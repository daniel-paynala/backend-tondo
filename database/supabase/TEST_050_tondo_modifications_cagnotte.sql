-- ============================================================================
-- 050 — Modification d'un paramètre de cagnotte : OTP, puis délai avant effet
--       (TEST, préfixe tondo_)
--
-- ── Ce que ça ouvre, et pourquoi c'est un amendement à RÈGLE 3 ──────────────
--
-- RÈGLE 3 disait : « numéro de retrait immuable une fois la cagnotte créée et
-- active ». L'intention était anti-fraude, mais l'immuabilité créait un piège
-- sans issue, déjà documenté dans `VerificationNumeroRetrait` :
--
--     « un numéro sans compte Airtel Money actif s'y gravait définitivement,
--       et le reversement échouait des semaines plus tard, sans recours »
--
-- Le seul recours était une intervention administrateur à la main, non tracée.
-- Un changement encadré est donc PLUS sûr que l'immuabilité : il laisse une
-- trace, il exige une preuve, et il se rétracte.
--
-- **Daniel a tranché le 2026-12-07** : la modification d'un paramètre de
-- cagnotte exige un OTP sur le numéro de l'organisateur, et le nouveau numéro
-- ne prend effet qu'après un délai pendant lequel l'organisateur peut annuler.
--
-- ── Pendant le délai, le retrait AUTOMATIQUE est suspendu ───────────────────
--
-- Décision explicite de Daniel, et c'est le cœur du dispositif. Laisser le
-- cron de 18 h verser pendant qu'une annulation est encore possible créerait
-- un mouvement irréversible au pire moment : vers l'ancien numéro que
-- l'organisateur veut quitter, ou vers le nouveau avant que le délai l'ait
-- validé. Rien ne bouge tant que le gérant peut revenir en arrière.
--
-- Le retrait automatique, lui, ne demande JAMAIS d'OTP : il verse sur le
-- numéro de retrait, sans humain dans la boucle. Une élévation
-- d'authentification n'y aurait personne à élever.
--
-- ── Un seul champ autorisé pour le moment ───────────────────────────────────
--
-- `champ` est contraint à `numero_retrait`. C'est volontairement étroit —
-- « uniquement pour le moment », dixit Daniel. Élargir demande de toucher la
-- contrainte CHECK : un ralentisseur délibéré, pour qu'aucun paramètre ne
-- devienne modifiable par inadvertance.
--
-- Idempotent : rejouable sans dommage.
-- ============================================================================

-- ── 1. Le drapeau, et le délai ──────────────────────────────────────────────
--
-- Le contrôle part ÉTEINT. Jouer ce fichier et déployer le code ne change rien
-- au comportement : la bascule est un geste séparé, conscient, et réversible.
ALTER TABLE public.tondo_project_config
  ADD COLUMN IF NOT EXISTS modification_cagnotte_controlee boolean,
  ADD COLUMN IF NOT EXISTS modification_cagnotte_delai_heures smallint;

COMMENT ON COLUMN public.tondo_project_config.modification_cagnotte_controlee IS
  'Modification encadrée des paramètres de cagnotte (OTP organisateur + délai avant effet + retrait auto suspendu). NULL ou false = éteint, aucune modification possible, comportement d''avant inchangé.';

COMMENT ON COLUMN public.tondo_project_config.modification_cagnotte_delai_heures IS
  'Heures entre la demande validée par OTP et son entrée en vigueur. NULL = valeur du code (48). Une limite qu''on ne peut pas changer est une impasse.';

-- ── 2. Les demandes en cours ────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS public.tondo_cagnotte_modifications (
  id                uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  project_id        uuid NOT NULL,

  -- La collecte dont un paramètre change.
  cagnotte_id       uuid NOT NULL,

  -- Qui a demandé. Le gérant, en principe — mais on l'écrit plutôt que de le
  -- déduire de la collecte : le jour où un administrateur agira pour un
  -- organisateur bloqué, le dossier dira lequel des deux a signé.
  demande_par       uuid NOT NULL,

  -- Le paramètre visé. Contraint plus bas à 'numero_retrait'.
  champ             text NOT NULL,

  -- La valeur demandée, et celle qu'elle remplace. Garder l'ancienne permet de
  -- reconstituer un dossier et de revenir en arrière sans deviner.
  valeur            text NOT NULL,
  valeur_precedente text,

  -- À partir de quand la valeur demandée s'applique.
  effectif_le       timestamptz NOT NULL,

  -- 'en_attente' | 'appliquee' | 'annulee'
  statut            text NOT NULL DEFAULT 'en_attente',

  -- Canal de la demande ('app', 'web', 'whatsapp') : une fraude qui passe
  -- toujours par le même canal se voit.
  canal             text,

  -- Quand le statut a quitté 'en_attente'.
  statut_le         timestamptz,

  date_creation     timestamptz NOT NULL DEFAULT now(),
  created_at        timestamptz NOT NULL DEFAULT now(),
  updated_at        timestamptz NOT NULL DEFAULT now()
);

COMMENT ON TABLE public.tondo_cagnotte_modifications IS
  'Modifications de paramètres de cagnotte en attente de leur délai. Une ligne en_attente suspend le retrait automatique de sa collecte.';

-- Un seul champ ouvert pour l'instant. Élargir est un geste conscient.
ALTER TABLE public.tondo_cagnotte_modifications
  DROP CONSTRAINT IF EXISTS tondo_cagnotte_modifications_champ;
ALTER TABLE public.tondo_cagnotte_modifications
  ADD CONSTRAINT tondo_cagnotte_modifications_champ
  CHECK (champ IN ('numero_retrait'));

ALTER TABLE public.tondo_cagnotte_modifications
  DROP CONSTRAINT IF EXISTS tondo_cagnotte_modifications_statut;
ALTER TABLE public.tondo_cagnotte_modifications
  ADD CONSTRAINT tondo_cagnotte_modifications_statut
  CHECK (statut IN ('en_attente', 'appliquee', 'annulee'));

-- Une valeur vide n'est pas une modification : ce serait effacer le numéro de
-- retrait, donc rendre la collecte inencaissable sans que rien ne le dise.
ALTER TABLE public.tondo_cagnotte_modifications
  DROP CONSTRAINT IF EXISTS tondo_cagnotte_modifications_valeur_non_vide;
ALTER TABLE public.tondo_cagnotte_modifications
  ADD CONSTRAINT tondo_cagnotte_modifications_valeur_non_vide
  CHECK (length(btrim(valeur)) > 0);

-- ── 3. La garde d'idempotence ───────────────────────────────────────────────
--
-- Une seule demande vivante par (collecte, champ). L'unicité est tenue par un
-- INDEX, pas par une lecture préalable : deux appels concurrents — l'app qui
-- réessaie, le bot et l'app en même temps — créeraient sinon deux demandes, et
-- la seconde repousserait en silence l'échéance de la première. C'est
-- exactement la leçon de la double-cotisation du 2026-08-31.
CREATE UNIQUE INDEX IF NOT EXISTS tondo_cagnotte_modifications_vivante_unique
  ON public.tondo_cagnotte_modifications (cagnotte_id, champ)
  WHERE statut = 'en_attente';

-- Lecture du cron de reversement automatique, à chaque passage : « cette
-- collecte a-t-elle une modification en cours ? ». Si oui, elle passe son tour.
CREATE INDEX IF NOT EXISTS tondo_cagnotte_modifications_cagnotte_idx
  ON public.tondo_cagnotte_modifications (cagnotte_id)
  WHERE statut = 'en_attente';

-- Lecture du cron qui applique les demandes échues.
CREATE INDEX IF NOT EXISTS tondo_cagnotte_modifications_echues_idx
  ON public.tondo_cagnotte_modifications (effectif_le)
  WHERE statut = 'en_attente';

DROP TRIGGER IF EXISTS trg_tondo_cagnotte_modifications_updated_at
  ON public.tondo_cagnotte_modifications;
CREATE TRIGGER trg_tondo_cagnotte_modifications_updated_at
  BEFORE UPDATE ON public.tondo_cagnotte_modifications
  FOR EACH ROW EXECUTE FUNCTION public.set_updated_at();

GRANT SELECT, INSERT, UPDATE, DELETE
  ON public.tondo_cagnotte_modifications TO service_role;

-- ── Contrôle ────────────────────────────────────────────────────────────────
-- Doit rendre 0 et 0 : table vide, et aucun projet contrôlé (drapeau éteint).
SELECT
  (SELECT count(*) FROM public.tondo_cagnotte_modifications) AS demandes,
  (SELECT count(*) FROM public.tondo_project_config
    WHERE modification_cagnotte_controlee IS TRUE)           AS projets_controles;
