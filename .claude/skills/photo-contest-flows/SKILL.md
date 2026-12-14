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
│  4. DÉPÔT DE PHOTOS                                             │
│     /mon-espace-candidat/ [photo_contest_gallery]               │
│     → upload JPG (ratio 3:2 ou 2:3, ±5%)                        │
│     → vignette générée via GD                                   │
│     → titre lu depuis EXIF/IPTC, éditable                       │
│     → quota max configurable (défaut 10)                        │
│     → statut initial : "en_attente"                             │
└────────────────────────────┬────────────────────────────────────┘
                             ↓
                  [PHASE JURY ACTIVE]
                             ↓
┌─────────────────────────────────────────────────────────────────┐
│  5. DÉLIBÉRATION JURY                                           │
│     /espace-jury/ [photo_contest_jury] (rôle jurymembre)        │
│     → vue anonymisée (pas de nom du photographe)                │
│     → vote R/X par juré (avec commentaire optionnel)            │
│     → règle de décision : unanimité / majorité / quorum         │
│     → transition automatique vers "retenue" ou "refusee"        │
└────────────────────────────┬────────────────────────────────────┘
                             ↓
┌─────────────────────────────────────────────────────────────────┐
│  6. SI RETENUE → PAIEMENT                                       │
│     → statut "participation_demandee"                           │
│     → Fluent CRM envoie email avec lien Stripe Checkout         │
│     → candidat paie via Stripe                                  │
│     → webhook checkout.session.completed                        │
│     → statut "paiement_recu"                                    │
│     → création entrée dans wp_pc_catalogue_items                │
└────────────────────────────┬────────────────────────────────────┘
                             ↓
┌─────────────────────────────────────────────────────────────────┐
│  7. CATALOGUE                                                   │
│     /catalogue/ [photo_contest_catalogue] (rôle pc_catalogue_editor) │
│     → composition éditoriale, fiches œuvres                     │
│     → export PDF print-ready (mPDF)                             │
│     → export CSV (BOM UTF-8 pour Excel)                         │
│     → export JSON (intégration InDesign)                        │
│     → statut "au_catalogue"                                     │
└─────────────────────────────────────────────────────────────────┘
```

## Statuts photo

Les statuts sont définis dans `PC_Photos::STATUTS` :

| Statut | Déclencheur | Action suivante |
|--------|-------------|-----------------|
| `en_attente` | Dépôt par candidat | Visible dans galerie, attend jury |
| `en_cours_examen` | Premier vote jury | Délibération en cours |
| `retenue` | Décision jury collective | → `participation_demandee` automatique |
| `refusee` | Décision jury collective | Email refus via Fluent CRM |
| `participation_demandee` | Photo retenue | Email avec lien Stripe envoyé |
| `paiement_recu` | Webhook Stripe OK | Création entrée catalogue |
| `au_catalogue` | Inclusion dans catalogue | Disponible pour export |

**Une transition n'est jamais manuelle** (sauf admin). Le code orchestrant est dans `PC_Jury` (pour retenue/refus) et `PC_Payments` (pour paiement_recu).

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
| Photo retenue | Ajout à la liste "Retenus" + email annonce |
| Photo refusée | Trigger automation `pc_photo_refusee` |
| Paiement demandé | Trigger automation `pc_participation_demandee` (avec lien Stripe personnalisé) |
| Paiement reçu | Ajout du tag "Payé" + email confirmation |
| Photo au catalogue | Trigger automation `pc_photo_au_catalogue` |

Les listes (`fluent_list_candidats`, `fluent_list_retenus`, `fluent_list_prochain`) et le tag (`fluent_tag_paye`) se choisissent dans `Photo Contest > Paramètres`, section « Fluent CRM ». Si Fluent CRM n'est pas actif, le plugin log et continue sans erreur (graceful degradation).

**Consentement marketing (RGPD)** — `PC_Fluent_CRM::sync_contact()` :
- Seule la case du profil « Je souhaite être prévenu(e) du prochain concours » (`opt_in_prochain`) vaut consentement.
- Nouveau contact (ou contact `pending`) : `transactional` sans la case (e-mails du concours et automations, jamais les campagnes), `subscribed` avec. Source `photo-contest`.
- Contact existant (fichier du club, désabonné…) : statut **conservé**, sauf case cochée → `subscribed` (Fluent CRM refuse de lui-même de réabonner un désabonné).
- Décocher la case retire de la liste "Prochain concours" sans toucher au statut (choix validé : un contact `subscribed` a pu s'abonner ailleurs, ex. newsletter du club ; le retrait complet passe par le lien de désabonnement des e-mails). Les campagnes du concours ciblent donc la liste "Prochain concours", jamais "tous les abonnés" ni la liste "Candidats".
- Toute erreur Fluent CRM est interceptée dans `sync_contact()` (log + `null`) : elle ne remonte jamais au webhook Stripe ni aux réponses AJAX.
- **Ne jamais remettre `'status' => 'subscribed'` en dur** dans les données de contact.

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
- Voit les photos payées (statut `paiement_recu` ou `au_catalogue`)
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
- `references/m1-inscription.md` — flux d'inscription et vérification email (le plus complexe)
- `references/m2-galerie.md` — gestion des photos, EXIF, vignettes
- `references/m3-jury.md` — règles de délibération, anonymisation
- `references/m4-paiements.md` — Stripe Checkout et webhook
- `references/m5-catalogue.md` — exports PDF/CSV/JSON

(Ces références peuvent être créées au fur et à mesure des interventions sur chaque module.)
