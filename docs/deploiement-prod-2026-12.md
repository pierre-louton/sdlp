# Checklist de déploiement en production — décembre 2026

Mise en production des PR fusionnées dans `main` le 14 décembre 2026 (commit `6cf5371` ou plus récent) sur O2Switch :

- [#8](https://github.com/pierre-louton/sdlp/pull/8) — Inscription : e-mail vérifié obligatoire, synchro Fluent CRM à la vérification
- [#9](https://github.com/pierre-louton/sdlp/pull/9) — Interception des e-mails en environnement local
- [#10](https://github.com/pierre-louton/sdlp/pull/10) — Page `/inscription-photographe/` branchée sur `[photo_contest_inscription]`

> **À faire en premier, même sans déployer :** supprimer en prod les soumissions du formulaire Fluent Forms « Inscription photographe ». Elles contiennent des mots de passe en clair (phase 2).

Cocher les étapes dans l'ordre. Les commandes se lancent en SSH, à la racine WordPress de la prod. Une version interactive de cette checklist (commandes préremplies, progression mémorisée) existe aussi sur claude.ai.

## 0. Paramètres de la session SSH

À définir une fois en début de session : toutes les commandes ci-dessous les utilisent.

```bash
SITE="https://adresse-du-site"     # sans / final
P="wp_"                            # préfixe des tables, donné par : wp db prefix
FORM=4                             # ID du formulaire Fluent Forms « Inscription photographe » (4 en local)
PAGE=77                            # ID de la page inscription-photographe (77 en local)
MAIL="adresse-de-test@exemple.fr"  # boîte de test que tu consultes : la prod envoie de vrais e-mails
```

## 1. Préparer et sauvegarder

Rien ne change encore en prod. On note l'état de départ et on garde de quoi revenir en arrière.

- [ ] **Ouvrir une session SSH à la racine WordPress et vérifier WP-CLI.** Si le préfixe n'est pas `wp_`, corriger `P`.
  ```bash
  wp core version
  wp db prefix
  ```
- [ ] **Noter l'état de départ du plugin.** Attendu : actif, version et schéma `2.1.0`. Si le schéma n'est pas en 2.1.0, la prod n'a pas encore reçu la 2.1.0 : dérouler aussi [`superpowers/validation-2.1.0.md`](superpowers/validation-2.1.0.md).
  ```bash
  wp plugin get photo-contest --fields=status,version
  wp option get pc_db_version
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

- [ ] **Supprimer les soumissions du formulaire « Inscription photographe »** *(urgent)*. Ce formulaire ne créait aucun compte, mais stockait les mots de passe saisis **en clair** (34 en local, venant de 2 adresses internes). Dans wp-admin : Fluent Forms → Entries → « Inscription photographe » → tout sélectionner → supprimer. Le formulaire lui-même peut rester. Contrôle : le compteur doit afficher `0`.
  ```bash
  wp db query "SELECT id, title FROM ${P}fluentform_forms"
  wp db query "SELECT COUNT(*) AS soumissions FROM ${P}fluentform_submissions WHERE form_id = $FORM"
  ```
- [ ] **Faire changer les mots de passe concernés** *(urgent)*. Les deux personnes (adresses du club et de louton.fr) changent leur mot de passe WordPress, et tout autre compte où elles le réutilisent.

## 3. Vérifier avant de déployer

- [ ] **Vérifier que l'environnement est « production »** *(bloquant)*. La première commande doit afficher `production`, la seconde ne rien trouver. Sinon, le mu-plugin de la PR #9 intercepterait **tous** les e-mails de la prod.
  ```bash
  wp eval 'echo wp_get_environment_type(), PHP_EOL;'
  wp config get WP_ENVIRONMENT_TYPE
  ```
- [ ] **Vérifier que le cron WordPress tourne** *(bloquant)*. L'ajout à la liste « Candidats » passe par l'événement cron `pc_cron_email_verifie`. Si `DISABLE_WP_CRON` vaut `true`, une tâche cron cPanel doit appeler `wp-cron.php` (par exemple toutes les 5 minutes, voir la dernière ligne). Aucune tâche ne doit être en retard de plusieurs heures.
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
- [ ] **Repérer (ou créer) la liste Fluent CRM « Candidats »** et noter son ID.

## 4. Déployer le code

Pas de migration de base : `PC_VERSION` reste `2.1.0`.

- [ ] **Mettre en ligne le dossier du plugin `photo-contest`** *(bloquant)*, avec la méthode habituelle (SFTP ou git). **Ne pas supprimer `vendor/`** sur le serveur : il n'est pas versionné et les dépendances Composer n'ont pas changé. Fichiers modifiés :
  - `photo-contest.php`
  - `includes/class-pc-registration.php`, `class-pc-profile.php`, `class-pc-fluent-crm.php`, `class-pc-photos.php`, `class-pc-shortcodes.php`
  - `templates/profile.php`, `templates/inscription.php`
  - `public/js/pc-profile.js`
- [ ] **Mettre en ligne le mu-plugin `pc-local-mail-catcher.php`.** Inactif en prod ; il garde la prod alignée sur le dépôt. **Seulement si l'environnement « production » est confirmé (phase 3).** Les deux mu-plugins doivent être listés.
  ```bash
  wp plugin list --status=must-use --fields=name
  ```
- [ ] **Vérifier que le plugin tourne et que le schéma n'a pas bougé.** Attendu : `active` et `2.1.0`, aucune erreur PHP.
  ```bash
  wp plugin get photo-contest --field=status
  wp option get pc_db_version
  ```

## 5. Configurer

- [ ] **Renseigner la liste « Candidats » dans les paramètres du plugin.** wp-admin → Photo Contest → Paramètres → liste Fluent CRM des candidats. Contrôle : la commande affiche l'ID de la liste.
  ```bash
  wp eval 'echo PC_Settings::get( "fluent_list_candidats" ), PHP_EOL;'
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
- [ ] **Base de données : seulement en dernier recours.** Le déploiement ne modifie pas le schéma. Restaurer le dump ferait perdre les inscriptions, dépôts et paiements arrivés depuis.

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
