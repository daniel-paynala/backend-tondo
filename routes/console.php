<?php

use App\Console\Commands\CleanReceiptsCommand;
use App\Console\Commands\EtancheiteCommand;
use App\Console\Commands\RapportActiviteCommand;
use App\Console\Commands\SanteCommand;
use App\Console\Commands\SurveillerFluxCommand;
use App\Console\Commands\ResumeQuotidienCommand;
use App\Console\Commands\TontineRappelsCommand;
use App\Console\Commands\TraiterRetraitsTontines;
use App\Console\Commands\AgregerEvenementsCommand;
use App\Console\Commands\AppliquerModificationsCommand;
use App\Console\Commands\TraiterReversementsAutoCagnottes;
use App\Console\Commands\VerifierPaiementsEnAttenteCommand;
use App\Console\Commands\ReconcilierCaisseCommand;
use App\Console\Commands\ReconcilierPayinsCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Retrait automatique des tontines périodiques — 20h heure de Libreville
 * (Africa/Libreville = UTC+1).
 *
 * Prérequis sur le serveur AWS :
 *   crontab -e
 *   * * * * * php /var/www/html/artisan schedule:run >> /dev/null 2>&1
 */
/*
 * Retrait automatique des tontines périodiques — 20h heure de Libreville.
 */
// ─────────────────────────────────────────────────────────────────────────────
// Échéances des cagnottes — chaque jour à 08h00
//
// Recalcule l'échéance de chaque cagnotte ouverte depuis la durée maximale
// réglée dans le back-office, et envoie les rappels (J-30, J-14, J-7, J-3,
// J-1). AVANT le reversement de 18 h : un réglage changé le matin produit
// ainsi les bons rappels le jour même, et la clôture reste au cron qui sait
// déjà déplacer de l'argent.
// ─────────────────────────────────────────────────────────────────────────────
Schedule::command(\App\Console\Commands\EcheancesCagnottesCommand::class)
    ->dailyAt('08:00')
    ->timezone('Africa/Libreville')
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command(TraiterRetraitsTontines::class)
    ->dailyAt('20:00')
    ->timezone('Africa/Libreville')
    ->withoutOverlapping()
    ->runInBackground();

/*
 * Reversements automatiques cotisations ouvertes — 18h heure de Libreville.
 * Modes : date atteinte, montant cible atteint, fréquence libre (N mois),
 * ou reversement systématique quotidien (solde > 0, sans échéance configurée).
 */
// ─────────────────────────────────────────────────────────────────────────────
// Modifications de paramètres échues — toutes les 15 minutes
//
// Applique les demandes dont le délai de 48 h est écoulé. Sans ce passage, une
// demande validée par OTP resterait en attente pour toujours — et avec elle la
// SUSPENSION du retrait automatique de sa collecte, qui doit durer le délai et
// pas davantage.
//
// Quinze minutes, et non une fois par jour : la granularité garantit qu'une
// demande échue est appliquée AVANT le reversement de 18 h ci-dessous, sans
// qu'on ait à écrire un cas particulier pour l'ordre des deux tâches.
// No-op instantané quand rien n'est échu.
// ─────────────────────────────────────────────────────────────────────────────
Schedule::command(AppliquerModificationsCommand::class)
    ->everyFifteenMinutes()
    ->withoutOverlapping();

Schedule::command(TraiterReversementsAutoCagnottes::class)
    ->dailyAt('18:00')
    ->timezone('Africa/Libreville')
    ->withoutOverlapping()
    ->runInBackground();

/*
 * Rappels de cotisation — 09h heure de Libreville.
 * Envoie des notifications aux membres qui n'ont pas cotisé à :
 *   J-5, J-2, J (jour du retrait), J+1 (retard).
 */
Schedule::command(TontineRappelsCommand::class)
    ->dailyAt('09:00')
    ->timezone('Africa/Libreville')
    ->withoutOverlapping()
    ->runInBackground();

/*
 * Vérification des paiements WhatsApp en attente — toutes les 5 secondes.
 * Remplace VerifierPaiementJob (ne nécessite pas de queue worker).
 * No-op instantané si aucun paiement en attente.
 */
Schedule::command(VerifierPaiementsEnAttenteCommand::class)
    ->everyFiveSeconds()
    ->withoutOverlapping();

/*
 * Réconciliation des payin restés 'initie' (confirmations Airtel TARDIVES non
 * captées par le polling app ou par le timeout 3 min du cron WhatsApp) —
 * toutes les 5 min. Crédite les paiements réellement confirmés côté agrégateur.
 * Idempotent (claim atomique + index unique trans_id).
 */
Schedule::command(ReconcilierPayinsCommand::class)
    ->everyFiveMinutes()
    ->withoutOverlapping();

/*
 * Nettoyage des PDFs de receipts/ vieux de plus de 24h — 02h chaque nuit.
 */
Schedule::command(CleanReceiptsCommand::class)
    ->dailyAt('02:00')
    ->timezone('Africa/Libreville')
    ->withoutOverlapping();

/*
 * Résumé quotidien du soir aux créateurs de cagnottes — 20h heure de Libreville.
 * N'envoie qu'aux créateurs dont AU MOINS UNE cagnotte a reçu une cotisation
 * aujourd'hui (« seulement s'il y a eu du mouvement »). Chaque envoi est un
 * template payant (UTILITY) : au plus 1/jour/créateur actif. Ne fait rien tant
 * que services.whatsapp.templates.resume_quotidien n'est pas renseigné.
 */
Schedule::command(ResumeQuotidienCommand::class)
    ->dailyAt('20:00')
    ->timezone('Africa/Libreville')
    ->withoutOverlapping()
    ->runInBackground();

/*
 * Agrégation de la télémétrie produit — 02h, heure creuse.
 *
 * Recalcule une fenêtre de 3 jours plutôt que la seule veille : l'app
 * bufferise et peut être hors ligne, donc des événements d'hier arrivent
 * aujourd'hui. L'écriture étant un UPSERT, repasser est sans effet de bord.
 * Purge dans la foulée les lignes brutes de plus de 90 jours.
 */
Schedule::command(AgregerEvenementsCommand::class)
    ->dailyAt('02:00')
    ->timezone('Africa/Libreville')
    ->withoutOverlapping()
    ->runInBackground();

// ─────────────────────────────────────────────────────────────────────────────
// Sonde de santé — 07:00
//
// N'écrit un courriel aux administrateurs QUE s'il y a quelque chose à dire.
// Un rapport quotidien systématique finit par ne plus être ouvert, et c'est
// le jour où il est rouge qu'on ne le lit pas.
// ─────────────────────────────────────────────────────────────────────────────
Schedule::command(SanteCommand::class, ['--alerter'])
    ->dailyAt('07:00')
    ->timezone('Africa/Libreville')
    ->withoutOverlapping()
    ->runInBackground();

// ─────────────────────────────────────────────────────────────────────────────
// Rapport d'activité — tous les jours à 07h05
//
// Celui-ci part MÊME quand tout va bien, à l'inverse de la sonde ci-dessus.
// Ce n'est pas une alerte mais une mesure : c'est sa régularité qui rend un
// jour anormal visible. Cinq minutes après la santé, pour que les deux
// courriels arrivent ensemble sans se concurrencer sur la même minute.
// ─────────────────────────────────────────────────────────────────────────────
// ─────────────────────────────────────────────────────────────────────────────
// Étanchéité des écosystèmes — chaque jour à 06h50
//
// Les pays partagent un seul `project_id` : la frontière est tenue par du code,
// pas par la structure. Une requête qui l'oublierait laisserait passer en
// silence. Cet audit cherche les traces plutôt que de faire confiance, et
// n'écrit que s'il trouve quelque chose — juste avant la sonde de 07h00, pour
// que les deux arrivent ensemble.
// ─────────────────────────────────────────────────────────────────────────────
Schedule::command(EtancheiteCommand::class, ['--alerter'])
    ->dailyAt('06:50')
    ->timezone('Africa/Libreville')
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command(RapportActiviteCommand::class, ['--envoyer'])
    ->dailyAt('07:05')
    ->timezone('Africa/Libreville')
    ->withoutOverlapping()
    ->runInBackground();

// ─────────────────────────────────────────────────────────────────────────────
// Vidange de la file d'attente — chaque minute
//
// La file est en `database` et AUCUN worker ne tourne : un job mis en file y
// restait indéfiniment, sans la moindre trace d'erreur. Les jobs WhatsApp
// (`EnvoyerRecuJob`, `VerifierPaiementJob`) étaient dans ce cas, et la
// notification d'un paiement marchand l'aurait été aussi.
//
// Vidanger depuis le planificateur plutôt que d'ajouter un service systemd :
// l'instance a déjà son timer, c'est une dépendance de moins à poser sur une
// machine partagée, et la file est courte par nature.
//
// `--stop-when-empty` rend la main dès qu'il n'y a plus rien ; `--max-time`
// garantit de sortir avant la minute suivante ; `withoutOverlapping` empêche
// deux vidanges de se marcher dessus.
// ─────────────────────────────────────────────────────────────────────────────
Schedule::command('queue:work', [
        '--stop-when-empty',
        '--max-time=50',
        '--tries=1',
    ])
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

// ─────────────────────────────────────────────────────────────────────────────
// Réconciliation de la caisse Paynala — chaque jour à 06h40
//
// Repose les lignes de commission manquantes dans `payout_paynala` et
// confronte le registre aux payins. Placée AVANT l'étanchéité (06:50) et la
// sonde de santé (07:00) pour qu'elles lisent une caisse déjà rattrapée.
//
// N'insère que dans `payout_paynala` : aucun UPDATE, aucun DELETE, aucun
// mouvement d'argent possible.
// ─────────────────────────────────────────────────────────────────────────────
Schedule::command(ReconcilierCaisseCommand::class)
    ->dailyAt('06:40')
    ->timezone('Africa/Libreville')
    ->withoutOverlapping()
    ->runInBackground();

// ─────────────────────────────────────────────────────────────────────────────
// Surveillance des flux — chaque jour à 07h10
//
// Après le rapport d'activité (07:05) : on prend connaissance des chiffres du
// jour avant d'être interpellé sur une de ses lignes.
//
// STRICTEMENT en lecture : aucune écriture en base, rien n'est bloqué ni
// suspendu. Elle signale des motifs à examiner, jamais des preuves — chacun a
// une explication honnête au moins aussi probable que l'autre.
// ─────────────────────────────────────────────────────────────────────────────
Schedule::command(SurveillerFluxCommand::class, ['--alerter'])
    ->dailyAt('07:10')
    ->timezone('Africa/Libreville')
    ->withoutOverlapping()
    ->runInBackground();
