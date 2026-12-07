<?php

namespace App\Console\Commands;

use App\Services\CaissePaynala;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Réconciliation de la caisse Paynala : le registre des commissions.
 *
 * ── Ce que cette commande fait, et ce qu'elle ne peut pas faire ──────────────
 *
 * L'engagement pris auprès d'Airtel parle de « rapprocher chaque jour le solde
 * du wallet d'opérations avec la somme des soldes des cagnottes ». La première
 * moitié n'est PAS réalisable : la passerelle Paynala n'expose aucun endpoint
 * de solde (quatre routes au total, aucune de consultation de wallet), donc
 * Tondo n'a aucun moyen de lire le solde réel. Prétendre le rapprocher serait
 * un mensonge dans un dossier de conformité.
 *
 * Ce qui est réalisable, et que cette commande fait réellement :
 *
 *  1. RATTRAPER — toute cotisation réussie doit avoir sa ligne de commission
 *     dans `payout_paynala`. L'écriture en ligne est best-effort (cf.
 *     {@see CaissePaynala}) ; c'est ici qu'on repose ce qui manque. Au premier
 *     passage, cela remplit rétroactivement tout l'historique.
 *
 *  2. CONFRONTER — la somme du registre doit égaler la somme des commissions
 *     recalculées depuis les payins. Un écart signale une ligne écrite à la
 *     main, une ligne modifiée, ou un payin retourné à `echec` après coup.
 *
 *  3. SIGNALER — les lignes de registre orphelines (dont le payin n'est plus
 *     en succès) et les payins legacy sans `montant_net`, dont la commission
 *     est inconnue et qu'on refuse d'inventer.
 *
 * ── Pourquoi c'est sûr de la planifier ───────────────────────────────────────
 *
 * La commande n'écrit QUE dans `payout_paynala`, et uniquement en insertion.
 * Elle ne touche ni aux payins, ni aux cagnottes, ni aux soldes : aucun
 * `UPDATE`, aucun `DELETE`, nulle part. Le pire qu'un bug puisse produire est
 * une ligne comptable en trop, visible et supprimable — jamais un mouvement
 * d'argent. `--dry-run` permet de tout inspecter sans rien écrire.
 */
class ReconcilierCaisseCommand extends Command
{
    protected $signature = 'tonji:reconcilier-caisse
                            {--dry-run : N\'écrit rien, affiche seulement ce qui serait posé}';

    protected $description = 'Rattrape et contrôle le registre des commissions Paynala (payout_paynala).';

    /** Taille des lots de lecture, pour ne pas charger tout l'historique en mémoire. */
    private const LOT = 500;

    public function handle(CaissePaynala $caisse): int
    {
        $sec = (bool) $this->option('dry-run');

        if ($sec) {
            $this->warn('Mode --dry-run : aucune écriture.');
        }

        // ── 1. Rattrapage ────────────────────────────────────────────────────
        //
        // On ne retient que les payins en succès ET pourvus d'un montant net :
        // sans lui, la commission n'est pas calculable (cf. montantCommission).
        $poses     = 0;  // Lignes de registre créées pendant ce passage.
        $aPoser    = 0;  // Lignes qui manquaient (= $poses hors --dry-run).
        $sansNet   = 0;  // Payins legacy : commission inconnue.
        $sansFrais = 0;  // Cotisations sans supplément (tontines, taux à 0).

        DB::table(project_table('payin'))
            ->where('statut', 'succes')
            ->orderBy('id')
            ->chunk(self::LOT, function ($payins) use ($caisse, $sec, &$poses, &$aPoser, &$sansNet, &$sansFrais) {
                // Les lignes de registre déjà présentes pour ce lot, en une
                // seule requête : on évite une lecture par payin.
                $attendus = [];
                foreach ($payins as $p) {
                    $attendus[] = CaissePaynala::PREFIXE . $p->trans_id;
                }

                $existants = DB::table(project_table('payout_paynala'))
                    ->whereIn('trans_id', $attendus)
                    ->pluck('trans_id')
                    ->flip();

                foreach ($payins as $payin) {
                    if (($payin->montant_net ?? null) === null) {
                        $sansNet++;
                        continue;
                    }

                    if ($caisse->montantCommission($payin) <= 0) {
                        $sansFrais++;
                        continue;
                    }

                    // Déjà au registre : rien à faire. Ce test n'est PAS la
                    // garde d'unicité — celle-ci reste l'index UNIQUE côté
                    // base, dans enregistrer(). Il sert seulement à ne pas
                    // tenter des milliers d'insertions inutiles.
                    if ($existants->has(CaissePaynala::PREFIXE . $payin->trans_id)) {
                        continue;
                    }

                    $aPoser++;

                    if (! $sec && $caisse->enregistrer($payin)) {
                        $poses++;
                    }
                }
            });

        // ── 2. Confrontation registre ↔ payins ───────────────────────────────
        //
        // Deux chemins indépendants vers le même nombre : si l'un dérive de
        // l'autre, c'est qu'une ligne a été écrite ou modifiée hors de ce code.
        $totalRegistre = (int) DB::table(project_table('payout_paynala'))
            ->where('statut', 'succes')
            ->sum('montant');

        $totalAttendu = 0;
        DB::table(project_table('payin'))
            ->where('statut', 'succes')
            ->whereNotNull('montant_net')
            ->orderBy('id')
            ->chunk(self::LOT, function ($payins) use ($caisse, &$totalAttendu) {
                foreach ($payins as $payin) {
                    $totalAttendu += $caisse->montantCommission($payin);
                }
            });

        $ecart = $totalRegistre - $totalAttendu;

        // ── 3. Lignes orphelines ─────────────────────────────────────────────
        //
        // Une ligne de registre dont le payin n'est plus en succès : le
        // paiement a été retourné ou corrigé après coup, et la commission ne
        // devrait plus être acquise. On ne supprime pas — cette commande
        // n'efface rien — on signale pour qu'un humain tranche.
        $orphelines = [];
        DB::table(project_table('payout_paynala'))
            ->where('statut', 'succes')
            ->orderBy('id')
            ->chunk(self::LOT, function ($lignes) use (&$orphelines) {
                $transPayins = [];
                foreach ($lignes as $l) {
                    // Retire le préfixe pour retrouver le payin d'origine.
                    $transPayins[] = substr($l->trans_id, strlen(CaissePaynala::PREFIXE));
                }

                $enSucces = DB::table(project_table('payin'))
                    ->whereIn('trans_id', $transPayins)
                    ->where('statut', 'succes')
                    ->pluck('trans_id')
                    ->flip();

                foreach ($lignes as $l) {
                    $origine = substr($l->trans_id, strlen(CaissePaynala::PREFIXE));
                    if (! $enSucces->has($origine)) {
                        $orphelines[] = $l->trans_id;
                    }
                }
            });

        // ── Restitution ──────────────────────────────────────────────────────
        $this->line('');
        $this->info('Registre des commissions Paynala');
        $this->table(
            ['Indicateur', 'Valeur'],
            [
                ['Lignes manquantes trouvées',     $aPoser],
                ['Lignes posées',                  $sec ? '— (dry-run)' : $poses],
                ['Total au registre (FCFA)',       number_format($totalRegistre, 0, ',', ' ')],
                ['Total recalculé payins (FCFA)',  number_format($totalAttendu, 0, ',', ' ')],
                ['Écart (FCFA)',                   number_format($ecart, 0, ',', ' ')],
                ['Payins legacy sans montant_net', $sansNet],
                ['Cotisations sans supplément',    $sansFrais],
                ['Lignes orphelines',              count($orphelines)],
            ]
        );

        // Hors dry-run, le rattrapage vient d'avoir lieu : un écart résiduel
        // n'est donc plus imputable à des lignes manquantes. C'est le seul cas
        // qui mérite une alerte.
        $anomalie = (! $sec && $ecart !== 0) || count($orphelines) > 0;

        if ($anomalie) {
            Log::warning('[caisse] réconciliation : anomalie détectée', [
                'ecart'            => $ecart,
                'total_registre'   => $totalRegistre,
                'total_attendu'    => $totalAttendu,
                'orphelines'       => array_slice($orphelines, 0, 20),
                'orphelines_total' => count($orphelines),
            ]);

            $this->error('Anomalie détectée — voir les logs.');

            if ($orphelines !== []) {
                $this->line('Orphelines (20 premières) : ' . implode(', ', array_slice($orphelines, 0, 20)));
            }

            return self::FAILURE;
        }

        if ($sec) {
            // Ne pas annoncer une caisse cohérente alors que l'écart affiché
            // juste au-dessus ne l'est pas : en dry-run il est normal, parce
            // que le rattrapage n'a pas eu lieu. Le dire plutôt que de
            // laisser croire que tout est en ordre.
            $this->info($aPoser > 0
                ? "{$aPoser} ligne(s) seraient posées — relancer sans --dry-run."
                : 'Rien à rattraper.');

            return self::SUCCESS;
        }

        $this->info('Caisse cohérente.');

        return self::SUCCESS;
    }
}
