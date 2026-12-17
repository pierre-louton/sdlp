# Checklist de déploiement en production — décembre 2026

Mise en production des PR suivantes, fusionnées dans `main` en décembre 2026, sur O2Switch :

- [#8](https://github.com/pierre-louton/sdlp/pull/8) — Inscription : e-mail vérifié obligatoire, synchro Fluent CRM à la vérification
- [#9](https://github.com/pierre-louton/sdlp/pull/9) — Interception des e-mails en environnement local
- [#10](https://github.com/pierre-louton/sdlp/pull/10) — Page `/inscription-photographe/` branchée sur `[photo_contest_inscription]`
- [#12](https://github.com/pierre-louton/sdlp/pull/12) — Fluent CRM : consentement marketing (contacts « transactional » sauf case cochée, liste « Prochain concours »), réglages Fluent CRM dans wp-admin
- [#13](https://github.com/pierre-louton/sdlp/pull/13) — E-mails aux candidats envoyés par le plugin (paiement reçu, relances J-10 / J-5, résultats du jury), file d'envoi par lots
- [#15](https://github.com/pierre-louton/sdlp/pull/15) — Lien de l'e-mail de relance vers le panier du profil
- [#18](https://github.com/pierre-louton/sdlp/pull/18) — Règle de délibération du jury réglable dans wp-admin (majorité, unanimité, quorum)
- [#22](https://github.com/pierre-louton/sdlp/pull/22) — Webhook Stripe : il n'était jamais traité (aucun paiement enregistré)
- [#24](https://github.com/pierre-louton/sdlp/pull/24) — Paiement Stripe : n'est plus perdu quand le candidat régénère son panier pendant qu'il paie ; double paiement signalé dans le journal PHP
- [#26](https://github.com/pierre-louton/sdlp/pull/26) — Paiement Stripe : enregistré seulement s'il est réglé (prélèvement SEPA : à la confirmation) ; l'endpoint écoute trois événements
- [#28](https://github.com/pierre-louton/sdlp/pull/28) — Paiement Stripe limité à la carte (Apple Pay et Google Pay compris) : plus de prélèvement SEPA, confirmé plusieurs jours après

> **À faire en premier, même sans déployer :** supprimer en prod les soumissions des formulaires Fluent Forms « Inscription photographe » (n° 4) et « Modification-profil » (n° 5). Elles contiennent des mots de passe en clair (phase 2).

> **Site distant en préproduction (décembre 2026).** Pour l'instant, le site distant reste en mode test pour accueillir des testeurs : la mise à jour d'aujourd'hui suit [`mise-a-jour-preprod-2026-12.md`](mise-a-jour-preprod-2026-12.md). Si ce guide a déjà été appliqué, le code, la migration, la page d'inscription et la suppression des soumissions sont faits : à l'ouverture réelle, il restera surtout les clés Stripe live, les dates, la case « Forcer l'ouverture du jury » à décocher et la correction des contacts Fluent CRM (phases 3 et 5).

Cocher les étapes dans l'ordre. Les commandes se lancent en SSH, à la racine WordPress de la prod. Une version interactive de cette checklist (commandes préremplies, progression mémorisée) existe aussi sur claude.ai.

## 0. Paramètres de la session SSH

À définir une fois en début de session : toutes les commandes ci-dessous les utilisent.

```bash
SITE="https://adresse-du-site"     # sans / final
P="wp_"                            # préfixe des tables, donné par : wp db prefix
FORMS="4, 5"                       # ID des formulaires Fluent Forms « Inscription photographe » et « Modification-profil »
PAGE=77                            # ID de la page inscription-photographe (77 en local)
MAIL="adresse-de-test@exemple.fr"  # boîte de test que tu consultes : la prod envoie de vrais e-mails
LC=0                               # ID de la liste Fluent CRM « Candidats » (à compléter en phase 3)
LR=0                               # ID de la liste Fluent CRM « Retenus » (à compléter en phase 3)
```

## 1. Préparer et sauvegarder

Rien ne change encore en prod. On note l'état de départ et on garde de quoi revenir en arrière.

- [ ] **Ouvrir une session SSH à la racine WordPress et vérifier WP-CLI.** Si le préfixe n'est pas `wp_`, corriger `P`.
  ```bash
  wp core version
  wp db prefix
  ```
- [ ] **Noter l'état de départ du plugin.** Le dump du 13/12/2026 montre un code de début juin 2026 et un schéma en **`2.0.0`** : la migration 2.1.0 tournera au déploiement (phase 4). Si le schéma affiche déjà `2.1.0`, le guide de préproduction a été appliqué.
  ```bash
  wp plugin get photo-contest --fields=status,version
  wp option get pc_db_version
  ```
- [ ] **Vérifier l'index unique des photos** *(bloquant si le schéma est en 2.0.0)*. La migration 2.1.0 contient une étape qui supprime les photos en double, **fichiers compris**. Elle ne trouve rien si l'index `unique_user_hash` existe déjà (c'est le cas dans le dump du 13/12). La commande doit renvoyer une ligne ; sinon, ne pas déployer avant d'avoir compté les doublons.
  ```bash
  wp db query "SHOW INDEX FROM ${P}pc_photos WHERE Key_name = 'unique_user_hash'"
  ```
- [ ] **Sauvegarder la base** *(bloquant)*. Hors de `public_html` : le dump contient les données personnelles des candidats.
  ```bash
  mkdir -p ~/sauvegardes
  wp db export ~/sauvegardes/sdlp-avant-deploiement-$(date +%Y%m%d-%H%M).sql
  ```
- [ ] **Sauvegarder le code du plugin et les mu-plugins** *(bloquant)*.
  ```bash
  tar czf ~/sauvegardes/photo-contest-avant-deploiement-$(date +%Y%m%d-%H%M).tgz wp-content/plugins/photo-contest wp-content/mu-plugins
  ```
- [ ] **Choisir un créneau calme et prévenir le club.** Pendant la phase 5, les inscriptions passent sur le nouveau formulaire.

## 2. Sécurité

Indépendant du déploiement : à faire tout de suite.

- [ ] **Supprimer les soumissions des formulaires « Inscription photographe » (n° 4) et « Modification-profil » (n° 5)** *(urgent)*. Ces formulaires ne créaient aucun compte, mais stockaient les mots de passe saisis **en clair** (dump du 13/12/2026 : 16 soumissions pour le n° 4, 11 pour le n° 5, venant d'adresses internes). Dans wp-admin : Fluent Forms → Entries → choisir le formulaire → tout sélectionner → supprimer, pour chacun des deux. Les formulaires eux-mêmes peuvent rester. Contrôle : la seconde commande ne doit renvoyer aucune ligne.
  ```bash
  wp db query "SELECT id, title FROM ${P}fluentform_forms"
  wp db query "SELECT form_id, COUNT(*) AS soumissions FROM ${P}fluentform_submissions WHERE form_id IN ($FORMS) GROUP BY form_id"
  ```
- [ ] **Faire changer les mots de passe concernés** *(urgent)*. Les deux personnes (adresses du club et de louton.fr) changent leur mot de passe WordPress, et tout autre compte où elles le réutilisent.

## 3. Vérifier avant de déployer

- [ ] **Vérifier que l'environnement est « production »** *(bloquant)*. La première commande doit afficher `production`, la seconde ne rien trouver. Sinon, le mu-plugin de la PR #9 intercepterait **tous** les e-mails de la prod.
  ```bash
  wp eval 'echo wp_get_environment_type(), PHP_EOL;'
  wp config get WP_ENVIRONMENT_TYPE
  ```
- [ ] **Vérifier que le cron WordPress tourne** *(bloquant)*. L'ajout à la liste « Candidats » passe par l'événement cron `pc_cron_email_verifie`, et les relances et résultats par la file d'envoi `pc_cron_envoi_mails` : sans cron, ces e-mails ne partent pas. Si `DISABLE_WP_CRON` vaut `true`, une tâche cron cPanel doit appeler `wp-cron.php` (par exemple toutes les 5 minutes, voir la dernière ligne). Aucune tâche ne doit être en retard de plusieurs heures.
  ```bash
  wp config get DISABLE_WP_CRON
  wp cron event list --fields=hook,next_run_relative --format=table | head -20
  # Tâche cPanel si DISABLE_WP_CRON = true (remplacer l'adresse du site) :
  # */5 * * * * wget -q -O /dev/null "https://adresse-du-site/wp-cron.php?doing_wp_cron"
  ```
- [ ] **Compter les candidats non vérifiés ou sans profil.** Après le déploiement, ils ne pourront plus se connecter sans valider leur e-mail : le lien leur est renvoyé automatiquement à la tentative de connexion. Colonnes : total, sans profil, e-mail non vérifié.
  ```bash
  wp db query "SELECT COUNT(*) AS total, SUM(p.user_id IS NULL) AS sans_profil, SUM(p.email_verifie = 0) AS non_verifies FROM ${P}users u JOIN ${P}usermeta m ON m.user_id = u.ID AND m.meta_key = '${P}capabilities' AND m.meta_value LIKE '%pc_candidat%' LEFT JOIN ${P}pc_profiles p ON p.user_id = u.ID"
  ```
- [ ] **Décider du sort des comptes historiques.**
  - **Option A, par défaut :** ne rien faire. Chacun reçoit un lien à sa prochaine connexion.
  - **Option B :** les marquer vérifiés d'avance. Ils ne passeront alors pas par l'ajout automatique à la liste « Candidats » : à faire à la main dans Fluent CRM si besoin.
  ```bash
  # Option B uniquement
  wp db query "UPDATE ${P}pc_profiles SET email_verifie = 1 WHERE email_verifie = 0"
  wp db query "INSERT INTO ${P}pc_profiles (user_id, email_verifie) SELECT u.ID, 1 FROM ${P}users u JOIN ${P}usermeta m ON m.user_id = u.ID AND m.meta_key = '${P}capabilities' AND m.meta_value LIKE '%pc_candidat%' LEFT JOIN ${P}pc_profiles p ON p.user_id = u.ID WHERE p.user_id IS NULL"
  ```
- [ ] **Repérer ou créer les listes Fluent CRM « Candidats », « Retenus » et « Prochain concours »**, et reporter les ID des deux premières dans `LC` et `LR`. « Prochain concours » ne contiendra que les candidats qui ont coché la case du profil : c'est la seule liste à cibler pour annoncer la prochaine édition.
  ```bash
  wp db query "SELECT id, title FROM ${P}fc_lists ORDER BY id"
  ```
- [ ] **Compter les contacts de candidats abonnés sans consentement.** Avant la PR #12, chaque candidat devenait contact « subscribed » (destinataire des campagnes) sans avoir coché la case. Sont comptés seulement : les contacts de candidats en « subscribed », sans la case cochée, hors import CSV du club, et rattachés à aucune liste du club. Ceux-là seront corrigés en phase 5. À ce stade, le site est encore en schéma 2.0.0 : la colonne `opt_in_prochain` n'existe pas (elle arrive avec la migration, phase 4) et personne n'a donc pu cocher la case ; la requête ne s'en sert pas. En phase 5, après la migration, la correction en tient compte.
  ```bash
  [ "${LC:-0}" -gt 0 ] && [ "${LR:-0}" -gt 0 ] && echo "LC=$LC LR=$LR" || echo "STOP : renseigner LC et LR (étape précédente)"
  wp db query "SELECT COUNT(*) AS a_corriger FROM ${P}fc_subscribers s JOIN ${P}users u ON u.user_email = s.email JOIN ${P}usermeta m ON m.user_id = u.ID AND m.meta_key = '${P}capabilities' AND m.meta_value LIKE '%pc_candidat%' WHERE s.status = 'subscribed' AND COALESCE(s.source, '') <> 'csv' AND NOT EXISTS (SELECT 1 FROM ${P}fc_subscriber_pivot pv WHERE pv.subscriber_id = s.id AND pv.object_type LIKE '%Lists' AND pv.object_id NOT IN ($LC, $LR))"
  ```

## 4. Déployer le code

Le code distant date de début juin 2026 : 32 fichiers ont changé depuis (classes, templates, CSS, JS, fichiers supprimés). On remplace donc **tout le dossier** du plugin, sans chercher à recopier une liste de fichiers. La migration de schéma 2.0.0 → 2.1.0 ajoute la colonne `opt_in_prochain` (profils) et l'index `idx_photo_statut` (paiements).

- [ ] **Remplacer le dossier du plugin `photo-contest`** *(bloquant)* par celui de `main`, **sans `tests/`** (scripts qui écrivent en base) et **en gardant le `vendor/` du serveur** (non versionné). La méthode pas à pas (contrôle de la racine WordPress, archive, `cp -a vendor`, échange des dossiers qui s'arrête à la première erreur, contrôle `sha1sum -c`) est dans [`mise-a-jour-preprod-2026-12.md`](mise-a-jour-preprod-2026-12.md), phases 0 et 4. Lancer la migration (étape suivante) juste après l'échange.
- [ ] **Mettre en ligne le mu-plugin `pc-local-mail-catcher.php`.** Inactif en prod ; il garde la prod alignée sur le dépôt. **Seulement si l'environnement « production » est confirmé (phase 3).** Les deux mu-plugins doivent être listés.
  ```bash
  wp plugin list --status=must-use --fields=name
  ```
- [ ] **Lancer la migration 2.1.0 et vérifier que le plugin tourne.** Attendu : `active`, `2.1.0`, puis une ligne pour chacune des deux dernières requêtes, et aucune erreur PHP.
  ```bash
  wp eval 'PC_Database::maybe_upgrade();'
  wp plugin get photo-contest --field=status
  wp option get pc_db_version
  wp db query "SHOW COLUMNS FROM ${P}pc_profiles LIKE 'opt_in_prochain'"
  wp db query "SHOW INDEX FROM ${P}pc_payments WHERE Key_name = 'idx_photo_statut'"
  ```
- [ ] **Vérifier le webhook Stripe** *(bloquant)*. Avant la PR #22, le webhook n'était jamais traité : WordPress répondait la page d'accueil en 200, aucun paiement n'était enregistré, et Stripe tient ces événements pour livrés. Un POST sans signature doit maintenant être refusé : attendu `400` (`200` = ancien code toujours en place).
  ```bash
  curl -s -o /dev/null -w "%{http_code}\n" -X POST "$SITE/?pc_stripe_webhook=1"
  ```

## 5. Configurer

- [ ] **Choisir les listes et le tag dans les paramètres du plugin.** wp-admin → Concours Photo → Paramètres → section « Fluent CRM » : listes « Candidats », « Retenus », « Prochain concours » et tag « Payé ». Contrôle : la commande affiche les quatre ID (0 = non configuré).
  ```bash
  wp eval 'foreach ( [ "fluent_list_candidats", "fluent_list_retenus", "fluent_list_prochain", "fluent_tag_paye" ] as $k ) echo $k, " = ", PC_Settings::get( $k ), PHP_EOL;'
  ```
- [ ] **Vérifier le tarif par photo** (Concours Photo → Paramètres → « Montant par photo déposée »), **avant l'ouverture des dépôts**. Le tarif de l'édition est **2 €** : la commande doit afficher `200 cts EUR` (c'était le cas dans le dump de prod du 13/12/2026). Une ancienne valeur `1500` (forfait d'inscription d'avant le paiement par photo) facturerait 15 € par photo : la remplacer par `200` et enregistrer. Un panier créé avant la correction garde l'ancien montant, qui est figé dans chaque ligne de paiement.
  ```bash
  wp eval 'echo PC_Settings::get( "montant_participation_cts" ), " cts ", PC_Settings::get( "devise" ), PHP_EOL;'
  ```
- [ ] **Vérifier que Stripe est en mode réel** (Concours Photo → Paramètres), **avant l'ouverture des dépôts**. Le dump de prod du 13/12/2026 contient `stripe_mode = test`. Le plugin ne lit pas ce réglage : ce sont **les clés** qui décident. Attendu : `sk_live_` et `pk_live_`. Avec `sk_test_`, les vraies cartes sont refusées (personne ne peut payer), et une carte de test Stripe suffit à envoyer des photos au jury sans payer. Le secret du webhook doit être celui de l'endpoint **live** (Stripe → Développeurs → Webhooks, en mode live). Si cet endpoint n'existe pas, le créer avec l'adresse affichée dans Concours Photo → Paramètres (`<site>/?pc_stripe_webhook=1`) et les événements `checkout.session.completed`, `checkout.session.async_payment_succeeded` et `checkout.session.async_payment_failed` (les deux derniers sont un filet de sécurité : le plugin limite le paiement à la carte, Apple Pay et Google Pay compris, même si d'autres moyens sont activés dans Stripe). Si l'endpoint existe déjà, vérifier ces trois événements. Avec des clés live et un secret de test, chaque webhook est rejeté : aucun paiement n'est enregistré et aucune photo n'arrive au jury. Passer aussi « Mode Stripe » sur `live` pour que l'admin reflète la réalité. Depuis la page de l'endpoint live, envoyer un événement de test : il doit apparaître en succès (200), ce qui vérifie aussi qu'aucun pare-feu de l'hébergeur ne bloque les appels de Stripe. Contrôle : la commande n'affiche que le début des clés.
  ```bash
  wp eval 'foreach ( [ "stripe_secret_key", "stripe_publishable_key" ] as $k ) echo $k, " = ", substr( (string) PC_Settings::get( $k ), 0, 8 ), "...", PHP_EOL; echo "stripe_mode = ", PC_Settings::get( "stripe_mode" ), " | secret webhook : ", PC_Settings::get( "stripe_webhook_secret" ) ? "renseigné" : "VIDE", PHP_EOL;'
  ```
- [ ] **Vérifier les adresses du logo et du règlement** (Concours Photo → Paramètres → « URL du logo », « URL du règlement PDF »). Sur le site distant, elles pointent vers `https://news.photo-club-pavillonnais.fr/wp-content/uploads/...` (confirmé le 17/12/2026). ⚠️ Le dump du 13/12/2026 les montre en `https://localhost/sdlp/...` parce qu'un remplacement de texte non sérialisé y est passé : c'est le dump qui est faux, pas le site, et ce dump ne doit jamais être réimporté tel quel (`pc_settings` deviendrait illisible). Le logo sert sur toutes les pages du concours (connexion, inscription, profil, espace candidat, jury, catalogue et son PDF), le règlement sur le profil et l'espace candidat. Les deux doivent commencer par l'adresse du site affichée sur la première ligne. Sinon, reprendre l'URL du fichier dans Médias et enregistrer. La boucle `curl` doit afficher `200` pour chaque adresse (`000` = adresse injoignable, `VIDE` = réglage non rempli).
  ```bash
  wp eval 'echo "site = ", home_url(), PHP_EOL; foreach ( [ "logo_url", "reglement_url" ] as $k ) echo $k, " = ", PC_Settings::get( $k ), PHP_EOL;'
  for k in logo_url reglement_url; do u=$(wp eval "echo PC_Settings::get( '$k' );"); if [ -z "$u" ]; then echo "VIDE  $k"; else curl -sL -o /dev/null --max-time 15 -w "%{http_code}  $k\n" "$u"; fi; done
  ```
- [ ] **Relire les e-mails aux candidats.** wp-admin → Concours Photo → Paramètres → section « E-mails aux candidats » : « Paiement reçu », « Relance des photos non réglées », « Résultats du jury ». Ajuster les textes si besoin et enregistrer. Vérifier aussi le **plafond d'envoi** de l'hébergement ou du SMTP configuré dans Fluent SMTP. La file envoie au plus 100 e-mails par passage du cron (relances et résultats). Avec `DISABLE_WP_CRON` et une tâche cPanel toutes les 5 minutes, cela fait au plus environ 1 200 e-mails par heure. Avec le cron déclenché par les visiteurs, le débit monte jusqu'à environ 6 000 par heure : si le SMTP a un plafond horaire, passer à la tâche cPanel. Les relances ne partent qu'entre 8 h et 21 h. ⚠️ L'e-mail « Paiement reçu » est actif dès la mise en ligne : tout paiement reçu à partir de là le déclenche (le décocher ici pour le reporter).
- [ ] **Vérifier le réglage « Édition »** (Concours Photo → Paramètres). Il identifie l'envoi des résultats du jury, qui ne part qu'**une fois par édition**. Vide, c'est l'année en cours. Avec une valeur fixe (« 2026 »), il faudra la changer avant la clôture de l'édition suivante, sinon les résultats ne partiront pas (le message de clôture le signale).
- [ ] **Passer la règle du jury sur « Majorité »** (Concours Photo → Paramètres → section « Délibération du jury »), **avant l'ouverture du jury** : c'est la décision du club pour l'édition 2026 (confirmée le 15/12/2026). ⚠️ Le dump de prod du 13/12/2026 contient **`quorum` avec `jury_quorum = 1`** : chaque photo y est décidée **au premier vote**. Sélectionner « Majorité » et enregistrer. Contrôle : la commande doit afficher `majorite`, puis le nombre de jurés attendu (le quorum est sans effet en majorité). Pour mémoire, les trois règles : **Majorité** (défaut des installations neuves : décision quand tous les jurés ont voté, une égalité vaut retenue), **Unanimité** (retenue seulement si aucun juré n'a choisi « Refuser ») ou **Quorum** (décision dès que le nombre de votes indiqué est atteint, à la majorité des votes exprimés, une égalité vaut retenue ; le quorum doit être inférieur ou égal au nombre de jurés, sinon aucune photo n'est décidée et tout est refusé à la clôture). Avec la majorité et l'unanimité, un juré qui ne vote pas sur une photo la bloque : elle sera refusée à la clôture. Tout compte `jurymembre` compte comme juré : retirer ce rôle aux anciens jurés **avant l'ouverture du jury**. Les votes déjà émis par un ancien juré restent comptés : si on lui retire le rôle après qu'il a voté, une photo peut être décidée sans que tous les jurés en place aient voté.
  ```bash
  wp eval 'echo PC_Settings::get( "regle_deliberation" ), " | quorum ", PC_Settings::get( "jury_quorum" ), " | jurés ", count( get_users( [ "role" => PC_ROLE_JURY, "fields" => "ID" ] ) ), PHP_EOL;'
  ```
- [ ] **Corriger les contacts abonnés sans consentement** (comptés en phase 3), en trois temps. Ils passent en « transactional » : ils reçoivent toujours les e-mails du concours et les automations, mais plus les campagnes.
  - **Quand ?** Aucune campagne Fluent CRM ne doit être en cours d'envoi (Campagnes → statut « Working »).
  - **Limite :** c'est un UPDATE SQL direct : il ne déclenche pas les hooks de Fluent CRM et n'apparaît pas dans l'historique des contacts.

  **a. Enregistrer les ID à corriger** (pour le retour arrière de la phase 7) et comparer avec le compte de la phase 3. Le nombre peut avoir un peu augmenté : l'ancien code tournait encore entre-temps. Si `LC`/`LR` ont été perdus (nouvelle session SSH), les redéfinir d'abord.
  ```bash
  [ "${LC:-0}" -gt 0 ] && [ "${LR:-0}" -gt 0 ] && echo "LC=$LC LR=$LR" || echo "STOP : renseigner LC et LR"
  W="FROM ${P}fc_subscribers s JOIN ${P}users u ON u.user_email = s.email JOIN ${P}usermeta m ON m.user_id = u.ID AND m.meta_key = '${P}capabilities' AND m.meta_value LIKE '%pc_candidat%' LEFT JOIN ${P}pc_profiles pr ON pr.user_id = u.ID WHERE s.status = 'subscribed' AND COALESCE(pr.opt_in_prochain, 0) = 0 AND COALESCE(s.source, '') <> 'csv' AND NOT EXISTS (SELECT 1 FROM ${P}fc_subscriber_pivot pv WHERE pv.subscriber_id = s.id AND pv.object_type LIKE '%Lists' AND pv.object_id NOT IN ($LC, $LR))"
  IDS=~/sauvegardes/contacts-crm-corriges-$(date +%Y%m%d-%H%M).txt
  [ "${LC:-0}" -gt 0 ] && [ "${LR:-0}" -gt 0 ] && wp db query "SELECT s.id $W" --skip-column-names | grep -E "^[0-9]+$" > "$IDS"
  wc -l < "$IDS"    # à comparer avec le compte de la phase 3
  ```
  **b. Seulement si le nombre est cohérent**, passer ces contacts en « transactional » :
  ```bash
  [ -s "$IDS" ] && wp db query "UPDATE ${P}fc_subscribers SET status = 'transactional' WHERE status = 'subscribed' AND id IN ($(paste -sd, "$IDS"))"
  ```
  **c. Resynchroniser les candidats qui ont coché la case** : ils passent en « subscribed » et rejoignent la liste « Prochain concours ». Attendu : `0 erreur(s)`.
  ```bash
  wp eval 'global $wpdb; $ok = 0; $ko = 0; foreach ( $wpdb->get_col( "SELECT user_id FROM " . PC_Database::table( PC_Database::TABLE_PROFILES ) . " WHERE opt_in_prochain = 1" ) as $id ) { try { PC_Fluent_CRM::get_instance()->sync_contact( (int) $id ) ? $ok++ : $ko++; } catch ( \Throwable $e ) { $ko++; echo $id, " : ", $e->getMessage(), PHP_EOL; } } echo $ok, " synchronisé(s), ", $ko, " erreur(s)", PHP_EOL;'
  ```
- [ ] **Remplacer le formulaire de la page d'inscription par le shortcode** *(bloquant)*. Ouvrir la page dans Elementor, supprimer le widget Fluent Forms, ajouter un widget **Shortcode** contenant `[photo_contest_inscription]`, mettre à jour.
  ```bash
  wp post list --post_type=page --name=inscription-photographe --fields=ID,post_title,post_status
  ```
- [ ] **Déclarer la page dans l'option `pc_page_inscription`** *(bloquant)*. Active la redirection des candidats connectés et les en-têtes anti-cache.
  ```bash
  wp option update pc_page_inscription $PAGE
  wp option get pc_page_inscription
  ```
- [ ] **Régénérer les fichiers Elementor** (ou wp-admin → Elementor → Outils → Régénérer les fichiers et données).
  ```bash
  wp elementor flush-css
  ```
- [ ] **Purger le cache AccelerateWP et vérifier les en-têtes de la page.** Purger tout le cache (les anciennes pages y sont encore). La réponse doit contenir `Cache-Control: … no-store, private` et aucun `HIT` de cache. Sinon, exclure `/inscription-photographe/` du cache dans AccelerateWP.
  ```bash
  curl -sI "$SITE/inscription-photographe/" | grep -iE "cache-control|x-cache|x-accel|cf-cache"
  ```

## 6. Recette en prod

Avec une vraie boîte e-mail : en prod, les e-mails partent pour de bon. Navigation privée pour les tests visiteur.

- [ ] **Visiteur : la page affiche « Créer mon compte » sans case règlement**, depuis le lien de la page d'accueil. La phrase « Après la confirmation de votre email, vous compléterez votre profil et accepterez le règlement… » est visible.
- [ ] **S'inscrire avec l'e-mail de test et recevoir le lien de confirmation.** Message attendu : « Compte créé avec succès ! ». Vérifier aussi les indésirables.
- [ ] **Avant de cliquer : tenter de se connecter.** Connexion refusée avec « … envoyé il y a moins de 15 minutes … ». **Aucun** nouvel e-mail ne doit arriver (le premier lien reste valide).
- [ ] **Cliquer le lien : connexion automatique et page profil**, avec le bandeau « Email confirmé — complétez votre profil pour continuer. ». Un second clic sur le même lien mène à la page de connexion avec « Lien de vérification invalide ou expiré ».
- [ ] **Quelques minutes plus tard : contact présent dans la liste « Candidats »** de Fluent CRM. La commande ne doit plus lister d'événement en attente.
  ```bash
  wp cron event list --hook=pc_cron_email_verifie --fields=hook,args,next_run_relative
  ```
- [ ] **Vérifier le consentement dans Fluent CRM.** Le contact de test est en « Transactional ». Cocher « Je souhaite être prévenu(e) du prochain concours » dans le profil et enregistrer : il passe en « Subscribed » et apparaît dans la liste « Prochain concours ». La décocher : il quitte la liste.
  ```bash
  wp db query "SELECT s.status, (SELECT GROUP_CONCAT(pv.object_id) FROM ${P}fc_subscriber_pivot pv WHERE pv.subscriber_id = s.id AND pv.object_type LIKE '%Lists') AS listes FROM ${P}fc_subscribers s WHERE s.email = '$MAIL'"
  ```
- [ ] **Compléter le profil, accepter le règlement, ouvrir l'espace candidat** : il s'ouvre sans redirection vers le profil.
- [ ] **Connecté : rouvrir `/inscription-photographe/`** : redirection immédiate vers le profil.
- [ ] **Se connecter en admin puis en juré** : aucun des deux n'est bloqué par la vérification d'e-mail.
- [ ] **Lire le journal d'erreurs** : aucune ligne `Fatal`, `headers already sent` ou `PC_` récente. Adapter le chemin si `WP_DEBUG_LOG` pointe ailleurs.
  ```bash
  wp config get WP_DEBUG_LOG
  tail -n 80 wp-content/debug.log | grep -iE "fatal|headers already|PC_|photo-contest"
  ```
- [ ] **Supprimer le compte de test**, puis son contact dans Fluent CRM (Contacts → rechercher l'adresse → supprimer).
  ```bash
  ID=$(wp user get "$MAIL" --field=ID)
  wp db query "DELETE FROM ${P}pc_profiles WHERE user_id = $ID; DELETE FROM ${P}pc_email_tokens WHERE user_id = $ID"
  wp user delete "$ID" --yes
  ```

## 7. En cas de problème : revenir en arrière

- [ ] **Restaurer le code du plugin et des mu-plugins** (archive la plus récente).
  ```bash
  ls -t ~/sauvegardes/photo-contest-avant-deploiement-*.tgz | head -1
  tar xzf "$(ls -t ~/sauvegardes/photo-contest-avant-deploiement-*.tgz | head -1)"
  ```
- [ ] **Rétablir l'ancienne page d'inscription et retirer l'option** : Elementor → Historique → Révisions → version précédente de la page.
  ```bash
  wp option delete pc_page_inscription
  ```
- [ ] **Rétablir le statut des contacts corrigés** (seulement si la correction de la phase 5 pose problème) : ils repassent en « subscribed ».
  ```bash
  IDS=$(ls -t ~/sauvegardes/contacts-crm-corriges-*.txt | head -1)
  [ -s "$IDS" ] && wp db query "UPDATE ${P}fc_subscribers SET status = 'subscribed' WHERE status = 'transactional' AND id IN ($(paste -sd, "$IDS"))"
  ```
- [ ] **Base de données : seulement en dernier recours.** La migration 2.1.0 n'ajoute qu'une colonne et un index, que l'ancien code ignore : pas besoin de la défaire. Restaurer le dump ferait perdre les inscriptions, dépôts et paiements arrivés depuis.

## 8. Surveiller pendant 48 heures

- [ ] **Journal d'erreurs sans nouvelle erreur du plugin.**
  ```bash
  tail -n 200 wp-content/debug.log | grep -iE "fatal|PC_|photo-contest"
  ```
- [ ] **Les inscriptions récentes finissent vérifiées.** Beaucoup de comptes récents bloqués en non vérifié signaleraient un problème d'envoi : vérifier alors le journal Fluent SMTP.
  ```bash
  wp db query "SELECT DATE(u.user_registered) AS jour, COUNT(*) AS inscrits, SUM(p.email_verifie = 1) AS verifies FROM ${P}users u JOIN ${P}pc_profiles p ON p.user_id = u.ID WHERE u.user_registered > NOW() - INTERVAL 3 DAY GROUP BY jour"
  ```
- [ ] **Pas d'événement `pc_cron_email_verifie` en retard.**
  ```bash
  wp cron event list --hook=pc_cron_email_verifie --fields=hook,args,next_run_relative
  ```
- [ ] **File d'envoi des e-mails : aucun lot bloqué.** La section « E-mails aux candidats » des réglages affiche les envois en cours (« 120 / 3400 ») ; un lot qui n'avance plus signale un cron arrêté. Aucune ligne `PC_Mailer:` dans le journal.
  ```bash
  wp db query "SELECT option_name, LEFT(option_value, 80) AS valeur FROM ${P}options WHERE option_name LIKE 'pc\\_mails\\_%'"  # file_ = en cours, pos_ = curseur, fait_ = terminé
  wp cron event list --hook=pc_cron_mail_paiement --fields=hook,args,next_run_relative
  wp cron event list --hook=pc_cron_envoi_mails --fields=hook,next_run_relative
  tail -n 200 wp-content/debug.log | grep "PC_Mailer"
  ```
