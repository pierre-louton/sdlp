# Photo Contest Manager — Guide projet pour Claude Code

> Ce fichier est lu automatiquement par Claude Code à chaque session.
> Il contient les informations indispensables pour intervenir sur ce projet.

## Vue d'ensemble

**Nom du produit** : SDLP — Semaines de la Photo / Photo Contest Manager
**Type** : Plugin WordPress sur mesure
**Client** : Photo Club Pavillonnais (Pierre Beaubié)
**Usage** : Concours photo international, 7 000 à 10 000 candidats/an

Le plugin gère le cycle de vie complet d'un concours photo : inscription, dépôt de photos, délibération du jury anonymisée, paiements Stripe pour impression, et génération du catalogue d'exposition.

## Stack technique

- **PHP** : 8.1 minimum (testé 8.3)
- **WordPress** : 6.4 minimum (testé 6.9)
- **Constructeur de page** : Elementor Free 3.x — **interactions complexes, voir skill `elementor-gotchas`**
- **Email marketing** : Fluent CRM 3.x **Free** (listes, tags, campagnes ; aucun déclencheur d'automation pour les événements du plugin)
- **E-mails aux candidats** : envoyés par le plugin (`PC_Mailer`, `wp_mail()` → Fluent SMTP), pas par Fluent CRM
- **Formulaires** : Fluent Forms
- **Paiements** : Stripe Checkout (SDK `stripe/stripe-php ^13.0`)
- **PDF** : mPDF (`mpdf/mpdf ^8.2`)
- **Base** : MariaDB 11.4
- **Dev local** : Apache 2.4 + MariaDB 13.1 + PHP 8.6 sur Windows (voir « Environnement local » ci-dessous)
- **Prod** : O2Switch avec AccelerateWP (cache Nginx)

## Environnement local (depuis décembre 2026)

Reconstruit après un crash disque.

| Élément | Emplacement / valeur |
|---------|----------------------|
| Apache 2.4 | `C:\Apache24\bin` (service Windows `httpd`) — force le HTTPS sur tout `localhost` |
| MariaDB 13.1 | `C:\Program Files\MariaDB 13.1\bin` (`mysql.exe`, `mysqldump.exe`) — identifiants dans `wp-config.php` |
| PHP 8.6 | `C:\php\current\php.exe` |
| WP-CLI | `C:\wp-cli\wp.bat` — utilisable depuis PowerShell (pas dans le PATH de Git Bash) |
| Racine des sites | `C:\www` |
| Site | `C:\www\sdlp` → **https://localhost/sdlp** |
| Base | `sdpc`, préfixe `wp_` (importée depuis un dump de prod plus ancien : voir « Base locale ≠ prod ») |
| Sauvegardes | `C:\www\sdlp-backups\` (dumps SQL + zips de plugins, à faire avant toute opération risquée) |
| E-mails | **Aucun e-mail ne part en local** : le mu-plugin `pc-local-mail-catcher.php` (actif seulement si `WP_ENVIRONMENT_TYPE` = `local`, défini dans `wp-config.php`) enregistre chaque e-mail en `.eml` dans `wp-content/pc-mails-local/` (+ `journal.log`). Inactif en prod. |
| Dépôt git | `C:\www\sdlp` lui-même (`origin` = `https://github.com/pierre-louton/sdlp.git`, identifiants dans Git Credential Manager) |

Plugins tiers actifs : Elementor, Essential Addons for Elementor (widget `eael-fluentform` de la page d'inscription), Fluent CRM, Fluent Forms, Fluent SMTP.

**Prod à la racine, local sous `/sdlp`** : un lien relatif à la racine (`/inscription-photographe`) fonctionne en prod mais casse en local. Utiliser des URL complètes, et migrer avec `wp search-replace 'ancienne-url' 'nouvelle-url' --all-tables-with-prefix --skip-columns=guid` (sauvegarde + `--dry-run` d'abord).

## Structure du plugin

```
wp-content/plugins/photo-contest/
├── photo-contest.php              # Bootstrap : constantes, autoload, activation
├── composer.json                  # Dépendances Stripe + mPDF
├── vendor/                        # Composer install requis
├── includes/                      # Classes métier (PC_*)
│   ├── class-pc-database.php      # Schéma BDD, création tables
│   ├── class-pc-roles.php         # Rôles WP + helpers is_candidat()/is_jury()
│   ├── class-pc-settings.php      # Get/set option pc_settings
│   ├── class-pc-security.php      # Login custom, blocage wp-login, rate limit
│   ├── class-pc-registration.php  # Inscription + vérification email
│   ├── class-pc-profile.php       # Complétion profil + acceptation règlement
│   ├── class-pc-photos.php        # Upload photos, vignettes, EXIF
│   ├── class-pc-jury.php          # Délibération anonymisée
│   ├── class-pc-payments.php      # Stripe Checkout + webhook
│   ├── class-pc-catalogue.php     # Composition catalogue + exports
│   ├── class-pc-shortcodes.php    # Tous les shortcodes front
│   ├── class-pc-fluent-crm.php    # Intégration Fluent CRM (contacts, listes, tags, consentement)
│   └── class-pc-mailer.php        # E-mails aux candidats + file d'envoi par lots (cron)
├── admin/
│   └── class-pc-admin.php         # Pages wp-admin : Paramètres, Paiements
├── public/
│   ├── css/                       # pc-login.css, pc-profile.css, pc-gallery.css, etc.
│   └── js/                        # pc-gallery.js, pc-jury.js, pc-catalogue.js
├── templates/                     # Templates PHP des shortcodes
│   ├── login.php                  # /connexion-photographe/
│   ├── inscription.php            # /inscription-photographe/ (public)
│   ├── profile.php                # /mon-profil/
│   ├── gallery.php                # /mon-espace-candidat/
│   ├── jury.php                   # /espace-jury/
│   └── catalogue.php              # /catalogue/
└── languages/                     # .pot pour i18n
```

## Préfixe et nommage — règle absolue

**Tout** ce que crée ce plugin utilise le préfixe `pc_` :
- Classes : `PC_*` (PascalCase avec PC_)
- Tables MySQL : `wp_pc_*`
- Options WordPress : `pc_settings`, `pc_page_*`, `pc_login_rewrite_flushed`
- Capabilities : `pc_manage_contest_settings`, `pc_manage_payments`
- Rôles : `pc_candidat`, `jurymembre`, `pc_catalogue_editor` (note : `jurymembre` sans préfixe pour raisons historiques)
- Query vars : `pc_login`, `pc_verify_email`, `pc_email_verifie`, `pc_verify_error`, `pc_stripe_webhook`
- Hooks : `pc_paiement_panier_recu`, `pc_photo_statut_changed`, etc.
- Constantes : `PC_PLUGIN_DIR`, `PC_PLUGIN_URL`, `PC_VERSION`, `PC_TEXT_DOMAIN`
- Text domain pour i18n : `photo-contest`

**Ne jamais inventer de nom hors de ce préfixe.** Si tu hésites, vérifie dans le code existant.

## Pages WordPress et IDs

Le plugin attend que ces options pointent vers des IDs de pages WordPress existantes :

| Option | Page attendue | Shortcode à mettre dedans |
|--------|---------------|---------------------------|
| `pc_page_inscription` | `inscription-photographe` | `[photo_contest_inscription]` (public) |
| `pc_page_profil` | `mon-profil` | `[photo_contest_profile]` |
| `pc_page_espace_candidat` | `mon-espace-candidat` | `[photo_contest_gallery]` |
| `pc_page_jury` | `espace-jury` | `[photo_contest_jury]` |
| `pc_page_catalogue` | `catalogue` | `[photo_contest_catalogue]` |

⚠️ **Page d'inscription ≠ page de profil**. Si la même page est utilisée pour les deux, on a une boucle de redirection. C'est déjà arrivé en local — voir `skills/photo-contest-flows/SKILL.md`.

La page de connexion `/connexion-photographe/` (ou autre slug défini dans `login_slug`) n'est **PAS** une page WordPress classique : elle est gérée par une **rewrite rule** dans `PC_Security::register_login_page()`. Ne pas créer de page wp-admin pour cette URL.

## Cycle de vie d'une photo — 5 statuts, paiement AVANT le jury

Deux champs distincts : le **statut de la photo** (`wp_pc_photos.statut`, libellés dans `PC_STATUTS_PHOTO`) et son **paiement** (`wp_pc_payments.statut_paiement` : `en_attente` → `paiement_recu`, ou `echoue` / `rembourse`). Le paiement ne change jamais le statut de la photo.

```
dépôt → en_attente ── paiement Stripe (webhook) : statut_paiement = paiement_recu,
            │         la photo reste en_attente ; seules les photos payées vont au jury
            ↓ premier vote d'un juré (PC_Jury::voter)
        en_examen ── délibération (unanimité / majorité / quorum) ──→ retenue | refusee

clôture du jury (admin, PC_Payments::execute_cloture) :
  en_attente / en_examen restantes (non payées ou non départagées) → refusee
  retenue → au_catalogue (+ entrée wp_pc_catalogue_items)
```

**Tarif** : prix fixe par photo déposée, réglé dans l'admin (`montant_participation_cts`, en centimes) : **2 € (`200`) en 2026**. **Règle du jury** : le club a retenu **« Majorité »** pour 2026 (`regle_deliberation = majorite`).

Les transitions sont automatiques : le jury produit `retenue` / `refusee`, la clôture fait le reste. Un candidat ne peut supprimer qu'une photo `en_attente` ou `refusee`. Les e-mails aux candidats (paiement reçu, relances J-10/J-5 des photos non réglées, résultats à la clôture) sont envoyés par `PC_Mailer`, voir `skills/photo-contest-flows/SKILL.md`.

## Conventions de code — règles strictes

1. **Toujours `defined( 'ABSPATH' ) || exit;`** en haut de chaque PHP
2. **Vérifier les nonces** sur toute action POST/AJAX : `check_admin_referer()` ou `wp_verify_nonce()`
3. **Sanitiser** les inputs : `sanitize_text_field()`, `sanitize_email()`, `esc_url_raw()`, `absint()`
4. **Échapper** les outputs : `esc_html()`, `esc_attr()`, `esc_url()`, `wp_kses_post()`
5. **Capabilities** plutôt que rôles : `current_user_can( 'pc_manage_contest_settings' )` plutôt que `in_array('administrator', $user->roles)`
6. **Préparer** les requêtes SQL : `$wpdb->prepare()` toujours, sauf requêtes 100% statiques
7. **i18n** : toujours passer les chaînes par `__()` ou `_e()` avec le text domain `PC_TEXT_DOMAIN`
8. **Pattern singleton** pour les classes principales : `PC_X::get_instance()`

## Pièges connus — à lire avant d'intervenir

Ces problèmes ont été rencontrés et résolus. Ne pas refaire les mêmes erreurs.

### Hooks Elementor (CRITIQUE)
Elementor démarre un output buffer sur `init` qui empêche tout `wp_set_auth_cookie()`, `wp_safe_redirect()` ou `header()` ultérieur. **Toute action nécessitant d'envoyer des headers doit s'exécuter sur `plugins_loaded` priorité 20** (après `pc_load_plugin` qui crée les instances, mais avant `init`). Voir `skills/elementor-gotchas/SKILL.md`.

### Base locale ≠ prod
La base locale `sdpc` vient d'un dump de prod **plus ancien** que la prod actuelle, et les tests l'ont modifiée. **Ne jamais déduire l'état de la prod des réglages locaux** (en décembre 2026, le local avait un tarif à 1500 alors que la prod était déjà à 200). Pour connaître la prod, lire le dernier dump de prod rangé dans `C:\www\sdlp-backups\` (`prod-AAAAMMJJ-*.sql`, qui contient des données personnelles et des secrets : ne jamais le mettre dans le dépôt), ou lancer `wp option get pc_settings` en SSH.

### Mode Stripe = les clés
Le réglage `stripe_mode` n'est lu nulle part dans le code : seules les clés (`sk_live_` / `sk_test_`) décident du mode. Le secret du webhook doit correspondre au même mode, sinon chaque webhook est rejeté et aucun paiement n'est enregistré.

### Timezone MySQL ≠ PHP
Un décalage de fuseau entre MySQL (UTC) et PHP (heure locale) fait échouer les comparaisons SQL `expires_at > NOW()`. L'environnement local actuel est aligné (MariaDB et PHP en Europe/Paris), mais rien ne garantit qu'il en soit de même en prod (O2Switch). **Toujours faire les comparaisons de dates côté PHP** avec `strtotime()` + `time()`.

### Rewrite rules après changement de slug
Si `login_slug` change dans les paramètres, l'option `pc_login_rewrite_flushed` stocke le slug pour lequel le dernier flush a eu lieu. Si le slug change, on re-flush automatiquement. Ne pas stocker un booléen dans cette option.

### Rate limiting d'inscription
Stocké en transients (`pc_reg_*`), persiste 24h. En dev, vider avec :
```sql
DELETE FROM wp_options WHERE option_name LIKE '_transient_pc_reg_%' OR option_name LIKE '_transient_timeout_pc_reg_%';
```

### Mu-plugin de redirection
`wp-content/mu-plugins/pc-login-redirect.php` redirige `/wp-login.php` vers le slug de connexion custom. **Il lit dynamiquement** le slug depuis l'option `pc_settings.login_slug` (défaut `connexion`, comme `PC_Security`). Ne jamais hardcoder de slug dans ce fichier. Redirection en 302, pas 301 : une 301 reste en cache navigateur après un changement de slug.

## Commandes WP-CLI utiles

À lancer depuis PowerShell dans `C:\www\sdlp` (`wp` = `C:\wp-cli\wp.bat`).

```bash
# Vérifier la version PHP/WP
wp core version
wp cli info

# Voir les utilisateurs par rôle
wp user list --role=pc_candidat
wp user list --role=jurymembre

# Lire/écrire des options
wp option get pc_settings
wp option update pc_page_profil 77

# Forcer un flush rewrite
wp rewrite flush

# Lancer le upgrade DB du plugin
wp eval 'PC_Database::maybe_upgrade();'
```

## Skills disponibles

Ces skills contiennent des informations détaillées sur des aspects spécifiques :

- **`.claude/skills/wp-conventions/`** — Conventions WordPress générales (nonces, sanitization, hooks)
- **`.claude/skills/elementor-gotchas/`** — Pièges Elementor : output buffers, conflits de templates, contournements éprouvés
- **`.claude/skills/photo-contest-flows/`** — Workflows métier détaillés : inscription, jury, paiement, exports

## Subagents disponibles

- **`code-reviewer`** — Relit du code PHP/JS, vérifie les conventions WP et du plugin
- **`test-runner`** — Lance des tests manuels guidés (création candidat, dépôt photo, etc.)
- **`db-inspector`** — Analyse la BDD, propose des requêtes de diagnostic et de réparation

## Workflow recommandé pour une modification

1. **Lire** ce CLAUDE.md et le skill pertinent
2. **Identifier** la classe et le fichier concerné (cf. structure ci-dessus)
3. **Vérifier** s'il n'y a pas un piège connu (Elementor, timezone, etc.)
4. **Modifier** en respectant les conventions de nommage et de sécurité
5. **Tester** avec le subagent `test-runner` ou en suivant le scénario du skill
6. **Faire relire** par le subagent `code-reviewer` avant déploiement
