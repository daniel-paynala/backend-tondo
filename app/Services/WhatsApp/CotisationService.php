<?php

namespace App\Services\WhatsApp;

use App\Models\TondoCagnotte;
use App\Models\TondoUser;
use App\Support\CollecteGuard;
use App\Support\FraisCalculator;
use App\Support\PlafondResolver;
use App\Services\CaissePaynala;
use App\Services\OperateurDetectorService;
use App\Services\PaynalaPaymentService;
use App\Services\TondoConfigService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Support\Registre;

/**
 * Logique de paiement (payin) pour le canal WhatsApp.
 *
 * Miroir fonctionnel de CotisationsController sans la couche HTTP :
 * retourne des tableaux associatifs au lieu de JsonResponse.
 *
 * Deux flux de paiement sont supportés :
 *   - Airtel Money réel : push envoyé sur le téléphone du cotisant, confirmation
 *     asynchrone via webhook ou polling du scheduler.
 *   - Mock (développement / opérateur non reconnu) : crédite immédiatement,
 *     retourne 'succes' en synchrone.
 *
 * Valeurs de retour de initier() :
 *   ['statut' => 'initie',  'trans_id' => '...']          → Airtel, push envoyé
 *   ['statut' => 'succes',  'trans_id' => '...', ...]     → Mock, crédité immédiatement
 *   ['statut' => 'erreur',  'message'  => '...']          → échec technique
 *
 * Valeurs de retour de verifierStatut() :
 *   'initie' | 'succes' | 'echec'
 */
class CotisationService
{
    public function __construct(
        private readonly PaynalaPaymentService    $paynala,
        private readonly OperateurDetectorService $detector,
        private readonly TondoConfigService       $config,
    ) {}

    // ── Créer un compte light ────────────────────────────────────────────────

    /**
     * Crée un compte utilisateur minimal pour un cotisant WhatsApp.
     *
     * Compte "light" : aucune date de naissance réelle (placeholder 1900-01-01),
     * kyc_valide = false. Utilisé pour les cotisants dont on n'a pas collecté
     * l'identité complète (ex : paiement spontané sur une cagnotte ouverte).
     * Si un compte existe déjà pour ce numéro (suffixe), il est retourné tel quel.
     *
     * @param  string $nom        Nom de famille (peut être vide pour un compte anonyme)
     * @param  string $prenom     Prénom (peut être vide)
     * @param  string $numeroE164 Numéro Mobile Money au format E.164 (+24177XXXXXX)
     * @param  string $projectId  UUID du projet Tondo
     * @return TondoUser          Compte créé ou existant
     */
    public function creerCompteLight(
        string $nom,
        string $prenom,
        string $numeroE164,
        string $projectId,
    ): TondoUser {
        // Recherche par suffixe (9 derniers chiffres) pour ignorer les variantes de préfixe (+241 vs 0)
        $suffixe  = substr(preg_replace('/\D/', '', $numeroE164), -9);
        $existant = TondoUser::where('project_id', $projectId)
            ->where('numero', 'like', "%{$suffixe}")
            ->first();

        if ($existant) {
            return $existant;
        }

        $user = new TondoUser();
        $user->id             = (string) Str::uuid();
        $user->project_id     = $projectId;
        $user->nom            = mb_strtoupper(trim($nom));
        $user->prenom         = ucfirst(mb_strtolower(trim($prenom)));
        $user->numero         = $numeroE164;
        $user->indicatif      = '+241';
        $user->pays           = 'GA';
        $user->operateur      = null;
        $user->date_naissance = '1900-01-01';   // placeholder — compte light WhatsApp
        $user->kyc_valide     = false;           // pas de vérification KYC opérateur
        $user->type_client    = 'particulier';
        $user->created_at     = now();
        $user->updated_at     = now();
        $user->save();

        return $user;
    }

    /**
     * Crée ou met à jour un compte utilisateur complet (certifié majeur).
     *
     * Compte "full" : date de naissance réelle fournie, certifie_majeur = true.
     * Utilisé lors de la création d'une cagnotte/tontine, où l'identité est requise.
     * Si un compte light existe déjà pour ce numéro, il est promu en compte full
     * (mise à jour du nom, prénom, date de naissance, certifie_majeur).
     *
     * @param  string $nom            Nom de famille
     * @param  string $prenom         Prénom
     * @param  string $numeroE164     Numéro E.164
     * @param  string $projectId      UUID du projet
     * @param  string $dateNaissance  Date au format Y-m-d (ex : '2000-01-01' — placeholder WA)
     * @return TondoUser              Compte créé ou mis à jour
     */
    public function creerCompteFull(
        string $nom,
        string $prenom,
        string $numeroE164,
        string $projectId,
        string $dateNaissance,
    ): TondoUser {
        // Recherche par suffixe pour tolérer les variantes de préfixe
        $suffixe  = substr(preg_replace('/\D/', '', $numeroE164), -9);
        $existant = TondoUser::where('project_id', $projectId)
            ->where('numero', 'like', "%{$suffixe}")
            ->first();

        if ($existant) {
            // Mise à jour du profil : promotion compte light → full
            $existant->nom             = mb_strtoupper(trim($nom));
            $existant->prenom          = ucfirst(mb_strtolower(trim($prenom)));
            $existant->date_naissance  = $dateNaissance;
            $existant->certifie_majeur = true;   // l'utilisateur a certifié avoir 18 ans
            $existant->updated_at      = now();
            $existant->save();
            return $existant;
        }

        $user = new TondoUser();
        $user->id              = (string) Str::uuid();
        $user->project_id      = $projectId;
        $user->nom             = mb_strtoupper(trim($nom));
        $user->prenom          = ucfirst(mb_strtolower(trim($prenom)));
        $user->numero          = $numeroE164;
        $user->indicatif       = '+241';
        $user->pays            = 'GA';
        $user->operateur       = null;
        $user->date_naissance  = $dateNaissance;
        $user->certifie_majeur = true;    // certifié majeur lors de la création
        $user->kyc_valide      = false;   // KYC opérateur non encore vérifié
        $user->type_client     = 'particulier';
        $user->created_at      = now();
        $user->updated_at      = now();
        $user->save();

        return $user;
    }

    // ── Initier un paiement ───────────────────────────────────────────────────

    /**
     * Initie le payin (Airtel push ou mock selon l'opérateur détecté).
     *
     * Calcul des frais :
     *   - Commission Paynala UNIQUEMENT. Les frais de retrait Airtel ont été
     *     retirés le 2026-08-31 (amende RÈGLE 3) — à la charge du bénéficiaire.
     * Les frais sont à la charge du cotisant (montant_brut > montant_net).
     *
     * Pour les tontines : une pénalité peut s'ajouter au montant brut si des cycles
     * ont déjà été complétés et que la tontine est configurée avec pénalité de retard.
     *
     * Ne nécessite pas de Request — opère directement sur les modèles Eloquent.
     *
     * @param  TondoUser    $user     Cotisant (le numéro de paiement est dans $user->numero)
     * @param  TondoCagnotte $cagnotte Cagnotte ou tontine cible
     * @param  int           $montant  Montant net voulu par le bénéficiaire (FCFA)
     * @return array{statut: string, trans_id?: string, montant_net?: int, frais?: int, montant_brut?: int, message?: string}
     */
    public function initier(
        TondoUser    $user,
        TondoCagnotte $cagnotte,
        int           $montant,
        string        $canal = 'bot',
    ): array {
        // ── Plafond total de collecte selon le type de cagnotte ──────────────
        // Chargé une fois ici, réutilisé pour la commission plus bas.
        $config  = $this->config->getOperatorConfig($cagnotte->project_id);
        // Le cotisant : même règle que sur l'app, et c'est ce canal qui
        // l'oublie d'habitude.
        if ($suspendu = app(\App\Services\CompteSuspendu::class)->refus($user)) {
            return ['statut' => 'erreur', 'message' => $suspendu];
        }

        $refusPlafond = app(\App\Services\PlafondCollecte::class)
            ->refus($cagnotte, $montant, $config);
        if ($refusPlafond !== null) {
            return ['statut' => 'erreur', 'message' => $refusPlafond];
        }

        // Garde de collecte (sécurité) : cagnotte publique validée par la
        // modération + association gérante approuvée (bloque en attente / rejetée
        // / suspendue).
        if ($raison = app(\App\Services\CollecteAutorisee::class)->refus($cagnotte, $user)) {
            return ['statut' => 'erreur', 'message' => $raison];
        }

        // Calcul de la pénalité (tontine uniquement, si paiement en retard)
        $penalite = 0;
        if ($cagnotte->type === 'tontine_periodique') {
            // Nombre de cycles déjà reversés pour évaluer le retard éventuel
            $cyclesCompletes = DB::table(project_table('payout'))
                ->where('cagnotte_id', $cagnotte->id)
                ->where('statut', 'succes')
                ->count();
            try {
                $penalite = app(\App\Services\TontineService::class)
                    ->calculerPenalite($cagnotte, $cyclesCompletes);
            } catch (\Throwable) {
                // TontineService peut ne pas être disponible ou la pénalité vaut 0 par défaut
                $penalite = 0;
            }
        }

        // Détection de l'opérateur du numéro cotisant (Airtel, Moov, inconnu…)
        $operateurInfo = $this->detector->detect($cagnotte->project_id, $user->numero);
        $isAirtel      = $operateurInfo && $operateurInfo['operateur'] === 'airtel';

        // Frais de retrait CONFIGURABLES (matrice cotisation × user ; 0 par défaut).
        $fraisRetraitRate = $this->fraisRetraitRate($cagnotte, $config);
        $totalAEnvoyer    = FraisCalculator::totalAEnvoyer($montant, $fraisRetraitRate);

        // Calcul des frais selon l'opérateur (commission Paynala + frais de retrait éventuel)
        if ($isAirtel) {
            $commission  = (float) $config['commission_paynala'];  // $config déjà chargé (plafond)
            $montantBrut = FraisCalculator::montantBrut($totalAEnvoyer, $commission);
        } else {
            $commission  = (float) ($config['commission_paynala'] ?? 0.02);
            $montantBrut = (int) round($totalAEnvoyer * (1 + $commission));
        }

        // Frais = différence entre ce que paie le cotisant et ce que reçoit le bénéficiaire
        $frais        = $montantBrut - $montant;
        // La pénalité s'ajoute en sus du montant brut (cotisant la supporte aussi)
        $montantTotal = $montantBrut + $penalite;

        if ($isAirtel) {
            return $this->initierAirtel(
                user: $user, cagnotte: $cagnotte,
                montantNet: $montant, frais: $frais,
                montantBrut: $montantTotal, penalite: $penalite,
                operateurIndicatif: $operateurInfo['indicatif'],
                canal: $canal,
            );
        }

        return $this->initierMock(
            user: $user, cagnotte: $cagnotte,
            montantNet: $montant, frais: $frais,
            montantBrut: $montantTotal, penalite: $penalite,
            canal: $canal,
        );
    }

    /**
     * Plafond TOTAL de collecte d'une cagnotte selon le type de compte du gérant.
     * Association → plafond de l'organisation (défaut = plafond association config) ;
     * particulier (ou type inconnu) → plafond particulier config.
     */
    /**
     * Garde de collecte : renvoie un message de blocage, ou null si autorisé.
     *  – Cagnotte PUBLIQUE : doit être `approuvee` (modération).
     *  – Association gérante : dossier `approuve` requis (bloque en_attente /
     *    rejete / suspendu → la suspension coupe la collecte).
     *  – Particulier / cagnotte privée : jamais bloqué ici.
     */
    /**
     * Taux de frais de retrait applicable (décimal) : matrice config croisant
     * cotisation (cagnotte/tontine) × user (particulier/association). 0 par défaut.
     */
    private function fraisRetraitRate(TondoCagnotte $cagnotte, array $config): float
    {
        $matrice        = $config['frais_retrait'] ?? [];
        $typeCotisation = $cagnotte->type === 'tontine_periodique' ? 'tontine' : 'cagnotte';
        $gerant         = TondoUser::find($cagnotte->user_id);
        $typeUser       = ($gerant && $gerant->type_compte === 'association') ? 'association' : 'particulier';

        return FraisCalculator::tauxRetrait($matrice, $typeCotisation, $typeUser);
    }

    // ── Vérifier le statut d'une transaction ─────────────────────────────────

    /**
     * Interroge l'API Paynala pour mettre à jour le statut d'un payin Airtel.
     *
     * Appelé soit manuellement (l'utilisateur tape "OK" dans le bot),
     * soit automatiquement par le scheduler toutes les minutes.
     *
     * Logique :
     *   1. Lit la ligne tondo_payin — si déjà 'succes' ou 'echec', retourne directement.
     *   2. Appelle PaynalaPaymentService::checkStatus() pour interroger Airtel.
     *   3. Sur SUCCESS : appelle crediterSurSucces() qui met à jour la DB en transaction.
     *   4. Sur FAILED  : marque la ligne 'echec' en DB.
     *   5. Sinon       : retourne 'initie' (toujours en attente).
     *
     * @param  string $transId    Identifiant interne de la transaction (ex : TONJIPAYIN...)
     * @param  string $projectId  UUID du projet Tondo
     * @return string             'initie' | 'succes' | 'echec'
     */
    public function verifierStatut(string $transId, string $projectId): string
    {
        $payin = DB::table(project_table('payin'))
            ->where('trans_id', $transId)
            ->where('project_id', $projectId)
            ->first();

        if (! $payin) {
            // Transaction introuvable → considérée en échec
            return 'echec';
        }

        // Statut déjà terminal : pas besoin d'interroger l'API
        if (in_array($payin->statut, ['succes', 'echec'])) {
            return $payin->statut;
        }

        try {
            $statusData = $this->paynala->checkStatus($transId);
        } catch (\Throwable $e) {
            // Erreur réseau ou API Paynala indisponible : on conserve 'initie'
            Log::warning('WhatsApp CotisationService::verifierStatut erreur', ['err' => $e->getMessage()]);
            return 'initie';
        }

        // L'API Paynala retourne 'status' en majuscules (SUCCESS, FAILED, PENDING…)
        $apiStatus = strtoupper($statusData['status'] ?? 'PENDING');

        if ($apiStatus === 'SUCCESS') {
            // Créditer le bénéficiaire et mettre à jour la DB en une transaction atomique
            $this->crediterSurSucces($payin, $statusData);
            return 'succes';
        }

        if ($apiStatus === 'FAILED') {
            // Un paiement JEUNE et « introuvable » n'est pas un échec : il peut
            // ne pas être encore indexé chez l'opérateur. Le marquer `echec`
            // serait définitif — la réconciliation ne balaie que les `initie` —
            // et un client qui confirmerait ensuite serait débité sans crédit.
            $jeune = ! empty($statusData['introuvable'])
                && $payin->date_creation
                && \Carbon\Carbon::parse($payin->date_creation)->gt(now()->subMinutes(15));

            if ($jeune) {
                Log::info('[payin] introuvable mais récent, laissé en attente', ['trans_id' => $transId]);

                return 'initie';
            }

            // `WHERE statut='initie'` : sans cette garde, un échec arrivé en
            // retard écrasait un succès écrit entre-temps par un autre chemin.
            DB::table(project_table('payin'))
                ->where('trans_id', $transId)
                ->where('statut', 'initie')
                ->update(['statut' => 'echec', 'response' => json_encode($statusData), 'updated_at' => now()]);

            return 'echec';
        }

        // PENDING ou tout autre statut inconnu : toujours en attente
        return 'initie';
    }

    // ── Privé — flux Airtel ───────────────────────────────────────────────────

    /**
     * Initie un paiement Airtel Money (push USSD sur le téléphone du cotisant).
     *
     * Séquence :
     *   1. Génère un identifiant de transaction interne (TONJIPAYIN + random).
     *   2. Convertit le numéro E.164 en format local Airtel (0XXXXXXXX).
     *   3. Appelle PaynalaPaymentService::createPayment() — envoie la demande push à Airtel.
     *   4. En DB (transaction atomique) : crée ou met à jour le membre,
     *      incrémente nombre_inscrits/nombre_membres, insère la ligne tondo_payin
     *      avec statut 'initie'.
     *
     * Le statut reste 'initie' jusqu'à confirmation Airtel (webhook ou polling).
     *
     * @param  TondoUser    $user               Cotisant
     * @param  TondoCagnotte $cagnotte           Cagnotte cible
     * @param  int           $montantNet         Montant que reçoit le bénéficiaire (FCFA)
     * @param  int           $frais              Commission Paynala + frais Airtel (FCFA)
     * @param  int           $montantBrut        Ce que débite réellement le cotisant (FCFA)
     * @param  int           $penalite           Pénalité de retard éventuelle (FCFA)
     * @param  string        $operateurIndicatif Indicatif Airtel (ex : '+241')
     * @return array{statut: string, trans_id?: string, montant_net?: int, frais?: int, montant_brut?: int, message?: string}
     */
    private function initierAirtel(
        TondoUser    $user,
        TondoCagnotte $cagnotte,
        int           $montantNet,
        int           $frais,
        int           $montantBrut,
        int           $penalite,
        string        $operateurIndicatif,
        string        $canal = 'bot',
    ): array {
        // Identifiant de transaction interne unique (traçabilité)
        $transId       = Registre::nouvelleReference('payin');
        // Numéro sans "+" pour extraire les chiffres locaux
        $phoneE164     = ltrim($user->numero, '+');
        // Supprime l'indicatif pour obtenir la partie locale (ex : 77123456)
        $localSansZero = substr($phoneE164, strlen(ltrim($operateurIndicatif, '+')));
        // Format Airtel local : préfixe "0" (ex : 077123456)
        $phoneAirtel   = '0' . $localSansZero;

        // ── La trace AVANT l'appel ───────────────────────────────────────────
        //
        // Même correction que sur le chemin de l'application : la notification
        // partait d'abord, et tout échec entre les deux laissait un client
        // débité sans ligne en base. La réconciliation ne balayant que les
        // payins `initie`, elle n'avait alors rien à rattraper.
        $idPayin = (string) Str::uuid();

        try {
            DB::transaction(function () use (
                $user, $cagnotte, $transId, $idPayin,
                $montantNet, $montantBrut, $frais, $penalite, $phoneAirtel, $canal
            ) {
                // Vérifier si l'utilisateur est déjà membre (paiement partiel antérieur)
                $participant = DB::table(project_table('participants'))
                    ->where('cagnotte_id', $cagnotte->id)
                    ->where('user_id', $user->id)
                    ->first();

                $isNew = ! $participant;

                if ($isNew) {
                    // Nouveau membre : insérer la ligne et incrémenter les compteurs
                    DB::table(project_table('participants'))->insert([
                        'id'               => (string) Str::uuid(),
                        'project_id'       => $cagnotte->project_id,
                        'cagnotte_id'      => $cagnotte->id,
                        'user_id'          => $user->id,
                        'nom'              => $user->nom,
                        'prenom'           => $user->prenom,
                        'numero_masque'    => $this->maskPhone($user->numero),
                        'statut_paiement'  => 'en_attente',   // sera mis à jour sur succès
                        'montant_paye'     => 0,
                        'created_at'       => now(),
                    ]);
                    // Pour les cagnottes ouvertes : incrémenter le nombre de membres uniques
                    if ($cagnotte->type === 'cagnotte_ouverte') {
                        DB::table(project_table('cagnottes'))->where('id', $cagnotte->id)
                            ->increment('nombre_participants');
                    }
                    // nombre_inscrits compte tous types (cagnotte + tontine)
                    DB::table(project_table('cagnottes'))->where('id', $cagnotte->id)
                        ->increment('nombre_inscrits');
                }

                // Insérer la ligne de payin avec statut 'initie' (push en attente de validation)
                DB::table(project_table('payin'))->insert([
                    'id'               => $idPayin,
                    'project_id'       => $cagnotte->project_id,
                    'cagnotte_id'      => $cagnotte->id,
                    'user_id'          => $user->id,
                    'trans_id'         => $transId,
                    // Renseigné APRÈS l'appel : il n'existe pas encore à cet instant.
                    'operateur_id'     => null,
                    'numero_tel'       => $user->numero,
                    'canal'            => $canal,
                    'montant'          => $montantBrut,   // montant débité au cotisant
                    'montant_net'      => $montantNet,    // net crédité (pour la réconciliation)

                    'statut'           => 'initie',
                    'request'          => json_encode([
                        'request_id'  => $transId,
                        'amount'      => $montantBrut,
                        'montant_net' => $montantNet,   // nécessaire pour crediterSurSucces
                        'phone'       => $phoneAirtel,
                        'canal'       => 'whatsapp',
                    ]),
                    // Renseignée APRÈS l'appel : elle n'existe pas encore ici.
                    'response'         => null,
                    'date_creation'    => now(),
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
            });
        } catch (\Throwable $e) {
            // Rien n'est parti : l'échec précède tout appel, aucun client n'est
            // débité. Le détail technique reste au journal, pas à l'écran.
            Log::error('[bot] enregistrement du payin impossible', [
                'trans_id' => $transId, 'erreur' => $e->getMessage(),
            ]);

            return ['statut' => 'erreur', 'message' => "Le paiement n'a pas pu être enregistré. Réessaie dans un instant."];
        }

        // ── L'appel, la trace étant posée ────────────────────────────────────
        //
        // `Throwable` et non `RuntimeException` : une coupure réseau lève une
        // `ConnectionException`, qui n'en hérite pas et passait au travers —
        // or c'est le cas où la demande peut avoir atteint Airtel malgré tout.
        try {
            $paymentData = $this->paynala->createPayment(
                requestId: $transId,
                amount:    $montantBrut,   // le cotisant paie le montant brut (frais inclus)
                phone:     $phoneAirtel,
                firstName: $user->prenom ?? '',
                lastName:  $user->nom    ?? '',
            );
        } catch (\Throwable $e) {
            // La ligne reste `initie` : la réconciliation tranchera.
            Log::error('[bot] appel de paiement en échec, payin laissé en initie', [
                'trans_id' => $transId, 'erreur' => $e->getMessage(),
            ]);

            return [
                'statut'  => 'erreur',
                'message' => "Le paiement n'a pas pu être lancé. Si tu reçois une demande de confirmation, ne la valide pas.",
            ];
        }

        // La trace est complétée avec ce que l'opérateur a rendu.
        DB::table(project_table('payin'))->where('id', $idPayin)->update([
            'operateur_id' => $paymentData['paymentId'] ?? null,
            'response'     => json_encode($paymentData),
            'updated_at'   => now(),
        ]);

        return [
            'statut'      => 'initie',
            'trans_id'    => $transId,
            'montant_net' => $montantNet,
            'frais'       => $frais,
            'montant_brut'=> $montantBrut,
        ];
    }

    // ── Privé — flux Mock ─────────────────────────────────────────────────────

    /**
     * Simule un paiement réussi immédiatement (sans appel externe).
     *
     * Utilisé en développement ou lorsque l'opérateur n'est pas Airtel.
     * Crédite directement montant_collecte et insère un paiement confirmé.
     * Retourne 'succes' en synchrone, contrairement au flux Airtel.
     *
     * @param  TondoUser    $user        Cotisant
     * @param  TondoCagnotte $cagnotte   Cagnotte cible
     * @param  int           $montantNet Montant net (bénéficiaire)
     * @param  int           $frais      Frais simulés
     * @param  int           $montantBrut Montant total débité (fictif)
     * @param  int           $penalite   Pénalité éventuelle
     * @return array{statut: string, trans_id: string, montant_net: int, frais: int, montant_brut: int}
     */
    private function initierMock(
        TondoUser    $user,
        TondoCagnotte $cagnotte,
        int           $montantNet,
        int           $frais,
        int           $montantBrut,
        int           $penalite,
        string        $canal = 'bot',
    ): array {
        $transId = Registre::nouvelleReference('payin');

        try {
            DB::transaction(function () use (
                $user, $cagnotte, $transId, $montantNet, $montantBrut, $penalite, $canal
            ) {
                $participant = DB::table(project_table('participants'))
                    ->where('cagnotte_id', $cagnotte->id)
                    ->where('user_id', $user->id)
                    ->first();

                // Réutiliser l'UUID existant ou en générer un nouveau
                $participantId = $participant?->id ?? (string) Str::uuid();

                if (! $participant) {
                    // Nouveau membre : insérer avec statut déjà 'paye' (mock = succès immédiat)
                    DB::table(project_table('participants'))->insert([
                        'id'              => $participantId,
                        'project_id'      => $cagnotte->project_id,
                        'cagnotte_id'     => $cagnotte->id,
                        'user_id'         => $user->id,
                        'nom'             => $user->nom,
                        'prenom'          => $user->prenom,
                        'numero_masque'   => $this->maskPhone($user->numero),
                        'statut_paiement' => 'paye',
                        'montant_paye'    => $montantNet,
                        'date_dernier_paiement' => now(),
                        'created_at'      => now(),
                    ]);
                    if ($cagnotte->type === 'cagnotte_ouverte') {
                        DB::table(project_table('cagnottes'))->where('id', $cagnotte->id)->increment('nombre_participants');
                    }
                    DB::table(project_table('cagnottes'))->where('id', $cagnotte->id)->increment('nombre_inscrits');
                } else {
                    // Membre existant : cumuler le montant payé (paiements multiples possibles)
                    DB::table(project_table('participants'))->where('id', $participantId)->update([
                        'statut_paiement'       => 'paye',
                        'montant_paye'          => DB::raw('montant_paye + ' . $montantNet),
                        'date_dernier_paiement' => now(),
                    ]);
                }

                // Insérer l'enregistrement dans l'historique des paiements confirmés
                DB::table(project_table('paiements'))->insert([
                    'id'             => (string) Str::uuid(),
                    'project_id'     => $cagnotte->project_id,
                    'cagnotte_id'    => $cagnotte->id,
                    'participant_id' => $participantId,
                    'user_id'        => $user->id,
                    'canal'          => $canal,
                    'trans_id'       => $transId,
                    'montant'        => $montantNet,   // montant net (ce que reçoit le bénéficiaire)
                    'date'           => now(),
                    'created_at'     => now(),
                ]);

                // Ligne de payin avec statut 'succes' dès le départ (mock)
                DB::table(project_table('payin'))->insert([
                    'id'            => (string) Str::uuid(),
                    'project_id'    => $cagnotte->project_id,
                    'cagnotte_id'   => $cagnotte->id,
                    'user_id'       => $user->id,
                    'trans_id'      => $transId,
                    'operateur_id'  => 'MOCK-' . substr($transId, -8),   // ID fictif traçable
                    'numero_tel'    => $user->numero,
                    'canal'            => $canal,
                    'montant'          => $montantBrut,
                    'montant_net'      => $montantNet,

                    'statut'           => 'succes',
                    'request'          => json_encode(['note' => 'mock whatsapp', 'canal' => 'whatsapp']),
                    'response'         => json_encode(['ok' => true, 'mocked' => true]),
                    'date_creation'    => now(),
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);

                // Créditer le solde de la cagnotte (montant_net uniquement, pas les frais)
                DB::table(project_table('cagnottes'))->where('id', $cagnotte->id)
                    ->update([
                        // `increment` ne sait toucher qu'une colonne : le cumul
                        // doit monter dans la même instruction que le solde.
                        'montant_collecte'  => DB::raw('montant_collecte + ' . $montantNet),
                        'cumul_cotisations' => DB::raw('cumul_cotisations + ' . $montantNet),
                        'updated_at'        => now(),
                    ]);

                // Registre de caisse. Best-effort : ne peut pas faire échouer
                // le crédit, le rattrapage est assuré par
                // `tonji:reconcilier-caisse`.
                app(CaissePaynala::class)->enregistrerDepuisTransId($transId);
            });
        } catch (\Throwable $e) {
            return ['statut' => 'erreur', 'message' => $e->getMessage()];
        }

        return [
            'statut'       => 'succes',
            'trans_id'     => $transId,
            'montant_net'  => $montantNet,
            'frais'        => $frais,
            'montant_brut' => $montantBrut,
        ];
    }

    // ── Créditer sur succès Airtel (appelé par verifierStatut) ───────────────

    /**
     * Met à jour la DB après confirmation Airtel (webhook ou polling).
     *
     * Exécuté dans une transaction DB atomique :
     *   1. Marque la ligne tondo_payin à 'succes'.
     *   2. Met à jour le membre (statut_paiement = 'paye', cumul montant_paye).
     *   3. Insère un enregistrement dans tondo_paiements (historique).
     *   4. Incrémente montant_collecte de la cagnotte (montant net).
     *
     * Le montant net est lu depuis le champ 'request' JSON enregistré lors de initierAirtel.
     * Fallback : 98 % du montant brut si la clé 'montant_net' est absente.
     *
     * @param  object $payin      Ligne tondo_payin (stdClass)
     * @param  array  $statusData Réponse de l'API Paynala (statut SUCCESS)
     */
    private function crediterSurSucces(object $payin, array $statusData): void
    {
        // Récupérer le montant net depuis la requête initiale stockée en JSON
        $requestMeta = json_decode($payin->request, true) ?? [];
        $netAmount   = $requestMeta['montant_net'] ?? (int) round($payin->montant * 0.98);

        DB::transaction(function () use ($payin, $statusData, $netAmount) {
            // 1. CLAIM ATOMIQUE : seul l'appel qui fait réellement passer le payin
            //    'initie' → 'succes' a le droit de créditer. Le bot a 3 déclencheurs
            //    concurrents (Job, cron, interaction) ; les perdants obtiennent
            //    0 ligne affectée et sortent SANS re-créditer → anti double-cotisation.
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

            // 2. Mettre à jour le membre correspondant
            $participant = DB::table(project_table('participants'))
                ->where('cagnotte_id', $payin->cagnotte_id)
                ->where('user_id', $payin->user_id)
                ->first();

            if ($participant) {
                DB::table(project_table('participants'))->where('id', $participant->id)->update([
                    'statut_paiement'       => 'paye',
                    'montant_paye'          => DB::raw('montant_paye + ' . $netAmount),
                    'date_dernier_paiement' => now(),
                ]);
            }

            // 3. L'historique des paiements, HORS du test sur le membre.
            //
            // L'insertion vivait dans le `if` ci-dessus : si la participation
            // avait disparu entre l'initiation et la confirmation, la cagnotte
            // était créditée SANS ligne de paiement. Le grand livre perdait une
            // entrée, et les deux canaux divergeaient — le contrôleur, lui,
            // écrit toujours la ligne avec un membre nul.
            DB::table(project_table('paiements'))->insert([
                'id'             => (string) Str::uuid(),
                'project_id'     => $payin->project_id,
                'cagnotte_id'    => $payin->cagnotte_id,
                'participant_id' => $participant->id ?? null,
                'user_id'        => $payin->user_id,
                'canal'          => $payin->canal ?? 'bot',
                // Commentaire saisi par le cotisant à l'initiation (app/web).
                // Le bot ne le collecte pas : reste NULL dans ce cas.
                'commentaire'    => $payin->commentaire ?? null,
                'trans_id'       => $payin->trans_id,
                'montant'        => $netAmount,
                'date'           => now(),
                'created_at'     => now(),
            ]);

            // ── Un crédit tardif sur une collecte CLÔTURÉE ───────────────────
            //
            // On crédite quand même : l'argent est réellement arrivé, le refuser
            // le ferait disparaître. Mais plus aucun cron ne reversera ce
            // reliquat — leur requête exige `statut IN ('active','en_cours')` —
            // donc il resterait enfermé en silence. On alerte pour qu'un humain
            // le reverse à la main.
            $statutCollecte = DB::table(project_table('cagnottes'))
                ->where('id', $payin->cagnotte_id)->value('statut');

            if ($statutCollecte === 'cloturee') {
                Log::critical('[payin] crédit sur une collecte clôturée — reliquat à reverser à la main', [
                    'trans_id'    => $payin->trans_id,
                    'cagnotte_id' => $payin->cagnotte_id,
                    'montant_net' => $netAmount,
                ]);
            }

            // 4. Créditer la cagnotte (montant net seulement)
            DB::table(project_table('cagnottes'))->where('id', $payin->cagnotte_id)
                ->update([
                    // Idem : une seule instruction pour les deux colonnes.
                    'montant_collecte'  => DB::raw('montant_collecte + ' . $netAmount),
                    'cumul_cotisations' => DB::raw('cumul_cotisations + ' . $netAmount),
                    'updated_at'        => now(),
                ]);

            // Registre de caisse. Posé APRÈS le claim atomique : seul le
            // déclencheur qui a réellement crédité passe ici, les perdants
            // sont sortis plus haut. L'index UNIQUE du registre reste la
            // garde de dernier ressort.
            app(CaissePaynala::class)->enregistrer($payin);
        });
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Masque les chiffres centraux d'un numéro pour l'affichage (protection vie privée).
     *
     * Exemple : +24177123456 → +241771****56
     * Conserve le préfixe et les 2 derniers chiffres, masque le reste.
     *
     * @param  string $phone  Numéro E.164 ou local
     * @return string         Numéro masqué
     */
    private function maskPhone(string $phone): string
    {
        // Conserver uniquement les chiffres et le "+"
        $clean = preg_replace('/[^\d+]/', '', $phone);
        if (strlen($clean) < 6) return $clean;
        // Le préfixe = tout sauf les 6 derniers caractères
        $prefix = substr($clean, 0, strlen($clean) - 6);
        return $prefix . str_repeat('*', strlen($clean) - strlen($prefix) - 2) . substr($clean, -2);
    }
}
