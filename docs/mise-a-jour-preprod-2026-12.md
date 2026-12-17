# Mise à jour du site distant pour les testeurs — décembre 2026

Le site distant (`https://news.photo-club-pavillonnais.fr`, hébergé chez O2Switch) sert pour l'instant de **préproduction** : il reste en mode test (clés Stripe `sk_test_`, jury forcé ouvert, dépôt, jury et catalogue ouverts en même temps) pour accueillir des testeurs. Ce guide le met à jour avec le code de `main` (au 17/12 : PR #8 à #20 et correctifs du paiement Stripe : webhook, PR #22, paiement perdu quand le panier est régénéré, PR #24, paiement enregistré seulement s'il est réglé, PR #26, et paiement limité à la carte, PR #28).

La checklist [`deploiement-prod-2026-12.md`](deploiement-prod-2026-12.md) reste la référence pour la future ouverture réelle. Pour la mise à jour d'aujourd'hui, suivre ce guide.

## Ce que l'on sait du site distant (dump du 13/12/2026)

| Élément | État constaté | Conséquence |
|---|---|---|
| Code du plugin | version de début juin 2026 (réglages `relance_jours`, `relance_max`, `email_batch_*`, pas de `relance_offset_*` ni `rgpd_texte`) | **32 fichiers** ont changé depuis : on remplace **tout le dossier** du plugin |
| Schéma (`pc_db_version`) | `2.0.0` | migration 2.1.0 : ajout de la colonne `opt_in_prochain` (profils) et de l'index `idx_photo_statut` (paiements) |
| Index `unique_user_hash` (photos) | présent | l'étape de la migration qui supprime les photos en double ne trouvera rien. **À revérifier avant de déployer** (phase 1) |
| Photos | 21 `en_attente`, 3 `retenue`, 1 `refusee` ; aucune dans un statut de l'ancien parcours (`participation_demandee`, `paiement_recu`) | rien à convertir. **À revérifier** (phase 1) |
| Paiements | 2 lignes de l'ancien parcours, sans `payment_token` (1 `en_attente`, 1 `paiement_recu`) | sans effet sur le nouveau parcours |
| Webhook Stripe | jamais traité avant la PR #22 (répondait la page d'accueil en 200) | les paiements de test passés n'ont rien enregistré, et Stripe les tient pour livrés |
| Formulaires Fluent Forms | n° 4 « Inscription photographe » : 16 soumissions ; n° 5 « Modification-profil » : 11 soumissions | **les deux** stockent des mots de passe en clair |
| Pages | 77 `inscription-photographe`, 112 espace candidat, 113 `mon-profil-2` (= `pc_page_profil`), 114 jury, 115 catalogue | `pc_page_inscription` est à déclarer (77) |
| Comptes | 3 administrateurs, 2 jurés, 4 candidats, 1 éditeur de catalogue | avec la règle « Majorité », **les 2 jurés** doivent voter chaque photo |
| Réglages | `quorum` avec `jury_quorum = 1`, tarif `200`, `edition = 2026`, `quota_photos = 10`, clés Stripe de test, `jury_actif` forcé, aucune date | on garde le mode test ; on passe seulement la règle du jury en « Majorité » |

> Le dump du 13/12 a subi un remplacement de texte non sérialisé (`https://news.photo-club-pavillonnais.fr` → `https://localhost/sdlp`) : ne jamais le réimporter tel quel, `pc_settings` deviendrait illisible. Le site distant, lui, a bien les bonnes adresses de logo et de règlement.

## Paquet de livraison

Préparé hors du dépôt dans `C:\www\sdlp-livraisons\preprod-20261217\` à partir de `main`. `<REV>` est la révision courte du commit dont il est issu : c'est elle que la phase 0 lit dans le nom des fichiers.

| Fichier | Contenu |
|---|---|
| `photo-contest-<REV>.tgz` | dossier `photo-contest/` complet, **sans** `vendor/` (non versionné, on garde celui du serveur) ni `tests/` (scripts qui écrivent en base, à ne jamais mettre sur un serveur) |
| `mu-plugins-<REV>.tgz` | `pc-login-redirect.php` et `pc-local-mail-catcher.php` |
| `SHA1SUMS-<REV>.txt` | empreintes des 48 fichiers, chemins relatifs à la racine WordPress, pour `sha1sum -c` |

Pour reconstruire le paquet après une nouvelle fusion (Git Bash, à la racine du dépôt, `main` à jour). La première ligne retire l'ancien paquet, pour qu'un seul reste dans le dossier ; ce guide n'a pas à être modifié :

```bash
D=/c/www/sdlp-livraisons/preprod-20261217; rm -f "$D"/photo-contest-*.tgz "$D"/mu-plugins-*.tgz "$D"/SHA1SUMS-*.txt
REV=$(git rev-parse --short HEAD); W=$(mktemp -d)
# core.autocrlf=false : sinon, sous Windows, git archive convertit les fins de ligne en CRLF
git -c core.autocrlf=false archive "$REV" wp-content/plugins/photo-contest \
  wp-content/mu-plugins/pc-login-redirect.php wp-content/mu-plugins/pc-local-mail-catcher.php | tar x -C "$W"
rm -rf "$W/wp-content/plugins/photo-contest/tests" "$W/wp-content/plugins/photo-contest/vendor"
( cd "$W/wp-content/plugins" && tar czf "$D/photo-contest-$REV.tgz" photo-contest )
( cd "$W/wp-content/mu-plugins" && tar czf "$D/mu-plugins-$REV.tgz" pc-login-redirect.php pc-local-mail-catcher.php )
( cd "$W" && find wp-content -type f | sort | xargs sha1sum -b > "$D/SHA1SUMS-$REV.txt" )
rm -rf "$W"
```

Ne pas contrôler ces empreintes sur la copie de travail Windows : git y a converti une partie des fichiers en CRLF, ils diffèrent donc du paquet sans que le code diffère.

Déposer les trois fichiers par SFTP dans `~/livraison/` (hors du site), après avoir supprimé de ce dossier ceux d'un paquet précédent : la phase 0 refuse de continuer s'il y en a plusieurs.

## 0. Paramètres de la session SSH

À coller au début de **chaque** session SSH : toutes les commandes s'en servent, et elles se perdent quand la session se ferme.

```bash
RACINE=~/news.photo-club-pavillonnais.fr   # racine WordPress du sous-domaine : à confirmer dans cPanel → Domaines
SITE="https://news.photo-club-pavillonnais.fr"
P="wp_"                                     # préfixe des tables (wp db prefix)
L=~/livraison
MAIL="adresse-de-test@exemple.fr"           # boîte de test : le site distant envoie de vrais e-mails
# Révision lue dans le nom du paquet déposé : un seul paquet, complet, dans ~/livraison
REV=$(ls "$L"/SHA1SUMS-*.txt 2>/dev/null | sed -n 's|.*/SHA1SUMS-\([0-9a-f]\{7,\}\)\.txt$|\1|p')
[ "$(echo "$REV" | grep -c .)" = 1 ] && [ -f "$L/photo-contest-$REV.tgz" ] && [ -f "$L/mu-plugins-$REV.tgz" ] && echo "OK : paquet $REV" || { REV=""; echo "STOP : ~/livraison doit contenir un seul paquet complet (3 fichiers)"; }
cd "$RACINE" && [ "$(wp option get home)" = "$SITE" ] && echo "OK : bonne installation WordPress" || echo "STOP : mauvaise racine, corriger RACINE"
```

Ne rien lancer d'autre tant que les deux dernières lignes n'affichent pas `OK`. Vérifier que la révision affichée est celle du paquet préparé. Chez O2Switch, `~/public_html` est souvent le site principal, pas le sous-domaine.

## 1. Constater (lecture seule)

- [ ] **Version, schéma, PHP, environnement.** Attendu : plugin actif, `pc_db_version` = `2.0.0`, PHP ≥ 8.1, environnement **différent de `local`** (sinon le mu-plugin intercepterait tous les e-mails du site). `wp config get WP_ENVIRONMENT_TYPE` affiche une erreur « not defined » si la constante n'existe pas : c'est normal (l'environnement vaut alors `production`).
  ```bash
  wp plugin get photo-contest --fields=status,version
  wp option get pc_db_version
  php -v | head -1
  wp eval 'echo wp_get_environment_type(), PHP_EOL;'
  wp config get WP_ENVIRONMENT_TYPE
  ```
- [ ] **Cron WordPress.** L'ajout à la liste « Candidats » (`pc_cron_email_verifie`), l'e-mail « Paiement reçu » (`pc_cron_mail_paiement`) et la file d'envoi (`pc_cron_envoi_mails`) passent par le cron : sans lui, ces e-mails ne partent pas. Si `DISABLE_WP_CRON` vaut `true`, une tâche cPanel doit appeler `wp-cron.php` (toutes les 5 minutes, ligne ci-dessous) ; s'il n'est pas défini (erreur « not defined »), le cron est déclenché par les visites. Aucune tâche ne doit être en retard de plusieurs heures.
  ```bash
  wp config get DISABLE_WP_CRON
  wp cron event list --fields=hook,next_run_relative --format=table | head -20
  # Tâche cPanel si DISABLE_WP_CRON = true :
  # */5 * * * * wget -q -O /dev/null "https://news.photo-club-pavillonnais.fr/wp-cron.php?doing_wp_cron"
  ```
- [ ] **Index unique des photos** *(bloquant)*. Doit renvoyer une ligne. Sinon, **STOP** : la migration supprimerait des photos en double, fichiers compris.
  ```bash
  wp db query "SHOW INDEX FROM ${P}pc_photos WHERE Key_name = 'unique_user_hash'"
  ```
- [ ] **Statuts de l'ancien parcours** *(bloquant)*. Le code de juin pouvait mettre des photos en `participation_demandee` ou `paiement_recu` : le nouveau code les ignore (ni jury, ni panier, ni suppression possible). Attendu : uniquement `en_attente`, `en_examen`, `retenue`, `refusee`, `au_catalogue` pour les photos. Sinon, décider avant d'ouvrir aux testeurs (remise à zéro des données de test, ou mise à jour ciblée).
  ```bash
  wp db query "SELECT statut, COUNT(*) AS n FROM ${P}pc_photos GROUP BY statut"
  wp db query "SELECT statut_paiement, payment_token IS NULL AS sans_token, COUNT(*) AS n FROM ${P}pc_payments GROUP BY statut_paiement, sans_token"
  ```
- [ ] **Candidats non vérifiés** : seuls ceux-là recevront un lien de vérification à leur prochaine connexion (le code de juin vérifiait déjà les e-mails). Colonnes : total, sans profil, e-mail non vérifié.
  ```bash
  wp db query "SELECT COUNT(*) AS total, SUM(p.user_id IS NULL) AS sans_profil, SUM(p.email_verifie = 0) AS non_verifies FROM ${P}users u JOIN ${P}usermeta m ON m.user_id = u.ID AND m.meta_key = '${P}capabilities' AND m.meta_value LIKE '%pc_candidat%' LEFT JOIN ${P}pc_profiles p ON p.user_id = u.ID"
  ```
- [ ] **Voir ce qui va changer** (informatif). Chaque ligne affichée est un fichier qui va être remplacé ou ajouté.
  ```bash
  sha1sum -c --quiet "$L/SHA1SUMS-$REV.txt" 2>/dev/null
  ```

## 2. Sécurité : soumissions avec mots de passe en clair

Avant la sauvegarde, pour que le dump ne les conserve pas. Les formulaires Fluent Forms n° 4 et n° 5 ne créaient aucun compte mais enregistraient le mot de passe saisi **en clair**.

- [ ] **Supprimer toutes les soumissions des formulaires 4 et 5.** wp-admin → Fluent Forms → Entries → choisir le formulaire → tout sélectionner → supprimer (pour chacun des deux). Les formulaires eux-mêmes peuvent rester. Contrôle : aucune ligne.
  ```bash
  wp db query "SELECT form_id, COUNT(*) AS soumissions FROM ${P}fluentform_submissions WHERE form_id IN (4, 5) GROUP BY form_id"
  ```
- [ ] **Journaux d'envoi.** Si ces formulaires envoyaient une notification avec toutes les données, les mots de passe peuvent aussi se trouver dans les journaux Fluent SMTP (aucun dans le dump du 13/12). Contrôle : `0`.
  ```bash
  wp db query "SELECT COUNT(*) AS suspects FROM ${P}fsmpt_email_logs WHERE body LIKE '%password%' OR body LIKE '%mot de passe%'"
  ```
- [ ] **Faire changer les mots de passe concernés** : les personnes des adresses du club et de louton.fr changent leur mot de passe WordPress et partout où elles le réutilisent.
- [ ] **Anciens dumps** : tout dump antérieur à cette phase (y compris `prod-20261213-*.sql` sur le poste local) contient encore ces mots de passe. Le supprimer une fois la mise à jour validée.

## 3. Sauvegarder

- [ ] **Base et code** *(bloquant)*.
  ```bash
  mkdir -p ~/sauvegardes
  wp db export ~/sauvegardes/sdlp-avant-maj-preprod-$(date +%Y%m%d-%H%M).sql
  tar czf ~/sauvegardes/photo-contest-avant-maj-preprod-$(date +%Y%m%d-%H%M).tgz wp-content/plugins/photo-contest wp-content/mu-plugins
  ```

## 4. Déployer le code

Les deux premières étapes s'enchaînent sans pause : entre l'échange des dossiers et la migration, l'enregistrement d'un profil échouerait (colonne `opt_in_prochain` absente).

- [ ] **Remplacer le dossier du plugin en gardant `vendor/`** *(bloquant)*. Le bloc s'arrête à la première erreur ; l'ancien dossier part dans `~/sauvegardes/` (laissé dans `plugins/`, il apparaîtrait comme un second plugin). Attendu : `OK : dossier échangé`.
  ```bash
  ANCIEN=~/sauvegardes/photo-contest.ancien-$(date +%Y%m%d-%H%M)
  ( set -e
    cd "$RACINE/wp-content/plugins"
    test -f photo-contest/vendor/autoload.php
    test ! -e "$ANCIEN"
    rm -rf photo-contest.nouveau && mkdir photo-contest.nouveau
    tar xzf "$L/photo-contest-$REV.tgz" -C photo-contest.nouveau --strip-components=1
    test -f photo-contest.nouveau/photo-contest.php
    cp -a photo-contest/vendor photo-contest.nouveau/
    mv photo-contest "$ANCIEN"
    mv photo-contest.nouveau photo-contest
  ) && echo "OK : dossier échangé" || echo "STOP : vérifier wp-content/plugins avant d'aller plus loin"
  echo "Ancien dossier : $ANCIEN"
  ```
- [ ] **Lancer la migration 2.1.0 et la vérifier.** Attendu : `2.1.0`, puis une ligne pour chacune des deux requêtes. Un message « Duplicate entry … unique_user_hash » éventuel est sans conséquence.
  ```bash
  cd "$RACINE"
  wp eval 'PC_Database::maybe_upgrade();'
  wp option get pc_db_version
  wp db query "SHOW COLUMNS FROM ${P}pc_profiles LIKE 'opt_in_prochain'"
  wp db query "SHOW INDEX FROM ${P}pc_payments WHERE Key_name = 'idx_photo_statut'"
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
- [ ] **Vérifier le webhook Stripe.** Un POST sans signature doit être refusé : attendu `400` (`200` = ancien code toujours en place).
  ```bash
  curl -s -o /dev/null -w "%{http_code}\n" -X POST "$SITE/?pc_stripe_webhook=1"
  ```
- [ ] **Ouvrir wp-admin → Concours Photo → Paramètres** : la page s'affiche sans erreur, avec les sections « Délibération du jury », « E-mails aux candidats » et « Fluent CRM ».

## 5. Configurer

- [ ] **Règle du jury : « Majorité »** (Concours Photo → Paramètres → Délibération du jury), la règle retenue par le club. Une photo n'est décidée que quand **les 2 jurés** ont voté. Contrôle :
  ```bash
  wp eval 'echo PC_Settings::get( "regle_deliberation" ), " | jurés ", count( get_users( [ "role" => PC_ROLE_JURY, "fields" => "ID" ] ) ), PHP_EOL;'
  ```
- [ ] **Listes et tag Fluent CRM** (Concours Photo → Paramètres → Fluent CRM) : « Candidats », « Retenus », « Prochain concours » (à créer dans Fluent CRM si elle n'existe pas) et tag « Payé ». Contrôle : quatre ID non nuls.
  ```bash
  wp eval 'foreach ( [ "fluent_list_candidats", "fluent_list_retenus", "fluent_list_prochain", "fluent_tag_paye" ] as $k ) echo $k, " = ", PC_Settings::get( $k ), PHP_EOL;'
  ```
- [ ] **Stripe reste en test.** Vérifier que le secret du webhook est celui de l'endpoint **de test** `https://news.photo-club-pavillonnais.fr/?pc_stripe_webhook=1` (Stripe → mode test → Développeurs → Webhooks) : sinon chaque paiement est rejeté (400) et rien n'est enregistré. Sur cette même page, l'endpoint doit écouter `checkout.session.completed`, `checkout.session.async_payment_succeeded` et `checkout.session.async_payment_failed` : ajouter ceux qui manquent (un événement non coché n'est simplement jamais envoyé). Envoyer un événement de test depuis cette page : il doit apparaître en succès (200). Si des paiements de test ont eu lieu avant cette mise à jour, les renvoyer depuis la même page (événement → Renvoyer) : ils n'avaient rien enregistré.
- [ ] **Relire les textes des e-mails** (Concours Photo → Paramètres → E-mails aux candidats). Ils partent pour de bon vers les testeurs dès la mise en ligne (« Paiement reçu » notamment).
- [ ] **Page d'inscription** *(bloquant)* : ouvrir la page 77 dans Elementor, remplacer le widget Fluent Forms par un widget **Shortcode** `[photo_contest_inscription]`, mettre à jour. Puis :
  ```bash
  wp option update pc_page_inscription 77
  wp elementor flush-css
  ```
- [ ] **Purger AccelerateWP** et vérifier que la page d'inscription n'est pas en cache (attendu : `no-store, private`, pas de `HIT`).
  ```bash
  curl -sI "$SITE/inscription-photographe/" | grep -iE "cache-control|x-cache|x-accel"
  ```

## 6. Recette avant d'ouvrir aux testeurs

Dérouler la phase 6 de [`deploiement-prod-2026-12.md`](deploiement-prod-2026-12.md) (inscription, lien de vérification, liste « Candidats », consentement, profil, espace candidat, admin et juré non bloqués, journal d'erreurs). En plus, avec un compte de test :

- [ ] **Déposer 2 photos et les payer** avec la carte de test `4242 4242 4242 4242` : e-mail « Paiement reçu », photos « payées », toujours `en_attente`, tag « Payé » sur le contact Fluent CRM. Contrôle côté base (référence `pi_…`) :
  ```bash
  wp db query "SELECT id, photo_id, statut_paiement, LEFT(reference_externe, 8) AS ref FROM ${P}pc_payments ORDER BY id DESC LIMIT 4"
  ```
- [ ] **Voter avec les 2 jurés** : seules les photos payées apparaissent au jury ; la photo passe en `retenue` ou `refusee` seulement après le second vote (une égalité vaut retenue).
- [ ] **Ne pas lancer la clôture du jury** sans l'avoir décidé. Elle :
  - refuse **toutes** les photos encore `en_attente` ou `en_examen`, payées ou non, y compris celles déposées le jour même ;
  - passe les `retenue` au catalogue ;
  - décoche « Forcer l'ouverture du jury » et active le catalogue : le jury est alors **fermé** pour les testeurs ;
  - envoie les résultats une seule fois pour l'édition `2026` ;
  - se défait mal (restauration de la base).

## 7. Ce que les testeurs peuvent et ne peuvent pas tester

- **Oui** : inscription et vérification de l'e-mail, profil et règlement, dépôt (10 photos max par catégorie), paiement en mode test (`4242 4242 4242 4242`, date future, CVC quelconque), vote des jurés, e-mail « Paiement reçu ».
- **Relances J-10 / J-5, sur demande seulement** : elles se calculent par rapport à `date_fermeture_depot`, vide aujourd'hui. Pour un test :
  1. poser une date de clôture du dépôt à exactement J+10 (ou J+5) ;
  2. entre 8 h et 21 h, lancer `wp cron event run pc_relance_impayes_daily` (sinon le cron ne passe qu'une fois par jour) ;
  3. pour rejouer le même test, supprimer l'option anti-doublon : `wp option list --search='pc_relance_sent_%'` puis `wp option delete …` ;
  4. **effacer la date** ensuite : une fois dépassée, elle ferme le dépôt et le paiement.
- **À leur dire** :
  - les e-mails sont réels : utiliser sa propre adresse ;
  - aucune carte réelle n'est acceptée ;
  - au-delà de **3 inscriptions depuis une même adresse IP en 24 h**, l'inscription est bloquée (gênant si plusieurs testeurs partagent une connexion) ;
  - les photos non payées n'apparaissent pas au jury ;
  - un candidat peut supprimer une photo `en_attente` **déjà payée**, et son paiement est alors perdu : à éviter (défaut connu).

## 8. Revenir en arrière

À partir d'une session SSH où la phase 0 a été recollée (variables et `cd "$RACINE"`). `ANCIEN` est le chemin affiché en phase 4 (sinon : `ls -dt ~/sauvegardes/photo-contest.ancien-*`).

```bash
cd "$RACINE"
ANCIEN=$(ls -dt ~/sauvegardes/photo-contest.ancien-* | head -1)
( set -e
  cd wp-content/plugins
  test -f "$ANCIEN/photo-contest.php"
  rm -rf photo-contest
  mv "$ANCIEN" photo-contest
) && echo "OK : ancien plugin restauré"
tar xzf "$(ls -t ~/sauvegardes/photo-contest-avant-maj-preprod-*.tgz | head -1)" wp-content/mu-plugins
wp option delete pc_page_inscription   # puis Elementor → Révisions de la page 77
```

- **Schéma** : pas besoin de restaurer la base pour lui. L'ancien code ignore la colonne et l'index ajoutés ; au premier chargement de wp-admin, il relance sa propre migration et remet `pc_db_version` à `2.0.0`, sans dommage.
- **Données** : celles créées pendant les tests suivent le nouveau parcours (paiement avant le jury, lignes de paiement sur des photos `en_attente`, votes en majorité). Elles ne sont **pas cohérentes** avec l'ancien code, qui jugeait d'abord et créait les paiements à la clôture : en cas de retour arrière après des tests, repartir du dump de la phase 3.

Une fois la recette validée, l'ancien dossier peut être supprimé de `~/sauvegardes/`.
