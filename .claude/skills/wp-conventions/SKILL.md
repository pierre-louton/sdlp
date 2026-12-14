---
name: wp-conventions
description: Conventions WordPress pour le développement du plugin Photo Contest. À utiliser systématiquement avant d'écrire du code PHP qui interagit avec WordPress (création de classes, hooks, formulaires, AJAX, requêtes SQL, sanitization, sécurité). Couvre les patterns de sécurité (nonces, capabilities, sanitize/escape), la structure des hooks, les conventions de nommage spécifiques au plugin, et les helpers WordPress à utiliser. Consulter même pour des modifications mineures.
---

# Conventions WordPress — Plugin Photo Contest

Ce skill définit les règles strictes de développement WordPress pour ce plugin. À suivre sans exception.

## 1. Sécurité — checklist obligatoire

Avant tout traitement de données utilisateur (POST, GET, AJAX, REST), Claude vérifie :

### Nonces
```php
// Création
wp_nonce_field( 'pc_action_name', 'pc_action_nonce' );  // dans un formulaire
wp_create_nonce( 'pc_action_name' );                     // pour AJAX/REST

// Vérification
check_admin_referer( 'pc_action_name', 'pc_action_nonce' );  // dans handler de formulaire
wp_verify_nonce( $_POST['nonce'], 'pc_action_name' );        // ailleurs
check_ajax_referer( 'pc_action_name', 'nonce' );             // dans handler AJAX
```

### Capabilities
**Toujours** utiliser `current_user_can()`, jamais une vérification de rôle directe :

```php
// ✅ BIEN
if ( ! current_user_can( 'pc_manage_contest_settings' ) ) {
    wp_die( __( 'Action non autorisée.', PC_TEXT_DOMAIN ), 403 );
}

// ❌ MAL
if ( ! in_array( 'administrator', wp_get_current_user()->roles ) ) { ... }
```

Capabilities du plugin (définies dans `PC_Roles`) :
- `pc_manage_contest_settings` — admin
- `pc_manage_payments` — admin
- `pc_upload_photos` — candidat
- `pc_vote_jury` — jury
- `pc_edit_catalogue` — éditeur catalogue

### Sanitization des entrées
| Type de donnée | Fonction |
|----------------|----------|
| Texte simple   | `sanitize_text_field( $_POST['nom'] )` |
| Email          | `sanitize_email( $_POST['email'] )` |
| URL            | `esc_url_raw( $_POST['url'] )` (pour stockage) |
| Entier         | `(int) $_POST['id']` ou `absint(...)` (positif) |
| Slug           | `sanitize_title( $_POST['slug'] )` ou `sanitize_key(...)` |
| HTML autorisé  | `wp_kses_post( $_POST['html'] )` |
| Tableau        | `array_map( 'sanitize_text_field', $_POST['liste'] )` |

### Échappement des sorties
| Contexte HTML | Fonction |
|---------------|----------|
| Texte         | `esc_html( $val )` |
| Attribut HTML | `esc_attr( $val )` |
| URL dans href | `esc_url( $val )` |
| JavaScript    | `esc_js( $val )` |
| HTML autorisé | `wp_kses_post( $val )` |
| JSON          | `wp_json_encode( $data )` |

**Règle d'or** : on échappe **au moment du rendu**, pas au moment du stockage.

### Requêtes SQL
**Toujours** `$wpdb->prepare()` sauf si la requête est 100 % statique :

```php
// ✅ BIEN
$row = $wpdb->get_row( $wpdb->prepare(
    "SELECT * FROM {$table} WHERE user_id = %d AND statut = %s",
    $user_id, $statut
), ARRAY_A );

// ❌ MAL — injection SQL possible
$row = $wpdb->get_row( "SELECT * FROM {$table} WHERE user_id = $user_id" );
```

Placeholders : `%d` (int), `%s` (string), `%f` (float). Pas de quotes autour : `prepare` les ajoute.

## 2. Structure des classes

Toutes les classes principales suivent le pattern **singleton** :

```php
<?php
defined( 'ABSPATH' ) || exit;

class PC_Mon_Module {
    private static ?self $instance = null;

    public static function get_instance(): self {
        self::$instance ??= new self();
        return self::$instance;
    }

    private function __construct() {
        // Hooks ici
        add_action( 'init', [ $this, 'init' ] );
    }

    public function init(): void {
        // ...
    }
}
```

Instancié dans `pc_load_plugin()` (fichier principal) sur le hook `plugins_loaded`.

## 3. Hooks — priorités

| Hook | Quand | Usage typique |
|------|-------|---------------|
| `plugins_loaded` (10) | Plugins chargés | Init des classes |
| `plugins_loaded` (20) | Après init plugin | **Headers/cookies/redirect** (évite Elementor) |
| `init` (10) | WP initialisé | Enregistrement rewrite rules, query vars, shortcodes |
| `template_redirect` | Avant rendu front | Logique de page custom |
| `wp_enqueue_scripts` | Front : assets | `wp_enqueue_style/script` |
| `admin_enqueue_scripts` | Admin : assets | Idem pour wp-admin |
| `admin_menu` | Build menu admin | `add_menu_page`, `add_submenu_page` |
| `admin_init` | Init admin | Sauvegarde de réglages |

⚠️ Voir le skill `elementor-gotchas` avant tout hook qui modifie des headers.

## 4. Internationalisation (i18n)

Toujours utiliser le text domain constant `PC_TEXT_DOMAIN` :

```php
__( 'Texte à traduire', PC_TEXT_DOMAIN )                          // retourne
_e( 'Texte à traduire', PC_TEXT_DOMAIN )                          // echo
esc_html__( 'Texte à traduire', PC_TEXT_DOMAIN )                  // retourne échappé
esc_html_e( 'Texte à traduire', PC_TEXT_DOMAIN )                  // echo échappé
sprintf( __( '%d photos restantes', PC_TEXT_DOMAIN ), $n )        // avec variable
_n( '%d photo', '%d photos', $n, PC_TEXT_DOMAIN )                 // pluriel
```

## 5. Tables custom — accès

```php
// Constantes de table dans PC_Database :
PC_Database::TABLE_PROFILES         // 'pc_profiles'
PC_Database::TABLE_PHOTOS           // 'pc_photos'
PC_Database::TABLE_JURY_VOTES       // 'pc_jury_votes'
PC_Database::TABLE_PAYMENTS         // 'pc_payments'
PC_Database::TABLE_CATALOGUE_ITEMS  // 'pc_catalogue_items'
PC_Database::TABLE_EMAIL_TOKENS     // 'pc_email_tokens'

// Nom complet avec préfixe
$table = PC_Database::table( PC_Database::TABLE_PROFILES );
// → 'wp_pc_profiles' (ou avec autre préfixe si défini)
```

## 6. AJAX — pattern type

```php
// Enregistrement
add_action( 'wp_ajax_pc_action_name',        [ $this, 'ajax_action_name' ] );  // connectés
add_action( 'wp_ajax_nopriv_pc_action_name', [ $this, 'ajax_action_name' ] );  // public

public function ajax_action_name(): void {
    // 1. Vérifier le nonce
    check_ajax_referer( 'pc_action_nonce', 'nonce' );

    // 2. Vérifier la capability
    if ( ! current_user_can( 'pc_upload_photos' ) ) {
        wp_send_json_error( [ 'message' => __( 'Action non autorisée.', PC_TEXT_DOMAIN ) ], 403 );
    }

    // 3. Sanitiser les inputs
    $param = sanitize_text_field( $_POST['param'] ?? '' );

    // 4. Logique métier
    // ...

    // 5. Réponse
    wp_send_json_success( [ 'data' => $resultat ] );
    // ou
    wp_send_json_error( [ 'message' => __( 'Erreur explicative.', PC_TEXT_DOMAIN ) ] );
}
```

Côté JS :
```javascript
fetch(pcConfig.ajaxUrl, {
  method: 'POST',
  body: new URLSearchParams({
    action: 'pc_action_name',
    nonce:  pcConfig.nonce,
    param:  'valeur',
  }),
})
.then(r => r.json())
.then(res => res.success ? handleOk(res.data) : handleErr(res.data.message));
```

## 7. Options du plugin

Une seule option WordPress consolidée : `pc_settings` (array).

```php
// Lire
$nom = PC_Settings::get( 'nom_concours', 'SDLP' );  // avec défaut
$all = PC_Settings::all();                          // tout le tableau

// Écrire
PC_Settings::set( [ 'nom_concours' => 'Nouveau nom' ] );  // merge
```

Les clés actuelles : voir `PC_Settings::DEFAULTS` dans `class-pc-settings.php`. Pour ajouter une option, l'ajouter dans `DEFAULTS` et l'utiliser via `PC_Settings::get()`.

Options à part (pour rapidité d'accès) :
- `pc_page_*` — IDs des pages WordPress
- `pc_login_rewrite_flushed` — slug du dernier flush
- `pc_db_version` — version du schéma (pour upgrade auto)

## 8. Erreurs à éviter

- ❌ Hardcoder un slug ou ID de page → toujours `PC_Settings::get()` ou `get_option('pc_page_*')`
- ❌ Mettre du HTML dans une option → utiliser une page WP avec shortcode
- ❌ Faire confiance à `$_POST`/`$_GET` sans sanitization
- ❌ Stocker des dates en string sans timezone → préférer Unix timestamp ou MySQL DATETIME avec gestion timezone côté PHP (voir piège timezone dans CLAUDE.md)
- ❌ Appeler `get_header()`/`get_footer()` depuis `template_redirect` → conflit Elementor
- ❌ Mettre à jour un fichier sans incrémenter `PC_VERSION` (ou son suffixe `.2`, `.3` dans `wp_enqueue_*`) → cache navigateur tenace
