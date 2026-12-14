<?php
defined( 'ABSPATH' ) || exit;

/**
 * Gestion des profils candidats.
 *
 * Responsabilités :
 *  - Création / mise à jour du profil étendu (table pc_profiles)
 *  - Détection de profil incomplet → redirection à la première connexion
 *  - Validation et enregistrement du règlement
 *  - Compatibilité WPML/Polylang pour les pages de redirection
 */
class PC_Profile {

    private static ?self $instance = null;

    public static function get_instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Interception après login pour complétion du profil
        add_action( 'wp_login',            [ $this, 'redirect_on_login' ], 10, 2 );
        add_action( 'template_redirect',   [ $this, 'enforce_profile_completion' ] );

        // AJAX : sauvegarde du profil
        add_action( 'wp_ajax_pc_save_profile',   [ $this, 'ajax_save_profile' ] );
        add_action( 'wp_ajax_pc_accept_reglement', [ $this, 'ajax_accept_reglement' ] );
    }

    // ──────────────────────────────────────────────────────────────────────
    // Lecture / écriture BDD
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Retourne le profil d'un utilisateur (ou null si inexistant).
     */
    public function get_profile( int $user_id ): ?array {
        global $wpdb;
        $table = PC_Database::table( PC_Database::TABLE_PROFILES );
        $row   = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d", $user_id ),
            ARRAY_A
        );
        return $row ?: null;
    }

    /**
     * Crée ou met à jour le profil d'un utilisateur.
     *
     * @param int   $user_id
     * @param array $data    Champs du profil (validés avant l'appel)
     */
    public function save_profile( int $user_id, array $data ): bool {
        global $wpdb;
        $table   = PC_Database::table( PC_Database::TABLE_PROFILES );
        $exists  = $this->get_profile( $user_id );

        $allowed_fields = [
            'prenom', 'nom', 'date_naissance',
            'adresse_rue', 'code_postal', 'ville', 'pays', 'telephone',
        ];

        $sanitized = [];
        foreach ( $allowed_fields as $field ) {
            if ( isset( $data[ $field ] ) ) {
                $sanitized[ $field ] = sanitize_text_field( $data[ $field ] );
            }
        }

        // Opt-in « prochain concours » : booléen transmis explicitement (0/1) par le formulaire.
        if ( array_key_exists( 'opt_in_prochain', $data ) ) {
            $sanitized['opt_in_prochain'] = ! empty( $data['opt_in_prochain'] ) ? 1 : 0;
        }

        if ( empty( $sanitized ) ) {
            return false;
        }

        // Marquer le profil complet si tous les champs obligatoires sont renseignés
        $sanitized['profil_complet'] = $this->is_profile_data_complete( $sanitized ) ? 1 : 0;

        $etait_complet = $this->is_profile_complete( $user_id );

        if ( $exists ) {
            $wpdb->update( $table, $sanitized, [ 'user_id' => $user_id ] );
        } else {
            $sanitized['user_id'] = $user_id;
            $wpdb->insert( $table, $sanitized );
        }

        // rows_affected = 0 quand les données sont identiques — on vérifie l'absence d'erreur SQL
        $ok = $wpdb->last_error === '';

        if ( $ok ) {
            $this->notifier( $user_id, $etait_complet );
        }
        return $ok;
    }

    /**
     * Après un enregistrement du profil ou du règlement :
     *  - pc_profile_updated à chaque enregistrement (PC_Fluent_CRM met à jour le contact) ;
     *  - pc_profile_completed une seule fois, au passage à « inscription terminée »
     *    (email vérifié, profil complet, règlement accepté).
     *
     * @param bool $etait_complet État de l'inscription AVANT l'enregistrement.
     */
    private function notifier( int $user_id, bool $etait_complet ): void {
        /**
         * Profil ou règlement enregistré.
         *
         * @param int $user_id
         */
        do_action( 'pc_profile_updated', $user_id );

        if ( ! $etait_complet && $this->is_profile_complete( $user_id ) ) {
            $this->marquer_inscription_terminee( $user_id );
        }
    }

    /**
     * Déclenche pc_profile_completed au plus une fois par candidat.
     * Le marqueur user meta pc_inscription_terminee protège contre un second
     * déclenchement : cron de vérification d'email en retard
     * (PC_Registration::traiter_email_verifie()) ou deux enregistrements simultanés.
     */
    public function marquer_inscription_terminee( int $user_id ): void {
        // add_user_meta( unique = true ) renvoie false si le marqueur existe déjà
        if ( ! add_user_meta( $user_id, 'pc_inscription_terminee', time(), true ) ) {
            return;
        }

        /**
         * Inscription terminée (email vérifié, profil complet, règlement accepté).
         * Déclenché une seule fois par candidat.
         *
         * @param int $user_id
         */
        do_action( 'pc_profile_completed', $user_id );
    }

    /**
     * Enregistre l'acceptation du règlement avec horodatage.
     */
    public function accept_reglement( int $user_id ): bool {
        global $wpdb;
        $table  = PC_Database::table( PC_Database::TABLE_PROFILES );
        $exists = $this->get_profile( $user_id );

        $data = [
            'reglement_accepte' => 1,
            'reglement_date'    => current_time( 'mysql' ),
        ];

        $etait_complet = $this->is_profile_complete( $user_id );

        if ( $exists ) {
            $wpdb->update( $table, $data, [ 'user_id' => $user_id ] );
        } else {
            $data['user_id'] = $user_id;
            $wpdb->insert( $table, $data );
        }

        // Comme save_profile() : on teste l'absence d'erreur SQL, pas le nombre de lignes
        $ok = $wpdb->last_error === '';

        if ( $ok ) {
            $this->notifier( $user_id, $etait_complet );
        }
        return $ok;
    }

    // ──────────────────────────────────────────────────────────────────────
    // Logique de complétion et redirection
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Vérifie si le candidat a terminé son inscription : email vérifié,
     * champs obligatoires renseignés et règlement accepté.
     * Conditionne l'accès à l'espace candidat et le dépôt de photos.
     * Source de vérité unique : PC_Registration::get_etape().
     */
    public function is_profile_complete( int $user_id ): bool {
        return PC_Registration::get_etape( $user_id ) === 'complet';
    }

    /**
     * Vérifie les données d'un profil sans passer par la BDD.
     */
    private function is_profile_data_complete( array $data ): bool {
        $required = [ 'prenom', 'nom', 'date_naissance', 'adresse_rue', 'code_postal', 'ville', 'pays', 'telephone' ];
        foreach ( $required as $field ) {
            if ( empty( $data[ $field ] ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Après le login d'un candidat, redirige vers la page de profil
     * si son profil n'est pas complet.
     */
    public function redirect_on_login( string $user_login, WP_User $user ): void {
        if ( ! in_array( PC_ROLE_CANDIDAT, (array) $user->roles, true ) ) {
            return;
        }

        if ( $this->is_profile_complete( $user->ID ) ) {
            return;
        }

        $profil_page_id = get_option( 'pc_page_profil' );
        if ( $profil_page_id ) {
            wp_safe_redirect( get_permalink( $profil_page_id ) );
            exit;
        }
    }

    /**
     * Sur chaque page front, force le candidat à compléter son profil
     * avant d'accéder à l'espace galerie.
     */
    public function enforce_profile_completion(): void {
        if ( ! is_user_logged_in() ) {
            return;
        }

        $user = wp_get_current_user();
        if ( ! in_array( PC_ROLE_CANDIDAT, (array) $user->roles, true ) ) {
            return;
        }

        // On ne bloque pas sur la page de profil elle-même
        $profil_page_id  = (int) get_option( 'pc_page_profil' );
        $espace_page_id  = (int) get_option( 'pc_page_espace_candidat' );
        $current_page_id = (int) get_queried_object_id();

        if ( $current_page_id === $profil_page_id ) {
            return;
        }

        // Si on est sur l'espace candidat et que le profil est incomplet → redirection
        if ( $current_page_id === $espace_page_id && ! $this->is_profile_complete( $user->ID ) ) {
            wp_safe_redirect( get_permalink( $profil_page_id ) );
            exit;
        }
    }

    // ──────────────────────────────────────────────────────────────────────
    // Handlers AJAX
    // ──────────────────────────────────────────────────────────────────────

    public function ajax_save_profile(): void {
        check_ajax_referer( 'pc_profile_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Non autorisé.', PC_TEXT_DOMAIN ) ] );
        }

        $user_id = get_current_user_id();
        $data    = $_POST; // filtré dans save_profile()

        if ( $this->save_profile( $user_id, $data ) ) {
            wp_send_json_success( [
                'message'          => __( 'Profil enregistré.', PC_TEXT_DOMAIN ),
                'profil_complet'   => $this->is_profile_complete( $user_id ),
            ] );
        } else {
            wp_send_json_error( [ 'message' => __( 'Erreur lors de la sauvegarde.', PC_TEXT_DOMAIN ) ] );
        }
    }

    public function ajax_accept_reglement(): void {
        check_ajax_referer( 'pc_reglement_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Non autorisé.', PC_TEXT_DOMAIN ) ] );
        }

        $user_id = get_current_user_id();

        if ( $this->accept_reglement( $user_id ) ) {
            wp_send_json_success( [
                'message' => __( 'Règlement accepté. Vous pouvez maintenant déposer vos photos.', PC_TEXT_DOMAIN ),
            ] );
        } else {
            wp_send_json_error( [ 'message' => __( 'Erreur lors de l\'enregistrement.', PC_TEXT_DOMAIN ) ] );
        }
    }
}
