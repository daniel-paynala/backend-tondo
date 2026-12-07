-- ============================================================================
-- 051 — La durée de vie d'une cagnotte devient CONTRAIGNANTE
--       (PRODUCTION, préfixe tonji_)
--
-- Le 049 avait posé le réglage, et il disait lui-même : « NULL = AUCUNE
-- limite, et c'est le défaut ». C'était le bon choix ce jour-là — poser une
-- colonne ne devait fermer aucune cagnotte tant que personne n'avait décidé
-- d'une durée.
--
-- Ce n'est plus tenable. On a écrit à Airtel que la durée maximale de six mois
-- est OBLIGATOIRE. Or aujourd'hui trois chemins la contournent :
--
--   1. la colonne accepte NULL, et le back-office invite explicitement à vider
--      le champ (« Laissez le champ vide pour ne poser aucune limite ») ;
--   2. le plafond accepté est de 3650 jours — dix ans ;
--   3. la valeur 0 est falsy en PHP, donc « 0 » vaut « pas de limite » ; l'API
--      s'en protège par un `min:7`, mais une écriture SQL directe passe.
--
-- Un réglage qu'on peut vider n'est pas une obligation, c'est une option. Ce
-- fichier fait porter la contrainte À LA BASE, pour qu'elle tienne même si un
-- jour quelqu'un écrit directement en SQL ou qu'une validation applicative est
-- oubliée dans un refactor.
--
-- ── Ce que ça NE change PAS ────────────────────────────────────────────────
--
-- La durée reste GLISSANTE et reste réglable depuis le back-office, entre 7 et
-- 180 jours. On ne fige pas six mois : on interdit de dépasser six mois.
--
-- Les tontines ne sont toujours pas concernées (`EcheanceCagnotte` ne regarde
-- que les cagnottes ouvertes). C'est une question encore ouverte vis-à-vis
-- d'Airtel, et ce fichier ne la tranche pas.
--
-- ── ORDRE DES OPÉRATIONS, ET POURQUOI ──────────────────────────────────────
--
-- Le `UPDATE` vient AVANT les contraintes, impérativement. Une contrainte
-- posée sur une table qui la viole déjà échoue et laisse le fichier à
-- mi-chemin. On normalise d'abord, on verrouille ensuite.
--
-- Le `DEFAULT` vient avant le `SET NOT NULL` pour la même raison : une
-- insertion concurrente sans valeur, entre les deux, serait refusée.
--
-- Rejouable : les trois étapes sont idempotentes.
-- ============================================================================

-- ── 1. Normaliser l'existant ───────────────────────────────────────────────
--
-- Toute ligne sans durée, à zéro, trop courte pour que les rappels se
-- déroulent, ou au-delà de six mois, est ramenée à 180 jours.
--
-- Conséquence assumée : une cagnotte plus vieille que 180 jours se verra poser
-- une échéance. Elle ne ferme PAS le soir même — le 049 lui accorde trente
-- jours de grâce, le temps que la série de rappels se déroule.
UPDATE public.tonji_project_config
   SET duree_max_cagnotte_jours = 180,
       updated_at               = now()
 WHERE duree_max_cagnotte_jours IS NULL
    OR duree_max_cagnotte_jours < 7
    OR duree_max_cagnotte_jours > 180;

-- ── 2. Un défaut, pour que l'absence de choix vaille six mois ──────────────
--
-- C'est le cœur du changement : ne rien dire ne veut plus dire « pas de
-- limite », ça veut dire six mois.
ALTER TABLE public.tonji_project_config
  ALTER COLUMN duree_max_cagnotte_jours SET DEFAULT 180;

ALTER TABLE public.tonji_project_config
  ALTER COLUMN duree_max_cagnotte_jours SET NOT NULL;

-- ── 3. Les bornes, portées par la base ─────────────────────────────────────
--
-- Plancher à 7 jours : en deçà, les cinq rappels (J-30, J-14, J-7, J-3, J-1)
-- n'ont pas le temps de se dérouler et l'organisateur verrait sa cagnotte
-- fermer presque sans préavis.
--
-- Plafond à 180 jours : c'est l'engagement pris auprès d'Airtel. Il était à
-- 3650 — dix ans — ce qui en faisait un garde-fou contre la faute de frappe,
-- pas une limite.
DO $$
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM pg_constraint
     WHERE conname = 'tonji_project_config_duree_max_bornes'
  ) THEN
    ALTER TABLE public.tonji_project_config
      ADD CONSTRAINT tonji_project_config_duree_max_bornes
      CHECK (duree_max_cagnotte_jours BETWEEN 7 AND 180);
  END IF;
END
$$;

COMMENT ON COLUMN public.tonji_project_config.duree_max_cagnotte_jours IS
  'Durée de vie maximale d''une cagnotte ouverte, en jours, comptés depuis la création. Obligatoire depuis le 051 : NOT NULL, défaut 180, bornée à [7, 180]. Le plafond de 180 est un engagement pris auprès d''Airtel, pas un réglage de confort. Ne concerne pas les tontines.';

-- ── Contrôle ───────────────────────────────────────────────────────────────
--
-- Attendu : toutes les lignes entre 7 et 180, aucune NULL.
SELECT project_id,
       duree_max_cagnotte_jours
  FROM public.tonji_project_config
 ORDER BY project_id;

-- Attendu : is_nullable = NO, column_default = 180.
SELECT column_name, is_nullable, column_default
  FROM information_schema.columns
 WHERE table_schema = 'public'
   AND table_name   = 'tonji_project_config'
   AND column_name  = 'duree_max_cagnotte_jours';

-- Attendu : une ligne, la contrainte de bornes.
SELECT conname, pg_get_constraintdef(oid)
  FROM pg_constraint
 WHERE conname = 'tonji_project_config_duree_max_bornes';
