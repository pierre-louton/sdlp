<?php
defined( 'ABSPATH' ) || exit;

/**
 * Module Inscription & Vérification Email.
 *
 * Nouveau flux candidat :
 *  1. Inscription sur /connexion/ → compte créé, email de vérification envoyé
 *  2. Clic sur le lien de vérification → email_verifie = 1
 *  3. Redirection vers profil → complétion + acceptation du règlement
 *  4. Accès galerie immédiat (dépôt libre après acceptation du règlement)
 *
 * Anti-fraude :
 *  - Rate limiting inscription : 3 comptes max / IP / 24h
 *  - Email unique (WordPress natif)
 *  - Vérification email obligatoire avant tout accès
 */
class PC_Registration {

    /** Délai minimal entre deux envois du lien de vérification à un même candidat. */
    public const DELAI_RENVOI_VERIF = 15 * MINUTE_IN_SECONDS;

    /** Événement cron qui traite une vérification d'email hors de plugins_loaded (voir handle_verify_email). */
    public const CRON_EMAIL_VERIFIE = 'pc_cron_email_verifie';

    private static ?self $instance = null;

    public static function get_instance(): self {
        self::$instance ??= new self();
        return self::$instance;
    }

    private function __construct() {
        // Enregistrement de la query var pour le lien de vérification
        add_action( 'init',               [ $this, 'register_verify_endpoint' ] );

        // CRITIQUE : intercepter le lien de vérification AVANT Elementor.
        // Le module image-loading-optimization d'Elementor démarre un output buffer
        // très tôt sur 'init' qui empêche ensuite tout envoi de header.
        // 'plugins_loaded' priorité 20 = APRÈS pc_load_plugin (qui crée nos classes
        // sur plugins_loaded sans priorité = 10) mais AVANT que 'init' ne démarre.
        add_action( 'plugins_loaded',     [ $this, 'handle_verify_email' ], 20 );

        // Page d'inscription publique : redirection du candidat connecté et en-têtes anti-cache.
        // Même contrainte qu'handle_verify_email (headers) : plugins_loaded 20.
        add_action( 'plugins_loaded',     [ $this, 'preparer_page_inscription' ], 20 );

        // AJAX inscription
        add_action( 'wp_ajax_nopriv_pc_register', [ $this, 'ajax_register' ] );

        // Refuser la connexion d'un candidat dont l'email n'est pas vérifié.
        // Priorité 40 : après PC_Security::limiter_tentatives (30), donc uniquement
        // quand le mot de passe est correct — aucune information sur l'existence du compte.
        add_filter( 'authenticate', [ $this, 'bloquer_email_non_verifie' ], 40 );

        // AJAX : renvoi du lien depuis la page profil (candidat connecté, email non vérifié)
        add_action( 'wp_ajax_pc_renvoyer_verification', [ $this, 'ajax_renvoyer_verification' ] );

        // Traitement différé de la vérification d'email (après un init complet)
        add_action( self::CRON_EMAIL_VERIFIE, [ $this, 'traiter_email_verifie' ] );
    }

    /**
     * Filtre authenticate : un candidat dont l'email n'est pas vérifié ne peut pas
     * se connecter. Le lien de vérification lui est renvoyé (au plus une fois
     * par DELAI_RENVOI_VERIF, pour ne pas spammer sa boîte ni le SMTP).
     *
     * @param WP_User|WP_Error|null $user
     * @return WP_User|WP_Error|null
     */
    public function bloquer_email_non_verifie( mixed $user ): mixed {
        if ( ! $user instanceof WP_User || ! in_array( PC_ROLE_CANDIDAT, (array) $user->roles, true ) ) {
            return $user;
        }
        if ( self::get_etape( $user->ID ) !== 'email_non_verifie' ) {
            return $user;
        }

        $message = __( 'Votre adresse email n\'est pas encore confirmée.', PC_TEXT_DOMAIN )
            . ' ' . $this->message_renvoi( $this->renvoyer_lien_verification( $user->ID ) );

        return new WP_Error( 'pc_email_non_verifie', $message );
    }

    /**
     * Renvoie le lien de vérification, sauf si un lien est parti il y a moins de
     * DELAI_RENVOI_VERIF (renvoyer invaliderait le lien précédent).
     *
     * @return string 'envoye' | 'deja_envoye' | 'echec'
     */
    public function renvoyer_lien_verification( int $user_id ): string {
        if ( get_transient( 'pc_verif_renvoi_' . $user_id ) ) {
            return 'deja_envoye';
        }
        $user = get_userdata( $user_id );
        if ( ! $user ) {
            return 'echec';
        }
        return $this->envoyer_email_verification( $user_id, $user->user_email ) ? 'envoye' : 'echec';
    }

    /**
     * Message affiché au candidat selon le résultat de renvoyer_lien_verification().
     */
    private function message_renvoi( string $statut ): string {
        $minutes = (int) ( self::DELAI_RENVOI_VERIF / MINUTE_IN_SECONDS );
        return match ( $statut ) {
            'envoye'      => __( 'Nous venons de vous envoyer un lien de confirmation : cliquez dessus pour activer votre compte.', PC_TEXT_DOMAIN ),
            'deja_envoye' => sprintf(
                /* translators: %d : nombre de minutes */
                __( 'Un lien de confirmation vous a été envoyé il y a moins de %d minutes : vérifiez votre boîte de réception (et vos courriers indésirables).', PC_TEXT_DOMAIN ),
                $minutes
            ),
            default       => __( 'L\'envoi du lien de confirmation a échoué. Réessayez dans quelques minutes ou contactez l\'organisation.', PC_TEXT_DOMAIN ),
        };
    }

    // ──────────────────────────────────────────────────────────────────
    // Page d'inscription publique (option pc_page_inscription)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Sur la page d'inscription ([photo_contest_inscription]) :
     *  - candidat déjà connecté → redirection vers son profil ;
     *  - visiteur → en-têtes anti-cache : la page contient un nonce, une copie mise en
     *    cache (Nginx / AccelerateWP) le servirait expiré et l'inscription échouerait.
     *
     * Tourne sur plugins_loaded 20 : la requête n'est pas encore analysée, la page
     * est reconnue par son chemin (ou ?page_id=).
     */
    public function preparer_page_inscription(): void {
        if ( ! $this->est_page_inscription() ) {
            return;
        }

        if ( is_user_logged_in() ) {
            if ( ! PC_Roles::is_candidat() ) {
                return; // admin / jury : le shortcode affiche un aperçu ou un message
            }
            while ( ob_get_level() > 0 ) {
                ob_end_clean();
            }
            // URL construite sans get_permalink() (voir handle_verify_email)
            $profil_id = (int) get_option( 'pc_page_profil' );
            wp_safe_redirect( $profil_id ? home_url( '/?page_id=' . $profil_id ) : home_url( '/' ) );
            exit;
        }

        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true ); // plugins de cache WordPress
        }
        nocache_headers();                     // cache HTTP / Nginx
    }

    /**
     * La requête courante vise-t-elle la page d'inscription ?
     */
    private function est_page_inscription(): bool {
        $page_id = (int) get_option( 'pc_page_inscription' );
        if ( ! $page_id || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || is_admin() ) {
            return false;
        }

        if ( isset( $_GET['page_id'] ) && absint( $_GET['page_id'] ) === $page_id ) {
            return true;
        }

        $chemin = trim( (string) parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' );
        $base   = trim( (string) parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
        if ( $base !== '' && str_starts_with( $chemin . '/', $base . '/' ) ) {
            $chemin = trim( substr( $chemin, strlen( $base ) ), '/' );
        }

        return $chemin !== '' && rawurldecode( $chemin ) === get_page_uri( $page_id );
    }

    // ──────────────────────────────────────────────────────────────────
    // Inscription
    // ──────────────────────────────────────────────────────────────────

    /**
     * Traite le formulaire d'inscription depuis la page /connexion/.
     * Appelé en AJAX (nopriv) ou directement depuis handle_login_page.
     */
    public function inscrire( string $email, string $password, string $password2 ): array {
        // Validation basique
        if ( empty( $email ) || ! is_email( $email ) ) {
            return [ 'success' => false, 'message' => __( 'Adresse email invalide.', PC_TEXT_DOMAIN ) ];
        }
        if ( strlen( $password ) < 8 ) {
            return [ 'success' => false, 'message' => __( 'Le mot de passe doit contenir au moins 8 caractères.', PC_TEXT_DOMAIN ) ];
        }
        if ( $password !== $password2 ) {
            return [ 'success' => false, 'message' => __( 'Les mots de passe ne correspondent pas.', PC_TEXT_DOMAIN ) ];
        }

        // Email déjà utilisé
        if ( email_exists( $email ) ) {
            return [ 'success' => false, 'message' => __( 'Cette adresse email est déjà utilisée.', PC_TEXT_DOMAIN ) ];
        }

        // Rate limiting par IP
        $ip  = $this->get_ip();
        $key = 'pc_reg_' . md5( $ip );
        $nb  = (int) get_transient( $key );
        if ( $nb >= 3 ) {
            return [ 'success' => false, 'message' => __( 'Trop d\'inscriptions depuis cette adresse. Réessayez dans 24h.', PC_TEXT_DOMAIN ) ];
        }

        // Création du compte WordPress
        $username = $this->generer_username( $email );
        $user_id  = wp_create_user( $username, $password, $email );

        if ( is_wp_error( $user_id ) ) {
            return [ 'success' => false, 'message' => $user_id->get_error_message() ];
        }

        // Assigner le rôle candidat
        $user = new WP_User( $user_id );
        $user->set_role( PC_ROLE_CANDIDAT );

        // Créer le profil (vide, email non vérifié)
        global $wpdb;
        $table = PC_Database::table( PC_Database::TABLE_PROFILES );
        $wpdb->insert( $table, [
            'user_id'       => $user_id,
            'email_verifie' => 0,
            'profil_complet'=> 0,
        ] );

        // Incrémenter le compteur IP
        set_transient( $key, $nb + 1, DAY_IN_SECONDS );

        // Envoyer l'email de vérification.
        // Pas de contact Fluent CRM à ce stade : il est créé et ajouté à la liste
        // « Candidats » une fois l'email vérifié (hook pc_candidat_email_verifie).
        $this->envoyer_email_verification( $user_id, $email );

        return [
            'success' => true,
            'message' => __( 'Compte créé ! Vérifiez votre email pour activer votre accès.', PC_TEXT_DOMAIN ),
        ];
    }

    // ──────────────────────────────────────────────────────────────────
    // Vérification email
    // ──────────────────────────────────────────────────────────────────

    /**
     * Génère et envoie un token de vérification email.
     * Chaque envoi invalide le lien précédent : en cas de succès, un transient bloque
     * tout renvoi pendant DELAI_RENVOI_VERIF (voir renvoyer_lien_verification()).
     *
     * @return bool true si wp_mail() a accepté l'email.
     */
    public function envoyer_email_verification( int $user_id, string $email ): bool {
        global $wpdb;

        $token    = bin2hex( random_bytes( 32 ) );
        $expires  = date( 'Y-m-d H:i:s', time() + 48 * HOUR_IN_SECONDS );
        $table    = PC_Database::table( PC_Database::TABLE_EMAIL_TOKENS );

        // Supprimer les anciens tokens non utilisés pour cet utilisateur
        $wpdb->delete( $table, [ 'user_id' => $user_id, 'type' => 'email_verification', 'used' => 0 ] );

        $wpdb->insert( $table, [
            'user_id'    => $user_id,
            'token'      => $token,
            'type'       => 'email_verification',
            'expires_at' => $expires,
        ] );

        $verify_url   = add_query_arg( [ 'pc_verify_email' => $token ], home_url( '/' ) );
        $nom_concours = PC_Settings::get( 'nom_concours', 'SDLP' );

        $sujet = sprintf(
            __( '[%s] Confirmez votre adresse email', PC_TEXT_DOMAIN ),
            $nom_concours
        );

        $message = sprintf(
            __( "Bonjour,\n\nMerci de vous être inscrit au concours %s.\n\nCliquez sur le lien ci-dessous pour confirmer votre adresse email :\n\n%s\n\nCe lien est valable 48 heures.\n\nÀ bientôt,\nL'équipe %s", PC_TEXT_DOMAIN ),
            $nom_concours,
            $verify_url,
            $nom_concours
        );

        $envoye = wp_mail( $email, $sujet, $message );
        if ( $envoye ) {
            set_transient( 'pc_verif_renvoi_' . $user_id, 1, self::DELAI_RENVOI_VERIF );
        }
        return $envoye;
    }

    /**
     * Enregistre la query var pour le lien de vérification.
     */
    public function register_verify_endpoint(): void {
        add_filter( 'query_vars', fn( $v ) => array_merge( $v, [ 'pc_verify_email' ] ) );
    }

    /**
     * Traite le clic sur le lien de vérification email.
     * Lit le token depuis $_GET directement car l'URL est de type ?pc_verify_email=token.
     */
    public function handle_verify_email(): void {
        // Lire depuis $_GET directement — plus fiable que get_query_var pour les params GET simples
        $token = sanitize_text_field( $_GET['pc_verify_email'] ?? '' );
        if ( ! $token ) return;

        // Nettoyer tout output déjà bufferisé (Elementor, cache plugins…)
        // pour garantir que wp_set_auth_cookie() et wp_safe_redirect() peuvent
        // envoyer leurs headers sans déclencher "headers already sent".
        while ( ob_get_level() > 0 ) {
            ob_end_clean();
        }

        global $wpdb;
        $table = PC_Database::table( PC_Database::TABLE_EMAIL_TOKENS );

        // La comparaison expires_at > NOW() peut échouer sur des serveurs locaux
        // (WAMP, etc.) à cause d'un décalage de timezone entre PHP et MySQL.
        // On récupère le token sans filtrer sur la date et on compare côté PHP.
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE token = %s AND type = 'email_verification' AND used = 0",
            sanitize_text_field( $token )
        ), ARRAY_A );

        // Vérification de l'expiration côté PHP (évite les décalages timezone MySQL/PHP)
        if ( $row && strtotime( $row['expires_at'] ) < time() ) {
            $row = null; // expiré
        }

        if ( ! $row ) {
            // Token invalide ou expiré — rediriger vers la page de connexion
            $login_slug = PC_Settings::get( 'login_slug', 'connexion' );
            wp_safe_redirect( add_query_arg( 'pc_verify_error', '1', home_url( '/' . $login_slug . '/' ) ) );
            exit;
        }

        $user_id = (int) $row['user_id'];

        // Marquer le token comme utilisé, de façon atomique : si deux clics arrivent
        // en même temps, un seul obtient used 0 → 1 ; l'autre est traité comme un lien déjà utilisé.
        $consomme = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET used = 1 WHERE id = %d AND used = 0",
            (int) $row['id']
        ) );
        if ( ! $consomme ) {
            $login_slug = PC_Settings::get( 'login_slug', 'connexion' );
            wp_safe_redirect( add_query_arg( 'pc_verify_error', '1', home_url( '/' . $login_slug . '/' ) ) );
            exit;
        }

        // Marquer l'email comme vérifié
        $profiles = PC_Database::table( PC_Database::TABLE_PROFILES );
        $exists   = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$profiles} WHERE user_id = %d", $user_id ) );

        if ( $exists ) {
            $wpdb->update( $profiles, [ 'email_verifie' => 1 ], [ 'user_id' => $user_id ] );
        } else {
            $wpdb->insert( $profiles, [ 'user_id' => $user_id, 'email_verifie' => 1 ] );
        }

        // Les hooks métier (Fluent CRM…) sont différés : on est sur plugins_loaded et la
        // requête se termine par exit avant init, or Fluent CRM n'attache ses déclencheurs
        // d'automation que sur init. Le cron les exécute dans une requête complète.
        $planifie = wp_schedule_single_event( time(), self::CRON_EMAIL_VERIFIE, [ $user_id ], true );
        // duplicate_event = déjà planifié dans les 10 dernières minutes (double clic,
        // préchargement du lien par un antivirus de messagerie) : cas normal, rien à signaler.
        if ( is_wp_error( $planifie ) && $planifie->get_error_code() !== 'duplicate_event' ) {
            error_log( 'PC_Registration::handle_verify_email : planification impossible pour l\'utilisateur ' . $user_id . ' : ' . $planifie->get_error_message() );
        }

        // Connecter l'utilisateur automatiquement
        wp_set_auth_cookie( $user_id, false );
        wp_set_current_user( $user_id );

        // Rediriger vers le profil — construire l'URL directement sans get_permalink()
        // car get_permalink() peut déclencher des hooks 'init' indirects (rewrite rules)
        // qui rouvriraient les output buffers d'Elementor.
        $profil_page_id = (int) get_option( 'pc_page_profil' );
        $profil_url     = $profil_page_id
            ? home_url( '/?page_id=' . $profil_page_id )
            : home_url( '/' );
        wp_safe_redirect( add_query_arg( 'pc_email_verifie', '1', $profil_url ) );
        exit;
    }

    /**
     * Cron CRON_EMAIL_VERIFIE : déclenche les hooks métier d'une vérification d'email.
     */
    public function traiter_email_verifie( int $user_id ): void {
        if ( self::get_etape( $user_id ) === 'email_non_verifie' ) {
            return;
        }

        /**
         * Email du candidat vérifié (écouté par PC_Fluent_CRM : ajout à la liste « Candidats »).
         * Déclenché par le cron, jamais pendant plugins_loaded.
         *
         * @param int $user_id
         */
        do_action( 'pc_candidat_email_verifie', $user_id );

        // Compte historique dont le profil et le règlement étaient déjà faits :
        // la vérification de l'email est la dernière étape, l'inscription est terminée.
        // Si le cron passe en retard, le candidat a pu terminer entre-temps : le marqueur
        // de PC_Profile::marquer_inscription_terminee() évite alors un second déclenchement.
        if ( self::get_etape( $user_id ) === 'complet' ) {
            PC_Profile::get_instance()->marquer_inscription_terminee( $user_id );
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // Vérification du statut candidat
    // ──────────────────────────────────────────────────────────────────

    /**
     * Retourne l'étape actuelle du candidat dans le flux d'inscription.
     * Utilisé par PC_Profile pour déterminer la redirection.
     */
    public static function get_etape( int $user_id ): string {
        global $wpdb;
        $table   = PC_Database::table( PC_Database::TABLE_PROFILES );
        $profile = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d", $user_id ), ARRAY_A );

        if ( ! $profile )                      return 'email_non_verifie';
        if ( ! $profile['email_verifie'] )     return 'email_non_verifie';
        if ( ! $profile['profil_complet'] )    return 'profil_incomplet';
        if ( ! $profile['reglement_accepte'] ) return 'reglement_non_accepte';
        return 'complet';
    }

    /**
     * Le candidat a accès à la galerie uniquement si l'étape est 'complet'.
     */
    public static function peut_deposer( int $user_id ): bool {
        return self::get_etape( $user_id ) === 'complet';
    }

    // ──────────────────────────────────────────────────────────────────
    // AJAX inscription
    // ──────────────────────────────────────────────────────────────────

    public function ajax_register(): void {
        check_ajax_referer( 'pc_register_nonce', 'nonce' );

        $email  = sanitize_email( $_POST['email']     ?? '' );
        $pwd1   = $_POST['password']                  ?? '';
        $pwd2   = $_POST['password2']                 ?? '';

        $result = $this->inscrire( $email, $pwd1, $pwd2 );
        $result['success']
            ? wp_send_json_success( $result )
            : wp_send_json_error( $result );
    }

    /**
     * AJAX : renvoi du lien de vérification depuis la page profil.
     */
    public function ajax_renvoyer_verification(): void {
        check_ajax_referer( 'pc_renvoi_verif_nonce', 'nonce' );

        $user_id = get_current_user_id();
        if ( ! $user_id || ! PC_Roles::is_candidat( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Non autorisé.', PC_TEXT_DOMAIN ) ] );
        }
        if ( self::get_etape( $user_id ) !== 'email_non_verifie' ) {
            wp_send_json_error( [ 'message' => __( 'Votre adresse email est déjà confirmée.', PC_TEXT_DOMAIN ) ] );
        }

        $statut  = $this->renvoyer_lien_verification( $user_id );
        $message = $this->message_renvoi( $statut );
        $statut === 'echec'
            ? wp_send_json_error( [ 'message' => $message ] )
            : wp_send_json_success( [ 'message' => $message ] );
    }

    // ──────────────────────────────────────────────────────────────────
    // Utilitaires
    // ──────────────────────────────────────────────────────────────────

    private function generer_username( string $email ): string {
        $base = sanitize_user( strstr( $email, '@', true ), true );
        $base = preg_replace( '/[^a-z0-9]/', '', strtolower( $base ) ) ?: 'candidat';

        $username = $base;
        $i        = 1;
        while ( username_exists( $username ) ) {
            $username = $base . $i;
            $i++;
        }
        return $username;
    }

    private function get_ip(): string {
        foreach ( [ 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ] as $h ) {
            if ( ! empty( $_SERVER[ $h ] ) ) {
                $ip = trim( explode( ',', $_SERVER[ $h ] )[0] );
                if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) return $ip;
            }
        }
        return '0.0.0.0';
    }
}