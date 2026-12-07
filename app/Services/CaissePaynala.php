<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Registre des commissions encaissées par Paynala sur les cotisations.
 *
 * ── Pourquoi ce service existe ───────────────────────────────────────────────
 *
 * La table `payout_paynala` a été créée dès le 003 pour tracer « la commission
 * 2 % que Paynala encaisse sur chaque cotisation ». Elle n'a jamais reçu une
 * seule ligne, parce qu'elle avait été dessinée sur un modèle du flux d'argent
 * qui ne correspond pas à la réalité : ses colonnes `trans_id`,
 * `operateur_id`, `request`, `response` et son statut par défaut `initie`
 * supposent que Tondo passe un APPEL pour déplacer la commission.
 *
 * Cet appel n'existe pas. La documentation officielle de la passerelle est
 * explicite : « Upon successful payment, funds are automatically distributed:
 * Net amount → Merchant's Airtel Money account, Commission → Platform
 * account ». Le partage est fait par la plateforme Paynala, Tondo n'y
 * participe pas — et ne peut même pas l'observer après coup, puisque
 * `payment_status_v2` ne renvoie que requestId, paymentId, status, amount,
 * currency, airtelMoneyId, verificationCode et message. Aucun champ de
 * commission, aucun net.
 *
 * ── Ce qu'on enregistre, alors ───────────────────────────────────────────────
 *
 * Ce que Tondo connaît parfaitement, parce qu'il l'a lui-même calculé et
 * stocké ligne par ligne au moment du paiement :
 *
 *     commission = payin.montant − payin.montant_net − payin.montant_penalite
 *
 * C'est le supplément réellement facturé au cotisant (taux `frais_retrait` de
 * la config, 2 % sur les cagnottes et 0 sur les tontines, plus l'éventuelle
 * surcommission `commission_paynala`). Cette valeur ne dépend NI de l'API
 * Paynala, NI de la configuration courante : elle est figée dans la ligne de
 * payin telle qu'elle a été facturée ce jour-là. Un changement de taux demain
 * ne réécrit pas le passé.
 *
 * ── Idempotence ──────────────────────────────────────────────────────────────
 *
 * Le `trans_id` du registre est `COM-<trans_id du payin>`, et la colonne porte
 * un index UNIQUE. La garde est donc l'index lui-même (`ON CONFLICT DO
 * NOTHING`), jamais un « je lis puis j'écris » — c'est exactement la leçon du
 * double-crédit du 2026-08-31, où une garde non atomique avait laissé passer
 * deux confirmations concurrentes.
 *
 * ── Pourquoi l'écriture est best-effort ──────────────────────────────────────
 *
 * {@see enregistrer()} ne laisse JAMAIS remonter d'exception. Une cotisation
 * est créditée parce que l'argent est réellement arrivé ; faire échouer ce
 * crédit parce qu'une ligne comptable n'a pas pu s'écrire ferait disparaître
 * de l'argent. Le registre est donc rattrapable : c'est
 * `tonji:reconcilier-caisse` qui fait foi, retrouve les lignes manquantes et
 * les pose. Ce même mécanisme sert au rattrapage rétroactif de l'historique.
 *
 * @see \App\Console\Commands\ReconcilierCaisseCommand
 */
class CaissePaynala
{
    /**
     * Préfixe du `trans_id` des lignes de registre.
     *
     * Constant, donc l'unicité du `trans_id` des payins se propage telle quelle
     * au registre. Permet aussi de reconnaître une ligne de registre d'un coup
     * d'œil en back-office.
     */
    public const PREFIXE = 'COM-';

    /**
     * Commission encaissée sur une ligne de payin, en FCFA.
     *
     * La pénalité de retard des tontines est retirée : elle est incluse dans
     * `montant` (cf. `CotisationsController::store()`, `montantTotal =
     * montantBrut + penalite`) mais elle revient à la cagnotte, pas à Paynala.
     *
     * @param  object $payin  Ligne de `payin` (montant, montant_net, montant_penalite).
     * @return int            Commission en FCFA. 0 si rien n'a été facturé, ou
     *                        si `montant_net` est absent (lignes legacy : la
     *                        commission est alors inconnue, pas nulle — on
     *                        refuse de l'inventer).
     */
    public function montantCommission(object $payin): int
    {
        // montant_net absent = ligne antérieure à l'introduction de la colonne.
        // On ne peut pas reconstituer la commission sans elle, et la déduire de
        // `montant` seul supposerait un taux dont on n'a aucun historique.
        if (($payin->montant_net ?? null) === null) {
            return 0;
        }

        $commission = (int) $payin->montant
            - (int) $payin->montant_net
            - (int) ($payin->montant_penalite ?? 0);

        // Une commission négative signalerait une incohérence de données
        // (net > brut). On ne l'écrit pas : la contrainte `montant > 0` de la
        // table la refuserait de toute façon, et la réconciliation la signale.
        return max(0, $commission);
    }

    /**
     * Pose la ligne de registre correspondant à un payin réussi.
     *
     * Ne lève jamais : voir la note « best-effort » de la classe. Appelée
     * depuis l'intérieur de la transaction de crédit, elle doit rester
     * incapable de la faire échouer.
     *
     * @param  object $payin  Ligne de `payin` déjà passée à `succes`.
     * @return bool           true si une ligne a été créée, false si elle
     *                        existait déjà, si la commission est nulle, ou si
     *                        l'écriture a échoué.
     */
    public function enregistrer(object $payin): bool
    {
        try {
            $commission = $this->montantCommission($payin);

            // Rien à encaisser : tontine (taux 0), ligne legacy sans net, ou
            // cotisation sans supplément. La table interdit `montant = 0`
            // (`check (montant > 0)`), donc il n'y a pas de ligne à zéro à
            // écrire — l'absence de ligne EST l'information.
            if ($commission <= 0) {
                return false;
            }

            // `insertOrIgnore` → `ON CONFLICT DO NOTHING` : c'est l'index
            // UNIQUE sur `trans_id` qui arbitre, pas une lecture préalable.
            // Deux confirmations concurrentes du même payin produisent donc
            // une seule ligne, sans verrou et sans condition de course.
            $pose = DB::table(project_table('payout_paynala'))->insertOrIgnore([
                'id'            => (string) Str::uuid(),
                'project_id'    => $payin->project_id,
                'cagnotte_id'   => $payin->cagnotte_id,
                'trans_id'      => self::PREFIXE . $payin->trans_id,

                // Pas d'identifiant opérateur : aucun mouvement n'est envoyé à
                // Airtel pour cette commission. Elle est retenue par la
                // plateforme Paynala au moment où le payin aboutit.
                'operateur_id'  => null,

                'montant'       => $commission,

                // `succes` et non `initie` : la commission est acquise à
                // l'instant où le payin réussit. Il n'y a pas d'état
                // intermédiaire, puisqu'il n'y a pas d'appel à attendre.
                'statut'        => 'succes',

                // Le détail du calcul, figé. C'est ce qui rend la ligne
                // auditable des années plus tard, même si les taux ont changé
                // entre-temps : on n'a pas à savoir quelle était la config du
                // jour, elle est ici.
                'request'       => json_encode([
                    'origine'          => 'payin',
                    'payin_trans_id'   => $payin->trans_id,
                    'montant_brut'     => (int) $payin->montant,
                    'montant_net'      => (int) $payin->montant_net,
                    'montant_penalite' => (int) ($payin->montant_penalite ?? 0),
                    'canal'            => $payin->canal ?? null,
                ]),
                'response'      => null,

                'date_creation' => now(),
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);

            return $pose > 0;
        } catch (\Throwable $e) {
            // On trace et on rend la main. `tonji:reconcilier-caisse`
            // retrouvera ce payin sans ligne de registre et la posera.
            Log::error('[caisse] ligne de registre non écrite — sera rattrapée par la réconciliation', [
                'trans_id' => $payin->trans_id ?? null,
                'erreur'   => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Pose la ligne de registre à partir du seul `trans_id` d'un payin.
     *
     * Confort pour les appelants qui n'ont pas l'objet complet sous la main
     * (le contrôleur mobile ne garde que `$transId` après son claim atomique).
     * Relit la ligne et délègue. Ne lève jamais, pour la même raison.
     */
    public function enregistrerDepuisTransId(string $transId): bool
    {
        try {
            $payin = DB::table(project_table('payin'))
                ->where('trans_id', $transId)
                ->first();

            return $payin ? $this->enregistrer($payin) : false;
        } catch (\Throwable $e) {
            Log::error('[caisse] relecture du payin impossible', [
                'trans_id' => $transId,
                'erreur'   => $e->getMessage(),
            ]);

            return false;
        }
    }
}
