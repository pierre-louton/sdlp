<?php
defined( 'ABSPATH' ) || exit;

/**
 * E-mails envoyés par le plugin aux candidats (texte brut, via wp_mail() donc Fluent SMTP).
 *
 * Fluent CRM Free n'offre aucun déclencheur d'automation pour les événements du plugin :
 * ces e-mails sont donc envoyés ici, indépendamment de Fluent CRM.
 *
 *  - paiement_confirme : tout de suite, depuis le webhook Stripe (un seul destinataire).
 *  - relance_paiement  : J-10 / J-5 avant la clôture des dépôts, par la file d'envoi.
 *  - resultats         : à la clôture du jury, un e-mail par candidat ayant au moins une
 *                        photo payée, par la file d'envoi.
 *
 * Sujet et texte modifiables dans Photo Contest → Paramètres (vide = texte par défaut),
 * chaque e-mail peut être désactivé.
 *
 * File d'envoi : chaque envoi groupé (« lot ») est une liste figée de user_id, stockée en
 * option, avec un curseur sauvegardé après chaque e-mail. Le cron CRON_FILE envoie au plus
 * PAR_PASSAGE e-mails (ou TEMPS_MAX secondes) puis se reprogramme : un passage interrompu
 * reprend où il s'est arrêté, sans doublon. Les données (panier, résultats) sont lues au
 * moment de l'envoi.
 */
class PC_Mailer {

    public const CRON_FILE   = 'pc_cron_envoi_mails';
    private const OPT_LOTS   = 'pc_mails_lots';        // [ lot_id => [ type, total, cree_le, commun ] ]
    private const OPT_IDS    = 'pc_mails_lot_ids_';    // + lot_id : int[] destinataires (figé)
    private const OPT_POS    = 'pc_mails_lot_pos_';    // + lot_id : nombre de destinataires traités
    private const OPT_FAITS  = 'pc_mails_lots_faits';  // [ lot_id => terminé le ] (anti-doublon)
    private const PAR_PASSAGE = 100;
    private const TEMPS_MAX   = 25;
    private const DELAI_SUITE = 60;

    public const TYPES = [ 'paiement_confirme', 'relance_paiement', 'resultats' ];

    private static ?self $instance = null;

    public static function get_instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( self::CRON_FILE, [ $this, 'traiter_file' ] );
        // Filet de sécurité : un lot en cours sans passage programmé (événement perdu,
        // plugin désactivé puis réactivé…) est relancé. OPT_LOTS est autoloadée : coût nul.
        add_action( 'init', function () {
            if ( get_option( self::OPT_LOTS ) ) {
                $this->programmer_passage( 5 );
            }
        } );
    }

    // ──────────────────────────────────────────────────────────────────────
    // Modèles
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Libellés, variables et textes par défaut de chaque e-mail.
     *
     * @return array<string, array{titre:string, quand:string, variables:string, sujet:string, corps:string}>
     */
    public static function modeles(): array {
        $communes = '{prenom}, {nom_concours}, {edition}, {lien_espace}';
        return [
            'paiement_confirme' => [
                'titre'     => __( 'Paiement reçu', PC_TEXT_DOMAIN ),
                'quand'     => __( 'Envoyé dès que Stripe confirme un paiement.', PC_TEXT_DOMAIN ),
                'variables' => $communes . ', {nb_photos}, {montant}',
                'sujet'     => __( '[{nom_concours}] Paiement reçu', PC_TEXT_DOMAIN ),
                'corps'     => __( "Bonjour {prenom},\n\nNous avons bien reçu votre paiement de {montant} pour {nb_photos} photo(s). Elles seront présentées au jury.\n\nVotre espace candidat :\n{lien_espace}\n\nMerci de votre participation,\nL'équipe {nom_concours}", PC_TEXT_DOMAIN ),
            ],
            'relance_paiement'  => [
                'titre'     => __( 'Relance des photos non réglées', PC_TEXT_DOMAIN ),
                'quand'     => __( 'Envoyé aux candidats ayant au moins une photo non réglée, aux jours de relance réglés plus haut (J-10 / J-5 avant la clôture des dépôts).', PC_TEXT_DOMAIN ),
                'variables' => $communes . ', {nb_photos}, {montant}, {date_cloture}, {jours}',
                'sujet'     => __( '[{nom_concours}] Plus que {jours} jours pour régler vos photos', PC_TEXT_DOMAIN ),
                'corps'     => __( "Bonjour {prenom},\n\nVous avez déposé {nb_photos} photo(s) qui ne sont pas encore réglées ({montant}). Seules les photos réglées sont présentées au jury.\n\nLes dépôts ferment le {date_cloture}. Vous pouvez régler depuis votre espace candidat :\n{lien_espace}\n\nL'équipe {nom_concours}", PC_TEXT_DOMAIN ),
            ],
            'resultats'         => [
                'titre'     => __( 'Résultats du jury', PC_TEXT_DOMAIN ),
                'quand'     => __( 'Envoyé à la clôture du jury, une fois par candidat, avec la liste de ses photos retenues et non retenues.', PC_TEXT_DOMAIN ),
                'variables' => $communes . ', {resultats}, {nb_retenues}',
                'sujet'     => __( '[{nom_concours}] Résultats du jury', PC_TEXT_DOMAIN ),
                'corps'     => __( "Bonjour {prenom},\n\nLe jury du concours {nom_concours} a terminé sa délibération.\n\n{resultats}\n\nVotre espace candidat :\n{lien_espace}\n\nMerci de votre participation,\nL'équipe {nom_concours}", PC_TEXT_DOMAIN ),
            ],
        ];
    }

    public static function est_actif( string $type ): bool {
        return (bool) PC_Settings::get( 'mail_' . $type . '_actif', true );
    }

    /** Sujet ou corps effectif : celui des réglages, sinon le texte par défaut. */
    public static function texte( string $type, string $partie ): string {
        $perso = trim( (string) PC_Settings::get( 'mail_' . $type . '_' . $partie, '' ) );
        return $perso !== '' ? $perso : self::modeles()[ $type ][ $partie ];
    }

    // ──────────────────────────────────────────────────────────────────────
    // Envoi unitaire
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Envoie l'e-mail $type à un candidat. Retourne true si wp_mail() l'a accepté,
     * false si désactivé, sans objet (rien à dire) ou en échec. Ne lève jamais d'exception.
     *
     * @param array $commun Données partagées par tout un lot (ex. date de clôture).
     */
    public function envoyer( string $type, int $user_id, array $commun = [] ): bool {
        if ( ! in_array( $type, self::TYPES, true ) || ! self::est_actif( $type ) ) {
            return false;
        }
        try {
            $user = get_userdata( $user_id );
            if ( ! $user || ! is_email( $user->user_email ) ) {
                return false;
            }
            $vars = $this->variables( $type, $user, $commun );
            if ( $vars === null ) {
                return false; // plus rien à annoncer (ex. panier réglé depuis)
            }
            $sujet = strtr( self::texte( $type, 'sujet' ), $vars );
            $corps = strtr( self::texte( $type, 'corps' ), $vars );
            $ok    = wp_mail( $user->user_email, wp_specialchars_decode( $sujet, ENT_QUOTES ), $corps );
            if ( ! $ok ) {
                error_log( "PC_Mailer: échec d'envoi « {$type} » (user {$user_id})" );
            }
            return $ok;
        } catch ( \Throwable $e ) {
            error_log( "PC_Mailer: erreur « {$type} » (user {$user_id}) : " . $e->getMessage() );
            return false;
        }
    }

    /**
     * Variables de remplacement, ou null si l'e-mail n'a plus d'objet.
     *
     * @return array<string,string>|null
     */
    private function variables( string $type, WP_User $user, array $commun ): ?array {
        $profil = PC_Profile::get_instance()->get_profile( $user->ID );
        $prenom = trim( (string) ( $profil['prenom'] ?? '' ) );
        $vars   = [
            '{prenom}'       => $prenom !== '' ? $prenom : $user->display_name,
            '{nom_concours}' => (string) PC_Settings::get( 'nom_concours', 'SDLP' ),
            '{edition}'      => (string) PC_Settings::get( 'edition', '' ),
            '{lien_espace}'  => $this->lien_espace(),
        ];

        switch ( $type ) {
            case 'paiement_confirme':
                $vars['{nb_photos}'] = (string) (int) ( $commun['nb_photos'] ?? 0 );
                $vars['{montant}']   = self::montant( (int) ( $commun['montant_cts'] ?? 0 ) );
                return $vars;

            case 'relance_paiement':
                $caddy = PC_Payments::get_instance()->get_caddy( $user->ID );
                if ( $caddy['nb_non_payees'] <= 0 ) {
                    return null;
                }
                $vars['{nb_photos}']    = (string) $caddy['nb_non_payees'];
                $vars['{montant}']      = self::montant( (int) $caddy['montant_du_cts'] );
                $vars['{date_cloture}'] = (string) ( $commun['date_cloture'] ?? '' );
                $vars['{jours}']        = (string) (int) ( $commun['jours'] ?? 0 );
                return $vars;

            case 'resultats':
                [ $retenues, $refusees ] = $this->photos_jugees( $user->ID );
                if ( ! $retenues && ! $refusees ) {
                    return null;
                }
                $vars['{resultats}']   = $this->texte_resultats( $retenues, $refusees );
                $vars['{nb_retenues}'] = (string) count( $retenues );
                return $vars;
        }
        return null;
    }

    /**
     * Titres des photos payées du candidat, séparées en retenues (au catalogue) et refusées.
     * Les photos jamais réglées n'ont pas été présentées au jury : elles sont ignorées.
     *
     * @return array{0:string[],1:string[]}
     */
    private function photos_jugees( int $user_id ): array {
        global $wpdb;
        $photos_t   = PC_Database::table( PC_Database::TABLE_PHOTOS );
        $payments_t = PC_Database::table( PC_Database::TABLE_PAYMENTS );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT p.titre, p.nom_fichier, p.statut FROM {$photos_t} p
             WHERE p.user_id = %d AND p.statut IN ( 'au_catalogue', 'retenue', 'refusee' )
               AND EXISTS ( SELECT 1 FROM {$payments_t} pay
                            WHERE pay.photo_id = p.id AND pay.statut_paiement = 'paiement_recu' )
             ORDER BY p.ordre_affichage, p.id",
            $user_id
        ), ARRAY_A ) ?: [];

        $retenues = $refusees = [];
        foreach ( $rows as $r ) {
            $titre = trim( (string) $r['titre'] ) !== '' ? (string) $r['titre'] : (string) $r['nom_fichier'];
            if ( $r['statut'] === 'refusee' ) {
                $refusees[] = $titre;
            } else {
                $retenues[] = $titre;
            }
        }
        return [ $retenues, $refusees ];
    }

    private function texte_resultats( array $retenues, array $refusees ): string {
        $blocs = [];
        if ( $retenues ) {
            $blocs[] = sprintf(
                /* translators: %d: nombre de photos */
                _n( 'Votre photo retenue pour l\'exposition et le catalogue (%d) :', 'Vos photos retenues pour l\'exposition et le catalogue (%d) :', count( $retenues ), PC_TEXT_DOMAIN ),
                count( $retenues )
            ) . "\n- " . implode( "\n- ", $retenues );
        } else {
            $blocs[] = __( 'Aucune de vos photos n\'a été retenue cette fois-ci.', PC_TEXT_DOMAIN );
        }
        if ( $refusees ) {
            $blocs[] = sprintf(
                /* translators: %d: nombre de photos */
                _n( 'Photo non retenue (%d) :', 'Photos non retenues (%d) :', count( $refusees ), PC_TEXT_DOMAIN ),
                count( $refusees )
            ) . "\n- " . implode( "\n- ", $refusees );
        }
        return implode( "\n\n", $blocs );
    }

    private function lien_espace(): string {
        $page_id = (int) get_option( 'pc_page_espace_candidat', 0 );
        return ( $page_id ? get_permalink( $page_id ) : '' ) ?: home_url( '/' );
    }

    public static function montant( int $centimes ): string {
        $devise = (string) PC_Settings::get( 'devise', 'EUR' );
        return number_format( $centimes / 100, 2, ',', ' ' ) . ' ' . ( strtoupper( $devise ) === 'EUR' ? '€' : $devise );
    }

    // ──────────────────────────────────────────────────────────────────────
    // File d'envoi
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Met en file un envoi groupé. Un lot_id déjà en cours ou déjà terminé est ignoré
     * (pas de second envoi des résultats si la clôture est relancée).
     *
     * @param int[] $user_ids
     * @return bool true si le lot a été créé.
     */
    public function planifier( string $lot_id, string $type, array $user_ids, array $commun = [] ): bool {
        $lot_id   = sanitize_key( $lot_id );
        $lots     = (array) get_option( self::OPT_LOTS, [] );
        $faits    = (array) get_option( self::OPT_FAITS, [] );
        $user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );

        if ( $lot_id === '' || isset( $lots[ $lot_id ] ) || isset( $faits[ $lot_id ] ) || ! in_array( $type, self::TYPES, true ) ) {
            return false;
        }
        if ( ! $user_ids || ! self::est_actif( $type ) ) {
            $faits[ $lot_id ] = time(); // rien à envoyer : marqué fait pour rester idempotent
            update_option( self::OPT_FAITS, $faits, false );
            return false;
        }

        update_option( self::OPT_IDS . $lot_id, $user_ids, false );
        update_option( self::OPT_POS . $lot_id, 0, false );
        $lots[ $lot_id ] = [ 'type' => $type, 'total' => count( $user_ids ), 'cree_le' => time(), 'commun' => $commun ];
        update_option( self::OPT_LOTS, $lots, true );

        $this->programmer_passage( 5 );
        return true;
    }

    /** Passage du cron : envoie la suite des lots en cours, dans la limite du passage. */
    public function traiter_file(): void {
        $debut  = microtime( true );
        $envois = 0;

        foreach ( array_keys( (array) get_option( self::OPT_LOTS, [] ) ) as $lot_id ) {
            $lots = (array) get_option( self::OPT_LOTS, [] );
            if ( ! isset( $lots[ $lot_id ] ) ) {
                continue;
            }
            $lot = $lots[ $lot_id ];
            $ids = (array) get_option( self::OPT_IDS . $lot_id, [] );
            $pos = (int) get_option( self::OPT_POS . $lot_id, 0 );

            while ( $pos < count( $ids ) ) {
                if ( $envois >= self::PAR_PASSAGE || ( microtime( true ) - $debut ) > self::TEMPS_MAX ) {
                    $this->programmer_passage( self::DELAI_SUITE );
                    return;
                }
                $user_id = (int) $ids[ $pos ];
                // Curseur avancé avant l'envoi : un passage coupé en plein envoi ne renvoie pas.
                update_option( self::OPT_POS . $lot_id, ++$pos, false );
                $this->envoyer( $lot['type'], $user_id, (array) $lot['commun'] );
                if ( $lot['type'] === 'relance_paiement' ) {
                    $this->notifier_relance_crm( $user_id, (array) $lot['commun'] );
                }
                $envois++;
            }
            $this->terminer_lot( $lot_id );
        }
    }

    /**
     * Compatibilité : le hook pc_relance_paiement reste émis pour Fluent CRM
     * (tags, ou automations si Fluent CRM Pro est installé un jour).
     */
    private function notifier_relance_crm( int $user_id, array $commun ): void {
        try {
            $caddy = PC_Payments::get_instance()->get_caddy( $user_id );
            if ( $caddy['nb_non_payees'] <= 0 ) {
                return;
            }
            do_action( 'pc_relance_paiement', $user_id, [
                'nb_non_payees'  => $caddy['nb_non_payees'],
                'montant_du_cts' => $caddy['montant_du_cts'],
                'date_cloture'   => (string) ( $commun['date_cloture_iso'] ?? '' ),
                'profil_url'     => $this->lien_espace(),
                'rang'           => (int) ( $commun['rang'] ?? 0 ),
            ] );
        } catch ( \Throwable $e ) {
            // Une panne côté CRM ne doit jamais bloquer la file d'envoi.
            error_log( "PC_Mailer: hook pc_relance_paiement (user {$user_id}) : " . $e->getMessage() );
        }
    }

    private function terminer_lot( string $lot_id ): void {
        $lots  = (array) get_option( self::OPT_LOTS, [] );
        $faits = (array) get_option( self::OPT_FAITS, [] );
        unset( $lots[ $lot_id ] );
        $faits[ $lot_id ] = time();
        update_option( self::OPT_LOTS, $lots, true );
        update_option( self::OPT_FAITS, $faits, false );
        delete_option( self::OPT_IDS . $lot_id );
        delete_option( self::OPT_POS . $lot_id );
    }

    private function programmer_passage( int $delai ): void {
        if ( ! wp_next_scheduled( self::CRON_FILE ) ) {
            wp_schedule_single_event( time() + $delai, self::CRON_FILE );
        }
    }

    /**
     * État des lots en cours, pour l'admin.
     *
     * @return array<string, array{type:string, total:int, envoyes:int, cree_le:int}>
     */
    public function etat_file(): array {
        $etat = [];
        foreach ( (array) get_option( self::OPT_LOTS, [] ) as $lot_id => $lot ) {
            $etat[ $lot_id ] = [
                'type'    => (string) $lot['type'],
                'total'   => (int) $lot['total'],
                'envoyes' => (int) get_option( self::OPT_POS . $lot_id, 0 ),
                'cree_le' => (int) $lot['cree_le'],
            ];
        }
        return $etat;
    }

    /** Identifiant du lot « résultats » de l'édition en cours (un seul envoi par édition). */
    public static function lot_resultats(): string {
        $edition = trim( (string) PC_Settings::get( 'edition', '' ) );
        return 'resultats_' . sanitize_key( $edition !== '' ? $edition : wp_date( 'Y' ) );
    }
}
