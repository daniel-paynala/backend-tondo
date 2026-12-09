-- ═══════════════════════════════════════════════════════════════════════════
--  AUDIT DE PRODUCTION — LECTURE SEULE
--
--  À coller dans l'éditeur SQL Supabase du projet de PRODUCTION (tables
--  préfixées `tonji_`). Ce fichier ne contient QUE des SELECT : aucun ALTER,
--  aucun UPDATE, aucun DELETE. Il peut être exécuté à tout moment, y compris
--  en pleine activité.
--
--  Pourquoi il existe : la production n'est pas jouée par `artisan migrate`,
--  et aucun accès à sa base n'existe depuis le poste de développement. Les
--  questions ci-dessous sont celles auxquelles on ne peut PAS répondre depuis
--  le code, et dont dépend la décision de déployer. `tonji:audit` ne les
--  remplace pas : il s'exécute depuis un serveur, et son contrôle de schéma
--  ne couvre que les 5 tables du registre.
--
--  Écrit le 2026-12-09 — VS Code
-- ═══════════════════════════════════════════════════════════════════════════


-- ── 1. Quels fichiers SQL ont été joués ? ──────────────────────────────────
--
-- Le code lit ces colonnes en attribut avec une valeur par défaut : si elles
-- manquent, la fonctionnalité est INERTE (pas d'erreur). En revanche, ÉCRIRE
-- dedans échoue en 500 — ce qui concerne l'enregistrement des préférences de
-- notification d'un admin et le réglage de la durée de vie des collectes.
--
-- Attendu : aucune ligne « MANQUANT ». Chaque manque = un fichier SQL à jouer
-- AVANT le déploiement du code.

WITH attendu(fichier, objet, nom_table, colonne) AS (VALUES
  ('040', 'tonji_cagnottes.cumul_cotisations',                      'tonji_cagnottes',      'cumul_cotisations'),
  ('041b','tonji_paiements.cagnotte_source_id',                     'tonji_paiements',      'cagnotte_source_id'),
  ('042', 'tonji_marchands.logo_chemin',                            'tonji_marchands',      'logo_chemin'),
  ('042', 'tonji_marchands.logo_maj_at',                            'tonji_marchands',      'logo_maj_at'),
  ('043', 'tonji_cagnottes.cotisation_bloquee',                     'tonji_cagnottes',      'cotisation_bloquee'),
  ('043', 'tonji_project_config.cotisations_bloquees',              'tonji_project_config', 'cotisations_bloquees'),
  ('044', 'users.suspendu_at',                                      'users',                'suspendu_at'),
  ('044', 'users.suspendu_motif',                                   'users',                'suspendu_motif'),
  ('044', 'tonji_project_config.max_cagnottes_actives',             'tonji_project_config', 'max_cagnottes_actives'),
  ('046', 'tonji_cagnottes.pays',                                   'tonji_cagnottes',      'pays'),
  ('046', 'tonji_project_config.capacites',                         'tonji_project_config', 'capacites'),
  ('049', 'tonji_project_config.duree_max_cagnotte_jours',          'tonji_project_config', 'duree_max_cagnotte_jours'),
  ('050', 'tonji_project_config.modification_cagnotte_controlee',   'tonji_project_config', 'modification_cagnotte_controlee'),
  ('050', 'tonji_project_config.modification_cagnotte_delai_heures','tonji_project_config', 'modification_cagnotte_delai_heures'),
  ('051', 'tonji_cagnottes.date_echeance',                          'tonji_cagnottes',      'date_echeance'),
  ('052', 'tonji_admins.notif_prefs',                               'tonji_admins',         'notif_prefs')
)
SELECT
  a.fichier                                       AS "SQL",
  a.objet                                         AS "objet attendu",
  CASE WHEN c.column_name IS NULL
       THEN '*** MANQUANT ***' ELSE 'présent' END AS "état"
FROM attendu a
LEFT JOIN information_schema.columns c
       ON c.table_schema = 'public'
      AND c.table_name   = a.nom_table
      AND c.column_name  = a.colonne
ORDER BY CASE WHEN c.column_name IS NULL THEN 0 ELSE 1 END, a.fichier, a.objet;


-- ── 2. Les TABLES nouvelles existent-elles ? ───────────────────────────────
--
-- ⚠️ Plus important que les colonnes. `tonji_cagnotte_modifications` est
-- interrogée SANS garde préalable par deux chemins :
--   · GET /api/mobile/cagnottes/{ref}/modifications → 500 si elle est absente
--     (c'est l'écran « Paramètres de la collecte » de l'app) ;
--   · la tâche `tonji:appliquer-modifications`, toutes les 15 minutes.
-- Donc : jouer le SQL 050 AVANT de déployer le backend.
--
-- `sessions` est dans la liste pour une autre raison : le pilote de session
-- vaut `database` en recette alors que la table n'existe pas, ce qui fait
-- répondre 500 à la racine « / ». À vérifier ici aussi.

SELECT t.nom AS "table attendue",
       CASE WHEN i.table_name IS NULL
            THEN '*** MANQUANTE ***' ELSE 'présente' END AS "état"
FROM (VALUES
        ('tonji_cagnotte_modifications'),
        ('tonji_rappels_echeance'),
        ('tonji_taches'),
        ('tonji_payout_paynala'),
        ('sessions')
     ) AS t(nom)
LEFT JOIN information_schema.tables i
       ON i.table_schema = 'public' AND i.table_name = t.nom
ORDER BY CASE WHEN i.table_name IS NULL THEN 0 ELSE 1 END, t.nom;


-- ── 3. Collectes dont l'argent ne peut PAS sortir ──────────────────────────
--
-- Deux cas, tous deux silencieux jusqu'au reversement :
--   · numéro de retrait VIDE → il n'y a rien à créditer ;
--   · numéro d'un opérateur sans décaissement (Moov, préfixes 062/065/066)
--     → nous n'avons aucune API pour y envoyer de l'argent.
--
-- En recette, ce contrôle trouve 1 collecte Moov active et 6 collectes actives
-- sans numéro. Tant que le dispositif de modification contrôlée n'est pas
-- allumé, le numéro est immuable (RÈGLE 3) : ces lignes ne se réparent pas
-- toutes seules.

SELECT reference,
       statut,
       COALESCE(NULLIF(btrim(numero_retrait), ''), '(vide)') AS numero_retrait,
       montant_collecte,
       CASE
         WHEN numero_retrait IS NULL OR btrim(numero_retrait) = ''
           THEN 'numéro de retrait absent'
         ELSE 'opérateur sans décaissement (Moov)'
       END AS probleme
FROM public.tonji_cagnottes
WHERE statut IN ('active', 'en_cours')
  AND (
        numero_retrait IS NULL
     OR btrim(numero_retrait) = ''
     OR right(regexp_replace(numero_retrait, '\D', '', 'g'), 8) ~ '^(62|65|66)'
      )
ORDER BY montant_collecte DESC;


-- ── 4. Lignes sans pays ────────────────────────────────────────────────────
--
-- Sans pays, personne ne peut cotiser à la collecte, et un compte ne peut ni
-- créer ni cotiser. La colonne vient du SQL 046 : les lignes antérieures ont
-- pu rester nulles. (La requête échoue si 046 n'est pas joué — voir § 1.)

SELECT 'collectes sans pays' AS quoi, count(*) AS combien
FROM public.tonji_cagnottes WHERE pays IS NULL
UNION ALL
SELECT 'comptes sans pays', count(*) FROM public.users WHERE pays IS NULL;


-- ── 5. Opérateurs dont on ne sait rien faire ───────────────────────────────
--
-- `capacites` à NULL vaut « aucune capacité » dans le code — une exigence
-- oubliée doit valoir non. Un opérateur ACTIF sans capacités décrites ne sait
-- donc ni encaisser, ni décaisser, ni vérifier un numéro.

SELECT operateur, pays, actif,
       CASE WHEN capacites IS NULL
            THEN '*** AUCUNE CAPACITÉ DÉCRITE ***'
            ELSE capacites::text END          AS capacites,
       modification_cagnotte_controlee        AS "modif. contrôlée",
       modification_cagnotte_delai_heures     AS "délai (h)"
FROM public.tonji_project_config
ORDER BY actif DESC, operateur;


-- ── 6. Demandes de modification en cours ───────────────────────────────────
--
-- Tant qu'une demande est « en_attente », le RETRAIT AUTOMATIQUE de la
-- collecte concernée est suspendu : une demande oubliée gèle l'argent. La
-- colonne « échue » signale celle que le planificateur aurait dû appliquer.
-- (La requête échoue si 050 n'est pas joué — voir § 2.)

SELECT m.statut,
       m.champ,
       m.canal,
       c.reference,
       m.valeur_precedente,
       m.valeur,
       m.effectif_le,
       (m.statut = 'en_attente' AND m.effectif_le < now()) AS "échue, non appliquée"
FROM public.tonji_cagnotte_modifications m
LEFT JOIN public.tonji_cagnottes c ON c.id = m.cagnotte_id
ORDER BY m.effectif_le DESC
LIMIT 50;


-- ── 7. Dernier passage des tâches planifiées ───────────────────────────────
--
-- ⚠️ À lire avec prudence tant que le correctif du 2026-12-07 n'est pas
-- déployé : pour une tâche lancée en arrière-plan, la trace est écrite au
-- LANCEMENT et non à la fin. Une tâche tuée en cours de route apparaît en
-- « succes ». 12 des 16 tâches sont dans ce cas, dont deux qui déplacent de
-- l'argent.

SELECT commande,
       statut,
       derniere_execution,
       now() - derniere_execution AS depuis,
       passages,
       echecs,
       message
FROM public.tonji_taches
ORDER BY derniere_execution DESC NULLS LAST;
