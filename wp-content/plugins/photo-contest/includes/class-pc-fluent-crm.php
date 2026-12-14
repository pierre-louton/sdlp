<?php
defined( 'ABSPATH' ) || exit;

/**
 * Intégration Fluent CRM.
 *
 * Gère la synchronisation des candidats avec les listes Fluent CRM
 * et déclenche les séquences email selon les changements de statut photo.
 *
 * Séquences gérées :
 *  - Inscription          : candidat ajouté à la liste "Tous les candidats"
 *  - Retenue              : candidat ajouté à la liste "Retenus", email d'annonce
 *  - Refusée              : email de notification de refus
 *  - Paiement panier reçu : tag "payé" + automation de confirmation
 *  - Relance paiement     : automation de relance J-10 / J-5
 */
class PC_Fluent_CRM {

    private static ?self $instance = null;

    public static function get_instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Écoute des changements de statut photo
        add_action( 'pc_fluent_notify_statut', [ $this, 'on_statut_change' ], 10, 3 );

        // Ajout à la liste « Candidats » une fois l'email vérifié.
        // (Pas sur user_register : ce hook se déclenche dans wp_create_user(),
        // avant que PC_Registration n'attribue le rôle pc_candidat.)
        add_action( 'pc_candidat_email_verifie', [ $this, 'on_email_verifie' ] );

        // Synchronisation à chaque enregistrement du profil ou du règlement
        add_action( 'pc_profile_updated', [ $this, 'on_profile_updated' ] );

        // Paiement panier reçu (webhook Stripe) : tag payé + automation de confirmation
        add_action( 'pc_paiement_panier_recu', [ $this, 'on_paiement_panier_recu' ], 10, 2 );

        // Relance de paiement (cron J-10 / J-5)
        add_action( 'pc_relance_paiement', [ $this, 'on_relance_paiement' ], 10, 2 );
    }

    // ──────────────────────────────────────────────────────────────────────
    // Vérification disponibilité Fluent CRM
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Vérifie que Fluent CRM est installé et actif.
     */
    public function is_fluent_active(): bool {
        return defined( 'FLUENTCRM' ) && function_exists( 'FluentCrmApi' );
    }

    // ──────────────────────────────────────────────────────────────────────
    // Gestion des contacts
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Crée ou met à jour un contact Fluent CRM depuis un user WordPress.
     *
     * Consentement marketing (RGPD) : seule la case « Je souhaite être prévenu(e) du
     * prochain concours » du profil (opt_in_prochain) vaut consentement.
     *  - Nouveau contact (ou contact « pending ») : « transactional » sans la case
     *    (e-mails du concours et automations seulement, aucune campagne), « subscribed » avec.
     *  - Contact existant : son statut est conservé (abonnement obtenu par le club,
     *    désabonnement…), sauf case cochée → « subscribed ». Fluent CRM refuse de lui-même
     *    de réabonner un contact désabonné, rejeté ou plaignant.
     * La liste « Prochain concours » (fluent_list_prochain) suit la case dans les deux sens.
     * Choix validé : décocher la case retire de cette liste mais ne rétrograde pas un contact
     * « subscribed » (il a pu s'abonner ailleurs, ex. newsletter du club) ; le retrait complet
     * passe par le lien de désabonnement des e-mails Fluent CRM.
     */
    public function sync_contact( int $user_id, array $extra_data = [] ): ?object {
        if ( ! $this->is_fluent_active() ) {
            return null;
        }

        $user    = get_userdata( $user_id );
        $profile = PC_Profile::get_instance()->get_profile( $user_id );

        if ( ! $user ) {
            return null;
        }

        // Une erreur Fluent CRM ne doit jamais remonter aux appelants (webhook Stripe, relances, AJAX profil).
        try {
            return $this->sync_contact_fluent( $user, $profile, $extra_data );
        } catch ( \Throwable $e ) {
            error_log( 'PC_Fluent_CRM::sync_contact error (user ' . $user_id . '): ' . $e->getMessage() );
            return null;
        }
    }

    /** Corps de sync_contact(), voir sa documentation. */
    private function sync_contact_fluent( WP_User $user, ?array $profile, array $extra_data ): ?object {
        $opt_in     = ! empty( $profile['opt_in_prochain'] );
        $contactApi = FluentCrmApi( 'contacts' );
        $existant   = $contactApi->getContact( $user->user_email );

        $contact_data = array_merge( [
            'email'      => $user->user_email,
            'first_name' => $profile['prenom'] ?? $user->first_name,
            'last_name'  => $profile['nom']    ?? $user->last_name,
            'phone'      => $profile['telephone'] ?? '',
            'address_line_1' => $profile['adresse_rue'] ?? '',
            'city'           => $profile['ville'] ?? '',
            'country'        => $profile['pays'] ?? '',
        ], $extra_data );

        if ( ! $existant ) {
            $contact_data['source'] = 'photo-contest';
        }
        if ( $opt_in ) {
            $contact_data['status'] = 'subscribed';
        } elseif ( ! $existant || $existant->status === 'pending' ) {
            $contact_data['status'] = 'transactional';
        }

        $contact = $contactApi->createOrUpdate( $contact_data );
        if ( ! $contact ) {
            return null;
        }

        if ( $profile !== null ) {
            $this->sync_liste_prochain( $contact, $opt_in );
        }
        return $contact;
    }

    /**
     * Aligne l'appartenance à la liste « Prochain concours » sur la case du profil.
     * Sans liste configurée : rien. Attacher/détacher sont sans effet si rien ne change.
     */
    private function sync_liste_prochain( object $contact, bool $opt_in ): void {
        $list_id = (int) PC_Settings::get( 'fluent_list_prochain', 0 );
        if ( ! $list_id ) {
            return;
        }
        if ( $opt_in ) {
            $contact->attachLists( [ $list_id ] );
        } else {
            $contact->detachLists( [ $list_id ] );
        }
    }

    /**
     * Ajoute un contact à une liste Fluent CRM par son ID.
     */
    public function add_to_list( int $user_id, int $list_id ): void {
        if ( ! $this->is_fluent_active() || ! $list_id ) {
            return;
        }

        $contact = $this->sync_contact( $user_id );
        if ( $contact ) {
            $contact->attachLists( [ $list_id ] );
        }
    }

    /**
     * Ajoute un tag Fluent CRM à un contact.
     */
    public function add_tag( int $user_id, int $tag_id ): void {
        if ( ! $this->is_fluent_active() || ! $tag_id ) {
            return;
        }

        $contact = $this->sync_contact( $user_id );
        if ( $contact ) {
            $contact->attachTags( [ $tag_id ] );
        }
    }

    // ──────────────────────────────────────────────────────────────────────
    // Hooks WordPress
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Email vérifié : création/mise à jour du contact + ajout à la liste « Candidats ».
     * Sans liste configurée, le contact est tout de même synchronisé.
     * Appelé par le cron PC_Registration::CRON_EMAIL_VERIFIE (requête complète, après init).
     */
    public function on_email_verifie( int $user_id ): void {
        $user = get_userdata( $user_id );
        if ( ! $user || ! in_array( PC_ROLE_CANDIDAT, (array) $user->roles, true ) ) {
            return;
        }

        try {
            $list_id = (int) PC_Settings::get( 'fluent_list_candidats', 0 );
            if ( $list_id ) {
                $this->add_to_list( $user_id, $list_id ); // inclut sync_contact()
            } else {
                $this->sync_contact( $user_id );
            }
        } catch ( \Throwable $e ) {
            error_log( 'PC_Fluent_CRM::on_email_verifie error: ' . $e->getMessage() );
        }
    }

    /**
     * Profil ou règlement enregistré : mise à jour des données de contact.
     * Une erreur Fluent CRM ne doit pas faire échouer l'enregistrement (réponse AJAX).
     */
    public function on_profile_updated( int $user_id ): void {
        try {
            $this->sync_contact( $user_id );
        } catch ( \Throwable $e ) {
            error_log( 'PC_Fluent_CRM::on_profile_updated error: ' . $e->getMessage() );
        }
    }

    /**
     * Sur changement de statut photo : déclenche la séquence correspondante.
     *
     * @param int    $user_id   Propriétaire de la photo
     * @param int    $photo_id
     * @param string $nouveau_statut
     */
    public function on_statut_change( int $user_id, int $photo_id, string $nouveau_statut ): void {
        if ( ! $this->is_fluent_active() ) {
            return;
        }

        switch ( $nouveau_statut ) {

            case 'retenue':
                // Ajout à la liste "Retenus"
                $list_retenus = (int) PC_Settings::get( 'fluent_list_retenus', 0 );
                $this->add_to_list( $user_id, $list_retenus );

                // Déclenchement de l'automation "photo retenue"
                $this->fire_automation( $user_id, 'pc_photo_retenue', [
                    'photo_id' => $photo_id,
                ] );
                break;

            case 'refusee':
                $this->fire_automation( $user_id, 'pc_photo_refusee', [
                    'photo_id' => $photo_id,
                ] );
                break;

            case 'au_catalogue':
                $this->fire_automation( $user_id, 'pc_photo_au_catalogue', [
                    'photo_id' => $photo_id,
                ] );
                break;
        }
    }

    // ──────────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Déclenche une automation Fluent CRM via un événement custom.
     * Les automations doivent être configurées dans Fluent CRM avec
     * le trigger "Custom Event" correspondant aux slugs utilisés ici.
     *
     * @param int    $user_id
     * @param string $event_slug  Slug de l'événement Fluent CRM
     * @param array  $event_data  Données passées à l'automation
     */
    private function fire_automation( int $user_id, string $event_slug, array $event_data = [] ): void {
        if ( ! $this->is_fluent_active() ) {
            return;
        }

        $contact = $this->sync_contact( $user_id );
        if ( ! $contact ) {
            return;
        }

        /**
         * Déclenche un événement custom Fluent CRM.
         * Dans Fluent CRM, créer une automation avec le déclencheur
         * "Custom Action Hook" et saisir le nom de l'action (ex: pc_photo_retenue).
         */
        try {
            // Méthode 1 : hook WordPress direct (compatible toutes versions)
            do_action( $event_slug, $contact, $event_data );

            // Méthode 2 : trigger Fluent CRM natif (Fluent CRM 2.7+)
            do_action( 'fluentcrm_fire_custom_trigger', $event_slug, $contact->id, $event_data );

        } catch ( \Exception $e ) {
            // Ne pas bloquer le flux principal si Fluent CRM échoue
            error_log( 'PC_Fluent_CRM::fire_automation error: ' . $e->getMessage() );
        }
    }

    /**
     * Webhook panier : pose le tag « payé » Fluent CRM pour le candidat + automation de confirmation.
     *
     * @param int $user_id
     * @param int $tag_id   ID du tag Fluent CRM à poser (0 = pas de tag configuré)
     */
    public function on_paiement_panier_recu( int $user_id, int $tag_id ): void {
        if ( $tag_id > 0 ) {
            $this->add_tag( $user_id, $tag_id );
        }
        $this->fire_automation( $user_id, 'pc_paiement_confirme', [] );
    }

    /**
     * Relance de paiement (J-10 / J-5 avant clôture des dépôts) : déclenche l'automation
     * Fluent CRM `pc_relance_paiement` avec le détail du caddy. Dégradation gracieuse si absent.
     *
     * fire_automation() émet lui-même do_action( 'pc_relance_paiement', $contact, … ) pour les
     * automations Fluent CRM : ce gestionnaire reçoit donc aussi cet écho (contact au lieu d'un
     * user_id), qu'il doit ignorer sous peine de TypeError / récursion.
     *
     * @param int|mixed $user_id
     * @param array     $data  Clés : nb_non_payees, montant_du_cts, date_cloture, profil_url, rang
     */
    public function on_relance_paiement( mixed $user_id, mixed $data = [] ): void {
        if ( ! is_int( $user_id ) || ! is_array( $data ) ) {
            return; // écho de fire_automation()
        }
        $this->fire_automation( $user_id, 'pc_relance_paiement', [
            'nb_non_payees' => (int) ( $data['nb_non_payees'] ?? 0 ),
            'montant'       => number_format( (int) ( $data['montant_du_cts'] ?? 0 ) / 100, 2, ',', ' ' ) . ' €',
            'date_cloture'  => (string) ( $data['date_cloture'] ?? '' ),
            'profil_url'    => (string) ( $data['profil_url'] ?? '' ),
            'rang'          => (int) ( $data['rang'] ?? 0 ),
        ] );
    }

    // ──────────────────────────────────────────────────────────────────────
    // Export / stats (utilisé par le back-office)
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Retourne le nombre de contacts dans une liste Fluent CRM.
     */
    public function count_list_contacts( int $list_id ): int {
        if ( ! $this->is_fluent_active() || ! $list_id ) {
            return 0;
        }

        $list = FluentCrmApi( 'lists' )->find( $list_id );
        return $list ? (int) $list->countSubscribers() : 0;
    }

    /**
     * Retourne toutes les listes Fluent CRM disponibles (pour le sélecteur admin).
     */
    public function get_all_lists(): array {
        if ( ! $this->is_fluent_active() ) {
            return [];
        }

        $lists = [];
        foreach ( FluentCrmApi( 'lists' )->all() as $l ) { // Collection Fluent CRM, pas un tableau
            $lists[] = [ 'id' => (int) $l->id, 'label' => $l->title ];
        }
        return $lists;
    }

    /**
     * Retourne tous les tags Fluent CRM disponibles (pour le sélecteur admin).
     */
    public function get_all_tags(): array {
        if ( ! $this->is_fluent_active() ) {
            return [];
        }

        $tags = [];
        foreach ( FluentCrmApi( 'tags' )->all() as $t ) { // Collection Fluent CRM, pas un tableau
            $tags[] = [ 'id' => (int) $t->id, 'label' => $t->title ];
        }
        return $tags;
    }
}