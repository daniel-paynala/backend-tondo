<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | OTP — driver de génération/vérification
    |--------------------------------------------------------------------------
    |
    | `dev`     : OTP statique « 123456 » accepté tel quel. Gratuit, instantané,
    |             renvoyé dans la réponse de request-otp via dev_hint. Mode
    |             par défaut en local.
    | `twilio`  : Twilio Verify — vrai SMS envoyé via l'API Verify. Le code
    |             est généré et stocké par Twilio (pas par Laravel), avec
    |             rate-limit anti-brute-force et expiration auto à 10 min.
    | `paynala` : Système OTP interne Paynala — code généré et stocké en cache
    |             Laravel (TTL 10 min, 5 tentatives max), livraison SMS via
    |             Wirepick. Pas de dépendance externe pour la vérification.
    |
    */
    'otp' => [
        'driver' => env('OTP_DRIVER', 'dev'),
        // Numéro de test pour la revue Apple ET Google Play : aucun SMS envoyé,
        // code fixe accepté, et vérification KYC opérateur court-circuitée (le
        // numéro est fictif, aucun compte Airtel Money réel ne peut exister
        // derrière — sans ce contournement, le relecteur ne pourrait ni
        // s'inscrire ni se connecter).
        // Laisser `test_msisdn` vide pour désactiver TOUT le mécanisme.
        // Ne s'applique qu'à ce seul numéro.
        'test_msisdn' => env('MOBILE_TEST_MSISDN'),
        'test_otp'    => env('MOBILE_TEST_OTP', '000000'),
        // Identité renvoyée par le faux KYC — pré-remplit le formulaire
        // d'inscription du relecteur.
        'test_nom'    => env('MOBILE_TEST_NOM', 'REVIEW'),
        'test_prenom' => env('MOBILE_TEST_PRENOM', 'Test'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Paynala Payment Gateway — Airtel Money Gabon
    |--------------------------------------------------------------------------
    |
    | PAYNALA_BASE_URL : https://api.paynala.com/functions/v1
    |
    | ⚠️ Il n'existe pas d'environnement de test Paynala : testapi.paynala.com ne
    | résout pas (constaté le 2026-09-11). La valeur par défaut ci-dessous reste
    | cette adresse morte à dessein — un environnement mal configuré échoue sans
    | rien déplacer, au lieu de tomber silencieusement sur la production.
    |
    | Le serveur de test utilise donc api.paynala.com, pour le KYC notamment.
    | Les encaissements et transferts y sont BLOQUÉS (APP_ENV=staging) tant que
    | PAYNALA_OPERATIONS_REELLES n'est pas explicitement à true : ils
    | déplaceraient de l'argent réel sur la base de soldes de test.
    |
    */
    'paynala' => [
        'client_id'     => env('PAYNALA_CLIENT_ID'),
        'client_secret' => env('PAYNALA_CLIENT_SECRET'),
        'base_url'      => env('PAYNALA_BASE_URL', 'https://testapi.paynala.com/functions/v1'),
        'operator_key'  => env('PAYNALA_OPERATOR_KEY'),
        'operations_reelles_en_test' => (bool) env('PAYNALA_OPERATIONS_REELLES', false),

        /*
         * Mode de décaissement selon le type du compte qui reçoit, tel que le
         * grade Airtel le donne. Un compte professionnel se paie en B2B, un
         * compte personnel en B2C — inverser les deux fait répondre
         * « Transaction Ambiguous » et débite la cagnotte pour rien.
         *
         * En réglage plutôt qu'en dur : si Paynala renomme ses modes ou en
         * ajoute un, cela se change dans un .env, sans redéploiement de code.
         */
        'routage_disburse' => [
            'entreprise'  => env('PAYNALA_MODE_ENTREPRISE', 'B2B'),
            'particulier' => env('PAYNALA_MODE_PARTICULIER', 'B2C'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | FCM — Push notifications mobile (Firebase Cloud Messaging)
    |--------------------------------------------------------------------------
    |
    | Remplace OneSignal (migration 2026-08 : le plan gratuit OneSignal plafonne
    | le push mobile à 1 000 MAU au 01/10/2026). FCM/APNs en direct = gratuit à
    | l'échelle. Identifiants générés dans la console Firebase.
    |
    */
    // Notifications push : FCM/APNs en direct (remplace OneSignal).
    // - project_id  : id du projet Firebase.
    // - credentials : chemin du JSON de compte de service (généré côté Firebase :
    //   Project settings → Service accounts → Generate new private key).
    'fcm' => [
        'project_id'  => env('FCM_PROJECT_ID'),
        'credentials' => env('FCM_CREDENTIALS_PATH', storage_path('app/fcm/service-account.json')),
    ],

    'wirepick' => [
        'client_id' => env('WIREPICK_CLIENT_ID'),
        'password'  => env('WIREPICK_PASSWORD'),
        // Nom d'expéditeur affiché sur le téléphone du destinataire (max 11 car.).
        'from'      => env('WIREPICK_FROM', 'Tonji'),
    ],

    'twilio' => [
        // Compte SMS / OTP (Verify)
        'account_sid'        => env('TWILIO_ACCOUNT_SID'),
        'auth_token'         => env('TWILIO_AUTH_TOKEN'),
        'verify_service_sid' => env('TWILIO_VERIFY_SERVICE_SID'),
        'override_recipient' => env('TWILIO_OVERRIDE_RECIPIENT'),

        // Compte WhatsApp (peut être différent du compte SMS)
        'wa_account_sid'     => env('TWILIO_WA_ACCOUNT_SID',  env('TWILIO_ACCOUNT_SID')),
        'wa_auth_token'      => env('TWILIO_WA_AUTH_TOKEN',   env('TWILIO_AUTH_TOKEN')),
        'wa_number'          => env('TWILIO_WA_NUMBER'),       // whatsapp:+14155238886

        'skip_signature'     => env('TWILIO_SKIP_SIGNATURE', false),
        // Si défini, tous les OTP Twilio sont envoyés à ce numéro
        // (au lieu du numéro saisi). Workaround pour le compte trial
        // qui n'autorise que les Verified Caller IDs. L'user qui tape
        // son numéro côté app reste enregistré avec SON numéro en DB ;
        // seul l'appel Twilio est redirigé. À retirer dès qu'on passe
        // en compte payant.
        'override_recipient' => env('TWILIO_OVERRIDE_RECIPIENT'),
    ],

    // ────────────────────────────────────────────────────────────────────────
    // Canal WhatsApp — fournisseur commutable (Twilio ↔ Meta Cloud API).
    //
    // `driver` est l'UNIQUE point de bascule : il pilote À LA FOIS la réception
    // (parsing + validation de signature du webhook) ET l'envoi sortant. La
    // config Twilio ci-dessus reste intacte : repasser driver = 'twilio'
    // réactive le canal existant sans aucune autre modification.
    //   - 'twilio' (défaut) : webhook TwiML + TwilioSenderService (existant).
    //   - 'meta'            : webhook JSON Cloud API + MetaSenderService (Graph API).
    // ────────────────────────────────────────────────────────────────────────
    'whatsapp' => [
        'driver' => env('WHATSAPP_DRIVER', 'twilio'),

        // ── Rendu de l'interface du bot — commutable (texte ↔ moderne) ──────────
        // Variable globale UNIQUE qui pilote l'APPARENCE des menus WhatsApp :
        //   - 'texte'   (défaut) : menus « tapez 1/2/3 » historiques. Aucun changement.
        //   - 'moderne'          : menus tappables (boutons ≤3, listes ≤10) quand
        //                          l'étape a une version interactive (BotUiMenus) ;
        //                          sinon, OU en cas d'échec d'envoi → RETOMBÉE
        //                          automatique sur le texte. BotService n'est jamais
        //                          modifié. N'a d'effet que sur le canal Meta.
        'ui' => env('WHATSAPP_UI', 'texte'),

        // Meta WhatsApp Cloud API — utilisé uniquement si driver = 'meta'.
        'meta' => [
            // Access token permanent (System User) pour appeler la Graph API.
            'token'           => env('META_WHATSAPP_TOKEN'),
            // Identifiant du numéro expéditeur (Phone Number ID, pas le numéro lui-même).
            'phone_number_id' => env('META_WHATSAPP_PHONE_NUMBER_ID'),
            // App Secret Meta — sert à valider la signature X-Hub-Signature-256 des webhooks.
            'app_secret'      => env('META_WHATSAPP_APP_SECRET'),
            // Token de vérification du webhook, comparé au hub.verify_token du GET Meta.
            'verify_token'    => env('META_WHATSAPP_VERIFY_TOKEN'),
            // Version de la Graph API (ex : v21.0).
            'graph_version'   => env('META_GRAPH_VERSION', 'v21.0'),
            // Bypass de la validation de signature (dev/CI uniquement, jamais en prod).
            'skip_signature'  => env('META_WHATSAPP_SKIP_SIGNATURE', false),
        ],

        // ── Flows (formulaires natifs WhatsApp) ────────────────────────────────
        // ID de chaque Flow PUBLIÉ chez Meta. Vide = Flow non configuré → repli
        // automatique sur le parcours texte. Un Flow n'a d'effet que si
        // WHATSAPP_UI=moderne ET son ID ci-dessous est renseigné (+ driver=meta).
        'flows' => [
            'creer_cagnotte' => env('TONJI_FLOW_CREER_CAGNOTTE_ID'),
        ],

        // ── Templates (notifications proactives hors fenêtre 24 h) ─────────────
        // Nom EXACT de chaque template APPROUVÉ chez Meta. Vide = fonctionnalité
        // désactivée (la commande cron ne fait rien). Chaque envoi est PAYANT (UTILITY).
        'templates' => [
            'langue'           => env('WHATSAPP_TEMPLATE_LANG', 'fr'),
            'resume_quotidien' => env('TONJI_TEMPLATE_RESUME_QUOTIDIEN'),
        ],
    ],

    // Envoi d'e-mails transactionnels via l'API Mailgun (réutilise le compte
    // Paynala, domaine paynala.com). Appelée en HTTP direct — pas besoin du
    // transport Mailgun de Laravel ni d'un package composer supplémentaire.
    'mailgun' => [
        /*
         * Hors production : toute adresse est remplacée par celle-ci, le
         * destinataire d'origine passant dans le sujet. Miroir de
         * RETRAIT_SMS_DESTINATAIRE_FORCE. Vide = aucun détournement, donc de
         * vrais commerçants reçoivent les essais de recette.
         */
        'destinataire_force' => env('MAIL_DESTINATAIRE_FORCE', ''),
        'domain'   => env('MAILGUN_DOMAIN', 'paynala.com'),
        'secret'   => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.eu.mailgun.net'),
        'from'     => env('MAIL_FROM_ADDRESS', 'noreply@paynala.com'),
        'from_name'=> env('MAIL_FROM_NAME', 'Tonji'),
    ],

    // URL du dashboard admin (pour les liens dans les e-mails d'invitation).
    // Lien du dashboard admin, utilisé par les boutons des e-mails sortants.
    //
    // SANS DÉFAUT, volontairement. Il valait auparavant l'URL de l'API, et
    // l'invitation d'un administrateur partait donc avec un bouton « Se
    // connecter » qui menait à du JSON — un lien plausible et faux, le pire
    // genre. Vide, le gabarit {@see \App\Services\Mail\EmailLayout::render()}
    // omet simplement le bouton : l'invitation garde ses identifiants, elle
    // perd seulement le raccourci.
    //
    // L'absence est signalée par `Registre::REGLAGES_SUSPECTS` (`vide_aussi`),
    // donc `tonji:sante` et `tonji:audit` la montrent au lieu de la taire.
    'admin_dashboard_url' => env('ADMIN_DASHBOARD_URL'),

    /*
     * Portail de suivi des marchands, cité en dernière ligne du message de
     * paiement. Vide par défaut : l'adresse n'est pas arrêtée, et la ligne
     * disparaît du message tant qu'elle ne l'est pas — mieux vaut pas de lien
     * qu'un lien mort dans un SMS facturé.
     */
    'portail_marchand_url' => env('PORTAIL_MARCHAND_URL', ''),

    // Supabase Storage — stockage des pièces des associations (bucket PRIVÉ).
    // Réutilise l'URL + la clé service_role déjà présentes dans le .env.
    // Alertes administrateurs : retenues hors production, sauf si l'on veut
    // justement vérifier la chaîne d'envoi depuis la recette.
    'admin_alertes' => [
        'hors_prod' => env('ADMIN_ALERTES_HORS_PROD', false),
    ],

    'supabase' => [
        'url'          => env('SUPABASE_URL'),
        'service_role' => env('SUPABASE_SERVICE_ROLE_KEY'),
        'bucket'       => env('SUPABASE_STORAGE_BUCKET', 'tonji-documents'),
    ],

];
