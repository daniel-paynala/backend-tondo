<?php

namespace App\Providers;

use App\Listeners\TracerTachePlanifiee;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Support\Facades\Event;

use App\Contracts\PushNotifier;
use App\Services\FcmService;
use App\Services\WhatsApp\Contracts\WhatsAppSender;
use App\Services\WhatsApp\MetaSenderService;
use App\Services\WhatsApp\TwilioSenderService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Fournisseur de services principal de l'application Tondo.
 *
 * Responsabilités typiques de ce provider :
 *  – `register()` : lier des interfaces à leurs implémentations dans le container IoC.
 *  – `boot()`     : bootstrapper des comportements globaux (macros, observers, gates…).
 *
 * Actuellement vide — les bindings spécifiques Tondo sont répartis dans
 * des providers dédiés (ex : PaymentServiceProvider, WhatsAppServiceProvider)
 * ou gérés par l'auto-discovery Laravel.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Enregistre les liaisons dans le container IoC.
     *
     * Appelé avant boot() — à utiliser pour les bindings dont d'autres providers
     * pourraient dépendre au démarrage.
     */
    public function register(): void
    {
        // Sender WhatsApp sortant : l'implémentation résolue dépend du driver
        // global (services.whatsapp.driver). Les appelants (cron paiements,
        // jobs de reçu, réponse Meta du webhook) type-hintent l'interface
        // WhatsAppSender et reçoivent donc automatiquement le bon fournisseur.
        $this->app->bind(WhatsAppSender::class, function ($app) {
            return config('services.whatsapp.driver') === 'meta'
                ? $app->make(MetaSenderService::class)
                : $app->make(TwilioSenderService::class);
        });

        // Notifications push : le contrat PushNotifier est résolu vers FCM
        // (migration OneSignal → FCM/APNs en direct). Les appelants type-hintent
        // l'interface et n'ont pas à connaître le fournisseur.
        $this->app->bind(PushNotifier::class, FcmService::class);
    }

    /**
     * Initialise les services après que tous les providers ont été enregistrés.
     *
     * Bon endroit pour : model observers, gate definitions, macro Blade,
     * configuration de la queue, validation rules personnalisées, etc.
     */
    public function boot(): void
    {
        // Tonji ne parle qu'une langue à ses utilisateurs et à ses admins. Les
        // messages de validation partent tels quels dans le dashboard et dans
        // l'app : on ne les laisse pas dépendre d'un APP_LOCALE oublié à « en »
        // dans un .env — c'est exactement ce qui a produit
        // « The numero tel has already been taken. » à l'écran.
        app()->setLocale('fr');

        // Trace du passage des tâches planifiées : sans elle, une tâche qui ne
        // tourne plus ne produit aucun signal.
        Event::listen(ScheduledTaskFinished::class, [TracerTachePlanifiee::class, 'finie']);
        Event::listen(ScheduledTaskFailed::class, [TracerTachePlanifiee::class, 'echouee']);
        // Fin réelle des tâches lancées en arrière-plan. Sans cette ligne, leur
        // trace est écrite dès le lancement et une tâche tuée en cours de route
        // passe pour un succès (cf. TracerTachePlanifiee::finie).
        Event::listen(ScheduledBackgroundTaskFinished::class, [TracerTachePlanifiee::class, 'finieEnFond']);

        $this->configurerRateLimiters();
    }

    /**
     * Définit les limiteurs de débit des endpoints publics sensibles.
     *
     * Au Gabon, les opérateurs mobiles placent beaucoup d'abonnés derrière peu
     * d'adresses IP (NAT) : un throttle PAR IP bloquerait des utilisateurs
     * légitimes. On limite donc en priorité PAR NUMÉRO de téléphone, avec un
     * garde-fou IP volontairement large (anti-abus massif uniquement).
     */
    private function configurerRateLimiters(): void
    {
        // Envoi d'OTP : limite le nombre de SMS (coût Wirepick) par numéro.
        RateLimiter::for('otp-request', function (Request $request) {
            $phone = $this->cleNumero($request);
            return [
                Limit::perMinutes(10, 3)->by("otpreq:phone:{$phone}"), // 3 SMS / 10 min / numéro
                Limit::perHour(8)->by("otpreq:phoneh:{$phone}"),       // 8 SMS / h / numéro
                Limit::perMinute(40)->by("otpreq:ip:{$request->ip()}"),// garde-fou IP large
            ];
        });

        // Vérification d'OTP : en plus du MAX_TRIES=5 par code (PaynalaOtpService),
        // borne les essais par numéro pour empêcher le brute-force multi-codes.
        RateLimiter::for('otp-verify', function (Request $request) {
            $phone = $this->cleNumero($request);
            return [
                Limit::perMinutes(10, 10)->by("otpver:phone:{$phone}"),
                Limit::perMinute(60)->by("otpver:ip:{$request->ip()}"),
            ];
        });

        // Portail marchand, demande de code : borne les e-mails envoyés et
        // freine l'énumération des numéros marchands. Plus serré que l'OTP
        // client — un commerçant ne se connecte pas dix fois par heure.
        RateLimiter::for('marchand-otp', function (Request $request) {
            $numero = preg_replace('/\D/', '', (string) $request->input('numero')) ?? '';
            return [
                Limit::perMinutes(10, 2)->by("motp:num:{$numero}"),
                Limit::perHour(6)->by("motph:num:{$numero}"),
                Limit::perMinute(20)->by("motp:ip:{$request->ip()}"),
            ];
        });

        // Vérification du code : le compteur d'essais vit déjà avec le code,
        // ceci borne en plus le brute-force qui tournerait sur plusieurs codes.
        RateLimiter::for('marchand-session', function (Request $request) {
            $numero = preg_replace('/\D/', '', (string) $request->input('numero')) ?? '';
            return [
                Limit::perMinutes(10, 10)->by("msess:num:{$numero}"),
                Limit::perMinute(30)->by("msess:ip:{$request->ip()}"),
            ];
        });

        // KYC check (public) : freine l'énumération de numéros Airtel/Tonji.
        RateLimiter::for('kyc-check', function (Request $request) {
            $phone = $this->cleNumero($request);
            return [
                Limit::perMinutes(10, 15)->by("kyc:phone:{$phone}"),
                Limit::perMinute(40)->by("kyc:ip:{$request->ip()}"),
            ];
        });

        // Vérification du numéro de retrait. Limitée par UTILISATEUR, et non
        // par numéro interrogé : la route renvoie le nom du titulaire Airtel,
        // donc la menace est l'énumération — or un énumérateur change de numéro
        // à chaque appel, et une limite indexée sur le numéro ne se déclencherait
        // jamais. Trente par heure couvrent largement l'usage réel (on vérifie
        // un numéro de retrait, on se corrige une ou deux fois) sans laisser
        // moissonner un annuaire.
        RateLimiter::for('kyc-numero', function (Request $request) {
            $cle = $request->user()?->id ?? $request->ip();
            return [
                Limit::perHour(30)->by("kycnum:user:{$cle}"),
                Limit::perMinute(8)->by("kycnum:user:{$cle}"),
            ];
        });

        // Connexion d'un agent. Le verrouillage après 5 PIN faux protège UN
        // agent ; ces limites protègent contre le balayage de MILLIERS
        // d'identifiants, qui se suivent (ECKTPE001, 002…).
        RateLimiter::for('agent-connexion', function (Request $request) {
            return [
                Limit::perMinute(20)->by('agcx:ip:' . $request->ip()),
                Limit::perMinute(10)->by('agcx:id:' . strtoupper((string) $request->input('identifiant'))),
            ];
        });

        // Opérations d'un agent connecté : large pour un comptoir réel, bas
        // pour un script.
        RateLimiter::for('agent-retraits', function (Request $request) {
            return [Limit::perMinute(60)->by('agret:' . ($request->user('agent')?->id ?? $request->ip()))];
        });

        // Login admin : par e-mail + IP (anti brute-force mot de passe).
        RateLimiter::for('admin-login', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email')));
            return [Limit::perMinute(5)->by("adminlogin:{$email}|{$request->ip()}")];
        });
    }

    /**
     * Clé de limitation basée sur le numéro saisi (chiffres uniquement), pour
     * regrouper indépendamment du format (+241…, 0…, indicatif séparé ou non).
     */
    private function cleNumero(Request $request): string
    {
        $numero = (string) $request->input('numero');
        return preg_replace('/\D/', '', $numero) ?: 'inconnu';
    }
}
