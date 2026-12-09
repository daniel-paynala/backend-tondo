<?php

namespace App\Console\Commands;

use App\Models\TondoCagnotte;
use App\Contracts\PushNotifier;
use App\Services\ReversementService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Déclenche les reversements automatiques des cotisations ouvertes.
 *
 * Planification : quotidienne à 18h00 (Africa/Libreville) dans routes/console.php.
 *
 * Quatre modes de déclenchement (priorité décroissante) :
 *  1. Date limite atteinte    — date_fin <= aujourd'hui
 *  2. Montant cible atteint   — montant_collecte >= montant_cible
 *  3. Fréquence libre         — reversement_auto_frequence_mois : tous les N mois
 *     depuis la dernière opération réussie (ou depuis la création si aucune).
 *  4. Systématique quotidien  — pas d'échéance configurée (ni date_fin, ni
 *     montant_cible, ni fréquence_mois) : si solde > 0, on reverse tout en fin
 *     de journée et la cagnotte reste active.
 *
 * Après succès :
 *  - Mode date / montant → cagnotte clôturée automatiquement (statut = cloturee).
 *  - Mode libre / quotidien → cagnotte reste active ; le prochain cycle reprend.
 *
 * En cas d'échec Paynala : log critique + mail admins, solde non restauré
 * (même politique que TraiterRetraitsTontines).
 */
class TraiterReversementsAutoCagnottes extends Command
{
    protected $signature   = 'cotisations:reversements-auto {--dry-run : Simule sans effectuer de transfert ni modifier la base}';
    protected $description = 'Déclenche les reversements automatiques des cotisations ouvertes.';

    /**
     * Point d'entrée de la commande.
     *
     * Sélectionne les cagnottes ouvertes éligibles et déclenche le reversement
     * selon le mode déterminé par `determinerMode()`.
     *
     * @param  PaynalaPaymentService $paynala Service de décaissement Mobile Money.
     * @param  PushNotifier      $notif   Service de notifications push.
     * @return int                            Code de retour (self::SUCCESS).
     */
    public function handle(
        ReversementService $reversements,
        PushNotifier       $notif,
    ): int {
        // Environnement de test : aucun transfert réel. On s'arrête avant de
        // parcourir les cagnottes, plutôt que de créer un payout en échec par
        // cagnotte éligible.
        if (\App\Services\PaynalaPaymentService::operationsReellesBloquees()) {
            $this->warn('Transferts réels bloqués sur l\'environnement de test (PAYNALA_OPERATIONS_REELLES).');
            return self::SUCCESS;
        }

        $isDryRun = (bool) $this->option('dry-run');
        // Heure locale Gabon pour éviter un décalage de date lié à UTC.
        $today    = now()->timezone('Africa/Libreville')->toDateString();

        $this->info("[{$today}] Reversements auto cotisations" . ($isDryRun ? ' (dry-run)' : '') . ' …');

        // Critères d'éligibilité : cagnotte ouverte, auto-reversement activé,
        // solde positif, et numéro de retrait renseigné.
        $cagnottes = self::eligibles($today)->get();

        $this->line("  {$cagnottes->count()} cotisation(s) éligible(s) trouvée(s).");

        $traites = 0;
        $ignores = 0;

        $sorties = app(\App\Services\SortiesAutorisees::class);

        foreach ($cagnottes as $cagnotte) {
            $mode = $this->determinerMode($cagnotte, $today);

            if (! $mode) {
                $ignores++;
                continue;
            }

            // Verrou des sorties — décidé par Daniel le 2026-10-06 : si le
            // transfert est verrouillé, le reversement automatique l'est
            // aussi. Un verrou que le cron de 18 h contournerait ne
            // verrouillerait rien : il suffirait d'attendre la nuit.
            //
            // Contrepartie assumée : l'argent reste dans la collecte tant que
            // le verrou tient. D'où un AVERTISSEMENT et non une ligne
            // d'information — un solde immobilisé doit se voir dans les
            // journaux, sinon personne ne saura pourquoi rien n'est parti.
            // La lecture du verrou est isolée PAR COLLECTE. Sans ce filet, une
            // colonne manquante — le SQL 036 pas encore joué — ferait lever
            // dès la première collecte et tuerait la passe entière : plus
            // aucun reversement pour personne, cette nuit-là et les suivantes.
            //
            // En cas d'échec de lecture, on saute CETTE collecte et on
            // continue. Refuser une sortie à tort se rattrape le lendemain ;
            // la laisser passer alors qu'un verrou existe peut-être, non.
            try {
                $autorise = $sorties->pour($cagnotte->id, $cagnotte->project_id)['transfert'];
            } catch (\Throwable $e) {
                $this->error("  → [{$cagnotte->reference}] verrou illisible — reversement suspendu.");
                Log::error('[reversements-auto] verrou illisible, collecte sautée', [
                    'cagnotte' => $cagnotte->reference,
                    'erreur'   => $e->getMessage(),
                ]);
                $ignores++;
                continue;
            }

            if (! $autorise) {
                $this->warn("  → [{$cagnotte->reference}] transfert verrouillé — reversement suspendu.");
                Log::warning('[reversements-auto] collecte verrouillée, reversement suspendu', [
                    'cagnotte'  => $cagnotte->reference,
                    'montant'   => (int) $cagnotte->montant_collecte,
                ]);
                $ignores++;
                continue;
            }

            $this->line("  → [{$cagnotte->reference}] « {$cagnotte->titre} » — mode : {$mode}");

            if ($isDryRun) {
                $this->info('    [dry-run] Reversement non effectué.');
                $traites++;
                continue;
            }

            // ── Une collecte qui échoue ne doit pas emporter les autres ──────
            //
            // Sans ce filet, une exception venue du décaissement — une phase
            // qui lève, un type inattendu, une colonne absente — arrêtait la
            // passe ENTIÈRE. Toutes les collectes suivantes restaient
            // impayées ce soir-là, et les suivants tant que la cause durait,
            // sans que rien ne distingue cela d'une nuit sans reversement.
            try {
                $ok = $this->traiter($cagnotte, $mode, $reversements, $notif);
            } catch (\Throwable $e) {
                $this->error("  → [{$cagnotte->reference}] échec inattendu — collecte sautée.");
                Log::critical('[reversements-auto] exception sur une collecte, passe poursuivie', [
                    'cagnotte' => $cagnotte->reference,
                    'erreur'   => $e->getMessage(),
                    'fichier'  => $e->getFile() . ':' . $e->getLine(),
                ]);
                $ignores++;
                continue;
            }

            if ($ok) {
                $traites++;
            } else {
                $ignores++;
            }
        }

        $this->info("Terminé — {$traites} reversement(s) effectué(s), {$ignores} ignoré(s).");

        return self::SUCCESS;
    }

    // ── Logique de déclenchement ──────────────────────────────────────────────

    /**
     * Retourne le mode de déclenchement applicable pour une cagnotte, ou null si
     * aucune condition n'est remplie aujourd'hui.
     *
     * Priorité décroissante :
     *  1. 'date'          — date_fin atteinte ou dépassée.
     *  2. 'montant_cible' — solde >= montant_cible.
     *  3. 'libre'         — N mois écoulés depuis le dernier reversement réussi.
     *  4. 'quotidien'     — aucune échéance configurée : reverse le solde chaque jour.
     *
     * @param  TondoCagnotte $cagnotte Cagnotte à évaluer.
     * @param  string        $today   Date du jour au format 'Y-m-d' (Africa/Libreville).
     * @return string|null            Mode de déclenchement ou null si pas encore le moment.
     */
    /**
     * Les cagnottes que ce cron doit examiner ce jour-là.
     *
     * Extraite pour être tenue par un test : c'est une requête sur le chemin
     * de l'argent, et ses deux branches ne se valent pas.
     *
     * La seconde est la raison d'être de cette méthode. Les filtres
     * « reversement automatique demandé » et « solde positif » écartaient une
     * cagnotte arrivée à échéance dont le gérant avait coupé le reversement,
     * ou dont le solde était vide : elle serait restée ouverte indéfiniment,
     * ce que la durée maximale est précisément censée empêcher.
     */
    public static function eligibles(string $today): \Illuminate\Database\Eloquent\Builder
    {
        return TondoCagnotte::where('type', 'cagnotte_ouverte')
            ->whereIn('statut', ['active', 'en_cours'])
            ->whereNotNull('numero_retrait')
            // ── Suspension pendant une modification de paramètre ─────────────
            //
            // Décision de Daniel (2026-12-07) : tant qu'une modification est en
            // attente de son délai, ce cron PASSE SON TOUR sur cette collecte.
            // Verser pendant que l'organisateur peut encore annuler créerait un
            // mouvement irréversible au pire moment — vers l'ancien numéro
            // qu'il veut quitter, ou vers le nouveau avant que le délai l'ait
            // validé.
            //
            // La clause vaut AUSSI pour la branche échéance ci-dessous, qui
            // « ferme dans tous les cas » : une clôture déplace de l'argent,
            // elle est donc concernée au même titre. La collecte se fermera au
            // passage suivant, une fois la modification appliquée ou annulée —
            // un retard de 48 h sur une clôture est acceptable, un virement
            // vers un numéro contesté ne l'est pas.
            //
            // Sous-requête plutôt qu'un filtre en PHP : le planificateur passe
            // sur tout le parc, et poser la question collecte par collecte
            // ferait une requête par ligne.
            //
            // ⚠️ La clause n'est posée QUE si la table existe. Le code part
            // toujours avant le schéma — en production le SQL se joue à la
            // main — donc il existe une fenêtre où cette table n'est pas
            // encore là. Sans ce contrôle, un parcours tout neuf et éteint par
            // défaut ferait échouer CE cron à chaque passage, et plus personne
            // ne serait reversé automatiquement : la fonctionnalité absente
            // casserait le chemin de l'argent de tout le monde.
            //
            // L'écarter n'affaiblit rien. Sans table, aucune demande ne peut
            // exister : « aucune modification en attente » est alors vrai par
            // construction, et la clause est exactement redondante.
            //
            // Une question au catalogue par passage, et le cron passe une fois
            // par jour : le coût ne se mesure pas.
            ->when(
                Schema::hasTable(project_table('cagnotte_modifications')),
                fn ($r) => $r->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))
                      ->from(project_table('cagnotte_modifications').' as m')
                      ->whereColumn('m.cagnotte_id', project_table('cagnottes').'.id')
                      ->where('m.statut', 'en_attente');
                }),
            )
            ->where(function ($q) use ($today) {
                // Le cas habituel.
                $q->where(function ($w) {
                    $w->where('reversement_auto', true)
                      ->where('montant_collecte', '>', 0);
                })
                // L'échéance ferme dans tous les cas.
                ->orWhere(function ($w) use ($today) {
                    $w->whereNotNull('date_echeance')
                      ->whereDate('date_echeance', '<=', $today);
                });
            });
    }

    private function determinerMode(TondoCagnotte $cagnotte, string $today): ?string
    {
        // Priorité 1 : date limite atteinte ou dépassée.
        //
        // La date qui fait foi est la plus PROCHE entre celle que
        // l'organisateur s'est donnée et l'échéance dérivée de la durée
        // maximale réglée dans le back-office (voir EcheanceCagnotte). La
        // durée plafonne, elle ne prolonge jamais : trois semaines choisies
        // restent trois semaines, même si le réglage autorise un an.
        $echeance = app(\App\Services\EcheanceCagnotte::class)->effective($cagnotte);

        if ($echeance !== null && $echeance <= $today) {
            return 'date';
        }

        // Priorité 2 : montant cible atteint ou dépassé (collecte suffisante).
        if ($cagnotte->montant_cible && (int) $cagnotte->montant_collecte >= (int) $cagnotte->montant_cible) {
            return 'montant_cible';
        }

        // Priorité 3 : fréquence libre (tous les N mois depuis le dernier payout réussi).
        if ($cagnotte->reversement_auto_frequence_mois) {
            // Récupérer la date du dernier reversement réussi pour calculer le suivant.
            $dernierPayout = DB::table(project_table('payout'))
                ->where('cagnotte_id', $cagnotte->id)
                ->where('statut', 'succes')
                ->max('date_creation');

            // Si jamais de reversement, on part de la date de création de la cagnotte.
            $reference = $dernierPayout
                ? Carbon::parse($dernierPayout)->timezone('Africa/Libreville')
                : $cagnotte->date_creation->timezone('Africa/Libreville');

            $prochainDeclenchement = $reference->copy()
                ->addMonths((int) $cagnotte->reversement_auto_frequence_mois);

            if ($prochainDeclenchement->toDateString() <= $today) {
                return 'libre';
            }
        }

        // Priorité 4 : pas d'échéance configurée → reverse quotidiennement si solde > 0.
        if (! $cagnotte->date_fin && ! $cagnotte->montant_cible && ! $cagnotte->reversement_auto_frequence_mois) {
            return 'quotidien';
        }

        return null;
    }

    // ── Exécution du reversement ──────────────────────────────────────────────

    /**
     * Exécute le reversement pour une cagnotte éligible en trois phases atomiques.
     *
     * Phase 1 — Réservation (transaction DB avec row-lock) :
     *   Vérifie le solde et insère la ligne payout + décrémente montant_collecte.
     *
     * Phase 2 — Appel Paynala :
     *   Envoie le virement Mobile Money. En cas d'échec, marque le payout 'echec'
     *   et alerte les admins. Le solde n'est PAS restauré automatiquement.
     *
     * Phase 3 — Confirmation (transaction DB) :
     *   Met le payout à 'succes' et clôture la cagnotte si le mode le demande.
     *
     * @param  TondoCagnotte         $cagnotte Cagnotte à reverser.
     * @param  string                $mode     Mode déterminé par determinerMode().
     * @param  PaynalaPaymentService $paynala  Service de décaissement.
     * @param  PushNotifier      $notif    Service de notifications push.
     * @return bool                            True si le reversement a réussi, false sinon.
     */
    private function traiter(
        TondoCagnotte      $cagnotte,
        string             $mode,
        ReversementService $reversements,
        PushNotifier       $notif,
    ): bool {
        $montant = (int) $cagnotte->montant_collecte;

        // Échéance atteinte sans un franc à rapatrier.
        //
        // La cagnotte doit quand même se fermer : c'est sa DURÉE qui expire,
        // pas sa collecte. Passer par le décaissement pour zéro créerait un
        // payout vide et, au refus de Paynala, une alerte administrateur pour
        // un incident qui n'existe pas.
        if ($montant <= 0) {
            // Même garde : le solde lu au début de la passe peut être périmé.
            // Sans la condition, un crédit arrivé entre-temps serait enfermé
            // dans une collecte clôturée que plus aucun cron ne reprend.
            $ferme = DB::table(project_table('cagnottes'))
                ->where('id', $cagnotte->id)
                ->where('montant_collecte', '<=', 0)
                ->update(['statut' => 'cloturee', 'updated_at' => now()]);

            if ($ferme === 0) {
                $this->warn('    Un crédit est arrivé pendant la passe — clôture reportée.');

                return false;
            }

            $this->line('    Échéance atteinte, solde nul — clôturée sans transfert.');

            return true;
        }

        // Le décaissement lui-même vit dans ReversementService, partagé avec la
        // suppression de compte : réservation sous row-lock, appel Paynala, puis
        // restauration du solde si le refus est explicite. Cette méthode ne garde
        // que l'habillage propre au cron — sortie console, alerte, notification.
        //
        // Modes 'libre' et 'quotidien' : la cagnotte continue de collecter, on ne
        // la clôture pas. Les autres modes (date limite, montant cible) la ferment.
        $res = $reversements->reverserSolde(
            cagnotte:     $cagnotte,
            source:       'cron_reversement_auto',
            // Préfixe de trans_id : désigne l'origine du transfert dans le grand
            // livre (payout). Les lignes antérieures au 2026-09-17 portent TONDOAUTO.
            cleTrans: 'payout_auto',
            cloturer:     ! in_array($mode, ['libre', 'quotidien'], true),
            trace:        ['mode' => $mode],
        );

        if (! $res['ok']) {
            $this->error("    {$res['erreur']}");

            // Alerte seulement si un payout a réellement été créé : une réservation
            // qui n'a pas abouti n'a pas d'identifiant à instruire.
            if ($res['payout_id'] !== null) {
                $this->envoyerAlertePaynalaKo(
                    $cagnotte,
                    $res['payout_id'],
                    (string) $res['trans_id'],
                    $res['montant'],
                    (string) $cagnotte->numero_retrait,
                    (string) $res['idempotency_key'],
                    (string) $res['erreur'],
                );
            }

            return false;
        }

        // ── Notification gérant ───────────────────────────────────────────────
        $montantFmt = number_format($montant, 0, ',', ' ');
        $corps = in_array($mode, ['libre', 'quotidien'])
            ? "{$montantFmt} FCFA transférés sur « {$cagnotte->titre} »."
            : "{$montantFmt} FCFA transférés — cotisation « {$cagnotte->titre} » clôturée.";

        $notif->notifyOne(
            userId:  $cagnotte->user_id,
            titleFr: 'Transfert automatique effectué',
            bodyFr:  $corps,
            data:    [
                'type'       => 'reversement_auto',
                'cagnotte_id' => $cagnotte->id,
                'reference'  => $cagnotte->reference,
            ],
        );

        $this->info("    ✓ {$montantFmt} FCFA versés → {$cagnotte->numero_retrait}" . ($mode !== 'libre' ? ' (clôturée)' : ''));

        return true;
    }

    // ── Alerte email ──────────────────────────────────────────────────────────

    /**
     * Envoie un mail d'alerte critique aux admins quand l'appel Paynala échoue.
     *
     * IMPORTANT : l'état du solde dépend de la nature de l'échec. Refus explicite
     * de Paynala → le solde a été RESTAURÉ, l'argent n'est pas parti. Timeout ou
     * réseau → l'issue est inconnue, le solde reste amputé et un admin doit
     * vérifier côté Paynala avant toute action corrective. Le message d'erreur
     * transmis ici précise lequel des deux cas s'est produit.
     *
     * @param  TondoCagnotte $cagnotte        Cagnotte concernée.
     * @param  string        $payoutId        UUID de la ligne tondo_payout créée.
     * @param  string        $transId         Identifiant interne de la transaction.
     * @param  int           $montant         Montant du virement tenté (FCFA).
     * @param  string        $numeroE164      Numéro E.164 du bénéficiaire.
     * @param  string        $idempotencyKey  Clé d'idempotence envoyée à Paynala.
     * @param  string        $errorMessage    Message d'erreur retourné par Paynala.
     */
    private function envoyerAlertePaynalaKo(
        TondoCagnotte $cagnotte,
        string $payoutId,
        string $transId,
        int    $montant,
        string $numeroE164,
        string $idempotencyKey,
        string $errorMessage,
    ): void {
        try {
            // ── Par Mailgun en direct, plus par la façade Mail ───────────────
            //
            // `MAIL_MAILER=log` en production écrivait cette alerte dans
            // `storage/logs/laravel.log` au lieu de l'envoyer : 22 courriels
            // avalés entre juin et août 2026, dont celui-ci. Voir
            // {@see \App\Services\Mail\AlertesArgent}.
            //
            // La liste des destinataires disparaît d'ici : le service
            // interroge les administrateurs actifs ET respecte leurs
            // préférences de notification, ce que ce bloc ne faisait pas.
            app(\App\Services\Mail\AlertesArgent::class)->decaissementEchoue(
                projectId:          (string) $cagnotte->project_id,
                cagnotteReference:  (string) $cagnotte->reference,
                payoutId:           $payoutId,
                transId:            $transId,
                montant:            $montant,
                numeroBeneficiaire: $numeroE164,
                idempotencyKey:     $idempotencyKey,
                errorMessage:       $errorMessage,
            );
        } catch (\Throwable $e) {
            Log::error('[reversements-auto] Impossible d\'envoyer l\'alerte de décaissement', [
                'mail_error' => $e->getMessage(),
            ]);
        }
    }
}
