-- ============================================================================
-- verif_sessions.sql — LECTURE SEULE
--
-- La table « sessions » a-t-elle bien été créée, et correctement ?
-- À coller dans le SQL Editor de Supabase, PROD comme RECETTE, sans rien
-- changer : cette table n'est pas préfixée, son nom vient de
-- `config('session.table')` que Laravel lit tel quel.
--
-- Écrit le 2026-12-09, après la création du SQL 053 sur les deux bases, pour
-- que le contrôle ne dépende pas de la parole de celui qui a fait la création.
-- Ne lit que des catalogues : aucune écriture, rejouable sans effet.
--
-- Attendu : quatre lignes, toutes à « OK ».
-- ============================================================================
WITH attendu(ordre, controle, attendu) AS (
  VALUES
    (1, 'La table existe',   'presente'),
    (2, 'Les 6 colonnes',    'id:text:NO | user_id:text:YES | ip_address:character varying:YES | user_agent:text:YES | payload:text:NO | last_activity:integer:NO'),
    (3, 'Les 3 index',       'sessions_last_activity_index | sessions_pkey | sessions_user_id_index'),
    (4, 'Le commentaire',    'mentionne SQL 053')
),
constate(ordre, constate) AS (
  SELECT 1, CASE WHEN EXISTS (
             SELECT 1 FROM information_schema.tables
              WHERE table_schema = 'public' AND table_name = 'sessions')
           THEN 'presente' ELSE 'ABSENTE' END

  UNION ALL
  SELECT 2, COALESCE(string_agg(column_name || ':' || data_type || ':' || is_nullable,
                                ' | ' ORDER BY ordinal_position), '(aucune colonne)')
    FROM information_schema.columns
   WHERE table_schema = 'public' AND table_name = 'sessions'

  UNION ALL
  SELECT 3, COALESCE(string_agg(indexname, ' | ' ORDER BY indexname), '(aucun index)')
    FROM pg_indexes
   WHERE schemaname = 'public' AND tablename = 'sessions'

  UNION ALL
  SELECT 4, COALESCE((
             SELECT CASE WHEN COALESCE(obj_description(c.oid), '') LIKE '%SQL 053%'
                         THEN 'mentionne SQL 053'
                         ELSE COALESCE(obj_description(c.oid), '(aucun commentaire)') END
               FROM pg_class c
              WHERE c.relname = 'sessions'
                AND c.relnamespace = 'public'::regnamespace),
           '(table absente)')
)
SELECT a.controle,
       a.attendu,
       c.constate,
       CASE WHEN a.attendu = c.constate THEN 'OK' ELSE 'ECART' END AS verdict
  FROM attendu a
  JOIN constate c USING (ordre)
 ORDER BY a.ordre;

-- ── Et la table sert-elle vraiment ? ───────────────────────────────────────
--
-- Séparée de la requête ci-dessus, qui n'interroge que des catalogues et ne
-- peut donc jamais échouer. Celle-ci lit la table elle-même.
--
-- Une ligne ou plus signifie qu'une session a réellement été écrite : la
-- preuve que le pilote `database` fonctionne, et non pas seulement que la
-- table existe. Zéro n'est pas une anomalie — seules les requêtes qui
-- traversent le groupe de middleware `web` en créent, en pratique l'URL
-- racine. Le compteur retombera à zéro après expiration.
SELECT count(*) AS lignes_de_session FROM public.sessions;
