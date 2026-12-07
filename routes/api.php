<?php

use App\Http\Controllers\Api\Admin\AdminsController;
use App\Http\Controllers\Api\Agent\RetraitsController as AgentRetraitsController;
use App\Http\Controllers\Api\Agent\SessionController as AgentSessionController;
use App\Http\Controllers\Api\Admin\AgentsController;
use App\Http\Controllers\Api\Admin\CategoriesMarchandsController;
use App\Http\Controllers\Api\Admin\MarchandsController;
use App\Http\Controllers\Api\Admin\PartenairesRetraitController;
use App\Http\Controllers\Api\Admin\SupportsRetraitController;
use App\Http\Controllers\Api\Admin\AuthController;
use App\Http\Controllers\Api\Admin\ConfigController as AdminConfigController;
use App\Http\Controllers\Api\Admin\LogsController;
use App\Http\Controllers\Api\Admin\ReconciliationController;
use App\Http\Controllers\Api\Admin\SanteController;
use App\Http\Controllers\Api\Admin\SignalementsController;
use App\Http\Controllers\Api\Admin\TontinesController;
use App\Http\Controllers\Api\Admin\TransactionsController;
use App\Http\Controllers\Api\Admin\UsersController;
use App\Http\Controllers\Api\Admin\OrganisationsController as AdminOrganisationsController;
use App\Http\Controllers\Api\Admin\PlafondDemandesController as AdminPlafondDemandesController;
use App\Http\Controllers\Api\Admin\PlafondsController as AdminPlafondsController;
use App\Http\Controllers\Api\Mobile\AuthController as MobileAuthController;
use App\Http\Controllers\Api\Mobile\CagnottesController as MobileCagnottesController;
use App\Http\Controllers\Api\Mobile\ConfigController as MobileConfigController;
use App\Http\Controllers\Api\Mobile\CotisationsController as MobileCotisationsController;
use App\Http\Controllers\Api\Mobile\MarchandsController as MobileMarchandsController;
use App\Http\Controllers\Api\Mobile\ReversementsController as MobileReversementsController;
use App\Http\Controllers\Api\Mobile\ModificationsCagnotteController as MobileModificationsCagnotteController;
use App\Http\Controllers\Api\Mobile\ProfilController as MobileProfilController;
use App\Http\Controllers\Api\Mobile\AssociationController as MobileAssociationController;
use App\Http\Controllers\Api\Mobile\DeviceTokensController as MobileDeviceTokensController;
use App\Http\Controllers\Api\Mobile\EvenementsController as MobileEvenementsController;
use App\Http\Controllers\Api\Mobile\PlafondController as MobilePlafondController;
use App\Http\Controllers\Api\Admin\CagnottesController as AdminCagnottesController;
use App\Http\Controllers\Api\Public\CagnottesController as PublicCagnottesController;
use App\Http\Controllers\Api\WhatsApp\WebhookController as WhatsAppWebhookController;
use App\Http\Controllers\Api\WhatsApp\StatusController as WhatsAppStatusController;
use App\Http\Controllers\Api\Ussd\UssdController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Marchand\SessionController as MarchandSessionController;
use App\Http\Controllers\Api\Marchand\SuiviController as MarchandSuiviController;

// ============================================================================
//  Health check public
// ============================================================================
Route::get('/health', fn () => response()->json([
    'status' => 'ok',
    'service' => 'tondo-backend',
    'time' => now()->toIso8601String(),
]));

// ============================================================================
//  Canal WhatsApp — préfixe /api/whatsapp/
//  Public (pas d'auth Sanctum) — sécurisé DANS le controller par validation de
//  signature (X-Twilio-Signature côté Twilio, X-Hub-Signature-256 côté Meta).
//  URL webhook à saisir :
//    - Twilio : console > Messaging > WhatsApp Senders > Webhook URL (POST)
//    - Meta   : console > WhatsApp > Configuration > URL de rappel (le GET sert
//               à la vérification hub.challenge, le POST reçoit les messages).
// ============================================================================
Route::prefix('whatsapp')->group(function () {
    // GET : vérification du webhook Meta (hub.challenge). Sans effet côté Twilio
    // (Twilio n'appelle jamais l'URL en GET).
    Route::get('/webhook',  [WhatsAppWebhookController::class, 'verifier']);
    Route::post('/webhook', [WhatsAppWebhookController::class, 'recevoir']);
    // Callback de statut : utilisé par Twilio uniquement. Chez Meta, les statuts
    // arrivent dans le même POST /webhook (tableau statuses[]).
    Route::post('/status',  [WhatsAppStatusController::class,  'recevoir']);
});

// ============================================================================
//  Canal USSD — préfixe /api/ussd/
//  Public (pas d'auth Sanctum) — sécurisé par l'entête X-Ussd-Secret
//  dont la valeur doit correspondre à la variable d'environnement USSD_SECRET.
//  Appelé par la passerelle USSD de l'opérateur (Airtel, Moov, etc.).
// ============================================================================
Route::prefix('ussd')->group(function () {
    // Infos d'une cagnotte + confirmation du MSISDN cotisant
    Route::get('/cagnotte/{reference}', [UssdController::class, 'infos']);

    // Initiation du paiement (validation montant + lancement Mobile Money)
    Route::post('/cotiser', [UssdController::class, 'cotiser']);
});

// ============================================================================
//  Cagnottes PUBLIQUES — préfixe /api/public/
//  Sans auth : liste + détail des cagnottes publiques APPROUVÉES (Explorer mobile
//  et page publique web). N'expose aucune donnée sensible (pas de n° de retrait).
// ============================================================================
Route::prefix('public')->group(function () {
    Route::get('/cagnottes',             [PublicCagnottesController::class, 'index']);
    Route::get('/cagnottes/{reference}', [PublicCagnottesController::class, 'show']);

    // Logo d'une enseigne — image publique, servie avec un cache long. Le
    // bucket étant privé, signer une URL par vignette coûterait un appel HTTP
    // par ligne du carnet.
    Route::get('/marchands/{id}/logo', [\App\Http\Controllers\Api\Public\LogosMarchandsController::class, 'show']);
});

// ============================================================================
//  API Dashboard — préfixe /api/admin/
//  Auth : Sanctum (guard 'admin'), tokens sur tondo_admins.
// ============================================================================
Route::prefix('admin')->group(function () {
    // Public — throttlé (anti brute-force mot de passe admin).
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:admin-login');

    // Protégé par token Sanctum
    Route::middleware('auth:admin')->group(function () {
        // Auth / session
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
        // Changement de son propre mot de passe (après invitation par e-mail).
        Route::patch('/me/password', [AuthController::class, 'changePassword']);
        // Préférences d'e-mails système de l'admin (signalements, problèmes…).
        Route::patch('/me/notifications', [AuthController::class, 'updateNotifications']);

        // Utilisateurs Tondo (mobile end-users)
        Route::get('/users', [UsersController::class, 'index']);
        Route::get('/users/{id}', [UsersController::class, 'show']);
        Route::patch('/users/{id}/plafond', [UsersController::class, 'setPlafond']);
        // Suspension d'un organisateur : ferme cotisations, transferts et
        // paiements marchands sur TOUTES ses collectes. Super admin.
        Route::patch('/users/{id}/suspension', [UsersController::class, 'setSuspension']);
        // Suppression (anonymisation) d'un compte — super_admin uniquement,
        // avec rapatriement préalable des soldes de ses cagnottes.
        Route::delete('/users/{id}', [UsersController::class, 'destroy']);

        // Administrateurs (CRUD, restrictions super_admin côté controller)
        Route::get('/admins', [AdminsController::class, 'index']);
        Route::post('/admins', [AdminsController::class, 'store']);
        Route::get('/admins/{id}', [AdminsController::class, 'show']);
        Route::patch('/admins/{id}', [AdminsController::class, 'update']);
        Route::delete('/admins/{id}', [AdminsController::class, 'destroy']);

        // Tontines & cagnottes (tondo_cagnottes)
        Route::get('/tontines', [TontinesController::class, 'index']);
        Route::get('/tontines/{id}', [TontinesController::class, 'show']);
        Route::post('/tontines/{id}/cloturer', [TontinesController::class, 'cloturer']);

        // Modération des cagnottes PUBLIQUES (validation crowdfunding)
        Route::get('/cagnottes/moderation',              [AdminCagnottesController::class, 'moderation']);
        Route::post('/cagnottes/{reference}/approuver',  [AdminCagnottesController::class, 'approuver']);
        Route::post('/cagnottes/{reference}/rejeter',    [AdminCagnottesController::class, 'rejeter']);
        Route::post('/cagnottes/{reference}/suspendre',  [AdminCagnottesController::class, 'suspendre']);
        // Verrous des sorties d'argent d'une collecte — super_admin.
        Route::patch('/cagnottes/{reference}/verrous',   [AdminCagnottesController::class, 'verrous']);

        // Modération des ASSOCIATIONS (validation des dossiers)
        Route::post('/organisations/{id}/approuver',            [AdminOrganisationsController::class, 'approuver']);
        Route::post('/organisations/{id}/rejeter',              [AdminOrganisationsController::class, 'rejeter']);
        Route::post('/organisations/{id}/suspendre',            [AdminOrganisationsController::class, 'suspendre']);
        Route::delete('/organisations/{id}',                    [AdminOrganisationsController::class, 'supprimer']);

        // Déblocages de plafond (justificatif) — décisions super_admin
        Route::post('/plafond-demandes/{id}/approuver', [AdminPlafondDemandesController::class, 'approuver']);
        Route::post('/plafond-demandes/{id}/rejeter',   [AdminPlafondDemandesController::class, 'rejeter']);

        // Transactions
        Route::get('/transactions', [TransactionsController::class, 'index']);
        Route::get('/transactions/payin', [TransactionsController::class, 'payin']);
        Route::get('/transactions/payout', [TransactionsController::class, 'payout']);
        Route::get('/transactions/payout-paynala', [TransactionsController::class, 'payoutPaynala']);

        // Signalements
        Route::get('/signalements', [SignalementsController::class, 'index']);
        Route::get('/signalements/{id}', [SignalementsController::class, 'show']);
        Route::patch('/signalements/{id}', [SignalementsController::class, 'update']);

        // Logs (audit)
        Route::get('/logs', [LogsController::class, 'index']);

        // Plafonds TOTAUX de collecte des cagnottes (particulier / association)
        Route::get('/plafonds-cagnotte',   [AdminPlafondsController::class, 'show']);
        Route::patch('/plafonds-cagnotte', [AdminPlafondsController::class, 'update']);  // super_admin
        // Frais de retrait configurables (matrice cotisation × user)
        Route::get('/frais-retrait',       [AdminPlafondsController::class, 'showFrais']);
        Route::patch('/frais-retrait',     [AdminPlafondsController::class, 'updateFrais']);  // super_admin

        // Configuration tarifaire per-opérateur / per-pays (CRUD)
        Route::get('/config',                               [AdminConfigController::class, 'index']);
        Route::post('/config',                              [AdminConfigController::class, 'store']);
        Route::patch('/config/{operateur}/{pays}',          [AdminConfigController::class, 'update']);
        Route::post('/config/{operateur}/{pays}/toggle',    [AdminConfigController::class, 'toggle']);
        Route::delete('/config/{operateur}/{pays}',         [AdminConfigController::class, 'destroy']);

        // ── Retrait en espèces : supports, partenaires, agents ───────────────
        // Un agent remet des BILLETS : habiliter un tiers à distribuer de
        // l'argent liquide n'est pas de la gestion courante. Écritures
        // réservées aux super admins et journalisées ; lectures ouvertes aux
        // autres rôles pour le support.
        //
        // ⚠️ Tout le bloc est conditionné au drapeau `tondo.retrait_especes_actif`.
        // Fermé, ces routes ne sont PAS enregistrées : 404, pas 403. C'est ce
        // qui empêche de créer un partenaire — donc une clé d'API — et sans
        // clé, le canal agent est inatteignable. Masquer les écrans du
        // dashboard ne ferait que retirer le chemin le plus commode.
        if (config('tondo.retrait_especes_actif')) {
        Route::get('/supports-retrait',                [SupportsRetraitController::class, 'index']);
        Route::post('/supports-retrait',               [SupportsRetraitController::class, 'store']);        // super_admin
        Route::patch('/supports-retrait/{id}',         [SupportsRetraitController::class, 'update']);       // super_admin
        Route::delete('/supports-retrait/{id}',        [SupportsRetraitController::class, 'destroy']);      // super_admin

        Route::get('/partenaires-retrait',             [PartenairesRetraitController::class, 'index']);
        Route::post('/partenaires-retrait',            [PartenairesRetraitController::class, 'store']);     // super_admin
        Route::patch('/partenaires-retrait/{id}',      [PartenairesRetraitController::class, 'update']);    // super_admin
        Route::delete('/partenaires-retrait/{id}',     [PartenairesRetraitController::class, 'destroy']);   // super_admin
        Route::post('/partenaires-retrait/{id}/cle',   [PartenairesRetraitController::class, 'rotationCle']); // super_admin

        Route::get('/agents',                          [AgentsController::class, 'index']);
        Route::post('/agents',                         [AgentsController::class, 'store']);                 // super_admin
        Route::patch('/agents/{id}',                   [AgentsController::class, 'update']);                // super_admin
        Route::post('/agents/{id}/statut',             [AgentsController::class, 'statut']);                // super_admin
        Route::post('/agents/{id}/pin',                [AgentsController::class, 'reinitialiserPin']);      // super_admin
        Route::delete('/agents/{id}',                  [AgentsController::class, 'destroy']);               // super_admin
        }

        // Marchands : destinations de transfert enregistrées. L'argent part
        // chez un tiers, donc mêmes règles que ci-dessus — écritures réservées
        // aux super admins, lectures ouvertes pour le support.
        Route::get('/categories-marchands',            [CategoriesMarchandsController::class, 'index']);
        Route::post('/categories-marchands',           [CategoriesMarchandsController::class, 'store']);    // super_admin
        Route::patch('/categories-marchands/{id}',     [CategoriesMarchandsController::class, 'update']);   // super_admin
        Route::delete('/categories-marchands/{id}',    [CategoriesMarchandsController::class, 'destroy']);  // super_admin

        Route::get('/marchands',                       [MarchandsController::class, 'index']);
        Route::post('/marchands',                      [MarchandsController::class, 'store']);              // super_admin
        Route::post('/marchands/verifier-numero',      [MarchandsController::class, 'verifierNumero']);
        Route::get('/marchands/{id}/paiements',        [MarchandsController::class, 'paiements']);
        Route::patch('/marchands/{id}',                [MarchandsController::class, 'update']);             // super_admin
        Route::delete('/marchands/{id}',               [MarchandsController::class, 'destroy']);            // super_admin
        Route::post('/marchands/{id}/logo',            [MarchandsController::class, 'logo']);                // super_admin
        Route::delete('/marchands/{id}/logo',          [MarchandsController::class, 'supprimerLogo']);       // super_admin

        // État du système : tâches planifiées, paiements bloqués, réglages.
        Route::get('/sante', [SanteController::class, 'index']);

        // Réconciliation financière
        Route::get('/reconcile',                             [ReconciliationController::class, 'index']);
        Route::get('/cagnottes/{reference}/reconcile',       [ReconciliationController::class, 'show']);
        // Diagnostic + correction automatique d'un écart de réconciliation
        Route::post('/cagnottes/{reference}/reconcile/diagnostiquer', [ReconciliationController::class, 'diagnostiquer']);
        Route::post('/cagnottes/{reference}/reconcile/corriger',      [ReconciliationController::class, 'corriger']);
    });
});

// ============================================================================
//  API Agent — préfixe /api/agent/
//  Terminaux des agents de retrait en espèces (TPE, guichet…), appelés par le
//  logiciel des PARTENAIRES.
//
//  Deux clés, jamais une seule :
//   1. X-Cle-Partenaire, sur toutes les routes — prouve que l'appel vient du
//      système du partenaire ;
//   2. le jeton de session de l'agent, obtenu avec son identifiant et son PIN.
//  Un PIN volé ne sert donc à rien hors d'un terminal du partenaire.
// ============================================================================
// ⚠️ Tout ce canal est conditionné au drapeau `tondo.retrait_especes_actif`.
// Fermé, ces routes n'existent pas : un appel reçoit 404, pas 401. Le chantier
// est expérimental et il remet du LIQUIDE, qui ne se conteste pas — tant que
// ses contours ne sont pas arrêtés, il ne doit pas être joignable en
// production, même protégé par une clé.
if (config('tondo.retrait_especes_actif')) {
Route::prefix('agent')->middleware('partenaire')->group(function () {
    Route::post('/connexion', [AgentSessionController::class, 'connexion'])->middleware('throttle:agent-connexion');

    Route::middleware('auth:agent')->group(function () {
        // Seule route ouverte tant que le PIN initial n'est pas changé.
        Route::post('/pin', [AgentSessionController::class, 'changerPin'])->middleware('agent.operationnel:pin');
        Route::post('/deconnexion', [AgentSessionController::class, 'deconnexion']);

        Route::middleware(['agent.operationnel', 'throttle:agent-retraits'])->group(function () {
            Route::get('/moi', [AgentSessionController::class, 'moi']);

            Route::get('/retraits', [AgentRetraitsController::class, 'index']);
            Route::post('/retraits', [AgentRetraitsController::class, 'store']);
            Route::get('/retraits/{reference}', [AgentRetraitsController::class, 'show']);
            Route::post('/retraits/{reference}/valider', [AgentRetraitsController::class, 'valider']);
            Route::post('/retraits/{reference}/annuler', [AgentRetraitsController::class, 'annuler']);
        });
    });
});
}

// ============================================================================
//  API Mobile — préfixe /api/mobile/
//  Auth : Sanctum guard `mobile` + OTP statique 123456 en dev. À swapper
//  contre un middleware `verify.supabase.jwt` quand on branchera Supabase
//  Auth phone OTP en prod (les controllers ne changent pas).
// ============================================================================
Route::prefix('mobile')->group(function () {
    // Public — flow OTP + vérification KYC pendant saisie. Throttlés par numéro
    // (cf. AppServiceProvider) : anti-spam SMS, anti brute-force, anti-énumération.
    Route::post('/auth/request-otp', [MobileAuthController::class, 'requestOtp'])->middleware('throttle:otp-request');
    Route::post('/auth/verify-otp',  [MobileAuthController::class, 'verifyOtp'])->middleware('throttle:otp-verify');
    // Appelé dès que le champ téléphone atteint 9 chiffres — pas d'auth
    Route::get('/auth/kyc-check',    [MobileAuthController::class, 'kycCheck'])->middleware('throttle:kyc-check');

    // Les pays servis, pour le sélecteur d'indicatif de l'inscription. Public :
    // il est lu AVANT qu'un compte existe. Lu depuis la configuration, pour
    // qu'ouvrir un pays dans le dashboard suffise à le faire apparaître.
    Route::get('/pays', [\App\Http\Controllers\Api\Mobile\PaysController::class, 'index']);

    // Protégé par token Sanctum (guard mobile)
    // CGU rendues depuis la config opérateur — PUBLIQUE : elles se lisent à
    // l'inscription, avant d'avoir un compte. L'acceptation, elle, est
    // authentifiée (POST /config/cgu/accepter, dans le groupe ci-dessous).
    Route::get('/config/cgu', [MobileConfigController::class, 'cgu']);

    Route::middleware('auth:mobile')->group(function () {
        // Auth / session
        Route::get('/auth/me',     [MobileAuthController::class, 'me']);
        Route::post('/auth/logout',[MobileAuthController::class, 'logout']);

        // Profil
        Route::get('/profil',              [MobileProfilController::class, 'show']);
        Route::patch('/profil',            [MobileProfilController::class, 'update']);
        Route::post('/profil/kyc-recheck',        [MobileProfilController::class, 'recheckKyc']);
        // Limitée en débit depuis qu'elle renvoie le nom du titulaire : sans cela,
        // elle constituerait un annuaire inversé des comptes Airtel Money.
        Route::post('/kyc/verifier-numero',        [MobileProfilController::class, 'verifierNumeroRetrait'])->middleware('throttle:kyc-numero');

        // Solde personnel — créé à la volée au premier accès.
        Route::get('/wallet', [\App\Http\Controllers\Api\Mobile\WalletController::class, 'show']);

        // Cotiser à une collecte en puisant dans son solde — mouvement
        // interne, sans opérateur et donc sans frais.
        Route::post('/wallet/cotiser', [\App\Http\Controllers\Api\Mobile\WalletCotisationController::class, 'store']);

        // Toute l'activité du compte, collectes confondues.
        Route::get('/activite', [\App\Http\Controllers\Api\Mobile\ActiviteController::class, 'index']);

        // Config dynamique (taux de frais, pilotés serveur)
        Route::get('/config/frais', [MobileConfigController::class, 'frais']);
        // Acceptation des CGU : la version envoyée doit être celle en vigueur.
        Route::post('/config/cgu/accepter', [MobileConfigController::class, 'accepterCgu']);

        // Signalement d'une cagnotte (notifie les admins abonnés par e-mail)
        Route::post('/signalements', [\App\Http\Controllers\Api\Mobile\SignalementsController::class, 'store']);

        // Lookup numéro (autocompletion ajout participant)
        Route::get('/users/lookup', [MobileProfilController::class, 'lookup']);

        // Type de compte (aiguillage post-inscription : particulier / association)
        Route::post('/compte/type-compte', [MobileAssociationController::class, 'definirTypeCompte']);

        // Jeton push (FCM) de l'appareil courant — (dés)enregistrement à la (dé)connexion
        Route::post('/devices',   [MobileDeviceTokensController::class, 'store']);
        Route::delete('/devices', [MobileDeviceTokensController::class, 'destroy']);

        // Télémétrie produit — envoyée par lots, jamais un appel par tap.
        Route::post('/evenements', [MobileEvenementsController::class, 'store']);

        // Plafond de collecte : statut + demande de déblocage (justificatif, asso)
        Route::get('/plafond/statut',   [MobilePlafondController::class, 'statut']);
        Route::post('/plafond/demande', [MobilePlafondController::class, 'demande']);

        // Associations — dossier (nom, description, statut) + pièces requises
        Route::get('/association',                       [MobileAssociationController::class, 'show']);
        Route::post('/association',                      [MobileAssociationController::class, 'store']);

        // Cagnottes (gérant)
        Route::get('/cagnottes/generate-reference',           [MobileCagnottesController::class, 'generateReference']);
        Route::get('/cagnottes',                              [MobileCagnottesController::class, 'index']);
        Route::post('/cagnottes',                             [MobileCagnottesController::class, 'store']);
        Route::get('/cagnottes/{reference}',                  [MobileCagnottesController::class, 'show']);
        Route::delete('/cagnottes/{reference}',               [MobileCagnottesController::class, 'destroy']);
        Route::post('/cagnottes/{reference}/cloturer',              [MobileCagnottesController::class, 'cloturer']);
        Route::post('/cagnottes/{reference}/fermer',               [MobileCagnottesController::class, 'fermer']);
        Route::post('/cagnottes/{reference}/demarrer',              [MobileCagnottesController::class, 'demarrer']);
        Route::post('/cagnottes/{reference}/rappel',               [MobileCagnottesController::class, 'rappel']);
        Route::patch('/cagnottes/{reference}/reversement-auto',    [MobileCagnottesController::class, 'patchReversementAuto']);

        // ── Modification encadrée d'un paramètre de collecte ─────────────────
        //
        // Amendement à RÈGLE 3 (Daniel, 2026-12-07) : le numéro de retrait se
        // change, mais sous OTP de l'organisateur et après un délai pendant
        // lequel le retrait AUTOMATIQUE de la collecte est suspendu.
        //
        // Routes inertes tant que `modification_cagnotte_controlee` est éteint :
        // le POST répond 403 et le GET annonce `modification_possible: false`.
        Route::get('/cagnottes/{reference}/modifications',  [MobileModificationsCagnotteController::class, 'index']);
        Route::post('/cagnottes/{reference}/modifications', [MobileModificationsCagnotteController::class, 'store']);
        Route::delete('/modifications/{id}',                [MobileModificationsCagnotteController::class, 'destroy']);
        Route::post('/cagnottes/{reference}/rejoindre',            [MobileCagnottesController::class, 'rejoindre']);
        Route::post('/cagnottes/{reference}/participants',          [MobileCagnottesController::class, 'storeParticipant']);
        Route::post('/cagnottes/{reference}/participants/ordre',    [MobileCagnottesController::class, 'ordonnerParticipants']);
        Route::delete('/cagnottes/{reference}/participants/moi',            [MobileCagnottesController::class, 'quitter']);
        Route::delete('/cagnottes/{reference}/participants/{participantId}', [MobileCagnottesController::class, 'retirerParticipant']);

        // Cotisations (payin)
        Route::post('/cotisations', [MobileCotisationsController::class, 'store']);
        Route::get('/cotisations/{trans_id}/status', [MobileCotisationsController::class, 'status']);

        // Reversements partiels (payout gérant → bénéficiaire, cagnotte ouverte)
        Route::post('/reversements', [MobileReversementsController::class, 'store']);
        // Destinations marchandes proposées au moment d'un transfert.
        // Droits de sortie d'une collecte, releves a chaque moment sensible.
        Route::get('/cagnottes/{reference}/sorties', [MobileReversementsController::class, 'sorties']);
        Route::get('/marchands', [MobileMarchandsController::class, 'index']);
        // Resolution d'une saisie client : numero OU code de l'enseigne.
        Route::get('/marchands/resoudre', [MobileMarchandsController::class, 'resoudre']);
    });
});

/*
|--------------------------------------------------------------------------
| Portail marchand — suivi des encaissements
|--------------------------------------------------------------------------
|
| Pas de compte : le marchand entre son numéro, reçoit un code par e-mail, et
| consulte. Le jeton rendu est sans état et de courte durée ; c'est lui qui
| porte le numéro, de sorte qu'aucun appel ne peut viser un autre commerce.
|
| Les deux premières routes sont PUBLIQUES et répondent la même chose quel que
| soit le numéro : dire « ce numéro n'est pas marchand » ferait de cette entrée
| un annuaire des commerces affiliés.
*/
Route::prefix('marchand')->group(function () {
    Route::post('/otp', [MarchandSessionController::class, 'demanderCode'])
        ->middleware('throttle:marchand-otp');
    Route::post('/session', [MarchandSessionController::class, 'ouvrir'])
        ->middleware('throttle:marchand-session');

    Route::middleware('jeton.marchand')->group(function () {
        Route::get('/transactions', [MarchandSuiviController::class, 'index']);
    });
});
