# M4 — Plan de test : paiement groupé par token (paiement AVANT le jury)

> Plan de validation du paiement des photos par le candidat, pendant la phase de dépôt.
> Couvre le panier « Caddy » de `/mon-profil/`, l'endpoint `/?pc_pay=<token>`, le webhook Stripe et ses effets.
>
> Fichier de code testé : `wp-content/plugins/photo-contest/includes/class-pc-payments.php`
> — panier `ajax_create_caddy_session()` + `creer_lignes_panier()`, endpoint `maybe_handle_payment_link()`,
>   webhook `on_checkout_completed()` + `on_token_checkout_completed()`.
>
> Historique : jusqu'à la Phase 2 (commit `6e3581d`), le paiement avait lieu **après** le jury (tokens créés à la clôture,
> statuts `participation_demandee` / `paiement_recu` sur la photo, cron `pc_send_payment_email_batch`). Ce modèle n'existe plus.

## Rappel du flux

```
Phase de dépôt (PC_Settings::is_depot_actif)
Candidat → /mon-profil/, section « Caddy » → AJAX ajax_create_caddy_session()
            → creer_lignes_panier() : 1 payment_token (UUID v4) pour le panier
            → 1 ligne/photo en_attente non payée dans wp_pc_payments (en_attente, même token,
              montant = montant_participation_cts) ; ligne en_attente orpheline du candidat remplacée
            → renvoie l'URL home_url('/?pc_pay=<token>')
                    ↓
maybe_handle_payment_link() (plugins_loaded:20, Elementor-safe)
            → valide token UUID v4 + ownership user_id → Stripe Checkout
              (1 line_item par ligne en_attente, metadata pc_payment_token + pc_user_id)
                    ↓
Stripe → webhook checkout.session.completed (payment_status = paid ; sinon, moyen différé :
         checkout.session.async_payment_succeeded, ou async_payment_failed → journal seulement)
       → on_checkout_completed()
            → détecte pc_payment_token → on_token_checkout_completed()
            → chaque ligne en_attente du token → paiement_recu (UPDATE conditionné à en_attente)
            → reference_externe = payment_intent (posée ICI uniquement)
            → la PHOTO garde son statut en_attente : elle devient visible du jury
            → do_action('pc_paiement_panier_recu') : tag Fluent CRM « Payé »
            → e-mail « Paiement reçu » par l'événement cron pc_cron_mail_paiement (PC_Mailer)
                    ↓
Fermeture des dépôts → jury (photos payées seulement) → clôture : retenue → au_catalogue
```

## Environnement & pré-requis

| Élément | Attendu |
|---|---|
| Plugin actif | `photo-contest/photo-contest.php` dans `active_plugins` |
| Version | `PC_VERSION = 2.1.0` |
| Tables | `wp_pc_payments`, `wp_pc_photos`, `wp_pc_catalogue_items` |
| Colonnes `wp_pc_payments` | `payment_token` (varchar 64, indexée), `statut_paiement` (enum), `reference_externe` (varchar 255), `montant_centimes`, `devise`, `methode` (et `email_envoye_at`, `nb_relances`, `derniere_relance_at`, hérités de l'ancien modèle, plus utilisés) |
| Webhook URL | `<home_url>/?pc_stripe_webhook=1` |

**WP-CLI** : `C:\wp-cli\wp.bat`, depuis PowerShell. Sinon, client MySQL direct :
`C:\Program Files\MariaDB 13.1\bin\mysql.exe` (lecture pour vérifier, écriture pour setup de test en dev uniquement).

### ⚠️ Piège timezone à vérifier

En local, MariaDB et PHP sont tous deux en Europe/Paris ; en prod (O2Switch), rien ne le garantit. Avant de juger un cron « en retard » ou « en cooldown », comparer `email_envoye_at` / `derniere_relance_at` avec `NOW()` **du même serveur**, jamais avec l'heure UTC. À reconfirmer selon la machine.

### 🚧 Bloquants config Stripe (à régler avant scénarios 4–7)

Lus dans `pc_settings` au 2026-06-03 — **à corriger pour les tests live** :
- `stripe_secret_key` = placeholder (pas une `sk_test_...`) → `Session::create()` échoue en 502
- `stripe_webhook_secret` = **vide** → tout webhook rejeté en 400, complétion impossible
- `stripe_publishable_key` = une adresse email (mal renseignée)
- `montant_participation_cts = 200` → 2,00 € par photo (référence pour les montants)

En local, récupérer le `whsec_...` via :
```
stripe login
stripe listen --forward-to "https://sdlp.test/?pc_stripe_webhook=1"
```
Carte test : `4242 4242 4242 4242`, date future, CVC quelconque.

---

## Scénario 1 — Préparation : photos `en_attente` non payées (phase de dépôt)

**But** : ≥ 2 photos `en_attente` sans paiement pour 1 candidat (+ idéalement 1 photo pour un 2e candidat → test multi-token).

**Pré-conditions** : dépôts ouverts (`depot_actif` coché, entre `date_ouverture` et `date_fermeture_depot`), sinon le panier refuse (« Aucune photo à payer » ou dépôts fermés).

**Vérif** :
```sql
SELECT p.user_id, COUNT(*) AS a_payer FROM wp_pc_photos p
WHERE p.statut = 'en_attente'
  AND NOT EXISTS (SELECT 1 FROM wp_pc_payments pay WHERE pay.photo_id = p.id AND pay.statut_paiement = 'paiement_recu')
GROUP BY p.user_id;
```
✅ ≥ 1 candidat avec ≥ 1 photo à payer.

---

## Scénario 2 — Panier « Caddy » → création du token

**Action** : connecté en candidat, `/mon-profil/`, section « Caddy », bouton de paiement (AJAX `pc_create_caddy_session`, nonce `pc_profile_nonce`).

**Vérif APRÈS** (avant d'être sur Stripe) :
```sql
SELECT user_id, payment_token, COUNT(*) nb_photos, SUM(montant_centimes) total_cts,
       GROUP_CONCAT(statut_paiement) statuts
FROM wp_pc_payments GROUP BY user_id, payment_token;

-- les photos ne changent PAS de statut
SELECT statut, COUNT(*) FROM wp_pc_photos GROUP BY statut;
```

**Critères de succès** :
- 1 `payment_token` UUID v4 pour ce panier, partagé par toutes ses lignes
- Nombre de lignes = photos `en_attente` non payées du candidat
- Lignes : `statut_paiement='en_attente'`, `montant_centimes` = `montant_participation_cts`, `devise`, `methode='stripe_checkout'`, `reference_externe=NULL`
- Relancer le panier remplace les lignes `en_attente` du candidat (pas de doublon par photo)
- La réponse AJAX contient l'URL `/?pc_pay=<token>`

**Critères d'échec (BLOQUANTS)** :
- Une photo déjà payée remise dans le panier → double facturation
- Une ligne d'un autre candidat supprimée ou réutilisée

---

## Scénario 3 — Endpoint `/?pc_pay=<token>` : cas limites (sans Stripe)

Hook `plugins_loaded:20` → `maybe_handle_payment_link()`. Testables au navigateur dès qu'un token existe (les validations précèdent l'appel Stripe, sauf 3g).

| # | Cas | URL / condition | Attendu |
|---|---|---|---|
| 3a | Token malformé | `/?pc_pay=not-a-uuid` | `wp_die` **400** « Lien invalide. » |
| 3b | UUID v4 inexistant | `/?pc_pay=<uuid v4 random>` | `wp_die` **404** « Lien invalide ou expiré. » |
| 3c | Token déjà entièrement payé | toutes lignes = `paiement_recu` | `wp_die` **410** « Ce paiement a déjà été effectué. » |
| 3d | Non connecté | token valide, déconnecté | **302** vers `/connexion/?redirect_to=<.../?pc_pay=token>` |
| 3e | Mauvais user | token de user A, connecté en user B | `wp_die` **403** « Ce lien ne vous est pas destiné. » |
| 3f | vendor/autoload absent | (théorique) | **503** + log |
| 3g | clé Stripe vide | `stripe_secret_key=''` | **503** « Service de paiement non configuré. » |

Fabriquer un cas 3c (DESTRUCTIF, valider avant) :
```sql
UPDATE wp_pc_payments SET statut_paiement='paiement_recu' WHERE payment_token='<token>';
```

**Gardes critiques de sécurité** : filtrage `en_attente` + ownership `get_current_user_id() !== $user_id`. Le cas 3e ne doit JAMAIS aboutir à une session Stripe.

> Note : avec une clé Stripe placeholder, un token valide + bon user passe les validations puis **échoue en 502** à `Session::create()`. Comportement attendu tant que la vraie clé n'est pas posée — pas un bug.

---

## Scénario 4 — Création session Stripe Checkout (nécessite `sk_test_`)

**Pré-conditions** : clé `sk_test_...` valide, connecté en propriétaire du token (créé au scénario 2), ≥ 1 ligne `en_attente`.

**Étapes** :
1. Ouvrir `/?pc_pay=<token>` connecté en bon user
2. Vérifier la redirection 302 vers `checkout.stripe.com`
3. Sur Checkout : **1 line item par photo `en_attente`**, chacun à `unit_amount = montant_centimes` (200), libellé = titre photo (ou « Photo #id »), devise EUR
4. Dashboard Stripe : la session porte `metadata.pc_payment_token` et `metadata.pc_user_id`

**Critères de succès** :
- Nombre de line items = lignes `en_attente` du token (pas les déjà payées)
- Montant total Checkout = `nb_photos_en_attente × 200`
- `customer_email` = email du candidat
- **AUCUNE écriture en base à ce stade** : ligne reste `en_attente`, `reference_externe` toujours NULL

**Vérif APRÈS création (avant paiement)** :
```sql
SELECT photo_id, statut_paiement, reference_externe
FROM wp_pc_payments WHERE payment_token='<token>';
-- attendu : tout 'en_attente', reference_externe NULL
```

---

## Scénario 5 — Webhook `checkout.session.completed` : complétion nominale

**Pré-condition critique** : `stripe_webhook_secret = whsec_...` renseigné, sinon **400 systématique**.

**Vérif AVANT paiement** :
```sql
SELECT photo_id, statut_paiement, reference_externe FROM wp_pc_payments WHERE payment_token='<token>';
SELECT id, statut FROM wp_pc_photos
WHERE id IN (SELECT photo_id FROM wp_pc_payments WHERE payment_token='<token>');
```

**Vérif APRÈS paiement** :
```sql
-- toutes les lignes du token basculent
SELECT photo_id, statut_paiement, reference_externe, methode
FROM wp_pc_payments WHERE payment_token='<token>';
-- attendu : 'paiement_recu', reference_externe = pi_xxx (identique sur toutes), methode='stripe_checkout'

-- montant préservé par ligne (jamais écrasé par amount_total)
SELECT DISTINCT montant_centimes FROM wp_pc_payments WHERE payment_token='<token>'; -- attendu : 200

-- les photos gardent leur statut (le paiement ne le change pas)
SELECT id, statut FROM wp_pc_photos
WHERE id IN (SELECT photo_id FROM wp_pc_payments WHERE payment_token='<token>'); -- attendu : 'en_attente'

-- e-mail « Paiement reçu » programmé (puis envoyé au passage du cron)
-- wp cron event list --hook=pc_cron_mail_paiement --fields=hook,args,next_run_relative
```

**Critères de succès** :
- Toutes les lignes `en_attente` du token → `paiement_recu`
- `reference_externe` = `payment_intent` (pi_…) **identique** sur toutes les lignes
- `montant_centimes` **inchangé** (200) — `amount_total` (N×200) ne doit JAMAIS écraser le montant unitaire
- Chaque photo reste `en_attente` et apparaît dans `/espace-jury/` une fois la phase jury ouverte
- Tag Fluent CRM « Payé » posé (si `fluent_tag_paye` est réglé), **avant** la mise en file de l'e-mail
- Un e-mail « Paiement reçu » (nombre de photos et montant du panier), en local dans `wp-content/pc-mails-local/`
- Aucune entrée `wp_pc_catalogue_items` (le catalogue n'est alimenté qu'à la clôture du jury)

**Critères d'échec** :
- Une seule ligne mise à jour sur N → boucle `foreach` cassée
- `montant_centimes` devenu N×200 → régression
- Photo passée à un autre statut que `en_attente` → régression vers l'ancien modèle

---

## Scénario 6 — Idempotence (rejeu du webhook)

**But** : un 2e `checkout.session.completed` pour le même token ne change RIEN.

**Étapes** : après scénario 5, rejouer l'event (`stripe events resend <evt_id>` ou dashboard). Comparer `reference_externe` et `updated_at` avant/après.

```sql
SELECT id, statut_paiement, reference_externe, updated_at FROM wp_pc_payments WHERE payment_token='<token>';
-- ... rejeu ... aucune ligne ne doit changer
```

**Succès** : `on_token_checkout_completed` fait `SELECT ... WHERE statut_paiement='en_attente'` → 0 ligne au rejeu → `return` immédiat. `reference_externe` et `updated_at` inchangés, pas de 2e tag ni de 2e e-mail « Paiement reçu ». Deux livraisons **simultanées** ne comptent que les lignes réellement passées de `en_attente` à `paiement_recu` (UPDATE conditionné) : un seul e-mail.

**Échec (BLOQUANT)** : `updated_at` modifié ou second e-mail.

---

## Scénario 7 — Paiement partiel déjà payé (token mixte)

**But** : si certaines lignes sont déjà `paiement_recu` et d'autres `en_attente`, un nouveau passage ne facture QUE les `en_attente`.

**Setup (DESTRUCTIF, valider avant)** :
```sql
UPDATE wp_pc_payments SET statut_paiement='paiement_recu', reference_externe='pi_manual'
WHERE id = <une ligne du token>;
```

**Étapes** : `/?pc_pay=<token>` → Checkout ne liste que les lignes restées `en_attente` → payer → webhook.

```sql
SELECT photo_id, statut_paiement, reference_externe FROM wp_pc_payments WHERE payment_token='<token>';
```

**Critères de succès** :
- Checkout facture seulement N restantes (montant = N_restantes × 200)
- La ligne déjà payée conserve son `reference_externe` d'origine (`pi_manual`), non écrasé
- Les lignes nouvellement payées prennent le nouveau `payment_intent`
- Si AUCUNE ligne `en_attente` au départ → **410** (cf. 3c) avant tout Stripe

---

## Scénario 8 — Relances J-10 / J-5 des photos non réglées (annexe)

Le cron quotidien `pc_relance_impayes_daily` met en file (`PC_Mailer`, lot `relance_{rang}_{Ymd}`) les candidats ayant au moins une photo `en_attente` non payée, à J-`relance_offset_1` et J-`relance_offset_2` de `date_fermeture_depot`. Envoi entre 8 h et 21 h, panier relu à l'envoi (un candidat qui a payé entre-temps n'est pas relancé).

```sql
SELECT option_name, LEFT(option_value, 80) FROM wp_options WHERE LEFT(option_name, 9) = 'pc_mails_';
```

**Critères** : un lot par relance (pas de second lot le même jour), e-mail avec le nombre de photos non réglées, le montant dû et les jours restants recalculés à l'envoi.

---

## Remise à zéro (NON destructif à valider — dev uniquement)

```sql
DELETE FROM wp_pc_payments WHERE payment_token='<token>';
-- les photos sont restées en_attente : rien à rétablir côté wp_pc_photos
```

---

## Synthèse

**Automatisable (lecture seule)** : environnement, version, schémas, snapshot BDD, format UUID des tokens, vérifs avant/après chaque étape. Les tests du dépôt `tests/test-pc-caddy.php` couvrent le panier et la clôture (cette dernière dans une transaction annulée).

**Manuel (Stripe)** : scénarios 4–7 (Checkout + webhook) nécessitent une vraie `sk_test_` et un `whsec_` + `stripe listen`. Les cas 3a–3g de l'endpoint sont testables au navigateur dès qu'un token existe.

**À régler avant les tests live** : les 3 bloquants config Stripe (cf. section dédiée en haut).
