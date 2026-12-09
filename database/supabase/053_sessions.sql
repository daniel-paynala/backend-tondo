-- ============================================================================
-- 053 — La table des sessions existe enfin
--       (PRODUCTION ET RECETTE : cette table n'est PAS préfixée)
--
-- `SESSION_DRIVER=database` est posé dans le `.env` des deux serveurs, et
-- `config('session.table')` vaut `sessions`. Cette table n'a jamais été créée.
-- Aucune migration ne la portait : le projet n'a pas de migration de sessions,
-- et le schéma de production se joue à la main.
--
-- ── Ce que ça casse, et ce que ça ne casse pas ──────────────────────────────
--
-- Rien dans l'application. L'API est sans état : l'authentification passe par
-- des jetons Sanctum, et AUCUNE route applicative n'ouvre de session. C'est
-- pour ça que personne ne l'a vu pendant six mois.
--
-- Ce qui casse, c'est tout ce qui traverse le groupe `web` — en pratique la
-- seule URL racine. `GET /` répond 500, et chaque passage d'un robot ou d'une
-- sonde ajoute une ligne « relation "sessions" does not exist » au journal :
-- 539 lignes accumulées en production depuis le 2026-06-22. Le vrai coût est
-- là, dans le bruit qui noie les erreurs qui comptent.
--
-- ── Pourquoi créer la table plutôt que changer de pilote ────────────────────
--
-- `SESSION_DRIVER=file` corrigerait aussi le symptôme, et sans table. Mais ça
-- demande d'éditer le `.env` de la production, alors qu'un `ALTER`/`CREATE`
-- additif ne touche à rien de ce qui tourne. Entre modifier la configuration
-- d'un serveur vivant et ajouter une table que personne ne lit encore, le
-- second est le geste le plus petit.
--
-- ── Pourquoi un seul fichier, sans jumeau TEST_ ─────────────────────────────
--
-- Toutes les autres tables portent le préfixe du projet (`tonji_` en
-- production, `tondo_` en recette), d'où deux fichiers par changement. Celle-ci
-- n'en porte pas : son nom vient de `config('session.table')`, que Laravel lit
-- tel quel. Le même fichier va donc dans les deux bases.
--
-- ── Un écart assumé avec le gabarit de Laravel ──────────────────────────────
--
-- Le stub du framework déclare `user_id` en `bigint` (`foreignId`). Ici les
-- comptes ont des identifiants UUID : Laravel y écrirait le retour de
-- `getAuthIdentifier()`, donc une chaîne. `bigint` provoquerait une erreur de
-- type le jour où une session serait authentifiée. La colonne est donc en
-- `text`, et sans clé étrangère — une session survit à la suppression du
-- compte, c'est le propre d'un cache.
--
-- Rejouable sans effet.
-- ============================================================================

CREATE TABLE IF NOT EXISTS public.sessions (
  id            text        NOT NULL PRIMARY KEY,
  user_id       text        NULL,
  ip_address    varchar(45) NULL,
  user_agent    text        NULL,
  payload       text        NOT NULL,
  last_activity integer     NOT NULL
);

-- Les deux index du gabarit Laravel. `last_activity` sert au ramassage des
-- sessions expirées, `user_id` à la déconnexion de toutes les sessions d'un
-- compte : sans eux, ces deux opérations balaient la table entière.
CREATE INDEX IF NOT EXISTS sessions_user_id_index       ON public.sessions (user_id);
CREATE INDEX IF NOT EXISTS sessions_last_activity_index ON public.sessions (last_activity);

COMMENT ON TABLE public.sessions IS
  'Sessions Laravel (SESSION_DRIVER=database). Non préfixée : le nom vient de config(session.table). Aucune route applicative ne l''utilise — l''API est sans état (jetons Sanctum) ; elle n''existe que pour le groupe de middleware web.';

-- ── Contrôle ───────────────────────────────────────────────────────────────
--
-- Attendu : 6 lignes, user_id en text et nullable, payload NOT NULL.
SELECT column_name, data_type, is_nullable
  FROM information_schema.columns
 WHERE table_schema = 'public'
   AND table_name   = 'sessions'
 ORDER BY ordinal_position;

-- Attendu : les deux index ci-dessus, plus la clé primaire.
SELECT indexname FROM pg_indexes
 WHERE schemaname = 'public' AND tablename = 'sessions'
 ORDER BY indexname;
