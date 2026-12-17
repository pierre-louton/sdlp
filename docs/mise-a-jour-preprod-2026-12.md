# Mise à jour du site distant pour les testeurs — décembre 2026

Le site distant (`https://news.photo-club-pavillonnais.fr`, hébergé chez O2Switch) sert pour l'instant de **préproduction** : il reste en mode test (clés Stripe `sk_test_`, jury forcé ouvert, dépôt, jury et catalogue ouverts en même temps) pour accueillir des testeurs. Ce guide le met à jour avec le code de `main` (commit `c1f1a8b`, PR #8 à #20).

La checklist [`deploiement-prod-2026-12.md`](deploiement-prod-2026-12.md) reste la référence pour la future ouverture réelle. Elle suppose à tort que le site distant tourne déjà la version de juin 2026 avec le schéma 2.1.0 : ce guide la remplace pour la mise à jour d'aujourd'hui.

## Ce que l'on sait du site distant (dump du 13/12/2026)

| Élément | État constaté | Conséquence |
|---|---|---|
| Code du plugin | version de début juin 2026 (réglages `relance_jours`, `relance_max`, `email_batch_*`, pas de `relance_offset_*` ni `rgpd_texte`) | **32 fichiers** ont changé depuis, et pas seulement ceux listés dans la checklist : on remplace **tout le dossier** du plugin |
| Schéma (`pc_db_version`) | `2.0.0` | la migration 2.1.0 tournera au premier chargement de wp-admin : ajout de la colonne `opt_in_prochain` (profils) et de l'index `idx_photo_statut` (paiements) |
| Index `unique_user_hash` (photos) | présent | l'étape de la migration qui supprime les photos en double ne trouvera rien. **À revérifier avant de déployer** (phase 1) |
| Formulaires Fluent Forms | n° 4 « Inscription photographe » : 16 soumissions ; n° 5 « Modification-profil » : 11 soumissions | **les deux** stockent des mots de passe en clair (le n° 5 n'était pas signalé jusqu'ici) |
| Pages | 77 `inscription-photographe`, 112 espace candidat, 113 `mon-profil-2` (= `pc_page_profil`), 114 jury, 115 catalogue | `pc_page_inscription` est à déclarer (77) |
| Comptes | 3 administrateurs, 2 jurés, 4 candidats, 1 éditeur de catalogue | avec la règle « Majorité », **les 2 jurés** doivent voter chaque photo |
| Réglages | `quorum` avec `jury_quorum = 1`, tarif `200`, `edition = 2026`, `quota_photos = 10`, clés Stripe de test, `jury_actif` forcé, aucune date | on garde le mode test ; on passe seulement la règle du jury en « Majorité » |

> Le dump du 13/12 a subi un remplacement de texte non sérialisé (`https://news.photo-club-pavillonnais.fr` → `https://localhost/sdlp`) : ne jamais le réimporter tel quel, `pc_settings` deviendrait illisible. Le site distant, lui, a bien les bonnes adresses de logo et de règlement.

## Paquet de livraison

Préparé hors du dépôt dans `C:\www\sdlp-livraisons\preprod-20261217\` à partir de `main` (`c1f1a8b`) :

| Fichier | Contenu |
|---|---|
| `photo-contest-c1f1a8b.tgz` | dossier `photo-contest/` complet, **sans** `vendor/` (non versionné, on garde celui du serveur) ni `tests/` (scripts qui écrivent en base, à ne jamais mettre sur un serveur) |
| `mu-plugins-c1f1a8b.tgz` | `pc-login-redirect.php` et `pc-local-mail-catcher.php` |
| `SHA1SUMS-c1f1a8b.txt` | empreintes des 48 fichiers, chemins relatifs à la racine WordPress, pour `sha1sum -c` |

Déposer les trois fichiers par SFTP dans `~/livraison/` (hors `public_html`).

## 0. Paramètres de la session SSH

```bash
cd ~/public_html          # racine WordPress : adapter si besoin
SITE="https://news.photo-club-pavillonnais.fr"
P="wp_"                   # préfixe des tables (wp db prefix)
REV="c1f1a8b"
L=~/livraison
MAIL="adresse-de-test@exemple.fr"   # boîte de test : le site distant envoie de vrais e-mails
```

## 1. Constater et sauvegarder

- [ ] **Version, schéma, PHP, environnement, cron.** Attendu : plugin actif, `pc_db_version` = `2.0.0`, PHP ≥ 8.1, environnement **différent de `local`** (sinon le mu-plugin intercepterait tous les e-mails du site).
  ```bash
  wp plugin get photo-contest --fields=status,version
  wp option get pc_db_version
  php -v | head -1
  wp eval 'echo wp_get_environment_type(), PHP_EOL;'
  wp config get WP_ENVIRONMENT_TYPE
  wp config get DISABLE_WP_CRON
  wp cron event list --fields=hook,next_run_relative --format=table | head -20
  ```
- [ ] **Vérifier l'index unique des photos** *(bloquant)*. Doit renvoyer une ligne. Sinon, **STOP** : la migration supprimerait des photos (fichiers compris) en double ; me recontacter avant d'aller plus loin.
  ```bash
  wp db query "SHOW INDEX FROM ${P}pc_photos WHERE Key_name = 'unique_user_hash'"
  ```
- [ ] **Voir ce qui va changer** (informatif). Chaque ligne affichée est un fichier qui va être remplacé ou ajouté.
  ```bash
  sha1sum -c --quiet "$L/SHA1SUMS-$REV.txt" 2>/dev/null
  ```
- [ ] **Sauvegarder la base et le code** *(bloquant)*.
  ```bash
  mkdir -p ~/sauvegardes
  wp db export ~/sauvegardes/sdlp-avant-maj-preprod-$(date +%Y%m%d-%H%M).sql
  tar czf ~/sauvegardes/photo-contest-avant-maj-preprod-$(date +%Y%m%d-%H%M).tgz wp-content/plugins/photo-contest wp-content/mu-plugins
  ```

## 2. Sécurité : soumissions avec mots de passe en clair

Les formulaires Fluent Forms n° 4 et n° 5 ne créaient aucun compte mais enregistraient le mot de passe saisi **en clair**.

- [ ] **Supprimer toutes les soumissions des formulaires 4 et 5.** wp-admin → Fluent Forms → Entries → choisir le formulaire → tout sélectionner → supprimer (à faire pour chacun). Les formulaires eux-mêmes peuvent rester. Contrôle : aucune ligne.
  ```bash
  wp db query "SELECT form_id, COUNT(*) AS soumissions FROM ${P}fluentform_submissions WHERE form_id IN (4, 5) GROUP BY form_id"
  ```
- [ ] **Faire changer les mots de passe concernés** : les personnes des adresses du club et de louton.fr changent leur mot de passe WordPress et partout où elles le réutilisent.

## 3. Déployer le code

- [ ] **Remplacer le dossier du plugin en gardant `vendor/`** *(bloquant)*. L'ancien dossier est conservé à côté jusqu'à la fin de la recette.
  ```bash
  cd wp-content/plugins
  rm -rf photo-contest.nouveau && mkdir photo-contest.nouveau
  tar xzf "$L/photo-contest-$REV.tgz" -C photo-contest.nouveau --strip-components=1
  cp -a photo-contest/vendor photo-contest.nouveau/
  mv photo-contest photo-contest.ancien && mv photo-contest.nouveau photo-contest
  cd ../..
  ```
- [ ] **Mettre en place les mu-plugins** (seulement si l'environnement n'est pas `local`, phase 1).
  ```bash
  mkdir -p wp-content/mu-plugins
  tar xzf "$L/mu-plugins-$REV.tgz" -C wp-content/mu-plugins
  wp plugin list --status=must-use --fields=name
  ```
- [ ] **Contrôler les fichiers.** Aucune ligne attendue.
  ```bash
  sha1sum -c --quiet "$L/SHA1SUMS-$REV.txt"
  ```
- [ ] **Lancer la migration 2.1.0 et la vérifier.** Attendu : `2.1.0`, puis une ligne pour chaque requête.
  ```bash
  wp eval 'PC_Database::maybe_upgrade();'
  wp option get pc_db_version
  wp db query "SHOW COLUMNS FROM ${P}pc_profiles LIKE 'opt_in_prochain'"
  wp db query "SHOW INDEX FROM ${P}pc_payments WHERE Key_name = 'idx_photo_statut'"
  ```
- [ ] **Ouvrir wp-admin → Photo Contest → Paramètres** : la page s'affiche sans erreur, avec les sections « Délibération du jury », « E-mails aux candidats » et « Fluent CRM ».

## 4. Configurer

- [ ] **Règle du jury : « Majorité »** (Paramètres → Délibération du jury), la règle retenue par le club. Les testeurs-jurés doivent savoir qu'une photo n'est décidée que quand **les 2 jurés** ont voté. Contrôle :
  ```bash
  wp eval 'echo PC_Settings::get( "regle_deliberation" ), " | jurés ", count( get_users( [ "role" => PC_ROLE_JURY, "fields" => "ID" ] ) ), PHP_EOL;'
  ```
- [ ] **Listes et tag Fluent CRM** (Paramètres → Fluent CRM) : « Candidats », « Retenus », « Prochain concours » (à créer dans Fluent CRM si elle n'existe pas) et tag « Payé ». Contrôle : quatre ID non nuls.
  ```bash
  wp eval 'foreach ( [ "fluent_list_candidats", "fluent_list_retenus", "fluent_list_prochain", "fluent_tag_paye" ] as $k ) echo $k, " = ", PC_Settings::get( $k ), PHP_EOL;'
  ```
- [ ] **Stripe reste en test.** Vérifier seulement que le secret du webhook est celui de l'endpoint **de test** `$SITE/?pc_stripe_webhook=1` (Stripe → mode test → Développeurs → Webhooks, événement `checkout.session.completed`) : sinon aucun paiement des testeurs ne sera enregistré.
- [ ] **Relire les textes des e-mails** (Paramètres → E-mails aux candidats). Ils partent pour de bon vers les testeurs dès la mise en ligne (« Paiement reçu » notamment).
- [ ] **Page d'inscription** *(bloquant)* : ouvrir la page 77 dans Elementor, remplacer le widget Fluent Forms par un widget **Shortcode** `[photo_contest_inscription]`, mettre à jour. Puis :
  ```bash
  wp option update pc_page_inscription 77
  wp elementor flush-css
  ```
- [ ] **Purger AccelerateWP** et vérifier que la page d'inscription n'est pas en cache (attendu : `no-store, private`, pas de `HIT`).
  ```bash
  curl -sI "$SITE/inscription-photographe/" | grep -iE "cache-control|x-cache|x-accel"
  ```
- [ ] **Comptes candidats existants** (4) : sans rien faire, chacun recevra un lien de vérification à sa prochaine connexion. C'est le comportement à faire tester.

## 5. Recette avant d'ouvrir aux testeurs

Dérouler la phase 6 de [`deploiement-prod-2026-12.md`](deploiement-prod-2026-12.md) (inscription, lien de vérification, liste « Candidats », consentement, profil, espace candidat, admin et juré non bloqués, journal d'erreurs). En plus, avec un compte de test :

- [ ] **Déposer 2 photos et les payer** avec la carte de test `4242 4242 4242 4242` : e-mail « Paiement reçu », photos « payées », toujours `en_attente`.
- [ ] **Voter avec les 2 jurés** : la photo passe en `retenue` ou `refusee` seulement après le second vote.
- [ ] **Ne pas lancer la clôture du jury** sans l'avoir décidé : elle refuse toutes les photos non départagées, envoie les résultats une seule fois pour l'édition `2026`, et se défait mal.

## 6. Ce que les testeurs peuvent et ne peuvent pas tester

- **Oui** : inscription et vérification de l'e-mail, profil et règlement, dépôt (10 photos max par catégorie), paiement en mode test (`4242 4242 4242 4242`, date future, CVC quelconque), vote des jurés, e-mail « Paiement reçu ».
- **Non, en l'état** : les relances J-10 / J-5, qui se calculent par rapport à `date_fermeture_depot`, vide aujourd'hui. Pour les tester, poser une date de clôture à J+10 ou J+5 le temps du test.
- **À leur dire** : les e-mails sont réels (utiliser leur propre adresse) ; aucune carte réelle n'est acceptée.

## 7. Revenir en arrière

```bash
cd wp-content/plugins && rm -rf photo-contest && mv photo-contest.ancien photo-contest && cd ../..
tar xzf "$(ls -t ~/sauvegardes/photo-contest-avant-maj-preprod-*.tgz | head -1)" wp-content/mu-plugins
wp option delete pc_page_inscription   # puis Elementor → Révisions de la page 77
```

La migration 2.1.0 ne fait qu'ajouter une colonne et un index : l'ancien code les ignore, pas besoin de restaurer la base.

Une fois la recette validée : `rm -rf wp-content/plugins/photo-contest.ancien`.
