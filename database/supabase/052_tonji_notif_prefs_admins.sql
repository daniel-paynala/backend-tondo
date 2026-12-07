-- ============================================================================
-- 052 — Les préférences d'e-mails des administrateurs existent enfin en base
--       (PRODUCTION, préfixe tonji_)
--
-- Le back-office propose depuis le 2026-08-13 un écran « Notifications » dans
-- le profil administrateur : quatre interrupteurs (signalements, problèmes,
-- rapports, autre). `AuthController::notifPrefs()` écrit le résultat dans
-- `admins.notif_prefs`.
--
-- Cette colonne N'A JAMAIS EXISTÉ en base. La migration Laravel a bien été
-- écrite — et elle prévenait elle-même : « en prod (base bootstrappée par
-- SQL), appliquer l'ALTER TABLE équivalent directement si les migrations ne
-- sont pas jouées ». Ça n'a pas été fait, ni en recette ni en production.
--
-- ── Ce que ça cassait ───────────────────────────────────────────────────────
--
-- En LECTURE, rien : l'attribut absent vaut `null`, `notifPrefs()` retombe sur
-- ses valeurs par défaut et tout est considéré comme activé. C'est pour ça que
-- personne ne l'a vu.
--
-- En ÉCRITURE, tout : un administrateur qui touche un de ces interrupteurs
-- déclenche un `UPDATE` sur une colonne inexistante — erreur SQL, réponse 500.
-- Autrement dit le seul mécanisme permettant de choisir qui reçoit quelles
-- alertes était hors service, au moment même où l'on ajoute une alerte de
-- surveillance des flux.
--
-- ── Portée ──────────────────────────────────────────────────────────────────
--
-- Une colonne, nullable, sans valeur par défaut. `null` signifie « tout
-- activé », ce qui est exactement le comportement actuel : AUCUN
-- administrateur ne verra ses notifications changer après ce fichier.
-- Rejouable sans effet.
-- ============================================================================

ALTER TABLE public.tonji_admins
  ADD COLUMN IF NOT EXISTS notif_prefs jsonb;

COMMENT ON COLUMN public.tonji_admins.notif_prefs IS
  'Préférences d''e-mails système, par catégorie : signalements, problemes, rapports, autre. NULL ou clé absente = activé (opt-out). Lue par AdminNotifier avant chaque envoi.';

-- ── Contrôle ───────────────────────────────────────────────────────────────
--
-- Attendu : une ligne, data_type = jsonb, is_nullable = YES.
SELECT column_name, data_type, is_nullable
  FROM information_schema.columns
 WHERE table_schema = 'public'
   AND table_name   = 'tonji_admins'
   AND column_name  = 'notif_prefs';

-- Attendu : tous les administrateurs à NULL, donc tout activé, donc rien de
-- changé pour personne.
SELECT email, actif, notif_prefs
  FROM public.tonji_admins
 ORDER BY email;
