<?php defined( 'ABSPATH' ) || exit;
class PC_Admin {
    /** Réglages Fluent CRM : listes et tag, par ID (0 = non configuré). */
    private const FLUENT_SETTINGS = [ 'fluent_list_candidats', 'fluent_list_retenus', 'fluent_list_prochain', 'fluent_tag_paye' ];

    private static ?self $instance = null;
    public static function get_instance(): self { self::$instance ??= new self(); return self::$instance; }
    private function __construct() {
        add_action( 'admin_menu',  [ $this, 'register_menus' ] );
        add_action( 'admin_init',  [ $this, 'maybe_upgrade_db' ] );
        add_action( 'admin_init',  [ $this, 'save_settings' ] );
        add_action( 'admin_notices', [ $this, 'stripe_notice' ] );
    }

    public function register_menus(): void {
        add_menu_page(
            __( 'Concours Photo', PC_TEXT_DOMAIN ),
            __( 'Concours Photo', PC_TEXT_DOMAIN ),
            'pc_manage_contest_settings',
            'photo-contest',
            [ $this, 'render_dashboard' ],
            'dashicons-format-gallery',
            30
        );
        add_submenu_page( 'photo-contest', __( 'Paramètres', PC_TEXT_DOMAIN ), __( 'Paramètres', PC_TEXT_DOMAIN ), 'pc_manage_contest_settings', 'photo-contest-settings', [ $this, 'render_settings' ] );
        add_submenu_page( 'photo-contest', __( 'Paiements', PC_TEXT_DOMAIN ), __( 'Paiements', PC_TEXT_DOMAIN ), 'pc_manage_payments', 'photo-contest-payments', [ $this, 'render_payments' ] );
    }

    public function render_dashboard(): void {
        $stats_pmt = PC_Payments::get_instance()->get_stats();
        $total_cts = (int) ( $stats_pmt['total_centimes'] ?? 0 );
        echo '<div class="wrap">';
        echo '<h1>' . esc_html__( 'Concours Photo — Tableau de bord', PC_TEXT_DOMAIN ) . '</h1>';
        echo '<table class="widefat" style="max-width:600px;margin-top:20px"><tbody>';
        printf( '<tr><th>%s</th><td><strong>%s</strong></td></tr>',
            esc_html__( 'Paiements reçus', PC_TEXT_DOMAIN ),
            esc_html( ( $stats_pmt['recus'] ?? 0 ) . ' (' . number_format( $total_cts / 100, 2, ',', ' ' ) . ' €)' )
        );
        printf( '<tr><th>%s</th><td>%s</td></tr>',
            esc_html__( 'En attente', PC_TEXT_DOMAIN ),
            esc_html( $stats_pmt['en_attente'] ?? 0 )
        );
        printf( '<tr><th>%s</th><td>%s</td></tr>',
            esc_html__( 'Échoués', PC_TEXT_DOMAIN ),
            esc_html( $stats_pmt['echoues'] ?? 0 )
        );
        echo '</tbody></table></div>';
    }

    public function render_settings(): void {
        $s = PC_Settings::all();
        echo '<div class="wrap"><h1>' . esc_html__( 'Paramètres du concours', PC_TEXT_DOMAIN ) . '</h1>';
        echo '<form method="post"><table class="form-table">';
        wp_nonce_field( 'pc_save_settings', 'pc_settings_nonce' );

        $fields = [
            'nom_concours'           => __( 'Nom du concours', PC_TEXT_DOMAIN ),
            'logo_url'               => __( 'URL du logo (depuis Médias WP)', PC_TEXT_DOMAIN ),
            'reglement_url'          => __( 'URL du règlement PDF (depuis Médias WP)', PC_TEXT_DOMAIN ),
            'edition'                => __( 'Édition', PC_TEXT_DOMAIN ),
            'quota_photos'           => __( 'Quota max photos par catégorie (par candidat)', PC_TEXT_DOMAIN ),
            'montant_participation_cts' => __( 'Montant par photo déposée (centimes, 200 = 2,00 €)', PC_TEXT_DOMAIN ),
            'devise'                 => __( 'Devise (ex: EUR)', PC_TEXT_DOMAIN ),
            'stripe_publishable_key' => __( 'Stripe — Clé publique (pk_...)', PC_TEXT_DOMAIN ),
            'stripe_secret_key'      => __( 'Stripe — Clé secrète (sk_...)', PC_TEXT_DOMAIN ),
            'stripe_webhook_secret'  => __( 'Stripe — Secret webhook (whsec_...)', PC_TEXT_DOMAIN ),
            'login_slug'             => __( 'URL de connexion (ex: connexion)', PC_TEXT_DOMAIN ),
            'catalogue_titre'        => __( 'Titre du catalogue', PC_TEXT_DOMAIN ),
            'catalogue_isbn'         => __( 'ISBN', PC_TEXT_DOMAIN ),
        ];

        foreach ( $fields as $key => $label ) {
            $val  = $s[ $key ] ?? '';
            $type = str_contains( $key, 'secret' ) || str_contains( $key, 'sk_' ) ? 'password' : 'text';
            printf(
                '<tr><th><label for="%1$s">%2$s</label></th><td><input class="regular-text" type="%4$s" id="%1$s" name="pc_settings[%1$s]" value="%3$s"></td></tr>',
                esc_attr( $key ), esc_html( $label ), esc_attr( $val ), esc_attr( $type )
            );
        }

        // Toggles
        $toggles = [
            'stripe_mode'     => [ __( 'Mode Stripe', PC_TEXT_DOMAIN ), 'test', 'live' ],
        ];
        foreach ( $toggles as $key => [ $label, $opt1, $opt2 ] ) {
            $val = $s[ $key ] ?? $opt1;
            printf( '<tr><th>%s</th><td><label><input type="radio" name="pc_settings[%s]" value="%s" %s> %s</label> &nbsp; <label><input type="radio" name="pc_settings[%s]" value="%s" %s> %s</label></td></tr>',
                esc_html( $label ),
                esc_attr( $key ), esc_attr( $opt1 ), checked( $val, $opt1, false ), esc_html( ucfirst( $opt1 ) ),
                esc_attr( $key ), esc_attr( $opt2 ), checked( $val, $opt2, false ), esc_html( ucfirst( $opt2 ) )
            );
        }

        // Checkboxes activations
        $checkboxes = [
            'depot_actif'     => __( 'Dépôt de photos actif', PC_TEXT_DOMAIN ),
            'jury_actif'      => __( 'Forcer l\'ouverture du jury (sinon auto à la clôture du dépôt)', PC_TEXT_DOMAIN ),
            'catalogue_actif' => __( 'Forcer l\'affichage du catalogue (sinon auto à la clôture de la délibération)', PC_TEXT_DOMAIN ),
        ];
        $cb_desc = [
            'jury_actif'      => __( 'Coché = jury ouvert immédiatement, quelles que soient les dates et l\'état de clôture (utile en test). Décoché = ouverture automatique dès la date de clôture du dépôt.', PC_TEXT_DOMAIN ),
            'catalogue_actif' => __( 'Coché = catalogue visible immédiatement (utile en test). Sinon activé automatiquement lors de la clôture de la délibération.', PC_TEXT_DOMAIN ),
        ];
        foreach ( $checkboxes as $key => $label ) {
            $desc = isset( $cb_desc[ $key ] )
                ? '<p class="description">' . esc_html( $cb_desc[ $key ] ) . '</p>'
                : '';
            printf( '<tr><th>%s</th><td><input type="checkbox" name="pc_settings[%s]" value="1" %s>%s</td></tr>',
                esc_html( $label ), esc_attr( $key ), checked( ! empty( $s[ $key ] ), true, false ), $desc
            );
        }

        echo '</table>';

        // ── Calendrier du concours ──────────────────────────────────────
        $fmt_input = static function ( string $stored ): string {
            $stored = trim( $stored );
            if ( $stored === '' ) {
                return '';
            }
            try {
                return ( new DateTimeImmutable( $stored, wp_timezone() ) )->format( 'Y-m-d\TH:i' );
            } catch ( Exception $e ) {
                return '';
            }
        };
        ?>
        <h2 style="margin-top:24px"><?php esc_html_e( 'Calendrier du concours', PC_TEXT_DOMAIN ); ?></h2>
        <table class="form-table">
            <tr>
                <th><label for="date_ouverture"><?php esc_html_e( 'Ouverture du dépôt', PC_TEXT_DOMAIN ); ?></label></th>
                <td>
                    <input type="datetime-local" id="date_ouverture" name="pc_settings[date_ouverture]"
                           value="<?php echo esc_attr( $fmt_input( $s['date_ouverture'] ?? '' ) ); ?>">
                    <p class="description"><?php esc_html_e( 'Date et heure d\'ouverture du dépôt. Vide = aucune contrainte. Heure du fuseau du site (Réglages → Général).', PC_TEXT_DOMAIN ); ?></p>
                </td>
            </tr>
            <tr>
                <th><label for="date_fermeture_depot"><?php esc_html_e( 'Clôture du dépôt', PC_TEXT_DOMAIN ); ?></label></th>
                <td>
                    <input type="datetime-local" id="date_fermeture_depot" name="pc_settings[date_fermeture_depot]"
                           value="<?php echo esc_attr( $fmt_input( $s['date_fermeture_depot'] ?? '' ) ); ?>">
                    <p class="description"><?php esc_html_e( 'Au-delà de cette date : le dépôt ferme et la phase jury s\'ouvre automatiquement.', PC_TEXT_DOMAIN ); ?></p>
                </td>
            </tr>
        </table>

        <?php
        // ── Délibération du jury ────────────────────────────────────────
        $regle   = in_array( $s['regle_deliberation'] ?? '', PC_Jury::REGLES, true ) ? $s['regle_deliberation'] : 'majorite';
        $nb_jury = count( get_users( [ 'role' => PC_ROLE_JURY, 'fields' => 'ID' ] ) );
        $regles  = [
            'majorite'  => [ __( 'Majorité', PC_TEXT_DOMAIN ), __( 'Décision quand tous les jurés ont voté : retenue s\'il y a au moins autant de « Retenir » que de « Refuser » (une égalité vaut retenue).', PC_TEXT_DOMAIN ) ],
            'unanimite' => [ __( 'Unanimité', PC_TEXT_DOMAIN ), __( 'Décision quand tous les jurés ont voté : retenue seulement si tous ont choisi « Retenir ». Un seul « Refuser » suffit à écarter la photo.', PC_TEXT_DOMAIN ) ],
            'quorum'    => [ __( 'Quorum', PC_TEXT_DOMAIN ), __( 'Décision dès que le nombre de votes ci-dessous est atteint, sans attendre les autres jurés : majorité des votes exprimés (une égalité vaut retenue).', PC_TEXT_DOMAIN ) ],
        ];
        ?>
        <h2 style="margin-top:24px"><?php esc_html_e( 'Délibération du jury', PC_TEXT_DOMAIN ); ?></h2>
        <table class="form-table">
            <tr>
                <th><?php esc_html_e( 'Règle de décision', PC_TEXT_DOMAIN ); ?></th>
                <td>
                    <fieldset>
                    <?php foreach ( $regles as $cle => [ $libelle, $aide ] ) : ?>
                        <label style="display:block;margin-bottom:8px">
                            <input type="radio" name="pc_settings[regle_deliberation]" value="<?php echo esc_attr( $cle ); ?>" <?php checked( $regle, $cle ); ?>>
                            <strong><?php echo esc_html( $libelle ); ?></strong> — <?php echo esc_html( $aide ); ?>
                        </label>
                    <?php endforeach; ?>
                    </fieldset>
                    <p class="description"><?php
                        printf(
                            /* translators: %d: nombre de comptes ayant le rôle juré */
                            esc_html__( 'Jurés actuellement inscrits : %d. À choisir avant l\'ouverture du jury : un changement ne s\'applique qu\'aux photos encore en délibération, à leur prochain vote.', PC_TEXT_DOMAIN ),
                            (int) $nb_jury
                        );
                    ?></p>
                </td>
            </tr>
            <tr>
                <th><label for="jury_quorum"><?php esc_html_e( 'Quorum (nombre de votes)', PC_TEXT_DOMAIN ); ?></label></th>
                <td>
                    <input type="number" min="1" max="50" id="jury_quorum" name="pc_settings[jury_quorum]"
                           value="<?php echo esc_attr( $s['jury_quorum'] ?? 3 ); ?>" class="small-text">
                    <p class="description"><?php esc_html_e( 'Utilisé seulement avec la règle « Quorum ». Défaut : 3.', PC_TEXT_DOMAIN ); ?></p>
                </td>
            </tr>
        </table>

        <?php
        // ── Photos ──────────────────────────────────────────────────────
        ?>
        <h2 style="margin-top:24px"><?php esc_html_e( 'Photos', PC_TEXT_DOMAIN ); ?></h2>
        <table class="form-table">
            <tr>
                <th><label for="poids_max_mo"><?php esc_html_e( 'Poids maximum par photo (Mo)', PC_TEXT_DOMAIN ); ?></label></th>
                <td>
                    <input type="number" min="1" max="100" id="poids_max_mo" name="pc_settings[poids_max_mo]"
                           value="<?php echo esc_attr( $s['poids_max_mo'] ?? 40 ); ?>" class="small-text">
                    <p class="description"><?php esc_html_e( 'Taille maximale d\'un fichier photo accepté à l\'upload (1-100). Défaut : 40. Doit rester inférieur à upload_max_filesize / post_max_size du serveur.', PC_TEXT_DOMAIN ); ?></p>
                </td>
            </tr>
        </table>

        <h2 style="margin-top:24px"><?php esc_html_e( 'Relances impayés (Phase 2)', PC_TEXT_DOMAIN ); ?></h2>
        <table class="form-table">
            <tr>
                <th><label for="relance_offset_1"><?php esc_html_e( '1re relance (jours avant clôture)', PC_TEXT_DOMAIN ); ?></label></th>
                <td>
                    <input type="number" min="0" max="60" id="relance_offset_1" name="pc_settings[relance_offset_1]"
                           value="<?php echo esc_attr( $s['relance_offset_1'] ?? 10 ); ?>" class="small-text">
                    <p class="description"><?php esc_html_e( '0 = désactivée. Défaut : 10 (J-10).', PC_TEXT_DOMAIN ); ?></p>
                </td>
            </tr>
            <tr>
                <th><label for="relance_offset_2"><?php esc_html_e( '2e relance (jours avant clôture)', PC_TEXT_DOMAIN ); ?></label></th>
                <td>
                    <input type="number" min="0" max="60" id="relance_offset_2" name="pc_settings[relance_offset_2]"
                           value="<?php echo esc_attr( $s['relance_offset_2'] ?? 5 ); ?>" class="small-text">
                    <p class="description"><?php esc_html_e( '0 = désactivée. Défaut : 5 (J-5).', PC_TEXT_DOMAIN ); ?></p>
                </td>
            </tr>
        </table>
        <?php $this->render_fluent_crm_settings( $s ); ?>
        <?php $this->render_mails_settings( $s ); ?>
        <h2 style="margin-top:24px"><?php esc_html_e( 'Données personnelles (RGPD)', PC_TEXT_DOMAIN ); ?></h2>
        <table class="form-table">
            <tr>
                <th><label for="rgpd_texte"><?php esc_html_e( 'Mention RGPD (profil candidat)', PC_TEXT_DOMAIN ); ?></label></th>
                <td>
                    <textarea id="rgpd_texte" name="pc_settings[rgpd_texte]" rows="5" class="large-text"><?php echo esc_textarea( $s['rgpd_texte'] ?? '' ); ?></textarea>
                    <p class="description"><?php esc_html_e( 'Texte affiché dans le profil du candidat sous son adresse email.', PC_TEXT_DOMAIN ); ?></p>
                </td>
            </tr>
        </table>
        <?php

        printf( '<p class="submit"><input type="submit" class="button-primary" value="%s"></p>', esc_attr__( 'Enregistrer', PC_TEXT_DOMAIN ) );
        echo '</form>';

        // URL webhook
        $webhook_url = add_query_arg( 'pc_stripe_webhook', '1', home_url( '/' ) );
        echo '<hr><h2>' . esc_html__( 'Configuration Stripe', PC_TEXT_DOMAIN ) . '</h2>';
        printf( '<p>%s <code>%s</code></p>',
            esc_html__( 'URL webhook à déclarer dans votre dashboard Stripe :', PC_TEXT_DOMAIN ),
            esc_html( $webhook_url )
        );
        echo '<p>' . esc_html__( 'Événements à écouter : checkout.session.completed, checkout.session.async_payment_succeeded, checkout.session.async_payment_failed', PC_TEXT_DOMAIN ) . '</p>';
        echo '<hr><h2>' . esc_html__( 'Installation des dépendances', PC_TEXT_DOMAIN ) . '</h2>';
        echo '<p><code>cd ' . esc_html( PC_PLUGIN_DIR ) . ' && composer install</code></p>';
        echo '</div>';
    }

    public function render_payments(): void {
        global $wpdb;
        $table  = PC_Database::table( PC_Database::TABLE_PAYMENTS );
        $rows   = $wpdb->get_results(
            "SELECT p.*, ph.ratio_type, ph.statut AS photo_statut, u.user_email
             FROM {$table} p
             LEFT JOIN {$wpdb->prefix}pc_photos ph ON ph.id = p.photo_id
             LEFT JOIN {$wpdb->users} u ON u.ID = p.user_id
             ORDER BY p.created_at DESC LIMIT 200",
            ARRAY_A
        ) ?: [];

        echo '<div class="wrap"><h1>' . esc_html__( 'Paiements', PC_TEXT_DOMAIN ) . '</h1>';
        echo '<table class="widefat striped"><thead><tr>';
        foreach ( [ 'ID', 'Photo', 'Candidat', 'Montant', 'Statut', 'Référence', 'Date' ] as $col )
            echo '<th>' . esc_html( $col ) . '</th>';
        echo '</tr></thead><tbody>';

        foreach ( $rows as $row ) {
            $montant = number_format( $row['montant_centimes'] / 100, 2, ',', ' ' ) . ' ' . $row['devise'];
            $statuts_labels = [
                'en_attente'    => '⏳ En attente',
                'paiement_recu' => '✅ Reçu',
                'echoue'        => '❌ Échoué',
                'rembourse'     => '↩ Remboursé',
            ];
            printf( '<tr><td>%d</td><td>#%s</td><td>%s</td><td>%s</td><td>%s</td><td><code>%s</code></td><td>%s</td></tr>',
                $row['id'],
                str_pad( $row['photo_id'], 5, '0', STR_PAD_LEFT ),
                esc_html( $row['user_email'] ?? '—' ),
                esc_html( $montant ),
                esc_html( $statuts_labels[ $row['statut_paiement'] ] ?? $row['statut_paiement'] ),
                esc_html( $row['reference_externe'] ?? '—' ),
                esc_html( wp_date( get_option( 'date_format' ), strtotime( $row['created_at'] ) ) )
            );
        }
        echo '</tbody></table></div>';
    }

    /**
     * Section « Fluent CRM » : sélecteurs de listes et de tag.
     * Sans Fluent CRM actif, aucun champ n'est envoyé : les valeurs enregistrées sont conservées.
     */
    private function render_fluent_crm_settings( array $s ): void {
        echo '<h2 style="margin-top:24px">' . esc_html__( 'Fluent CRM', PC_TEXT_DOMAIN ) . '</h2>';

        $crm = PC_Fluent_CRM::get_instance();
        if ( ! $crm->is_fluent_active() ) {
            echo '<p>' . esc_html__( 'Fluent CRM n\'est pas actif : les listes ne peuvent pas être choisies.', PC_TEXT_DOMAIN ) . '</p>';
            return;
        }

        $lists  = $crm->get_all_lists();
        $champs = [
            'fluent_list_candidats' => [
                __( 'Liste « Candidats »', PC_TEXT_DOMAIN ),
                __( 'Chaque candidat y est ajouté quand il confirme son email. Liste de suivi du concours : ne pas l\'utiliser pour des campagnes, les candidats n\'y ont pas tous consenti.', PC_TEXT_DOMAIN ),
                $lists,
            ],
            'fluent_list_retenus'   => [
                __( 'Liste « Retenus »', PC_TEXT_DOMAIN ),
                __( 'Candidats ayant au moins une photo retenue par le jury.', PC_TEXT_DOMAIN ),
                $lists,
            ],
            'fluent_list_prochain'  => [
                __( 'Liste « Prochain concours »', PC_TEXT_DOMAIN ),
                __( 'Candidats ayant coché « Je souhaite être prévenu(e) du prochain concours » dans leur profil ; retirés s\'ils la décochent. C\'est la liste à cibler pour annoncer la prochaine édition.', PC_TEXT_DOMAIN ),
                $lists,
            ],
            'fluent_tag_paye'       => [
                __( 'Tag « Payé »', PC_TEXT_DOMAIN ),
                __( 'Posé quand le paiement des photos retenues est reçu.', PC_TEXT_DOMAIN ),
                $crm->get_all_tags(),
            ],
        ];

        echo '<table class="form-table">';
        foreach ( $champs as $key => [ $label, $desc, $options ] ) {
            $val = (int) ( $s[ $key ] ?? 0 );
            printf( '<tr><th><label for="%1$s">%2$s</label></th><td><select id="%1$s" name="pc_settings[%1$s]"><option value="0">%3$s</option>',
                esc_attr( $key ), esc_html( $label ), esc_html__( '— Aucune —', PC_TEXT_DOMAIN )
            );
            foreach ( $options as $opt ) {
                printf( '<option value="%d" %s>%s</option>',
                    (int) $opt['id'], selected( $val, (int) $opt['id'], false ), esc_html( $opt['label'] . ' (#' . $opt['id'] . ')' )
                );
            }
            printf( '</select><p class="description">%s</p></td></tr>', esc_html( $desc ) );
        }
        echo '</table>';
    }

    /**
     * Section « E-mails aux candidats » : activation, sujet et texte de chaque e-mail de PC_Mailer,
     * plus l'état des envois groupés en cours. Un champ vide (ou égal au texte par défaut) suit
     * le texte par défaut du plugin.
     */
    private function render_mails_settings( array $s ): void {
        echo '<h2 style="margin-top:24px">' . esc_html__( 'E-mails aux candidats', PC_TEXT_DOMAIN ) . '</h2>';
        echo '<p>' . esc_html__( 'Envoyés par le plugin, en texte brut, avec l\'expéditeur configuré dans Fluent SMTP. Les mots entre accolades sont remplacés à l\'envoi.', PC_TEXT_DOMAIN ) . '</p>';

        $etat = PC_Mailer::get_instance()->etat_file();
        if ( $etat ) {
            $modeles = PC_Mailer::modeles();
            echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'Envois en cours :', PC_TEXT_DOMAIN ) . '</strong></p><ul style="margin-left:1.5em;list-style:disc">';
            foreach ( $etat as $lot ) {
                printf( '<li>%s : %d / %d</li>',
                    esc_html( $modeles[ $lot['type'] ]['titre'] ?? $lot['type'] ), (int) $lot['envoyes'], (int) $lot['total']
                );
            }
            echo '</ul></div>';
        }

        echo '<table class="form-table">';
        foreach ( PC_Mailer::modeles() as $type => $m ) {
            $k = 'mail_' . $type;
            printf(
                '<tr><th>%1$s</th><td>'
                . '<label><input type="checkbox" name="pc_settings[%2$s_actif]" value="1" %3$s> %4$s</label>'
                . '<p class="description">%5$s</p>'
                . '<p><label for="%2$s_sujet">%6$s</label><br><input class="large-text" type="text" id="%2$s_sujet" name="pc_settings[%2$s_sujet]" value="%7$s"></p>'
                . '<p><label for="%2$s_corps">%8$s</label><br><textarea class="large-text" rows="9" id="%2$s_corps" name="pc_settings[%2$s_corps]">%9$s</textarea></p>'
                . '<p class="description">%10$s <code>%11$s</code></p>'
                . '</td></tr>',
                esc_html( $m['titre'] ),
                esc_attr( $k ),
                checked( PC_Mailer::est_actif( $type ), true, false ),
                esc_html__( 'Envoyer cet e-mail', PC_TEXT_DOMAIN ),
                esc_html( $m['quand'] ),
                esc_html__( 'Sujet', PC_TEXT_DOMAIN ),
                esc_attr( PC_Mailer::texte( $type, 'sujet' ) ),
                esc_html__( 'Texte', PC_TEXT_DOMAIN ),
                esc_textarea( PC_Mailer::texte( $type, 'corps' ) ),
                esc_html__( 'Variables :', PC_TEXT_DOMAIN ),
                esc_html( $m['variables'] )
            );
        }
        echo '</table>';
    }

    public function save_settings(): void {
        if ( ! isset( $_POST['pc_settings_nonce'] ) ) return;
        if ( ! wp_verify_nonce( $_POST['pc_settings_nonce'], 'pc_save_settings' ) ) return;
        if ( ! current_user_can( 'pc_manage_contest_settings' ) ) return;

        $data = $_POST['pc_settings'] ?? [];
        // Sanitize
        $clean = [];
        foreach ( $data as $k => $v ) {
            $clean[ sanitize_key( $k ) ] = is_array( $v ) ? array_map( 'sanitize_text_field', $v ) : sanitize_text_field( $v );
        }
        // Checkboxes non cochées
        foreach ( [ 'depot_actif', 'jury_actif', 'catalogue_actif' ] as $cb ) {
            $clean[ $cb ] = ! empty( $clean[ $cb ] );
        }
        // Fluent CRM : IDs entiers, seulement s'ils ont été envoyés (Fluent CRM inactif → conservés)
        foreach ( self::FLUENT_SETTINGS as $fk ) {
            if ( array_key_exists( $fk, $data ) ) {
                $clean[ $fk ] = is_scalar( $data[ $fk ] ) ? absint( $data[ $fk ] ) : 0;
            }
        }
        // E-mails aux candidats : case à cocher + sujet/texte ; texte identique au défaut → '' (suit le défaut)
        foreach ( PC_Mailer::modeles() as $type => $m ) {
            $k = 'mail_' . $type;
            $clean[ $k . '_actif' ] = ! empty( $data[ $k . '_actif' ] );
            foreach ( [ 'sujet', 'corps' ] as $partie ) {
                if ( ! isset( $data[ $k . '_' . $partie ] ) || ! is_scalar( $data[ $k . '_' . $partie ] ) ) {
                    unset( $clean[ $k . '_' . $partie ] );
                    continue;
                }
                $brut   = wp_unslash( (string) $data[ $k . '_' . $partie ] );
                // Texte brut : balises retirées, mais ni « %20 » ni « < » isolé altérés
                // (sanitize_*_field les casserait). Le sujet tient sur une ligne.
                $valeur = wp_strip_all_tags( wp_check_invalid_utf8( $brut ) );
                $valeur = str_replace( "\r\n", "\n", $valeur );
                if ( $partie === 'sujet' ) {
                    $valeur = trim( preg_replace( '/\s+/u', ' ', $valeur ) );
                }
                $clean[ $k . '_' . $partie ] = trim( $valeur ) === trim( str_replace( "\r\n", "\n", $m[ $partie ] ) ) ? '' : $valeur;
            }
        }
        // Phase 2 : bornes des nouveaux réglages
        $clean['relance_offset_1']             = max( 0, min( 60, (int) ( $data['relance_offset_1'] ?? 10 ) ) );
        $clean['relance_offset_2']             = max( 0, min( 60, (int) ( $data['relance_offset_2'] ?? 5 ) ) );
        $clean['poids_max_mo']                 = max( 1, min( 100, (int) ( $data['poids_max_mo'] ?? 40 ) ) );
        // Délibération du jury : règle dans la liste connue, quorum borné
        $clean['regle_deliberation']           = in_array( $clean['regle_deliberation'] ?? '', PC_Jury::REGLES, true )
            ? $clean['regle_deliberation'] : PC_Settings::get( 'regle_deliberation', 'majorite' );
        $clean['jury_quorum']                  = max( 1, min( 50, (int) ( $data['jury_quorum'] ?? PC_Settings::get( 'jury_quorum', 3 ) ) ) );
        $clean['rgpd_texte']                   = isset( $data['rgpd_texte'] ) ? sanitize_textarea_field( $data['rgpd_texte'] ) : PC_Settings::get( 'rgpd_texte', '' );
        // Dates calendrier : normalisées en heure murale du fuseau du site (Y-m-d H:i:s).
        foreach ( [ 'date_ouverture', 'date_fermeture_depot' ] as $dk ) {
            $clean[ $dk ] = PC_Settings::normalize_stored_date( (string) ( $data[ $dk ] ?? '' ) );
        }
        PC_Settings::set( $clean );
        add_action( 'admin_notices', fn() => print '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Paramètres enregistrés.', PC_TEXT_DOMAIN ) . '</p></div>' );
    }

    public function stripe_notice(): void {
        if ( ! current_user_can( 'pc_manage_contest_settings' ) ) return;
        if ( ! empty( PC_Settings::get( 'stripe_secret_key' ) ) ) return;
        $url = admin_url( 'admin.php?page=photo-contest-settings' );
        echo '<div class="notice notice-warning"><p>';
        printf( esc_html__( 'Photo Contest : %s pour activer les paiements Stripe.', PC_TEXT_DOMAIN ),
            '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Configurez vos clés Stripe', PC_TEXT_DOMAIN ) . '</a>'
        );
        echo '</p></div>';
    }

    public function maybe_upgrade_db(): void {
        PC_Database::maybe_upgrade();
    }
}
