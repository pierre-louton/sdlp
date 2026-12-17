---
name: elementor-gotchas
description: Pièges et contournements pour Elementor Free dans le plugin Photo Contest. CONSULTER OBLIGATOIREMENT avant tout code qui appelle wp_set_auth_cookie(), wp_safe_redirect(), header(), setcookie(), ou tout code qui s'exécute sur les hooks init, template_redirect, send_headers. Couvre les conflits d'output buffer du module image-loading-optimization d'Elementor, le bon hook pour les actions modifiant les headers, et les patterns de pages autonomes (style wp-login.php) pour éviter les conflits de templates.
---

# Pièges Elementor — Plugin Photo Contest

Ce skill documente les conflits récurrents avec Elementor Free et leurs solutions éprouvées en production.

## Le problème central : `image-loading-optimization`

Le module `wp-content/plugins/elementor/modules/image-loading-optimization/module.php` démarre un **output buffer** très tôt dans le cycle WordPress, à la ligne 96 de ce fichier.

**Conséquence** : tout code ultérieur qui tente d'envoyer des headers (cookies, redirections, content-type) déclenche le warning fatal :

```
PHP Warning: Cannot modify header information - headers already sent by
(output started at .../elementor/modules/image-loading-optimization/module.php:96)
in .../wp-includes/pluggable.php on line 1535
```

Les fonctions concernées : `wp_set_auth_cookie()`, `wp_safe_redirect()`, `setcookie()`, `header()`, `wp_logout()`, `nocache_headers()`.

## Solution : hook `plugins_loaded` priorité 20

C'est la **seule fenêtre fiable** pour envoyer des headers sans conflit avec Elementor :

```php
private function __construct() {
    // ✅ BON : avant qu'Elementor n'ouvre son buffer
    add_action( 'plugins_loaded', [ $this, 'handle_action' ], 20 );

    // ❌ MAUVAIS : Elementor a déjà bufferisé
    add_action( 'init', [ $this, 'handle_action' ] );
    add_action( 'template_redirect', [ $this, 'handle_action' ] );
}
```

### Pourquoi priorité 20

- `plugins_loaded` priorité 10 (défaut) : c'est là que `pc_load_plugin()` instancie nos classes
- `plugins_loaded` priorité 20 : nos classes existent, Elementor n'a pas encore initialisé son buffer
- `init` : trop tard, Elementor a déjà bufferisé

### Quand utiliser ce hook
- Validation de tokens depuis l'URL (`?pc_verify_email=...`) qui doivent poser un cookie
- Endpoints custom qui font du `wp_redirect()`
- Toute action GET qui ne retourne pas une page WordPress classique

### Exception : le webhook Stripe (`init` priorité 100)

`PC_Payments::maybe_handle_webhook()` tourne sur **`init` priorité 100**, pas sur `plugins_loaded` 20. Le paiement reçu passe par Fluent CRM (tag « Payé », automations), qui enregistre ses déclencheurs et intégrations sur `init` (priorités 1 à 99) : traité plus tôt, le tag serait posé sans qu'aucune automation ne réagisse, et les `__()` de la chaîne déclencheraient la notice `_load_textdomain_just_in_time` (WP 6.7+). Ne pas « corriger » ce hook.

Ce choix tient parce que :
- dans Elementor 4.4.3, le module `image-loading-optimization` ouvre son buffer sur **`get_header`** (`module.php:58`), donc bien après `init`. La boucle `ob_end_clean()` reste en place comme filet de sécurité ;
- aucun plugin du site ne sort ni ne redirige sur `init` avant la priorité 100 pour l'adresse `?pc_stripe_webhook=1` ;
- le webhook lit **`$_GET`**, jamais `get_query_var()` : à `init` (et à `plugins_loaded`), WordPress n'a pas encore analysé la requête, `get_query_var()` y est toujours vide. C'est ce qui empêchait le webhook de fonctionner avant la PR #22.

La règle `plugins_loaded` 20 reste le choix par défaut pour les autres points d'entrée : le constat d'origine (buffer ouvert dès `init`) portait sur une version plus ancienne d'Elementor, et d'autres plugins peuvent bufferiser.

### Quand ne PAS utiliser ce hook
- Affichage d'une page front (utiliser `template_redirect` ou le système de shortcodes)
- Enregistrement de hooks, rewrite rules, query vars (utiliser `init`)
- Enqueue de scripts/styles (utiliser `wp_enqueue_scripts`)

## Filet de sécurité : nettoyer les buffers

Même avec le bon hook, un autre plugin peut bufferiser entre-temps. Ajouter en premier dans le handler :

```php
public function handle_action(): void {
    if ( empty( $_GET['pc_verify_email'] ) ) return;

    // Filet de sécurité : vider tout buffer ouvert
    while ( ob_get_level() > 0 ) {
        ob_end_clean();
    }

    // ... maintenant on peut envoyer des headers en sécurité
    wp_set_auth_cookie( $user_id );
    wp_safe_redirect( $url );
    exit;
}
```

## Construire les URLs sans `get_permalink()`

`get_permalink()` peut déclencher des hooks `init` indirects (rewrite rules), qui rouvrent les output buffers d'Elementor.

```php
// ❌ MAUVAIS : peut déclencher init et donc Elementor
$url = get_permalink( get_option( 'pc_page_profil' ) );

// ✅ BON : URL directe par page_id
$page_id = (int) get_option( 'pc_page_profil' );
$url = $page_id ? home_url( '/?page_id=' . $page_id ) : home_url( '/' );

// ✅ BON aussi : URL par slug si on connaît le slug
$url = home_url( '/mon-profil/' );
```

## Conflit `get_header()` / `get_footer()` dans `template_redirect`

Quand Elementor est actif, il prend le contrôle du système de templates. Appeler `get_header()` manuellement crée un conflit → page blanche.

### Solution : page HTML autonome (style `wp-login.php`)

Pour les pages custom du plugin (connexion par exemple), on **n'utilise pas le système de templates WordPress** :

```php
public function handle_login_page(): void {
    if ( ! $this->is_login_page() ) return;

    // Nettoyer les buffers
    while ( ob_get_level() > 0 ) {
        ob_end_clean();
    }

    // Couper Elementor sur cette page
    add_filter( 'elementor/frontend/the_content', '__return_false' );
    add_filter( 'elementor_pro/frontend/the_content', '__return_false' );
    remove_all_actions( 'elementor/page_templates/canvas/before_content' );
    remove_all_actions( 'elementor/page_templates/canvas/after_content' );

    status_header( 200 );
    nocache_headers();
    header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );

    ?><!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
    <meta charset="<?php bloginfo( 'charset' ); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo esc_html( $title ); ?></title>
    <link rel="stylesheet" href="<?php echo esc_url( PC_PLUGIN_URL . 'public/css/pc-login.css?v=' . PC_VERSION ); ?>">
</head>
<body class="pc-login-page">
    <?php include PC_PLUGIN_DIR . 'templates/login.php'; ?>
</body>
</html>
    <?php
    exit;
}
```

**À noter** : on ne met **pas** `wp_head()` ni `wp_footer()` — ils chargent des scripts Elementor qui peuvent re-déclencher des conflits. Si on a besoin de scripts WordPress (jQuery par exemple), on les inclut manuellement par `<script src="...">`.

## Détection du déclencheur de page

Une rewrite rule peut être ignorée si le slug change. Détecter via deux mécanismes :

```php
public function is_login_page(): bool {
    // Via rewrite rule
    if ( get_query_var( 'pc_login' ) === '1' ) return true;

    // Via REQUEST_URI direct (cas des query strings : /connexion/?param=...)
    $path = trim( parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' );
    return $path === $this->login_slug || $path === $this->login_slug . '/';
}
```

## Diagnostiquer un nouveau conflit

Quand un warning `headers already sent` apparaît :

1. **Lire le log** : `wp-content/debug.log` indique précisément le fichier et la ligne qui ont produit l'output prématuré
2. **Identifier le plugin coupable** : c'est presque toujours Elementor ou un plugin de cache
3. **Déplacer le hook** vers `plugins_loaded` priorité 20
4. **Ajouter le filet** `while ( ob_get_level() > 0 ) ob_end_clean();`
5. **Si persistant** : vérifier qu'on n'utilise pas `get_permalink()`, `get_the_permalink()`, `wp_redirect()` (préférer `wp_safe_redirect()`) ou `do_action('init')` manuellement
6. **En dernier recours** : passer en page HTML autonome (style `wp-login.php`)

## Configuration de debug en développement

Dans `wp-config.php` :

```php
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );      // log vers wp-content/debug.log
define( 'WP_DEBUG_DISPLAY', false ); // PAS d'affichage navigateur (sinon casse les flux AJAX/redirect)
@ini_set( 'display_errors', 0 );
```

⚠️ `WP_DEBUG_DISPLAY = true` affiche les warnings dans la page utilisateur — à ne **jamais** activer dans un flux d'inscription/connexion, ça masque la vraie sortie HTML.

## Récap : tableau de décision rapide

| Tu veux... | Hook | Précaution |
|------------|------|------------|
| Poser un cookie de connexion | `plugins_loaded` 20 | `ob_end_clean()` en premier |
| Rediriger vers une URL | `plugins_loaded` 20 | Construire l'URL sans `get_permalink` |
| Afficher une page custom (avec layout) | Page WP + shortcode | Aucun |
| Afficher une page custom (sans layout, style wp-login) | `template_redirect` | Page HTML autonome + désactiver Elementor |
| Enregistrer une rewrite rule | `init` | Re-flush si slug changé |
| Charger des CSS/JS sur le front | `wp_enqueue_scripts` | Versioner pour casser le cache |
| Répondre à un webhook qui sollicite Fluent CRM | `init` priorité 100 | Tester `$_GET` (pas `get_query_var()`), POST seulement, `ob_end_clean()` + `exit` |
