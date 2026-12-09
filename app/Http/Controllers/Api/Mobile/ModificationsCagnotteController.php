<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\TondoCagnotte;
use App\Models\TondoCagnotteModification;
use App\Services\ModificationCagnotte;
use App\Services\OtpService;
use App\Services\VerificationNumeroRetrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Modifier un paramètre de cagnotte : preuve, puis délai, puis effet.
 *
 * Amendement à RÈGLE 3, tranché par Daniel le 2026-12-07 : le numéro de
 * retrait n'est plus gravé pour toujours, mais il ne se change pas d'un geste.
 * Trois temps, décrits dans {@see ModificationCagnotte} :
 *
 *   1. un OTP sur le numéro de l'ORGANISATEUR ;
 *   2. un délai (48 h par défaut) pendant lequel il peut annuler, et pendant
 *      lequel le RETRAIT AUTOMATIQUE de la collecte est suspendu ;
 *   3. l'application par le planificateur.
 *
 * L'OTP est réservé à CE parcours. Un reversement — automatique comme amorcé —
 * n'en demande pas : décision de Daniel du même jour.
 *
 * Ce contrôleur ne porte que le formulaire, l'appartenance et l'OTP. La règle
 * de délai vit dans le service, partagé avec le planificateur et, demain, avec
 * le bot WhatsApp.
 */
class ModificationsCagnotteController extends Controller
{
    public function __construct(
        private readonly ModificationCagnotte $modifications,
        private readonly OtpService $otp,
    ) {}

    /**
     * GET /api/mobile/cagnottes/{reference}/modifications
     *
     * La modification en cours sur cette collecte, s'il y en a une.
     *
     * Route minuscule et appelée souvent : l'app en a besoin à l'arrivée sur
     * l'écran de la collecte pour afficher le bandeau « changement en cours,
     * retrait automatique suspendu », et après chaque action pour rafraîchir.
     */
    public function index(Request $request, string $reference): JsonResponse
    {
        $user = $request->user();

        // ── L'état du dispositif se lit AVANT de toucher la table ────────────
        //
        // Cette route est appelée à chaque arrivée sur l'écran d'une collecte.
        // Le code part toujours avant le schéma — en production le SQL se joue
        // à la main — donc il existe une fenêtre où la table des demandes n'est
        // pas encore là. Si on l'interrogeait d'abord, cette fenêtre
        // transformerait une fonctionnalité simplement ÉTEINTE en écran en
        // erreur pour tout le monde, organisateur ou non.
        //
        // On répond donc « pas possible » sans rien demander à la base : c'est
        // la vérité quand le drapeau est à faux, et ça ne coûte pas une
        // requête. Le drapeau et le délai viennent de `project_config`, une
        // table qui existe depuis toujours.
        $possible = $this->modifications->active($user->project_id);
        $delai    = $this->modifications->delaiHeures($user->project_id);

        if (! $possible) {
            return response()->json([
                'modification_possible' => false,
                'delai_heures'          => $delai,
                'modification'          => null,
            ]);
        }

        $cagnotte = $this->collecteDuGerant($request, $reference);

        if (! $cagnotte) {
            return response()->json(['modification' => null], 404);
        }

        $demande = $this->modifications->enAttente($cagnotte->id);

        return response()->json([
            // Le drapeau voyage avec la réponse : l'app masque le bouton
            // « modifier » quand le dispositif est éteint, plutôt que de le
            // proposer et de se faire refuser.
            'modification_possible' => true,
            'delai_heures'          => $delai,
            'modification'          => $demande ? $this->serialize($demande) : null,
        ]);
    }

    /**
     * POST /api/mobile/cagnottes/{reference}/modifications
     *
     * Body : { champ: 'numero_retrait', valeur: '074XXXXXX', code_otp?: '123456' }
     *
     * Deux temps dans un seul point d'entrée :
     *  – sans `code_otp` : tout est vérifié, PUIS l'OTP part. Répondre 428.
     *  – avec `code_otp` : on vérifie le code et on enregistre la demande.
     *
     * L'ordre compte : vérifier avant d'envoyer évite d'expédier un SMS
     * (facturé, et qui fait sonner le téléphone de quelqu'un) pour une demande
     * qu'on allait refuser de toute façon.
     */
    public function store(Request $request, string $reference): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            // Un seul champ ouvert pour le moment — la contrainte CHECK en base
            // dit la même chose, et les deux doivent rester d'accord.
            'champ'    => ['required', Rule::in([TondoCagnotteModification::CHAMP_NUMERO_RETRAIT])],
            'valeur'   => ['required', 'string', 'regex:/^\+?\d{8,15}$/'],
            'code_otp' => ['nullable', 'string', 'regex:/^\d{4,8}$/'],
        ]);

        if (! $this->modifications->active($user->project_id)) {
            return response()->json([
                'code'    => 'modification_indisponible',
                'message' => 'La modification des paramètres d\'une collecte n\'est pas disponible.',
            ], 403);
        }

        $cagnotte = $this->collecteDuGerant($request, $reference);

        if (! $cagnotte) {
            // Même réponse qu'une collecte inexistante : distinguer les deux
            // dirait à qui tâtonne des références lesquelles existent.
            return response()->json([
                'code'    => 'introuvable',
                'message' => 'Collecte introuvable ou accès refusé.',
            ], 404);
        }

        $nouveau = $this->versE164($data['valeur']);

        // Rien à faire si c'est déjà la valeur en place. Enregistrer une
        // demande sans objet suspendrait le retrait automatique 48 h pour rien.
        if ($this->memeNumero($nouveau, (string) $cagnotte->numero_retrait)) {
            return response()->json([
                'code'    => 'valeur_inchangee',
                'message' => 'Ce numéro est déjà le numéro de retrait de cette collecte.',
            ], 422);
        }

        // Une demande vivante existe : on la rend plutôt que d'en empiler une
        // seconde. Redemander ne doit pas repousser l'échéance.
        if ($existante = $this->modifications->enAttente($cagnotte->id, $data['champ'])) {
            return response()->json([
                'code'         => 'deja_en_attente',
                'message'      => 'Une modification est déjà en cours sur cette collecte.',
                'modification' => $this->serialize($existante),
            ], 409);
        }

        // ── Le numéro visé peut-il vraiment recevoir les fonds ? ─────────────
        //
        // Remplacer un numéro qui marche par un numéro mort serait pire que de
        // ne rien changer : la collecte deviendrait inencaissable, et on ne le
        // découvrirait qu'au reversement suivant.
        //
        // La règle est celle de {@see VerificationNumeroRetrait::accepte()},
        // commune à tous les canaux : l'opérateur doit savoir DÉCAISSER et le
        // compte doit être vérifié.
        //
        // ⚠️ On laissait auparavant passer Moov et les vérifications
        // indisponibles, au motif qu'une panne amont ne doit pas bloquer un
        // parcours légitime. C'était une erreur pour ce champ précis : nous
        // n'avons pas d'API de décaissement Moov, donc un numéro Moov gravé
        // ici rendait la collecte inencaissable — et le numéro est immuable dès
        // qu'elle est active (RÈGLE 3). Mieux vaut faire attendre que graver
        // une impasse.
        $faits = app(VerificationNumeroRetrait::class)->verifier($nouveau, $user->project_id);

        if (! VerificationNumeroRetrait::accepte($faits)) {
            $motif = VerificationNumeroRetrait::motifRefus($faits);

            return response()->json([
                'code'    => match ($motif) {
                    VerificationNumeroRetrait::REFUS_PAYOUT       => 'operateur_sans_decaissement',
                    VerificationNumeroRetrait::REFUS_OPERATEUR    => 'operateur_inconnu',
                    VerificationNumeroRetrait::REFUS_SANS_COMPTE  => 'numero_sans_compte',
                    default                                       => 'verification_indisponible',
                },
                'message' => match ($motif) {
                    VerificationNumeroRetrait::REFUS_PAYOUT => sprintf(
                        "Nous ne pouvons pas encore envoyer d'argent vers un numéro %s. "
                        . 'Indiquez un numéro Airtel Money : la collecte y sera reversée.',
                        ucfirst((string) ($faits['operateur'] ?? '')),
                    ),
                    VerificationNumeroRetrait::REFUS_OPERATEUR
                        => 'Opérateur non reconnu pour ce numéro. Indiquez un numéro Airtel Money.',
                    VerificationNumeroRetrait::REFUS_SANS_COMPTE
                        => 'Ce numéro n\'a pas de compte Mobile Money actif. '
                            . 'Vérifiez-le : un numéro sans compte ne pourrait pas recevoir les fonds.',
                    default
                        => 'Vérification du numéro indisponible pour l\'instant. Réessayez dans quelques minutes.',
                },
            ], 422);
        }

        // ── Premier temps : la preuve ────────────────────────────────────────
        if (empty($data['code_otp'])) {
            // Le code part sur le numéro de l'ORGANISATEUR, pas sur le nouveau
            // numéro. C'est une élévation d'authentification : elle prouve que
            // la session n'est pas détournée. L'envoyer au destinataire ne
            // prouverait rien — un complice accepterait aussi bien.
            $indice = $this->otp->sendOtp($user->numero);

            return response()->json([
                'code'          => 'otp_requis',
                'message'       => 'Un code de confirmation vous a été envoyé par SMS.',
                'numero_masque' => ModificationCagnotte::masquer((string) $user->numero),
                // Rendu uniquement par le pilote `dev` ; `null` partout ailleurs.
                'code_dev'      => $indice,
            ], 428);
        }

        if (! $this->otp->checkOtp($user->numero, $data['code_otp'])) {
            return response()->json([
                'code'    => 'otp_invalide',
                'message' => 'Code incorrect ou expiré. Demandez un nouveau code.',
            ], 422);
        }

        // ── Deuxième temps : la demande, avec sa date d'effet ────────────────
        $demande = $this->modifications->demander(
            cagnotte:  $cagnotte,
            demandeur: $user,
            champ:     $data['champ'],
            valeur:    $nouveau,
            canal:     $this->canal($request),
        );

        return response()->json([
            'code'         => 'enregistree',
            'message'      => 'Modification enregistrée. Elle prendra effet le '
                .$demande->effectif_le->timezone('Africa/Libreville')->format('d/m/Y à H:i')
                .'. Le reversement automatique est suspendu jusque-là, et vous pouvez annuler.',
            'modification' => $this->serialize($demande),
        ], 201);
    }

    /**
     * DELETE /api/mobile/modifications/{id}
     *
     * L'organisateur renonce avant l'échéance. Le retrait automatique reprend
     * au passage suivant du planificateur.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $user = $request->user();

        if (! $this->modifications->annuler($id, $user->id)) {
            // Ni trouvée, ni à lui, ni encore annulable : une seule réponse,
            // pour ne pas renseigner sur l'existence d'un identifiant.
            return response()->json([
                'code'    => 'non_annulable',
                'message' => 'Cette modification n\'existe pas ou n\'est plus annulable.',
            ], 404);
        }

        return response()->json([
            'code'    => 'annulee',
            'message' => 'Modification annulée. Le numéro de retrait reste inchangé '
                .'et le reversement automatique reprend.',
        ]);
    }

    /**
     * La collecte visée, si elle appartient bien au demandeur.
     *
     * Seul le créateur modifie les paramètres de sa collecte — le même test que
     * partout ailleurs sur le chemin de l'argent.
     */
    private function collecteDuGerant(Request $request, string $reference): ?TondoCagnotte
    {
        $user = $request->user();

        $cagnotte = TondoCagnotte::where('project_id', $user->project_id)
            ->where('reference', $reference)
            ->first();

        return ($cagnotte && $cagnotte->user_id === $user->id) ? $cagnotte : null;
    }

    /**
     * Forme exposable d'une demande.
     *
     * La valeur sort MASQUÉE. `numero_retrait` n'est jamais rendu en clair par
     * l'API mobile, et une demande de modification ne doit pas devenir la
     * fuite par laquelle il le deviendrait.
     *
     * @return array<string, mixed>
     */
    private function serialize(TondoCagnotteModification $m): array
    {
        return [
            'id'                 => $m->id,
            'champ'              => $m->champ,
            'valeur_masquee'     => ModificationCagnotte::masquer($m->valeur),
            'precedente_masquee' => $m->valeur_precedente
                ? ModificationCagnotte::masquer($m->valeur_precedente)
                : null,
            'effectif_le'        => $m->effectif_le->toIso8601String(),
            'statut'             => $m->statut,
            // Ce que l'app a besoin de savoir pour décider d'afficher le
            // bouton « annuler », sans refaire le raisonnement de son côté.
            'annulable'          => $m->statut === TondoCagnotteModification::STATUT_EN_ATTENTE,
            // Tant qu'une demande est en attente, le reversement automatique de
            // la collecte ne part pas. L'app l'annonce dans un bandeau.
            'retrait_auto_suspendu' => $m->statut === TondoCagnotteModification::STATUT_EN_ATTENTE,
        ];
    }

    /**
     * Normalise un numéro saisi vers le format E.164 gabonais.
     *
     * L'app envoie `074577473`, le web parfois `+241074577473` : les deux
     * doivent produire la même chaîne, sans quoi la comparaison avec le numéro
     * en place échouerait et une modification sans objet serait acceptée.
     */
    private function versE164(string $saisi): string
    {
        $chiffres = preg_replace('/\D/', '', $saisi) ?? '';

        // Déjà préfixé par l'indicatif pays.
        if (str_starts_with($chiffres, '241')) {
            return '+' . $chiffres;
        }

        return '+241' . ltrim($chiffres, '0');
    }

    /** Deux numéros désignent-ils le même abonné ? (chiffres seuls, 8 derniers) */
    private function memeNumero(string $a, string $b): bool
    {
        $a = preg_replace('/\D/', '', $a) ?? '';
        $b = preg_replace('/\D/', '', $b) ?? '';

        return $a !== '' && $b !== '' && substr($a, -8) === substr($b, -8);
    }

    /**
     * Canal de la demande, tracé pour l'audit.
     *
     * Même règle que `ReversementsController::canal()` : tout ce qui n'est pas
     * reconnu comme l'app compte comme le web. Une erreur d'étiquette ne coûte
     * qu'une ligne de statistique.
     */
    private function canal(Request $request): string
    {
        $agent = (string) $request->userAgent();

        return str_contains($agent, 'Dart') || str_contains($agent, 'Tonji') ? 'app' : 'web';
    }
}
