# Requêtes SQL de diagnostic — Photo Contest

Boîte à outils pour diagnostiquer rapidement des problèmes en base.

## État du plugin

```sql
-- Toutes les options du plugin
SELECT option_name, option_value 
FROM wp_options 
WHERE option_name LIKE 'pc_%';

-- Version du schéma BDD
SELECT option_value FROM wp_options WHERE option_name = 'pc_db_version';

-- Slug de connexion configuré : pc_settings est un tableau PHP sérialisé, pas du JSON
-- (JSON_EXTRACT ne marche pas) ; passer par WP-CLI :
--   wp option pluck pc_settings login_slug
```

## Pages mappées

```sql
-- Vérifier que les IDs des pages correspondent à des pages existantes
SELECT 
    o.option_name AS pc_option,
    o.option_value AS page_id,
    p.post_name AS slug,
    p.post_status AS statut,
    p.post_title AS titre
FROM wp_options o
LEFT JOIN wp_posts p ON p.ID = CAST(o.option_value AS UNSIGNED)
WHERE o.option_name IN (
    'pc_page_inscription',
    'pc_page_profil',
    'pc_page_espace_candidat',
    'pc_page_jury',
    'pc_page_catalogue'
)
ORDER BY o.option_name;
```

## Candidats

```sql
-- Liste des candidats avec leur profil
SELECT 
    u.ID, 
    u.user_email, 
    u.user_registered,
    p.nom, p.prenom,
    p.profil_complet,
    p.email_verifie,
    p.reglement_accepte
FROM wp_users u
INNER JOIN wp_usermeta m ON u.ID = m.user_id AND m.meta_key = 'wp_capabilities'
LEFT JOIN wp_pc_profiles p ON p.user_id = u.ID
WHERE m.meta_value LIKE '%pc_candidat%'
ORDER BY u.user_registered DESC;

-- Candidats avec email vérifié mais profil incomplet
SELECT u.ID, u.user_email, p.email_verifie, p.profil_complet
FROM wp_users u
INNER JOIN wp_pc_profiles p ON p.user_id = u.ID
WHERE p.email_verifie = 1 AND p.profil_complet = 0;
```

## Photos par statut

```sql
-- Répartition des photos par statut
SELECT statut, COUNT(*) AS nb 
FROM wp_pc_photos 
GROUP BY statut;

-- Photos d'un candidat spécifique
SELECT id, titre, statut, ratio_type, created_at 
FROM wp_pc_photos 
WHERE user_id = ?
ORDER BY ordre_affichage ASC;

-- Photos jugées ou en délibération sans paiement reçu (anomalie : le paiement a lieu
-- AVANT le jury, qui ne voit que les photos payées ; le statut de la photo ne bouge pas au paiement)
SELECT ph.id, ph.titre, u.user_email, ph.statut
FROM wp_pc_photos ph
INNER JOIN wp_users u ON u.ID = ph.user_id
LEFT JOIN wp_pc_payments pmt ON pmt.photo_id = ph.id AND pmt.statut_paiement = 'paiement_recu'
WHERE ph.statut IN ('en_examen', 'retenue', 'au_catalogue')
AND pmt.id IS NULL;

-- Photos à payer d'un candidat (ce que contient son panier « Caddy »)
SELECT ph.id, ph.titre FROM wp_pc_photos ph
WHERE ph.user_id = ? AND ph.statut = 'en_attente'
AND NOT EXISTS (SELECT 1 FROM wp_pc_payments pmt WHERE pmt.photo_id = ph.id AND pmt.statut_paiement = 'paiement_recu');
```

## Délibération jury

```sql
-- Avancement des votes par juré
SELECT 
    u.user_login,
    u.user_email,
    COUNT(v.id) AS nb_votes,
    SUM(CASE WHEN v.decision = 'retenue' THEN 1 ELSE 0 END) AS retenu,
    SUM(CASE WHEN v.decision = 'refusee' THEN 1 ELSE 0 END) AS refuse
FROM wp_users u
INNER JOIN wp_usermeta m ON u.ID = m.user_id AND m.meta_key = 'wp_capabilities'
LEFT JOIN wp_pc_jury_votes v ON v.jury_user_id = u.ID
WHERE m.meta_value LIKE '%jurymembre%'
GROUP BY u.ID;

-- Photos avec vote partagé (besoin de discussion)
SELECT photo_id, 
       SUM(CASE WHEN decision = 'retenue' THEN 1 ELSE 0 END) AS pour_retenir,
       SUM(CASE WHEN decision = 'refusee' THEN 1 ELSE 0 END) AS pour_refuser
FROM wp_pc_jury_votes
GROUP BY photo_id
HAVING pour_retenir > 0 AND pour_refuser > 0;
```

## Tokens email (debug inscription)

```sql
-- Tokens actifs
SELECT id, user_id, type, expires_at, used, created_at
FROM wp_pc_email_tokens 
WHERE used = 0
ORDER BY created_at DESC;

-- Tokens du dernier candidat inscrit
SELECT t.* 
FROM wp_pc_email_tokens t
WHERE t.user_id = (SELECT ID FROM wp_users ORDER BY user_registered DESC LIMIT 1);

-- Vider tous les tokens (dev only)
TRUNCATE TABLE wp_pc_email_tokens;
```

## Paiements

```sql
-- Stats paiements
SELECT 
    statut_paiement, 
    COUNT(*) AS nb, 
    SUM(montant_centimes)/100 AS total_eur
FROM wp_pc_payments
GROUP BY statut_paiement;

-- Lignes en attente depuis plus de 7 jours (paniers abandonnés : sans gravité, la ligne
-- est remplacée au prochain passage en caisse du candidat)
SELECT p.*, u.user_email
FROM wp_pc_payments p
INNER JOIN wp_users u ON u.ID = p.user_id
WHERE p.statut_paiement = 'en_attente'
AND p.created_at < DATE_SUB(NOW(), INTERVAL 7 DAY);
```

## Catalogue

```sql
-- État du catalogue
SELECT 
    SUM(CASE WHEN inclus_catalogue = 1 THEN 1 ELSE 0 END) AS inclus,
    SUM(CASE WHEN inclus_catalogue = 0 THEN 1 ELSE 0 END) AS exclus,
    COUNT(*) AS total
FROM wp_pc_catalogue_items;

-- Liste catalogue ordonnée
SELECT c.ordre_catalogue, c.titre_catalogue, c.tirage, c.inclus_catalogue, u.user_email
FROM wp_pc_catalogue_items c
INNER JOIN wp_pc_photos ph ON ph.id = c.photo_id
INNER JOIN wp_users u ON u.ID = ph.user_id
WHERE c.inclus_catalogue = 1
ORDER BY c.ordre_catalogue ASC;
```

## Réparations courantes

```sql
-- Réinitialiser le rate limiting d'inscription (dev)
DELETE FROM wp_options 
WHERE option_name LIKE '_transient_pc_reg_%' 
   OR option_name LIKE '_transient_timeout_pc_reg_%';

-- Réinitialiser le rate limiting de connexion (dev)
DELETE FROM wp_options 
WHERE option_name LIKE '_transient_pc_login_attempts_%' 
   OR option_name LIKE '_transient_timeout_pc_login_attempts_%';

-- Forcer un re-flush des rewrite rules
DELETE FROM wp_options WHERE option_name = 'pc_login_rewrite_flushed';

-- Supprimer un candidat de test (remplacer USER_ID) : tables du plugin d'abord, rien
-- n'est supprimé en cascade (fichiers des photos et contact Fluent CRM à part)
DELETE FROM wp_pc_catalogue_items WHERE user_id = USER_ID;
DELETE FROM wp_pc_jury_votes WHERE photo_id IN (SELECT id FROM wp_pc_photos WHERE user_id = USER_ID);
DELETE FROM wp_pc_payments WHERE user_id = USER_ID;
DELETE FROM wp_pc_photos WHERE user_id = USER_ID;
DELETE FROM wp_pc_email_tokens WHERE user_id = USER_ID;
DELETE FROM wp_pc_profiles WHERE user_id = USER_ID;
-- puis le compte WordPress : wp user delete USER_ID --yes (et non un DELETE direct sur wp_users)
```

## Bonnes pratiques

- **Toujours sauvegarder** avant un UPDATE/DELETE en production
- **Tester sur staging** d'abord
- **Vérifier les FK implicites** : supprimer un user doit nettoyer ses photos, ses paiements, ses votes
- **Pas d'INSERT direct** dans `wp_users` : utiliser `wp_insert_user()` côté WP-CLI/PHP
