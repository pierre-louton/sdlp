---
name: photo-contest-flows
description: Workflows métier du plugin Photo Contest Manager (SDLP). À consulter avant toute modification touchant l'un des modules suivants : authentification candidat (M1), galerie candidat avec dépôt de photos (M2), interface jury anonymisée avec délibération (M3), paiements Stripe Checkout et webhook (M4), composition et exports du catalogue PDF/CSV/JSON (M5). Couvre les transitions de statuts photo, les intégrations Fluent CRM, les pages WordPress requises avec leurs shortcodes, et les pages du cycle de vie d'un candidat de l'inscription jusqu'au catalogue.
---

# Workflows métier — Photo Contest Manager

Ce skill décrit le fonctionnement attendu de chaque module. Il sert de référence pour vérifier qu'une modification respecte la logique métier.

## Vue d'ensemble du cycle de vie

```
┌─────────────────────────────────────────────────────────────────┐
│  1. INSCRIPTION (public)                                        │
│     /inscription-photographe/ [photo_contest_inscription]       │
│     → email + mot de passe (règlement accepté à l'étape 3)      │
│     → option pc_page_inscription ; candidat connecté → profil   │
│     → création compte WP avec rôle pc_candidat                  │
│     → envoi email vérification                                  │
└────────────────────────────┬────────────────────────────────────┘
                             ↓
┌─────────────────────────────────────────────────────────────────┐
│  2. VÉRIFICATION EMAIL                                          │
│     Clic sur lien dans email → ?pc_verify_email=token           │
│     → validation token, marquage email_verifie=1                │
│     → cron pc_cron_email_verifie → hook pc_candidat_email_verifie│
│       (Fluent CRM : contact + liste « Candidats »)              │
│     → wp_set_auth_cookie() (connexion automatique)              │
│     → redirection vers /mon-profil/                             │
└────────────────────────────┬────────────────────────────────────┘
                             ↓
┌─────────────────────────────────────────────────────────────────┐
│  3. COMPLÉTION DU PROFIL + RÈGLEMENT                            │
│     /mon-profil/ [photo_contest_profile]                        │
│     → nom, prénom, adresse, téléphone, date naissance           │
│     → enregistrement dans wp_pc_profiles                        │
│     → pc_profile_updated à chaque enregistrement (sync CRM)     │
│     → pc_profile_completed une seule fois (inscription finie)   │
└────────────────────────────┬────────────────────────────────────┘
                             ↓
┌─────────────────────────────────────────────────────────────────┐
│  4. DÉPÔT DE PHOTOS (dépôts ouverts : depot_actif + dates)      │
│     /mon-espace-candidat/ [photo_contest_gallery]               │
│     → upload JPG (ratio 3:2 ou 2:3, ±5%)                        │
│     → vignette générée via GD                                   │
│     → titre lu depuis EXIF/IPTC, éditable                       │
│     → quota max configurable (défaut 10)                        │
│     → statut initial : "en_attente"                             │
│     → supprimable par le candidat tant qu'en_attente/refusee    │
└────────────────────────────┬────────────────────────────────────┘
                             ↓
┌─────────────────────────────────────────────────────────────────┐
│  5. PAIEMENT (AVANT le jury, pendant les dépôts)                │
│     → panier « Caddy » de /mon-profil/ (photos non réglées)     │
│     → lignes wp_pc_payments "en_attente", Stripe Checkout       │
│     → webhook checkout.session.completed (si payment_status     │
│       = paid), sinon async_payment_succeeded (SEPA…)            │
│     → "paiement_recu" (la PHOTO reste en_attente)               │
│     → tag CRM « Payé » puis e-mail « Paiement reçu » (PC_Mailer)│
│     → relances J-10 / J-5 des photos non réglées (PC_Mailer)    │
└────────────────────────────┬────────────────────────────────────┘
                             ↓
                  [FERMETURE DES DÉPÔTS → PHASE JURY]
                             ↓
┌─────────────────────────────────────────────────────────────────┐
│  6. DÉLIBÉRATION JURY                                           │
│     /espace-jury/ [photo_contest_jury] (rôle jurymembre)        │
│     → seules les photos PAYÉES, en_attente ou en_examen         │
│     → vue anonymisée (pas de nom du photographe)                │
│     → vote R/X par juré (avec commentaire optionnel)            │
│     → premier vote : "en_examen"                                │
│     → règle réglable : majorité (défaut) / unanimité / quorum   │
│     → transition automatique vers "retenue" ou "refusee"        │
└────────────────────────────┬────────────────────────────────────┘
                             ↓
┌─────────────────────────────────────────────────────────────────┐
│  7. CLÔTURE DU JURY (admin : Photo Contest → Clôture)           │
│     PC_Payments::execute_cloture()                              │
│     → en_attente / en_examen restantes → "refusee"              │
│     → "retenue" → "au_catalogue" + entrée wp_pc_catalogue_items │
│     → jury fermé, catalogue_actif = true                        │
│     → e-mail « Résultats du jury » (file PC_Mailer)             │
└────────────────────────────┬────────────────────────────────────┘
                             ↓
┌─────────────────────────────────────────────────────────────────┐
│  8. CATALOGUE                                                   │
│     /catalogue/ [photo_contest_catalogue] (pc_catalogue_editor) │
│     → photos "au_catalogue" uniquement                          │
│     → composition éditoriale, fiches œuvres                     │
│     → export PDF print-ready (mPDF)                             │
│     → export CSV (BOM UTF-8 pour Excel)                         │
│     → export JSON (intégration InDesign)                        │
└─────────────────────────────────────────────────────────────────┘
```

## Statuts photo

Cinq statuts, libellés dans la constante `PC_STATUTS_PHOTO` (`photo-contest.php`), colonne `wp_pc_photos.statut` (VARCHAR, pas d'ENUM : `PC_Photos::update_statut()` refuse toute valeur hors de cette liste et émet `pc_photo_statut_changed`).

| Statut | Déclencheur | Suite |
|--------|-------------|-------|
| `en_attente` | Dépôt par le candidat | Présentée au jury **seulement si payée** ; supprimable par le candidat |
| `en_examen` | Premier vote d'un juré (`PC_Jury::voter`) | Délibération en cours |
| `retenue` | Délibération close (`PC_Jury::deliberer`, règle ci-dessous) | Passe `au_catalogue` à la clôture |
| `refusee` | Délibération close, **ou** clôture du jury pour toute photo encore `en_attente` / `en_examen` (non payée ou non départagée) | Supprimable par le candidat ; listée « non retenue » dans l'e-mail de résultats si elle était payée |
| `au_catalogue` | Clôture du jury (`PC_Payments::execute_cloture`) ; `PC_Catalogue` crée l'entrée `wp_pc_catalogue_items` | Composition et exports du catalogue |

**Règle de délibération** (`Photo Contest > Paramètres`, section « Délibération du jury » ; `regle_deliberation`, liste `PC_Jury::REGLES`, valeur inconnue traitée comme `majorite`) :

| Règle | Délibération close quand… | Décision |
|-------|---------------------------|----------|
| `majorite` (défaut) | tous les comptes `jurymembre` ont voté | `retenue` si nb « retenue » ≥ nb « refusee » (égalité = retenue) |
| `unanimite` | tous les comptes `jurymembre` ont voté | `retenue` seulement si aucun « refusee » |
| `quorum` | le nombre de votes atteint `jury_quorum` (1 à 50, défaut 3) | comme `majorite` |

Avec `majorite` et `unanimite`, un juré qui ne vote pas bloque la photo (refusée à la clôture) ; un compte `jurymembre` inactif compte aussi. Le nombre de votes compte **tous** les votes de la photo, y compris ceux d'un ancien juré à qui on a retiré le rôle, alors que le nombre de jurés ne compte que les comptes `jurymembre` actuels : retirer le rôle après un vote peut faire décider une photo sans que tous les jurés en place aient voté. Avec `quorum`, un `jury_quorum` supérieur au nombre de jurés ne décide jamais rien (tout est refusé à la clôture). Changer la règle n’agit qu’au vote suivant sur les photos encore en délibération. Avant décembre 2026, la règle n’était pas réglable et `unanimite` (valeur par défaut) se comportait comme `majorite`.

**Le paiement est un champ à part** : `wp_pc_payments.statut_paiement` (`en_attente` à la création du panier, `paiement_recu` par le webhook Stripe, `echoue`, `rembourse`). Le webhook ne touche **jamais** `wp_pc_photos.statut`. Une photo est « payée » s'il existe pour elle une ligne `paiement_recu` (`PC_Payments::photo_est_payee()`).

**Tarif** : prix fixe **par photo déposée**, réglage `montant_participation_cts` en centimes (Photo Contest > Paramètres, « Montant par photo déposée »). **2 € (`200`) pour l'édition 2026**, comme les années précédentes ; c'est aussi la valeur par défaut. Une valeur enregistrée prime toujours sur le défaut. Le montant est figé dans `wp_pc_payments.montant_centimes` à la création du panier : changer le tarif n'agit pas sur les paniers existants. L'ancienne valeur `1500` (15 €) était le forfait d'inscription du modèle d'avant 2.1.0.

**Mode Stripe** : le réglage `stripe_mode` (`test` / `live`) n'est **lu nulle part** dans le code ; seules les clés décident (`sk_live_` / `sk_test_`). En mode test, les vraies cartes sont refusées, mais une carte de test fait passer des photos au jury sans paiement. Le secret du webhook doit correspondre au mode des clés, sinon chaque webhook est rejeté (400) et aucun paiement n'est enregistré.

**Une transition n'est jamais manuelle** (sauf admin). Le code orchestrant est dans `PC_Jury` (`en_examen`, `retenue` / `refusee`) et `PC_Payments::execute_cloture()` (clôture). Les anciens statuts `en_cours_examen`, `participation_demandee` et `paiement_recu` (comme statut de photo) n'existent plus : ils datent du modèle où l'on payait après le jury.

## Pages WordPress requises et shortcodes

| Page | Slug typique | Shortcode | Accès |
|------|--------------|-----------|-------|
| Inscription | `inscription-photographe` | `[photo_contest_inscription]` | Public |
| Mon profil | `mon-profil` | `[photo_contest_profile]` | Candidat connecté |
| Mon espace | `mon-espace-candidat` | `[photo_contest_gallery]` | Candidat connecté |
| Espace jury | `espace-jury` | `[photo_contest_jury]` | Rôle jurymembre |
| Catalogue | `catalogue` | `[photo_contest_catalogue]` | Rôle pc_catalogue_editor |

**Page de connexion** `/connexion-photographe/` : pas une page WP, c'est une rewrite rule gérée par `PC_Security`. Le slug est configurable via `pc_settings.login_slug`.

**IMPORTANT** : la page d'inscription et la page de profil DOIVENT être deux pages distinctes. Sinon → boucle de redirection (le shortcode `[photo_contest_inscription]` redirige les candidats connectés vers la page de profil ; si c'est la même page, on tourne en rond).

## Intégrations Fluent CRM

Déclenchements automatiques par `PC_Fluent_CRM` :

| Événement | Action Fluent CRM |
|-----------|-------------------|
| Compte créé + email vérifié | Ajout à la liste "Candidats" |
| Profil enregistré | Mise à jour des champs contact + liste "Prochain concours" selon la case `opt_in_prochain` |
| Photo retenue | Ajout à la liste "Retenus" (+ événement `pc_photo_retenue`) |
| Photo refusée | Événement `pc_photo_refusee` |
| Paiement reçu | Ajout du tag "Payé" (+ événement `pc_paiement_confirme`) |
| Photo au catalogue | Événement `pc_photo_au_catalogue` |
| Relance J-10 / J-5 | Événement `pc_relance_paiement` (émis par la file de `PC_Mailer`) |

⚠️ Les « événements » (`fire_automation()`) ne déclenchent **rien** avec Fluent CRM Free 3.x : aucun déclencheur ne les écoute (« Custom Action Hook », « Tag Applied »… sont réservés à Pro, et aucune automation n'existe en base). Les e-mails aux candidats sont envoyés par `PC_Mailer` (section suivante). Si Fluent CRM Pro est installé un jour, ne pas recréer ces e-mails en automation : ils partiraient en double.

⚠️ `fire_automation( $user_id, $event, … )` émet `do_action( $event, $contact, … )` : un écho **sous le même nom** que l'événement, avec un contact Fluent au lieu d'un `user_id`. `on_relance_paiement()` écoute `pc_relance_paiement` et ignore donc cet écho (argument non entier). C'est vrai pour **tous** les événements émis par `fire_automation()` (`pc_paiement_confirme`, `pc_photo_retenue`, `pc_photo_refusee`, `pc_photo_au_catalogue`…) : tout `add_action` ajouté un jour sur l'un de ces noms doit accepter `mixed` et ignorer un premier argument non entier, sinon TypeError.

Les listes (`fluent_list_candidats`, `fluent_list_retenus`, `fluent_list_prochain`) et le tag (`fluent_tag_paye`) se choisissent dans `Photo Contest > Paramètres`, section « Fluent CRM ». Si Fluent CRM n'est pas actif, le plugin log et continue sans erreur (graceful degradation).

**Consentement marketing (RGPD)** — `PC_Fluent_CRM::sync_contact()` :
- Seule la case du profil « Je souhaite être prévenu(e) du prochain concours » (`opt_in_prochain`) vaut consentement.
- Nouveau contact (ou contact `pending`) : `transactional` sans la case (e-mails du concours et automations, jamais les campagnes), `subscribed` avec. Source `photo-contest`.
- Contact existant (fichier du club, désabonné…) : statut **conservé**, sauf case cochée → `subscribed` (Fluent CRM refuse de lui-même de réabonner un désabonné).
- Décocher la case retire de la liste "Prochain concours" sans toucher au statut (choix validé : un contact `subscribed` a pu s'abonner ailleurs, ex. newsletter du club ; le retrait complet passe par le lien de désabonnement des e-mails). Les campagnes du concours ciblent donc la liste "Prochain concours", jamais "tous les abonnés" ni la liste "Candidats".
- Toute erreur Fluent CRM est interceptée dans `sync_contact()` (log + `null`) : elle ne remonte jamais au webhook Stripe ni aux réponses AJAX.
- **Ne jamais remettre `'status' => 'subscribed'` en dur** dans les données de contact.

## E-mails aux candidats (`PC_Mailer`)

Texte brut via `wp_mail()` (donc Fluent SMTP en prod, `pc-local-mail-catcher` en local). Sujet/texte modifiables dans `Photo Contest > Paramètres`, section « E-mails aux candidats » (vide = texte par défaut de `PC_Mailer::modeles()`), chaque e-mail désactivable (`mail_{type}_actif`).

| Type | Quand | Envoi |
|------|-------|-------|
| `paiement_confirme` | Webhook Stripe `checkout.session.completed` si réglé, sinon `checkout.session.async_payment_succeeded` (`on_token_checkout_completed`), une fois par panier : seules les lignes réellement passées de `en_attente` à `paiement_recu` comptent, donc ni un rejeu ni deux livraisons simultanées ne renvoient | Événement cron immédiat `pc_cron_mail_paiement`, **après** `pc_paiement_panier_recu` (tag CRM) : un SMTP lent ne retarde ni le tag ni la réponse à Stripe |
| `relance_paiement` | Cron `pc_relance_impayes_daily`, à J-`relance_offset_1` / J-`relance_offset_2` de `date_fermeture_depot` ; panier relu et `{jours}` recalculé à l'envoi (un candidat qui a payé entre-temps n'est pas relancé, un lot qui passe minuit reste juste, rien après la fermeture). Lien `{lien_paiement}` = page profil + `#pcp-section-caddy` : le panier est sur `/mon-profil/`, **pas** dans l'espace candidat (`{lien_espace}`) | File, lot `relance_{rang}_{Ymd}`, envoyé entre 8 h et 21 h seulement (filtre `pc_mails_plage_relances`, `[ début, fin ]`) |
| `resultats` | `PC_Payments::execute_cloture()` : un e-mail par candidat ayant ≥1 photo **payée** ; liste ses photos retenues (`au_catalogue`) et non retenues ; candidats sans photo jugée ignorés | File, lot `resultats_{edition}` (réglage « Édition », sinon l'année) : un seul envoi par édition, même si la clôture est relancée. Le message de clôture dit si les e-mails partent ou **pourquoi ils ne partent pas** (déjà envoyés pour cette édition, e-mail désactivé) : à chaque nouvelle édition, changer le réglage « Édition » **avant** la clôture |

**File d'envoi** : `planifier( lot_id, type, user_ids, commun )` renvoie un état (`planifie`, `deja_en_cours`, `deja_fait`, `desactive`, `aucun`, `invalide`). Seul un lot **terminé** est marqué fait : un e-mail désactivé ou sans destinataire au moment de l'appel ne bloque pas un envoi ultérieur. Chaque lot a ses propres options : `pc_mails_file_{lot}` (type, données communes, liste figée des destinataires), `pc_mails_pos_{lot}` (curseur), puis `pc_mails_fait_{lot}` une fois terminé ; `pc_mails_actif` (autoload) signale au filet `init` qu'il reste des lots. Ces options sont lues et écrites **en SQL direct**, jamais via `get_option()` : le cache d'options d'un autre processus pourrait être périmé et écraser un lot ajouté entre-temps.

Le cron `pc_cron_envoi_mails` prend un **verrou atomique** (`pc_mails_verrou`, `INSERT IGNORE`, repris s'il n'est plus rafraîchi depuis 2 min), envoie au plus 100 e-mails ou 25 s par passage, puis se reprogramme 60 s plus tard. Le curseur est avancé **avant** chaque envoi : deux passages ne servent jamais le même destinataire. En contrepartie, une erreur fatale en plein envoi (timeout, mémoire) peut faire perdre cet e-mail **sans trace** dans le journal. Sans cron WordPress fonctionnel, rien ne part.

**Débit** : 100 e-mails par passage. Avec `DISABLE_WP_CRON` et une tâche cPanel toutes les 5 min, au plus environ 1 200 par heure. Avec le cron déclenché par les visiteurs, le passage suivant part 60 s plus tard, donc jusqu'à environ 6 000 par heure si le site a du trafic. Si le SMTP a un plafond horaire, préférer la tâche cPanel.

⚠️ `tests/test-pc-caddy.php` appelle `execute_cloture()`, qui agit sur **toute** la base : il l'exécute dans une transaction annulée. Tout nouveau test qui l'appelle doit faire de même.

Les e-mails n'échouent jamais bruyamment : erreur ou refus de `wp_mail()` → `error_log( 'PC_Mailer: …' )`.

## Sécurité par rôle

### Candidat (`pc_candidat`)
- **Création du compte** : auto-inscription via `/inscription-photographe/` (shortcode `[photo_contest_inscription]`, public). Aucune intervention admin requise.
- Accède uniquement à son propre espace (`/mon-espace-candidat/`, `/mon-profil/`)
- Voit uniquement ses propres photos (filtrage SQL `WHERE user_id = current_user_id()`)
- Ne peut **pas** voir les photos d'autres candidats (vérifié au niveau du fichier serveur)
- Ne peut **pas** accéder à `/wp-admin/` (redirigé par `PC_Security::rediriger_non_admins`)

### Membre du jury (`jurymembre`)
- **Création du compte** : **désignation par l'administrateur uniquement** via wp-admin. Il n'existe **aucune** page publique d'inscription jury. Le formulaire `[photo_contest_inscription]` n'attribue que le rôle `pc_candidat` — toute autre voie passe par `Utilisateurs > Ajouter` (ou modification du rôle d'un utilisateur existant) dans wp-admin.
- Voit toutes les photos en délibération
- Ne voit **jamais** l'identité du candidat (anonymisation au niveau de l'affichage et de l'API)
- Numérotation interne uniquement

### Éditeur catalogue (`pc_catalogue_editor`)
- **Création du compte** : **désignation par l'administrateur uniquement** via wp-admin. Aucune voie d'inscription publique. Même règle que pour `jurymembre`.
- Voit les photos au catalogue (statut `au_catalogue`, entrées créées à la clôture du jury)
- Compose le catalogue, exporte
- Pas d'accès aux paiements ni aux paramètres

### Administrateur
- Tout

## Fichiers de stockage

```
wp-content/uploads/photo-contest/
├── private/                 # Hors webroot effectif (protégé par .htaccess)
│   ├── originals/           # JPG originaux des candidats
│   │   └── {user_id}/
│   │       └── {photo_id}.jpg
│   └── thumbs/              # Vignettes générées par GD
│       └── {photo_id}_thumb.jpg
└── catalogue/               # Exports PDF/CSV/JSON
    └── catalogue_{edition}.pdf
```

L'accès aux originaux passe **toujours** par une URL signée (`?pc_photo=ID&token=...`) vérifiée par `PC_Photos::serve_private_photo()`. Jamais d'URL directe.

## Diagnostics rapides

Pour diagnostiquer un problème métier, voir `references/diagnostic-bdd.md` qui contient les requêtes SQL utiles.

## Modules détaillés

Pour aller plus loin sur un module spécifique, voir les fichiers de référence :
- `references/diagnostic-bdd.md` — requêtes SQL de diagnostic
- `references/m4-paiements-tests.md` — plan de test du paiement (panier « Caddy », `/?pc_pay=`, Stripe Checkout, webhook)

(Ces références peuvent être créées au fur et à mesure des interventions sur chaque module.)
