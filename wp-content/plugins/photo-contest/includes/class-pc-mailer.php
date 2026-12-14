<?php
defined( 'ABSPATH' ) || exit;

/**
 * E-mails envoyés par le plugin aux candidats (texte brut, via wp_mail() donc Fluent SMTP).
 *
 * Fluent CRM Free n'offre aucun déclencheur d'automation pour les événements du plugin :
 * ces e-mails sont donc envoyés ici, indépendamment de Fluent CRM.
 *
 *  - paiement_confirme : après le webhook Stripe, par un événement cron immédiat
 *                        (CRON_PAIEMENT) pour ne pas ralentir la réponse à Stripe.
 *  - relance_paiement  : J-10 / J-5 avant la clôture des dépôts, par la file d'envoi,
 *                        uniquement entre HEURE_DEBUT et HEURE_FIN (heure du site).
 *  - resultats         : à la clôture du jury, un e-mail par candidat ayant au moins une
 *                        photo payée, par la file d'envoi. Un seul envoi par édition.
 *
 * Sujet et texte modifiables dans Photo Contest → Paramètres (vide = texte par défaut),
 * chaque e-mail peut être désactivé.
 *
 * File d'envoi : chaque envoi groupé (« lot ») a sa propre option (liste figée de user_id)
 * et son curseur. Le cron CRON_FILE prend un verrou atomique, envoie au plus PAR_PASSAGE
 * e-mails (ou TEMPS_MAX secondes) puis se reprogramme. L'état de la file est lu et écrit en
 * SQL direct (jamais via le cache d'options, qui peut être périmé d'un processus à l'autre).
 * Le curseur avance AVANT chaque envoi : deux passages ne renvoient jamais au même
 * destinataire ; en contrepartie, une erreur fatale en plein envoi (timeout, mémoire) peut
 * faire perdre cet e-mail, sans trace dans le journal. Les données (panier, résultats) sont
 * lues au moment de l'envoi.
 */
class PC_Mailer {

    public const CRON_FILE     = 'pc_cron_envoi_mails';
    public const CRON_PAIEMENT = 'pc_cron_mail_paiement';

    private const OPT_FILE    = 'pc_mails_file_';  // + lot_id : [ type, total, cree_le, commun, ids ]
    private const OPT_POS     = 'pc_mails_pos_';   // + lot_id : destinataires traités
    private const OPT_FAIT    = 'pc_mails_fait_';  // + lot_id : terminé le (anti-doublon)
    private const OPT_VERROU  = 'pc_mails_verrou'; // horodatage du passage en cours
    private const OPT_ACTIF   = 'pc_mails_actif';  // autoload : au moins un lot en file (filet)

    private const PAR_PASSAGE   = 100;
    private const TEMPS_MAX     = 25;
    private const DELAI_SUITE   = 60;
    private const VERROU_PERIME = 120; // sans progrès depuis 2 min : passage considéré mort
    private const HEURE_DEBUT   = 8;   // plage d'envoi des relances (filtre pc_mails_plage_relances)
    private const HEURE_FIN     = 21;

    public const TYPES = [ 'paiement_confirme', 'relance_paiement', 'resultats' ];

    private static ?self $instance = null;

    /** Valeur du verrou détenu par ce processus (null si aucun). */
    private ?string $verrou = null;

    public static function get_instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( self::CRON_FILE, [ $this, 'traiter_file' ] );
        add_action( self::CRON_PAIEMENT, [ $this, 'envoyer_paiement_confirme' ], 10, 3 );
        add_action( 'init', [ $this, 'filet_file' ] );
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
                'quand'     => __( 'Envoyé aux candidats ayant au moins une photo non réglée, aux jours de relance réglés plus haut (J-10 / J-5 avant la clôture des dépôts), entre 8 h et 21 h.', PC_TEXT_DOMAIN ),
                'variables' => $communes . ', {lien_paiement}, {nb_photos}, {montant}, {date_cloture}, {jours}',
                'sujet'     => __( '[{nom_concours}] Plus que {jours} jours pour régler vos photos', PC_TEXT_DOMAIN ),
                'corps'     => __( "Bonjour {prenom},\n\nVous avez déposé {nb_photos} photo(s) qui ne sont pas encore réglées ({montant}). Seules les photos réglées sont présentées au jury.\n\nLes dépôts ferment le {date_cloture}. Vous pouvez régler depuis votre profil, rubrique « Paiement de mes photos » :\n{lien_paiement}\n\nL'équipe {nom_concours}", PC_TEXT_DOMAIN ),
            ],
            'resultats'         => [
                'titre'     => __( 'Résultats du jury', PC_TEXT_DOMAIN ),
                'quand'     => __( 'Envoyé à la clôture du jury, une fois par candidat et par édition (réglage « Édition », sinon l\'année), avec la liste de ses photos retenues et non retenues.', PC_TEXT_DOMAIN ),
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
            // Textes stockés assainis (entités possibles) : décodés, l'e-mail est en texte brut.
            $sujet = wp_specialchars_decode( strtr( self::texte( $type, 'sujet' ), $vars ), ENT_QUOTES );
            $corps = wp_specialchars_decode( strtr( self::texte( $type, 'corps' ), $vars ), ENT_QUOTES );
            $ok    = wp_mail( $user->user_email, $sujet, $corps );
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
     * Confirmation de paiement, hors de la requête du webhook Stripe : la pose du tag CRM
     * et la réponse à Stripe ne dépendent pas de la lenteur du SMTP. Si le cron refuse
     * l'événement, envoi direct (après tout le reste du webhook).
     *
     * @param string $reference Référence Stripe : rend l'événement unique (WP fusionne
     *                          les événements identiques programmés à moins de 10 min).
     */
    public function planifier_paiement_confirme( int $user_id, int $nb_photos, int $montant_cts, string $reference ): void {
        if ( ! self::est_actif( 'paiement_confirme' ) || $nb_photos <= 0 ) {
            return;
        }
        $args = [ $user_id, [ 'nb_photos' => $nb_photos, 'montant_cts' => $montant_cts ], $reference ];
        $ok   = wp_schedule_single_event( time(), self::CRON_PAIEMENT, $args, true );
        if ( $ok !== true ) {
            $this->envoyer( 'paiement_confirme', $user_id, $args[1] );
        }
    }

    /** Callback de CRON_PAIEMENT. */
    public function envoyer_paiement_confirme( int $user_id, array $donnees = [], string $reference = '' ): void {
        $this->envoyer( 'paiement_confirme', $user_id, $donnees );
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
                $jours = self::jours_restants( (string) ( $commun['date_cloture_iso'] ?? '' ) );
                if ( $jours === null || $jours < 0 ) {
                    return null; // dépôts déjà fermés
                }
                $caddy = PC_Payments::get_instance()->get_caddy( $user->ID );
                if ( $caddy['nb_non_payees'] <= 0 ) {
                    return null;
                }
                $vars['{nb_photos}']    = (string) $caddy['nb_non_payees'];
                $vars['{montant}']      = self::montant( (int) $caddy['montant_du_cts'] );
                $vars['{date_cloture}'] = (string) ( $commun['date_cloture'] ?? '' );
                $vars['{jours}']        = (string) $jours; // recalculé à l'envoi : un lot qui passe minuit reste juste
                $vars['{lien_paiement}'] = $this->lien_paiement();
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

    /** Jours entiers entre aujourd'hui et une date Y-m-d (fuseau du site), null si invalide. */
    private static function jours_restants( string $date_iso ): ?int {
        if ( $date_iso === '' ) {
            return null;
        }
        try {
            $tz  = wp_timezone();
            $fin = ( new DateTimeImmutable( $date_iso, $tz ) )->setTime( 0, 0 );
            $auj = ( new DateTimeImmutable( 'now', $tz ) )->setTime( 0, 0 );
            return (int) $auj->diff( $fin )->format( '%r%a' );
        } catch ( \Exception $e ) {
            return null;
        }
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

    /**
     * Lien de l'espace candidat. get_permalink() est sans risque ici (aucun en-tête HTTP
     * envoyé : cron, webhook déjà répondu) et donne l'URL lisible attendue dans un e-mail.
     */
    private function lien_espace(): string {
        $page_id = (int) get_option( 'pc_page_espace_candidat', 0 );
        return ( $page_id ? get_permalink( $page_id ) : '' ) ?: home_url( '/' );
    }

    /**
     * Lien de paiement : le panier est sur la page profil (section #pcp-section-caddy),
     * pas dans l'espace candidat.
     */
    private function lien_paiement(): string {
        $page_id = (int) get_option( 'pc_page_profil', 0 );
        $url     = $page_id ? get_permalink( $page_id ) : '';
        return $url ? $url . '#pcp-section-caddy' : $this->lien_espace();
    }

    public static function montant( int $centimes ): string {
        $devise = (string) PC_Settings::get( 'devise', 'EUR' );
        return number_format( $centimes / 100, 2, ',', ' ' ) . ' ' . ( strtoupper( $devise ) === 'EUR' ? '€' : $devise );
    }

    // ──────────────────────────────────────────────────────────────────────
    // File d'envoi
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Met en file un envoi groupé.
     *
     * @param int[] $user_ids
     * @return string 'planifie' | 'deja_en_cours' | 'deja_fait' | 'desactive' | 'aucun' | 'invalide'
     *                Seul un lot terminé est marqué « fait » : un e-mail désactivé ou sans
     *                destinataire au moment de l'appel ne bloque pas un envoi ultérieur.
     */
    public function planifier( string $lot_id, string $type, array $user_ids, array $commun = [] ): string {
        $lot_id   = sanitize_key( $lot_id );
        $user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );

        if ( $lot_id === '' || ! in_array( $type, self::TYPES, true ) ) {
            return 'invalide';
        }
        if ( ! self::est_actif( $type ) ) {
            return 'desactive';
        }
        if ( $this->lire( self::OPT_FAIT . $lot_id ) !== null ) {
            return 'deja_fait';
        }
        if ( ! $user_ids ) {
            return 'aucun';
        }
        $lot = [ 'type' => $type, 'total' => count( $user_ids ), 'cree_le' => time(), 'commun' => $commun, 'ids' => $user_ids ];
        if ( ! $this->ajouter( self::OPT_FILE . $lot_id, maybe_serialize( $lot ) ) ) {
            return 'deja_en_cours';
        }
        // Le lot a pu se terminer entre la vérification et la création (terminer_lot écrit
        // « fait » avant de supprimer la file) : on ne le recrée pas.
        if ( $this->lire( self::OPT_FAIT . $lot_id ) !== null ) {
            $this->supprimer( self::OPT_FILE . $lot_id );
            return 'deja_fait';
        }
        $this->ecrire( self::OPT_POS . $lot_id, 0 );
        update_option( self::OPT_ACTIF, 1, true );
        $this->programmer_passage( 5 );
        return 'planifie';
    }

    /** Passage du cron : envoie la suite des lots en cours, sous verrou, dans la limite du passage. */
    public function traiter_file(): void {
        if ( ! $this->prendre_verrou() ) {
            $this->programmer_passage( self::DELAI_SUITE ); // un autre passage tourne
            return;
        }
        try {
            $debut   = microtime( true );
            $envois  = 0;
            $attente = null; // secondes avant l'ouverture de la plage horaire, si un lot attend

            foreach ( $this->lots() as $lot_id ) {
                $lot = $this->lire( self::OPT_FILE . $lot_id );
                if ( ! is_array( $lot ) || empty( $lot['ids'] ) ) {
                    $this->terminer_lot( $lot_id );
                    continue;
                }
                if ( $lot['type'] === 'relance_paiement' ) {
                    $delai = self::secondes_avant_plage();
                    if ( $delai > 0 ) {
                        $attente = $attente === null ? $delai : min( $attente, $delai );
                        continue;
                    }
                }
                $ids = (array) $lot['ids'];

                while ( ( $pos = (int) $this->lire( self::OPT_POS . $lot_id ) ) < count( $ids ) ) {
                    if ( $envois >= self::PAR_PASSAGE || ( microtime( true ) - $debut ) > self::TEMPS_MAX ) {
                        $this->programmer_passage( self::DELAI_SUITE );
                        return;
                    }
                    // Verrou perdu (passage resté bloqué plus de VERROU_PERIME, repris par un autre) : on s'arrête.
                    if ( ! $this->entretenir_verrou() ) {
                        return;
                    }
                    $user_id = (int) $ids[ $pos ];
                    $this->ecrire( self::OPT_POS . $lot_id, $pos + 1 ); // avant l'envoi : jamais de doublon
                    $this->envoyer( $lot['type'], $user_id, (array) $lot['commun'] );
                    if ( $lot['type'] === 'relance_paiement' ) {
                        $this->notifier_relance_crm( $user_id, (array) $lot['commun'] );
                    }
                    $envois++;
                }
                $this->terminer_lot( $lot_id );
            }

            if ( $attente !== null ) {
                $this->programmer_passage( $attente );
            } elseif ( ! $this->lots() ) {
                delete_option( self::OPT_ACTIF );
            }
        } finally {
            $this->rendre_verrou();
        }
    }

    /** Secondes avant l'ouverture de la plage d'envoi des relances (0 si on y est). */
    private static function secondes_avant_plage(): int {
        [ $debut, $fin ] = array_map( 'intval', (array) apply_filters( 'pc_mails_plage_relances', [ self::HEURE_DEBUT, self::HEURE_FIN ] ) ) + [ self::HEURE_DEBUT, self::HEURE_FIN ];
        $maintenant = new DateTimeImmutable( 'now', wp_timezone() );
        $heure      = (int) $maintenant->format( 'G' );
        if ( $heure >= $debut && $heure < $fin ) {
            return 0;
        }
        $ouverture = $maintenant->setTime( $debut, 0 );
        if ( $heure >= $fin ) {
            $ouverture = $ouverture->modify( '+1 day' );
        }
        return max( 60, $ouverture->getTimestamp() - $maintenant->getTimestamp() );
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
                'profil_url'     => $this->lien_paiement(),
                'rang'           => (int) ( $commun['rang'] ?? 0 ),
            ] );
        } catch ( \Throwable $e ) {
            // Une panne côté CRM ne doit jamais bloquer la file d'envoi.
            error_log( "PC_Mailer: hook pc_relance_paiement (user {$user_id}) : " . $e->getMessage() );
        }
    }

    private function terminer_lot( string $lot_id ): void {
        $this->ecrire( self::OPT_FAIT . $lot_id, time() );
        $this->supprimer( self::OPT_FILE . $lot_id );
        $this->supprimer( self::OPT_POS . $lot_id );
    }

    /**
     * Filet de sécurité (init) : un lot en file sans passage programmé (événement perdu,
     * plugin désactivé puis réactivé…) est relancé. OPT_ACTIF est autoloadée : coût nul.
     */
    public function filet_file(): void {
        if ( get_option( self::OPT_ACTIF ) ) {
            $this->programmer_passage( self::DELAI_SUITE );
        }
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
        foreach ( $this->lots() as $lot_id ) {
            $lot = $this->lire( self::OPT_FILE . $lot_id );
            if ( ! is_array( $lot ) ) {
                continue;
            }
            $etat[ $lot_id ] = [
                'type'    => (string) $lot['type'],
                'total'   => (int) $lot['total'],
                'envoyes' => (int) $this->lire( self::OPT_POS . $lot_id ),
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

    // ──────────────────────────────────────────────────────────────────────
    // Stockage de la file : SQL direct sur wp_options, sans cache d'options
    // ──────────────────────────────────────────────────────────────────────

    /** @return string[] lot_id des lots en file, du plus ancien au plus récent */
    private function lots(): array {
        global $wpdb;
        $noms = $wpdb->get_col( $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id",
            $wpdb->esc_like( self::OPT_FILE ) . '%'
        ) );
        return array_map( fn( $n ) => substr( $n, strlen( self::OPT_FILE ) ), $noms );
    }

    private function lire( string $nom ): mixed {
        global $wpdb;
        $v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $nom ) );
        return $v === null ? null : maybe_unserialize( $v );
    }

    private function ecrire( string $nom, mixed $valeur ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )
             ON DUPLICATE KEY UPDATE option_value = VALUES( option_value )",
            $nom, (string) maybe_serialize( $valeur )
        ) );
        wp_cache_delete( $nom, 'options' );
    }

    /** Création atomique : false si l'option existe déjà. $valeur est déjà sérialisée. */
    private function ajouter( string $nom, string $valeur ): bool {
        global $wpdb;
        $n = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )",
            $nom, $valeur
        ) );
        wp_cache_delete( $nom, 'options' );
        return 1 === (int) $n;
    }

    private function supprimer( string $nom ): void {
        global $wpdb;
        $wpdb->delete( $wpdb->options, [ 'option_name' => $nom ] );
        wp_cache_delete( $nom, 'options' );
    }

    /** Verrou atomique ; repris s'il n'a pas été entretenu depuis VERROU_PERIME secondes. */
    private function prendre_verrou(): bool {
        $jeton = self::jeton_verrou();
        if ( $this->ajouter( self::OPT_VERROU, $jeton ) ) {
            $this->verrou = $jeton;
            return true;
        }
        $ancien = (string) $this->lire( self::OPT_VERROU );
        if ( time() - (int) $ancien <= self::VERROU_PERIME ) {
            return false;
        }
        if ( $this->remplacer_verrou( $ancien, $jeton ) ) {
            $this->verrou = $jeton;
            return true;
        }
        return false;
    }

    /** Rafraîchit le verrou ; false s'il a été repris par un autre passage. */
    private function entretenir_verrou(): bool {
        if ( $this->verrou === null ) {
            return false;
        }
        $jeton = self::jeton_verrou();
        if ( ! $this->remplacer_verrou( $this->verrou, $jeton ) ) {
            $this->verrou = null;
            return false;
        }
        $this->verrou = $jeton;
        return true;
    }

    /** Ne libère que son propre verrou (jamais celui d'un passage qui l'aurait repris). */
    private function rendre_verrou(): void {
        global $wpdb;
        if ( $this->verrou !== null ) {
            $wpdb->delete( $wpdb->options, [ 'option_name' => self::OPT_VERROU, 'option_value' => $this->verrou ] );
            wp_cache_delete( self::OPT_VERROU, 'options' );
            $this->verrou = null;
        }
    }

    /** Remplacement conditionnel (compare-and-swap) de la valeur du verrou. */
    private function remplacer_verrou( string $attendu, string $nouveau ): bool {
        global $wpdb;
        return 1 === (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
            $nouveau, self::OPT_VERROU, $attendu
        ) );
    }

    /** « horodatage.aléa » : (int) donne l'âge du verrou, l'aléa rend chaque valeur unique. */
    private static function jeton_verrou(): string {
        return time() . '.' . wp_generate_password( 8, false );
    }
}
