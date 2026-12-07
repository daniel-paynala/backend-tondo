<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\TondoCagnotte;
use App\Support\CollecteGuard;
use App\Support\FraisCalculator;
use App\Support\PlafondResolver;
use App\Contracts\PushNotifier;
use App\Services\CaissePaynala;
use App\Services\OperateurDetectorService;
use App\Services\PaynalaPaymentService;
use App\Services\TondoConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Support\Registre;

/**
 * Cotisations entrantes (payin).
 *
 * Flux selon l'opérateur du payeur :
 *  – Airtel  → appel Paynala API, statut initial = `initie`,
 *              cagnotte créditée après confirmation via `GET /cotisations/{trans_id}/status`.
 *  – Autres  → mock immédiat (statut `succes`), à remplacer quand Moov etc. sont intégrés.
 *
 * Frais 2 % à la charge du cotisant (RÈGLE 4-bis).
 * request_id Paynala : alphanumérique uniquement (pas de tiret — contrainte API).
 */
class CotisationsController extends Controller
{
    public function __construct(
        private readonly PaynalaPaymentService    $paynala,
        private readonly OperateurDetectorService $detector,
    ) {}

    /**
     * Lit le taux de commission Paynala depuis la config projet.
     * Ne jamais hardcoder ce taux — il peut évoluer sans déploiement.
     *
     * @param string $projectId UUID du projet Tondo
     * @return float Taux décimal (ex : 0.02 pour 2 %)
     */
    private function commissionPaynala(string $projectId): float
    {
        $config = app(TondoConfigService::class)->getOperatorConfig($projectId);
        return (float) $config['commission_paynala'];
    }

    /**
     * Plafond TOTAL de collecte d'une cagnotte selon le type de compte du gérant.
     * Association → plafond de l'organisation (défaut = plafond association config).
     * Particulier (ou type inconnu) → plafond particulier config.
     */
    /**
     * Garde de collecte : renvoie un message de blocage, ou null si la
     * cotisation est autorisée.
     *  – Cagnotte PUBLIQUE : doit être `approuvee` par la modération (une
     *    publique en attente/rejetée/suspendue ne collecte pas, même via lien).
     *  – Association gérante : son dossier doit être `approuve` (bloque
     *    en_attente / rejete / suspendu → la suspension coupe la collecte).
     *  – Particulier / cagnotte privée : jamais bloqué ici.
     */
    /**
     * Taux de frais de retrait applicable (décimal), lu dans la matrice config
     * croisant le type de cotisation (cagnotte/tontine) et le type de compte du
     * gérant (particulier/association). 0 par défaut = aucun frais de retrait.
     */
    private function fraisRetraitRate(mixed $cagnotte, array $config): float
    {
        $matrice        = $config['frais_retrait'] ?? [];
        $typeCotisation = $cagnotte->type === 'tontine_periodique' ? 'tontine' : 'cagnotte';
        $gerant         = \App\Models\TondoUser::find($cagnotte->user_id);
        $typeUser       = ($gerant && $gerant->type_compte === 'association') ? 'association' : 'particulier';

        return FraisCalculator::tauxRetrait($matrice, $typeCotisation, $typeUser);
    }

    /**
     * POST /api/mobile/cotisations
     * Body : {
     *   cagnotte_reference: string,  // 4-5 chiffres
     *   montant: int,                // FCFA, montant net que touche la cagnotte
     *   indicatif_payeur?: string,   // override du numéro de l'user authentifié
     *   numero_payeur?: string,
     * }
     *
     * Réponse immédiate :
     *  – operateur Airtel : statut = `initie` → mobile doit poller /status
     *  – autres            : statut = `succes` (mock)
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cagnotte_reference' => ['required', 'string', 'regex:/^\d{6}$/'],
            'montant'            => ['required', 'integer', 'min:100', 'max:500000'],
            'indicatif_payeur'   => ['nullable', 'string', 'regex:/^\+?\d{1,4}$/'],
            'numero_payeur'      => ['nullable', 'string', 'regex:/^\d{6,12}$/'],
            // Canal d'origine (app par défaut ; 'web' pour tondo-web qui tape le
            // même endpoint). Le bot et l'USSD passent par d'autres entrées.
            'canal'              => ['nullable', 'in:app,web'],
            // Commentaire libre du cotisant (facultatif) : préciser une
            // particularité du don, ou signaler qu'il cotise pour quelqu'un
            // d'autre. Purement descriptif, jamais utilisé dans un calcul.
            'commentaire'        => ['nullable', 'string', 'max:140'],
        ]);

        $user = $request->user();

        // Canal traçable de la cotisation (défaut 'app' si le client ne l'envoie pas).
        $canal = $data['canal'] ?? 'app';

        // Commentaire normalisé : une saisie vide vaut « pas de commentaire ».
        $commentaire = trim((string) ($data['commentaire'] ?? '')) ?: null;

        $cagnotte = TondoCagnotte::where('project_id', $user->project_id)
            ->where('reference', $data['cagnotte_reference'])
            ->first();

        if (! $cagnotte) {
            throw ValidationException::withMessages([
                'cagnotte_reference' => 'Cagnotte introuvable.',
            ]);
        }

        $statutsValides = ['active', 'en_cours'];
        if (! in_array($cagnotte->statut, $statutsValides)) {
            throw ValidationException::withMessages([
                'cagnotte_reference' => 'Cagnotte clôturée — cotisation impossible.',
            ]);
        }

        // Garde de collecte (sécurité) : cagnotte publique VALIDÉE par la
        // modération + association gérante APPROUVÉE (bloque une asso en attente,
        // rejetée ou suspendue). Ne dépend pas du gate client.
        // Le COTISANT lui-même : un compte suspendu ne cotise plus nulle part,
        // pas même chez quelqu'un d'autre. Contrôlé avant la collecte, parce
        // que la raison le concerne lui et non la cagnotte qu'il visait.
        if ($raison = app(\App\Services\CompteSuspendu::class)->refus($user)) {
            throw ValidationException::withMessages(['cagnotte_reference' => $raison]);
        }

        if ($raison = app(\App\Services\CollecteAutorisee::class)->refus($cagnotte, $user)) {
            throw ValidationException::withMessages(['cagnotte_reference' => $raison]);
        }

        // ── Plafond total de collecte (selon le type de cagnotte) ────────────
        // Chargé une fois ici, réutilisé pour la commission plus bas.
        $config  = app(TondoConfigService::class)->getOperatorConfig($user->project_id);
        $plafonds = app(\App\Services\PlafondCollecte::class);
        if ($refus = $plafonds->refus($cagnotte, (int) $data['montant'], $config)) {
            throw ValidationException::withMessages(['montant' => $refus]);
        }

        // Contrôle double cotisation (tontine uniquement) :
        // un membre ne peut cotiser qu'une fois par cycle.
        // statut_paiement = 'paye' indique que le cycle courant est déjà réglé.
        if ($cagnotte->type === 'tontine_periodique') {
            // ── Le montant d'une tontine n'est pas libre ──────────────────────
            //
            // Il n'était contrôlé QUE sur le canal USSD. Ici, seul `min:100`
            // s'appliquait : un membre d'une tontine à 50 000 pouvait verser
            // 100 FCFA et passer `paye`. Le cron verse ensuite au bénéficiaire
            // dès que « tout le monde a payé » — les autres finançaient donc
            // celui qui avait sous-payé.
            //
            // Égalité STRICTE, comme l'USSD : un montant supérieur n'est pas
            // plus acceptable, il fausserait la part de chacun dans le tour.
            $attendu = (int) ($cagnotte->montant_par_cycle ?? 0);

            if ($attendu > 0 && (int) $data['montant'] !== $attendu) {
                throw ValidationException::withMessages([
                    'montant' => "Cette tontine impose exactement "
                        . number_format($attendu, 0, ',', ' ') . ' FCFA par cotisation.',
                ]);
            }

            $dejaPayeCycle = DB::table(project_table('participants'))
                ->where('cagnotte_id', $cagnotte->id)
                ->where('user_id', $user->id)
                ->where('statut_paiement', 'paye')
                ->exists();

            if ($dejaPayeCycle) {
                return response()->json([
                    'message'  => 'Vous avez déjà cotisé pour ce cycle.',
                    'statut'   => 'deja_paye',
                ], 422);
            }
        }

        // Numéro qui paie (E.164). Par défaut celui de l'user authentifié.
        $numeroPayeurE164 = $user->numero;
        if (! empty($data['indicatif_payeur']) && ! empty($data['numero_payeur'])) {
            $numeroPayeurE164 = '+' . ltrim($data['indicatif_payeur'], '+') . ltrim($data['numero_payeur'], '0');
        }

        $montantNet = $data['montant'];

        // Pénalité de retard pour les tontines : calculée avant les frais.
        // Les frais (2 % + Airtel) s'appliquent uniquement sur montantNet.
        // La pénalité s'ajoute telle quelle au montant total final (sans frais).
        $penalite = 0;
        if ($cagnotte->type === 'tontine_periodique') {
            $cyclesCompletes = (int) DB::table(project_table('payout'))
                ->where('cagnotte_id', $cagnotte->id)
                ->where('statut', 'succes')
                ->count();
            $penalite = app(\App\Services\TontineService::class)->calculerPenalite($cagnotte, $cyclesCompletes);
        }

        // Détecte l'opérateur depuis le numéro E.164 du payeur.
        $operateurInfo = $this->detector->detect($user->project_id, $numeroPayeurE164);
        $isAirtel      = $operateurInfo && $operateurInfo['operateur'] === 'airtel';

        // Frais de retrait CONFIGURABLES (matrice cotisation × user ; 0 par défaut) —
        // à la charge du cotisant quand > 0. Commission Paynala toujours appliquée.
        $fraisRetraitRate = $this->fraisRetraitRate($cagnotte, $config);
        $totalAEnvoyer    = FraisCalculator::totalAEnvoyer($montantNet, $fraisRetraitRate);

        if ($isAirtel) {
            $commission  = (float) $config['commission_paynala'];  // $config déjà chargé (plafond)
            $montantBrut = FraisCalculator::montantBrut($totalAEnvoyer, $commission);
        } else {
            $commission  = $this->commissionPaynala($user->project_id);
            $montantBrut = (int) round($totalAEnvoyer * (1 + $commission));
        }
        $frais = $montantBrut - $montantNet;

        // Montant total débité = (base + frais) + pénalité
        $montantTotal = $montantBrut + $penalite;

        if ($isAirtel) {
            return $this->storeAirtel(
                user: $user,
                cagnotte: $cagnotte,
                numeroPayeurE164: $numeroPayeurE164,
                operateurIndicatif: $operateurInfo['indicatif'],
                montantNet: $montantNet,
                frais: $frais,
                montantBrut: $montantTotal,
                penalite: $penalite,
                canal: $canal,
                commentaire: $commentaire,
            );
        }

        return $this->storeMock(
            user: $user,
            cagnotte: $cagnotte,
            numeroPayeur: $numeroPayeurE164,
            montantNet: $montantNet,
            frais: $frais,
            montantBrut: $montantTotal,
            penalite: $penalite,
            canal: $canal,
            commentaire: $commentaire,
        );
    }

    /**
     * GET /api/mobile/cotisations/{trans_id}/status
     *
     * Pour les paiements Airtel en cours (`statut = initie`), interroge l'API
     * Paynala et met à jour la DB si le statut a changé (SUCCESS → crédite la
     * cagnotte, FAILED → marque echec). Idempotent : si déjà `succes`/`echec`,
     * retourne l'état courant sans appel réseau.
     */
    public function status(Request $request, string $transId): JsonResponse
    {
        $user = $request->user();

        $payin = DB::table(project_table('payin'))
            ->where('trans_id', $transId)
            ->where('project_id', $user->project_id)
            ->first();

        if (! $payin) {
            return response()->json(['message' => 'Transaction introuvable.'], 404);
        }

        // Déjà finalisé — pas d'appel réseau.
        if (in_array($payin->statut, ['succes', 'echec'])) {
            return response()->json([
                'trans_id' => $transId,
                'statut'   => $payin->statut,
            ]);
        }

        // Interroge l'API Paynala.
        try {
            $statusData = $this->paynala->checkStatus($transId);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $apiStatus = strtoupper($statusData['status'] ?? 'PENDING');

        if ($apiStatus === 'SUCCESS') {
            $requestMeta = json_decode($payin->request, true) ?? [];
            $commission  = $this->commissionPaynala($payin->project_id);
            $netAmount   = $requestMeta['montant_net'] ?? (int) round($payin->montant / (1 + $commission));

            try {
                DB::transaction(function () use ($payin, $statusData, $netAmount) {
                    // 1) CLAIM ATOMIQUE : seule la requête qui fait réellement passer
                    //    le payin de 'initie' → 'succes' a le droit de créditer. Un
                    //    2e appel concurrent (polling multiple) obtient 0 ligne
                    //    affectée et sort SANS re-créditer → anti double-cotisation.
                    $claimed = DB::table(project_table('payin'))
                        ->where('trans_id', $payin->trans_id)
                        ->where('statut', 'initie')
                        ->update([
                            'statut'     => 'succes',
                            'response'   => json_encode($statusData),
                            'updated_at' => now(),
                        ]);
                    if ($claimed === 0) {
                        return; // déjà crédité par un autre déclencheur
                    }

                    // 2) Met à jour le membre.
                    $participant = DB::table(project_table('participants'))
                        ->where('cagnotte_id', $payin->cagnotte_id)
                        ->where('user_id', $payin->user_id)
                        ->first();

                    if ($participant) {
                        DB::table(project_table('participants'))
                            ->where('id', $participant->id)
                            ->update([
                                'statut_paiement'      => 'paye',
                                'montant_paye'         => DB::raw('montant_paye + ' . $netAmount),
                                'date_dernier_paiement' => now(),
                            ]);
                    }

                    // 3) Enregistre le paiement (audit fonctionnel).
                    DB::table(project_table('paiements'))->insert([
                        'id'             => (string) Str::uuid(),
                        'project_id'     => $payin->project_id,
                        'cagnotte_id'    => $payin->cagnotte_id,
                        'participant_id' => $participant?->id,
                        'user_id'        => $payin->user_id,
                        'canal'          => $payin->canal ?? 'app',
                        // Commentaire saisi à l'initiation, porté par le payin.
                        'commentaire'    => $payin->commentaire ?? null,
                        'trans_id'       => $payin->trans_id,
                        'montant'        => $netAmount,
                        'date'           => now(),
                        'created_at'     => now(),
                    ]);

                    // 4) Crédite la cagnotte.
                    DB::table(project_table('cagnottes'))
                        ->where('id', $payin->cagnotte_id)
                        ->update([
                            // Le cumul monte avec le solde, dans le MÊME ordre SQL :
                            // deux instructions séparées dériveraient sous les
                            // confirmations concurrentes — le terrain exact du
                            // double-crédit du 2026-08-31.
                            'montant_collecte'  => DB::raw('montant_collecte + ' . $netAmount),
                            'cumul_cotisations' => DB::raw('cumul_cotisations + ' . $netAmount),
                            'updated_at'        => now(),
                        ]);

                    // Registre de caisse : la part Paynala sur cette cotisation.
                    // Best-effort, dans la transaction mais incapable de la faire
                    // échouer — l'argent est arrivé, une ligne comptable absente
                    // ne doit pas annuler le crédit. `tonji:reconcilier-caisse`
                    // repose ce qui manque.
                    app(CaissePaynala::class)->enregistrer($payin);
                });
            } catch (\Throwable $e) {
                return response()->json(['message' => 'Erreur lors de la mise à jour du paiement.', 'error' => $e->getMessage()], 500);
            }

            $this->envoyerNotifsSucces(
                payeurId:    $payin->user_id,
                cagnotteId:  $payin->cagnotte_id,
                montantNet:  $netAmount,
            );

            return response()->json(['trans_id' => $transId, 'statut' => 'succes']);
        }

        if ($apiStatus === 'FAILED') {
            // Un paiement JEUNE et « introuvable » n'est pas un échec : il peut
            // ne pas être encore indexé chez l'opérateur. L'écran interroge ce
            // statut à la seconde près, donc ce cas est fréquent — et `echec`
            // est définitif, la réconciliation ne reprenant que les `initie`.
            if (! empty($statusData['introuvable'])
                && $payin->date_creation
                && \Carbon\Carbon::parse($payin->date_creation)->gt(now()->subMinutes(15))) {
                return response()->json([
                    'trans_id' => $transId,
                    'statut'   => 'initie',
                    'message'  => 'Paiement en cours de vérification.',
                ]);
            }

            // `WHERE statut='initie'` : sans cette garde, un échec arrivé en
            // retard écrasait un succès écrit entre-temps par un autre chemin.
            DB::table(project_table('payin'))
                ->where('trans_id', $transId)
                ->where('statut', 'initie')
                ->update([
                    'statut'     => 'echec',
                    'response'   => json_encode($statusData),
                    'updated_at' => now(),
                ]);

            $message = $statusData['message'] ?? 'Paiement refusé ou expiré.';

            return response()->json([
                'trans_id' => $transId,
                'statut'   => 'echec',
                'message'  => $message,
            ]);
        }

        // Toujours PENDING.
        return response()->json(['trans_id' => $transId, 'statut' => 'initie']);
    }

    // ─────────────────────────────────────────────────────────────────

    /**
     * Flux Airtel : appel Paynala → membre créé en `en_attente`, cagnotte
     * non encore créditée. La confirmation arrive via `status()`.
     */
    private function storeAirtel(
        mixed  $user,
        mixed  $cagnotte,
        string $numeroPayeurE164,
        string $operateurIndicatif,
        int    $montantNet,
        int    $frais,
        int    $montantBrut,
        int    $penalite = 0,
        string $canal = 'app',
        ?string $commentaire = null,
    ): JsonResponse {
        // request_id alphanumérique uniquement (contrainte API Paynala — pas de tirets).
        $transId = Registre::nouvelleReference('payin');

        // Numéro local Airtel (9 chiffres : 074XXXXXX).
        $phoneE164      = ltrim($numeroPayeurE164, '+');
        $localSansZero  = substr($phoneE164, strlen($operateurIndicatif));
        $phoneAirtel    = '0' . $localSansZero;

        // ── La trace AVANT l'appel, et c'est tout l'enjeu ────────────────────
        //
        // L'ordre était inverse : on poussait la notification Airtel, puis on
        // écrivait la ligne `payin`. Entre les deux, tout échec laissait un
        // client DÉBITÉ sans aucune trace en base — et `tonji:reconcilier-payins`
        // ne balaie que les payins `initie`, donc sans ligne il ne pouvait rien
        // rattraper. L'argent disparaissait sans alerte.
        //
        // Il suffisait d'un double appui : le deuxième passage avait déjà poussé
        // sa notification quand son insertion de participant violait l'index
        // unique, ce qui annulait toute la transaction.
        //
        // Désormais la ligne existe d'abord, en `initie`. Si l'appel échoue
        // ensuite, elle reste `initie` : la réconciliation interrogera le statut
        // et tranchera — crédit si le client a confirmé, `echec` sinon.
        $idPayin = (string) Str::uuid();

        try {
            DB::transaction(function () use (
                $user, $cagnotte, $numeroPayeurE164, $idPayin,
                $transId, $montantNet, $montantBrut, $frais, $phoneAirtel, $penalite, $canal,
                $commentaire
            ) {
                // 1) Membre (placeholder en_attente).
                $participant = DB::table(project_table('participants'))
                    ->where('cagnotte_id', $cagnotte->id)
                    ->where('user_id', $user->id)
                    ->first();

                $isNew = ! $participant;

                if ($isNew) {
                    $participantId = (string) Str::uuid();
                    DB::table(project_table('participants'))->insert([
                        'id'                   => $participantId,
                        'project_id'           => $cagnotte->project_id,
                        'cagnotte_id'          => $cagnotte->id,
                        'user_id'              => $user->id,
                        'nom'                  => $user->nom,
                        'prenom'               => $user->prenom,
                        'numero_masque'        => $this->maskPhone($user->numero),
                        'statut_paiement'      => 'en_attente',
                        'montant_paye'         => 0,
                        'date_dernier_paiement' => null,
                        'created_at'           => now(),
                    ]);

                    $incrMembres = $cagnotte->type === 'cagnotte_ouverte'
                        ? ['nombre_participants' => DB::raw('nombre_participants + 1')]
                        : [];
                    DB::table(project_table('cagnottes'))
                        ->where('id', $cagnotte->id)
                        ->update(array_merge(
                            $incrMembres,
                            ['nombre_inscrits' => DB::raw('nombre_inscrits + 1')],
                        ));
                }
                // Membre déjà inscrit : on ne change pas son statut_paiement
                // (il peut être 'paye' d'un cycle précédent). La mise à jour se fera
                // dans status() à la confirmation Airtel.

                // 2) Trace payin (statut initie — cagnotte pas encore créditée).
                DB::table(project_table('payin'))->insert([
                    'id'            => $idPayin,
                    'project_id'    => $cagnotte->project_id,
                    'cagnotte_id'   => $cagnotte->id,
                    'user_id'       => $user->id,
                    'trans_id'      => $transId,
                    // Renseigné APRÈS l'appel : à cet instant il n'existe pas encore.
                    'operateur_id'  => null,
                    'numero_tel'    => $numeroPayeurE164,
                    'canal'            => $canal,
                    // Recopié sur la ligne `paiements` à la confirmation Airtel
                    // (status() ou réconciliation) : sans ça il serait perdu.
                    'commentaire'      => $commentaire,
                    'montant'          => $montantBrut,
                    'montant_net'      => $montantNet,
                    'montant_penalite' => $penalite,
                    'statut'           => 'initie',
                    'request'          => json_encode([
                        'request_id'         => $transId,
                        'amount'             => $montantBrut,
                        'montant_net'        => $montantNet,
                        'montant_penalite'   => $penalite,
                        'phone'              => $phoneAirtel,
                        'is_new_membre' => $isNew,
                        'cagnotte_type'      => $cagnotte->type,
                    ]),
                    'response'      => null,
                    'date_creation' => now(),
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ]);
            });
        } catch (\Throwable $e) {
            // Rien n'est parti : la transaction a échoué AVANT tout appel, donc
            // aucun client n'est débité. On refuse franchement.
            return response()->json(['message' => 'Erreur lors de l\'enregistrement du paiement.', 'error' => $e->getMessage()], 500);
        }

        // ── L'appel, la trace étant posée ────────────────────────────────────
        //
        // `Throwable` et non `RuntimeException` : une coupure réseau lève une
        // `ConnectionException`, qui n'hérite PAS de `RuntimeException` et
        // passait donc à travers l'ancien filet. Or c'est précisément le cas où
        // la demande peut avoir atteint Airtel malgré le délai dépassé.
        try {
            $paymentData = $this->paynala->createPayment(
                requestId: $transId,
                amount:    $montantBrut,
                phone:     $phoneAirtel,
                firstName: $user->prenom ?? '',
                lastName:  $user->nom    ?? '',
            );
        } catch (\Throwable $e) {
            // La ligne reste `initie` : la réconciliation interrogera le statut
            // et trouvera le paiement si le client a confirmé malgré l'erreur.
            Log::error('[cotisation] appel de paiement en échec, payin laissé en initie', [
                'trans_id' => $transId,
                'erreur'   => $e->getMessage(),
            ]);

            return response()->json([
                'message'  => 'Le paiement n\'a pas pu être lancé. Si vous avez reçu une '
                    . 'demande de confirmation, ne la validez pas.',
                'trans_id' => $transId,
            ], 502);
        }

        // La trace est complétée avec ce que l'opérateur a rendu.
        DB::table(project_table('payin'))->where('id', $idPayin)->update([
            'operateur_id' => $paymentData['paymentId'] ?? null,
            'response'     => json_encode($paymentData),
            'updated_at'   => now(),
        ]);

        return response()->json([
            'trans_id'        => $transId,
            'statut'          => 'initie',
            'montant_net'     => $montantNet,
            'frais'           => $frais,
            'penalite'        => $penalite,
            'montant_brut'    => $montantBrut,
            'message'         => 'Vérifiez votre téléphone et confirmez le paiement Airtel Money.',
        ], 201);
    }

    /**
     * Flux mock (opérateurs non encore intégrés) — paiement immédiatement réussi.
     */
    private function storeMock(
        mixed  $user,
        mixed  $cagnotte,
        string $numeroPayeur,
        int    $montantNet,
        int    $frais,
        int    $montantBrut,
        int    $penalite = 0,
        string $canal = 'app',
        ?string $commentaire = null,
    ): JsonResponse {
        $transId = Registre::nouvelleReference('payin');

        try {
            DB::transaction(function () use (
                $user, $cagnotte, $numeroPayeur, $transId, $montantNet, $montantBrut, $penalite, $canal,
                $commentaire
            ) {
                $participant = DB::table(project_table('participants'))
                    ->where('cagnotte_id', $cagnotte->id)
                    ->where('user_id', $user->id)
                    ->first();

                if (! $participant) {
                    $participantId = (string) Str::uuid();
                    DB::table(project_table('participants'))->insert([
                        'id'                   => $participantId,
                        'project_id'           => $cagnotte->project_id,
                        'cagnotte_id'          => $cagnotte->id,
                        'user_id'              => $user->id,
                        'nom'                  => $user->nom,
                        'prenom'               => $user->prenom,
                        'numero_masque'        => $this->maskPhone($user->numero),
                        'statut_paiement'      => 'paye',
                        'montant_paye'         => $montantNet,
                        'date_dernier_paiement' => now(),
                        'created_at'           => now(),
                    ]);
                    $incrMembres = $cagnotte->type === 'cagnotte_ouverte'
                        ? ['nombre_participants' => DB::raw('nombre_participants + 1')]
                        : [];
                    DB::table(project_table('cagnottes'))
                        ->where('id', $cagnotte->id)
                        ->update(array_merge(
                            $incrMembres,
                            ['nombre_inscrits' => DB::raw('nombre_inscrits + 1')],
                        ));
                } else {
                    $participantId = $participant->id;
                    DB::table(project_table('participants'))
                        ->where('id', $participantId)
                        ->update([
                            'statut_paiement'      => 'paye',
                            'montant_paye'         => DB::raw('montant_paye + ' . $montantNet),
                            'date_dernier_paiement' => now(),
                        ]);
                }

                DB::table(project_table('paiements'))->insert([
                    'id'             => (string) Str::uuid(),
                    'project_id'     => $cagnotte->project_id,
                    'cagnotte_id'    => $cagnotte->id,
                    'participant_id' => $participantId,
                    'user_id'        => $user->id,
                    'canal'          => $canal,
                    'commentaire'    => $commentaire,
                    'trans_id'       => $transId,
                    'montant'        => $montantNet,
                    'date'           => now(),
                    'created_at'     => now(),
                ]);

                DB::table(project_table('payin'))->insert([
                    'id'            => (string) Str::uuid(),
                    'project_id'    => $cagnotte->project_id,
                    'cagnotte_id'   => $cagnotte->id,
                    'user_id'       => $user->id,
                    'trans_id'      => $transId,
                    'operateur_id'  => 'MOCK-' . substr($transId, -8),
                    'numero_tel'    => $numeroPayeur,
                    'canal'            => $canal,
                    'commentaire'      => $commentaire,
                    'montant'          => $montantBrut,
                    'montant_net'      => $montantNet,
                    'montant_penalite' => $penalite,
                    'statut'           => 'succes',
                    'request'          => json_encode(['note' => 'mock — agrégateur non intégré', 'penalite' => $penalite]),
                    'response'         => json_encode(['ok' => true, 'mocked' => true]),
                    'date_creation' => now(),
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ]);

                DB::table(project_table('cagnottes'))
                    ->where('id', $cagnotte->id)
                    ->update([
                        // Même règle qu'au-dessus : le cumul suit le solde dans
                        // la même instruction.
                        'montant_collecte'  => DB::raw('montant_collecte + ' . $montantNet),
                        'cumul_cotisations' => DB::raw('cumul_cotisations + ' . $montantNet),
                        'updated_at'        => now(),
                    ]);

                // Registre de caisse — voir la note du flux Airtel ci-dessus.
                // Relecture par trans_id : la ligne de payin vient d'être
                // insérée dans cette même transaction, elle est donc visible.
                app(CaissePaynala::class)->enregistrerDepuisTransId($transId);
            });
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Cotisation échouée.',
                'error'   => $e->getMessage(),
            ], 500);
        }

        $this->envoyerNotifsSucces(
            payeurId:   $user->id,
            cagnotteId: $cagnotte->id,
            montantNet: $montantNet,
        );

        $cagnotte->refresh();

        return response()->json([
            'trans_id'     => $transId,
            'statut'       => 'succes',
            'montant_net'  => $montantNet,
            'frais'        => $frais,
            'penalite'     => $penalite,
            'montant_brut' => $montantBrut,
            'cagnotte'     => [
                'reference'           => $cagnotte->reference,
                'titre'               => $cagnotte->titre,
                'montant_collecte'    => (int) $cagnotte->montant_collecte,
                'nombre_participants' => $cagnotte->nombre_participants,
            ],
        ], 201);
    }

    /**
     * Envoie les notifications post-paiement réussi :
     *  1. Confirmation au payeur.
     *  2. Alerte "X a cotisé" au créateur de la cagnotte (si différent du payeur).
     */
    private function envoyerNotifsSucces(string $payeurId, string $cagnotteId, int $montantNet): void
    {
        $cagnotte = DB::table(project_table('cagnottes'))->where('id', $cagnotteId)->first();
        if (! $cagnotte) {
            return;
        }

        $payeur = DB::table('users')->where('id', $payeurId)->first();
        $svc    = app(PushNotifier::class);

        // 1) Confirmation au payeur.
        $svc->notifyOne(
            userId:  $payeurId,
            titleFr: 'Paiement confirmé',
            bodyFr:  "Votre cotisation de {$montantNet} FCFA pour « {$cagnotte->titre} » a été enregistrée.",
            data:    ['type' => 'paiement_effectue', 'cagnotte_id' => $cagnotteId],
        );

        // 2) Alerte au gérant (seulement s'il n'est pas lui-même le payeur).
        if ($cagnotte->user_id !== $payeurId) {
            $prenomNom = $payeur ? trim(($payeur->prenom ?? '') . ' ' . ($payeur->nom ?? '')) : 'Un membre';
            $svc->notifyOne(
                userId:  $cagnotte->user_id,
                titleFr: 'Nouvelle cotisation reçue',
                bodyFr:  "{$prenomNom} a cotisé {$montantNet} FCFA sur « {$cagnotte->titre} ».",
                data:    ['type' => 'cotisation_recue', 'cagnotte_id' => $cagnotteId],
            );
        }
    }

    /**
     * Masque un numéro E.164 pour l'affichage (ex : "+24177****56").
     * Conserve l'indicatif + les 2 derniers chiffres, remplace le reste par *.
     *
     * @param string $phone Numéro E.164 (ex : "+24177123456")
     * @return string Numéro masqué (ex : "+24177****56")
     */
    private function maskPhone(string $phone): string
    {
        // Retire tous les caractères non numériques sauf le +.
        $clean = preg_replace('/[^\d+]/', '', $phone);
        if (strlen($clean) < 6) {
            return $clean;
        }
        // Préfixe = indicatif + chiffres d'opérateur (tout sauf les 6 derniers).
        $prefix = substr($clean, 0, strlen($clean) - 6);
        $last2  = substr($clean, -2);

        return $prefix . str_repeat('*', strlen($clean) - strlen($prefix) - 2) . $last2;
    }
}
