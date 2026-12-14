<?php
/**
 * Photo Contest — Login redirect (mu-plugin)
 * Redirige wp-login.php vers la page de connexion custom (slug lu dans
 * pc_settings.login_slug, « connexion » par défaut).
 * Supprimez ce fichier pour rétablir l'accès à /wp-login.php.
 */
defined( 'ABSPATH' ) || exit;

$actions_ok = [
    'logout',
    'lostpassword',
    'retrievepassword',
    'resetpass',
    'rp',
    'confirmaction',
    'postpass',
];

$action = sanitize_key( $_GET['action'] ?? $_POST['action'] ?? '' );

if (
    isset( $_SERVER['SCRIPT_FILENAME'] ) &&
    str_ends_with( $_SERVER['SCRIPT_FILENAME'], 'wp-login.php' ) &&
    ! in_array( $action, $actions_ok, true ) &&
    ! isset( $_GET['key'] )
) {
    // Slug lu dynamiquement (PC_Settings n'est pas encore chargé au stade des mu-plugins).
    $pc_settings = get_option( 'pc_settings', [] );
    $login_slug  = is_array( $pc_settings ) && ! empty( $pc_settings['login_slug'] )
        ? sanitize_title( $pc_settings['login_slug'] )
        : 'connexion';

    // 302 et non 301 : une redirection permanente serait mise en cache par les
    // navigateurs et continuerait de pointer vers l'ancien slug après un changement.
    header( 'Location: ' . esc_url_raw( home_url( '/' . $login_slug . '/' ) ), true, 302 );
    exit;
}
