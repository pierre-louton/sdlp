<?php
/**
 * Plugin Name: Photo Contest — Interception des e-mails en local
 * Description: En environnement local uniquement (WP_ENVIRONMENT_TYPE = 'local'), aucun e-mail ne part :
 *              chaque e-mail est enregistré en fichier .eml dans wp-content/pc-mails-local/.
 *
 * Sans effet en production : wp_get_environment_type() y vaut 'production' par défaut.
 * Fonctionne avec Fluent SMTP, dont la version de wp_mail() applique aussi le filtre pre_wp_mail.
 */
defined( 'ABSPATH' ) || exit;

if ( wp_get_environment_type() !== 'local' ) {
    return;
}

/** Dossier des e-mails interceptés (wp-content/* n'est pas versionné). */
function pc_local_mail_dir(): string {
    return WP_CONTENT_DIR . '/pc-mails-local';
}

/**
 * Intercepte l'e-mail avant tout envoi. Priorité maximale pour passer après
 * d'éventuels autres filtres pre_wp_mail.
 *
 * @param null|bool $retour Valeur courante du filtre.
 * @param array     $atts   to, subject, message, headers, attachments.
 * @return bool true : wp_mail() considère l'e-mail comme envoyé.
 */
function pc_local_mail_intercepter( $retour, array $atts ): bool {
    $dir = pc_local_mail_dir();
    if ( ! is_dir( $dir ) ) {
        wp_mkdir_p( $dir );
        // Les e-mails contiennent des liens de connexion : pas d'accès HTTP au dossier.
        file_put_contents( $dir . '/.htaccess', "Require all denied\n" );
        file_put_contents( $dir . '/index.php', "<?php // Silence.\n" );
    }

    $to      = implode( ', ', (array) $atts['to'] );
    $headers = is_array( $atts['headers'] ) ? $atts['headers'] : array_filter( explode( "\n", str_replace( "\r\n", "\n", (string) $atts['headers'] ) ) );
    $pj      = array_map( 'basename', (array) $atts['attachments'] );

    $a_content_type = false;
    foreach ( $headers as $h ) {
        if ( stripos( $h, 'content-type:' ) === 0 ) {
            $a_content_type = true;
        }
    }

    $eml  = 'To: ' . $to . "\r\n";
    $eml .= 'Subject: =?UTF-8?B?' . base64_encode( (string) $atts['subject'] ) . "?=\r\n";
    $eml .= 'Date: ' . gmdate( 'r' ) . "\r\n";
    $eml .= 'X-PC-Local-Mail-Catcher: intercepte' . "\r\n";
    if ( $pj ) {
        $eml .= 'X-PC-Pieces-Jointes-Non-Incluses: ' . implode( ', ', $pj ) . "\r\n";
    }
    foreach ( $headers as $h ) {
        $eml .= trim( $h ) . "\r\n";
    }
    if ( ! $a_content_type ) {
        $eml .= "Content-Type: text/plain; charset=UTF-8\r\n";
    }
    $eml .= "MIME-Version: 1.0\r\n\r\n" . (string) $atts['message'];

    $slug    = trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( (string) $atts['subject'] ) ) ), '-' );
    $fichier = $dir . '/' . gmdate( 'Ymd-His' ) . '-' . substr( md5( uniqid( '', true ) ), 0, 6 ) . '-' . substr( $slug, 0, 60 ) . '.eml';
    file_put_contents( $fichier, $eml );

    file_put_contents(
        $dir . '/journal.log',
        wp_date( 'Y-m-d H:i:s' ) . "\t" . $to . "\t" . $atts['subject'] . "\t" . basename( $fichier ) . "\n",
        FILE_APPEND
    );

    return true;
}
add_filter( 'pre_wp_mail', 'pc_local_mail_intercepter', PHP_INT_MAX, 2 );

/**
 * Rappel visible dans la barre d'admin : les e-mails ne partent pas.
 */
add_action( 'admin_bar_menu', function ( WP_Admin_Bar $bar ): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }
    $bar->add_node( [
        'id'    => 'pc-local-mail-catcher',
        'title' => '✉ ' . __( 'E-mails interceptés (local)', 'photo-contest' ),
        'meta'  => [ 'title' => __( 'Aucun e-mail ne part : voir wp-content/pc-mails-local/', 'photo-contest' ) ],
    ] );
}, 999 );
