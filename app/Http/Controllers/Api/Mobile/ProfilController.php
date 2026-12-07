<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Services\PaynalaPaymentService;
use App\Services\TondoConfigService;
use App\Services\VerificationNumeroRetrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Gestion du profil mobile. Les champs collectés à l'inscription
 * (nom, prenom, date_naissance, numero) ne sont PAS modifiables ici —
 * c'est une règle métier (anti-fraude + KYC opérateur déjà fait sur
 * le numéro). Sont modifiables : les champs "différés" (sexe, adresse,
 * email) demandés au moment où c'est nécessaire (RÈGLE 4-bis).
 */
class ProfilController extends Controller
{
    /**
     * GET /api/mobile/profil
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'user' => [
                'id' => $user->id,
                'nom' => $user->nom,
                'prenom' => $user->prenom,
                'numero' => $user->numero,
                'date_naissance' => $user->date_naissance?->toDateString(),
                'type_client' => $user->type_client,
                'kyc_valide' => $user->kyc_valide,
                'sexe' => $user->sexe,
                'adresse' => $user->adresse,
                'email' => $user->email,
            ],
        ]);
    }

    /**
     * POST /api/mobile/profil/kyc-recheck
     *
     * Re-vérifie si le numéro de l'utilisateur est bien un compte
     * Airtel Money actif. Efface le cache KYC pour forcer un appel frais.
     *
     * Réponses :
     *  200 + user     → KYC confirmé, kyc_valide mis à true.
     *  422            → numéro introuvable sur Airtel Money.
     *  503            → API Paynala indisponible, réessayer plus tard.
     */
    public function recheckKyc(Request $request): JsonResponse
    {
        $user    = $request->user();
        $numero  = $user->numero; // E164 : +24177XXXXXX

        // Numéro local 9 chiffres pour l'API Paynala (077XXXXXX).
        $numeroNet = preg_replace('/\s+/', '', $numero);
        $msisdn = str_starts_with($numeroNet, '+241')
            ? '0' . substr($numeroNet, 4)
            : (str_starts_with($numeroNet, '241')
                ? '0' . substr($numeroNet, 3)
                : ltrim($numeroNet, '+'));

        // Effacer le cache pour forcer une nouvelle vérification.
        Cache::forget('paynala_kyc_' . $msisdn);
        Cache::forget('paynala_kyc_type_' . $msisdn);

        $paynala = app(PaynalaPaymentService::class);
        $result  = $paynala->checkKyc($msisdn);

        if ($result === false) {
            return response()->json([
                'message' => 'Ce numéro ne possède pas de compte Airtel Money actif.',
            ], 422);
        }

        if ($result === null) {
            return response()->json([
                'message' => 'La vérification Mobile Money est en cours d\'activation. Réessayez dans quelques heures ou contactez le support.',
            ], 503);
        }

        // KYC confirmé — mettre à jour l'utilisateur.
        $user->kyc_valide = true;

        // Profiter du type_client résolu par le KYC si disponible.
        $typeFromKyc = $paynala->resolveTypeClientFromKyc($msisdn);
        if ($typeFromKyc) {
            $user->type_client = $typeFromKyc;
        }

        $user->save();

        return response()->json([
            'message' => 'Numéro Mobile Money vérifié avec succès.',
            'user'    => [
                'id'             => $user->id,
                'nom'            => $user->nom,
                'prenom'         => $user->prenom,
                'numero'         => $user->numero,
                'date_naissance' => $user->date_naissance?->toDateString(),
                'type_client'    => $user->type_client,
                'kyc_valide'     => $user->kyc_valide,
                'sexe'           => $user->sexe,
                'adresse'        => $user->adresse,
                'email'          => $user->email,
            ],
        ]);
    }

    /**
     * POST /api/mobile/kyc/verifier-numero
     * Body : { numero: '077XXXXXX' } — 9 chiffres format local.
     *
     * Détecte l'opérateur et vérifie le compte Mobile Money si Airtel.
     * Réponse : { operateur, kyc_ok, titulaire, message }
     *   operateur : 'airtel' | 'moov' | 'inconnu'
     *   kyc_ok    : true (Airtel vérifié) | false (pas de compte) | null (indispo/Moov)
     *   titulaire : nom du titulaire du compte Airtel, null hors cas vérifié
     *
     * Le titulaire est la raison d'être de cet appel autant que le booléen : le
     * numéro de retrait devient IMMUABLE à la création (RÈGLE 3), et une
     * inversion de deux chiffres donne rarement une erreur — elle donne un
     * autre numéro, valide, appartenant à quelqu'un d'autre. Afficher le nom
     * est la seule chose qui permette à l'utilisateur de s'en apercevoir avant
     * qu'il ne soit trop tard.
     *
     * ⚠️ Conséquence assumée : cette route devient un annuaire inversé, un
     * numéro donnant le nom de son titulaire Airtel. D'où la limitation de
     * débit posée sur elle (`throttle:kyc-check`) — elle n'en avait aucune.
     */
    public function verifierNumeroRetrait(Request $request): JsonResponse
    {
        $data = $request->validate([
            'numero' => ['required', 'string', 'regex:/^0\d{8}$/'],
        ]);

        // Les faits viennent du service partagé par les canaux ; seule leur
        // formulation appartient à l'API. C'est ce qui garantit qu'un numéro
        // refusé ici l'est aussi sur WhatsApp, et pour la même raison.
        $faits = app(VerificationNumeroRetrait::class)
            ->verifier($data['numero'], $request->user()->project_id);

        // La DÉCISION est rendue par le serveur, pas déduite par chaque client.
        // Avant, l'API ne rendait que des faits et l'app, le web et le bot en
        // tiraient chacun leur conclusion — c'est ainsi qu'un numéro Moov était
        // accepté par deux canaux sur trois.
        $accepte = VerificationNumeroRetrait::accepte($faits);
        $motif   = VerificationNumeroRetrait::motifRefus($faits);

        $message = match ($motif) {
            null => 'Compte Airtel Money vérifié.',
            VerificationNumeroRetrait::REFUS_PAYOUT => sprintf(
                "Nous ne pouvons pas encore envoyer d'argent vers un numéro %s. "
                . 'Utilisez un numéro Airtel Money.',
                ucfirst((string) $faits['operateur']),
            ),
            VerificationNumeroRetrait::REFUS_OPERATEUR    => 'Opérateur non reconnu.',
            VerificationNumeroRetrait::REFUS_SANS_COMPTE  => 'Ce numéro ne possède pas de compte Airtel Money actif.',
            default                                       => 'Vérification indisponible pour l\'instant.',
        };

        return response()->json([
            // Le seul champ sur lequel un client doit se décider.
            'accepte'   => $accepte,
            'motif'     => $motif,
            // Conservés pour l'affichage et la compatibilité des clients déjà
            // déployés, qui lisent encore `operateur` et `kyc_ok`.
            'operateur' => $faits['operateur'],
            'kyc_ok'    => $faits['kycOk'],
            'titulaire' => $faits['titulaire'],
            'message'   => $message,
        ]);
    }

    /**
     * GET /api/mobile/users/lookup?numero=+24177xxxxxx
     *
     * Vérifie si un numéro est enregistré dans Tondo.
     * Renvoie { found: true, nom, prenom } ou { found: false }.
     * Utilisé par l'écran d'ajout de membres pour éviter la saisie manuelle.
     */
    public function lookup(Request $request): JsonResponse
    {
        $numero    = preg_replace('/[\s\-]/', '', $request->string('numero')->toString());
        $projectId = $request->user()->project_id;

        $utilisateur = \App\Models\TondoUser::where('project_id', $projectId)
            ->where('numero', $numero)
            ->first();

        $opInfo = app(TondoConfigService::class)->detectOperateur($numero, $projectId);

        if (! $utilisateur) {
            return response()->json([
                'found'          => false,
                'operateur'      => $opInfo['operateur'],
                'operateur_logo' => $opInfo['operateur_logo'],
            ]);
        }

        return response()->json([
            'found'          => true,
            'nom'            => $utilisateur->nom,
            'prenom'         => $utilisateur->prenom,
            'operateur'      => $opInfo['operateur'],
            'operateur_logo' => $opInfo['operateur_logo'],
        ]);
    }

    /**
     * PATCH /api/mobile/profil
     * Body : { sexe?, adresse?, email? }
     *
     * Seuls les champs différés sont éditables.
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sexe' => ['nullable', 'in:homme,femme'],
            'adresse' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        $user = $request->user();
        $user->fill($data)->save();

        return response()->json([
            'user' => [
                'id' => $user->id,
                'nom' => $user->nom,
                'prenom' => $user->prenom,
                'numero' => $user->numero,
                'date_naissance' => $user->date_naissance?->toDateString(),
                'type_client' => $user->type_client,
                'kyc_valide' => $user->kyc_valide,
                'sexe' => $user->sexe,
                'adresse' => $user->adresse,
                'email' => $user->email,
            ],
        ]);
    }
}
