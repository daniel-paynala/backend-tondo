<?php

namespace App\Services\WhatsApp;

/**
 * Catalogue des versions INTERACTIVES des menus du bot WhatsApp.
 *
 * Couche additive, 100 % découplée de {@see BotService} : on NE modifie jamais
 * le bot texte. Ici on associe une ÉTAPE de session (ex : 'menu') à sa version
 * tappable (boutons ≤3 ou liste ≤10 lignes). Le WebhookController n'utilise ce
 * catalogue que si la variable globale services.whatsapp.ui vaut 'moderne' ;
 * si pour() renvoie null, ou si l'envoi interactif échoue → repli sur le texte.
 *
 * RÈGLE D'OR : l'`id` de chaque bouton/ligne DOIT être exactement le choix
 * qu'attend le bot texte pour cette étape (ex : "1" pour Cotiser au menu
 * principal, "0" pour annuler au récap). WhatsApp renvoie cet id quand
 * l'utilisateur tape ; il est réinjecté tel quel dans BotService::traiter(),
 * donc la logique texte ne bouge pas.
 *
 * Le CORPS du message interactif n'est pas défini ici : le WebhookController
 * reprend le texte du bot débarrassé du bloc « 1️⃣ 2️⃣… / Tapez le numéro »
 * (voir corpsSansOptions), ce qui préserve tout le contenu dynamique (récap,
 * nom de cagnotte, avertissements…) sans dupliquer la liste numérotée.
 *
 * Pour AJOUTER un menu : ajouter un cas dans pour() renvoyant un spec. Un spec
 * peut fixer un corps sur-mesure via la clé 'texte' (sinon corps = texte nettoyé).
 */
class BotUiMenus
{
    /**
     * Version interactive d'une étape, ou null si aucune (→ repli texte).
     *
     * Toutes les étapes de SAISIE (code, montant, numéro, OTP, titre, date…),
     * la LISTE des cagnottes (contenu variable) et l'ATTENTE de paiement
     * retournent null volontairement : elles restent en texte.
     *
     * @param  string|null $etape     Étape courante de la session (lue APRÈS traiter()).
     * @param  array<string, mixed> $contexte  Données de session. Le bot y range
     *        ce que le menu texte vient d'afficher, pour que la version
     *        tappable propose exactement les mêmes options — ce fichier n'a
     *        accès ni à la collecte ni aux verrous.
     * @return array{type:string,bouton?:string,texte?:string,boutons?:array<int,array{id:string,titre:string}>,sections?:array<int,array{titre:string,lignes:array<int,array{id:string,titre:string,desc?:string}>}>}|null
     */
    public static function pour(?string $etape, array $contexte = []): ?array
    {
        return match ($etape) {
            // 'menu' en PAUSE : menu principal gardé en TEXTE le temps de trancher
            // le rendu (2 messages + corps « Ou : » du 2e). Réactiver = décommenter.
            // 'menu'                    => self::menuPrincipal(),
            'creer.type'                 => self::choixType(),
            // 'creer.cotisation.nom' en PAUSE : création de cagnotte gardée en
            // PARCOURS TEXTE (le Flow n'est pas encore publié chez Meta).
            // Réactiver = décommenter (et renseigner TONJI_FLOW_CREER_CAGNOTTE_ID).
            // 'creer.cotisation.nom'    => self::flowCreerCagnotte(),
            'creer.tontine.periodicite'  => self::periodicite(),
            'creer.tontine.jour_mois'    => self::jourDuMois(),
            'creer.recap'                => self::confirmationCreation(),
            'gerer.certification'        => self::certificationMajorite(),
            'gerer.cagnotte'             => self::menuCagnotte($contexte),
            'gerer.fermer.confirm'       => self::confirmationFermeture(),
            default                      => null,   // pas de version interactive → texte
        };
    }

    /**
     * Menu principal en BOUTONS, sur DEUX messages (3 puis 2).
     *
     * WhatsApp plafonne à 3 boutons/message : on fournit les 5 boutons et le
     * WebhookController les découpe automatiquement en groupes de 3 → un 1er
     * message (Cotiser/Créer/Gérer) puis un 2e (Rejoindre/Aide), tous tappables.
     * Le corps du 2e message vient de 'suite'. Les id correspondent au dispatch
     * de handleMenu() (1=Cotiser, 2=Rejoindre, 3=Créer, 4=Gérer, 5=Aide).
     */
    private static function menuPrincipal(): array
    {
        // Ordre d'origine du bot (= handleMenu) : Cotiser(1), Rejoindre(2),
        // Créer(3), Gérer(4), Aide(5). Sans emoji. Les 5 boutons partent en 2
        // messages (3 puis 2) via le découpage du WebhookController.
        //
        // ⚠️ Titres de bouton limités à 20 car. par WhatsApp : « Cotiser à une
        // cagnotte » (22) et « Rejoindre une cagnotte » (22) ne rentrent pas —
        // on garde la forme courte. Créer/Gérer tiennent en entier.
        return [
            'type'    => 'boutons',
            'texte'   => "Bienvenue sur Tonji ! Que veux-tu faire ?",
            'suite'   => 'Ou :',
            'boutons' => [
                // Groupe 1 (message 1) — formes conjuguées (tutoiement), ≤ 20 car.
                ['id' => '1', 'titre' => 'Cotise'],
                ['id' => '2', 'titre' => 'Rejoins une cagnotte'],
                ['id' => '3', 'titre' => 'Crée une cagnotte'],
                // Groupe 2 (message 2)
                ['id' => '4', 'titre' => 'Gère tes cagnottes'],
                ['id' => '5', 'titre' => 'Contacte le support'],
            ],
        ];
    }

    /**
     * Créer une cagnotte → FORMULAIRE natif (Flow) au lieu du parcours texte.
     *
     * Se déclenche quand l'utilisateur vient de choisir « Créer » (étape
     * 'creer.cotisation.nom', où le bot texte allait demander le nom). Renvoie
     * null si aucun Flow n'est publié/configuré → le parcours texte reprend
     * normalement. Le pré-remplissage du numéro est ajouté par le WebhookController
     * (il a le numéro de l'expéditeur ; ici on ne connaît que l'étape).
     */
    private static function flowCreerCagnotte(): ?array
    {
        $flowId = config('services.whatsapp.flows.creer_cagnotte');
        if (empty($flowId)) {
            return null;   // Flow non configuré → parcours texte
        }

        return [
            'type'    => 'flow',
            'texte'   => "✨ Créons ta cagnotte — remplis le formulaire 👇",
            'flow'    => 'creer_cagnotte',
            'flow_id' => (string) $flowId,
            'cta'     => 'Créer une cagnotte',
            'screen'  => 'CREER_CAGNOTTE',
        ];
    }

    /** Créer → choix du type : Cagnotte (1) ou Tontine (2). 2 options → boutons. */
    private static function choixType(): array
    {
        return [
            'type'    => 'boutons',
            'boutons' => [
                ['id' => '1', 'titre' => '💰 Cagnotte'],
                ['id' => '2', 'titre' => '🔄 Tontine'],
            ],
        ];
    }

    /** Créer tontine → périodicité : 1 sem (1), 2 sem (2), 1 mois (3). 3 → boutons. */
    private static function periodicite(): array
    {
        return [
            'type'    => 'boutons',
            'boutons' => [
                ['id' => '1', 'titre' => '1 semaine'],
                ['id' => '2', 'titre' => '2 semaines'],
                ['id' => '3', 'titre' => '1 mois'],
            ],
        ];
    }

    /** Créer tontine → jour du mois : le 5 (1), le 7 (2), le 15 (3). 3 → boutons. */
    private static function jourDuMois(): array
    {
        return [
            'type'    => 'boutons',
            'boutons' => [
                ['id' => '1', 'titre' => 'Le 5'],
                ['id' => '2', 'titre' => 'Le 7'],
                ['id' => '3', 'titre' => 'Le 15'],
            ],
        ];
    }

    /** Récap création → confirmer (1) / annuler (0). Boutons. */
    private static function confirmationCreation(): array
    {
        return [
            'type'    => 'boutons',
            'boutons' => [
                ['id' => '1', 'titre' => '✅ Confirmer'],
                ['id' => '0', 'titre' => '❌ Annuler'],
            ],
        ];
    }

    /** Gérer → certification de majorité : un seul bouton (id "1"). */
    private static function certificationMajorite(): array
    {
        return [
            'type'    => 'boutons',
            'boutons' => [
                ['id' => '1', 'titre' => '✅ Je certifie'],
            ],
        ];
    }

    /**
     * Menu d'une cagnotte gérée : Historique (1), Transférer (2), Payer (3),
     * Fermer (4), Retour à la liste (5).
     *
     * **Les identifiants sont ceux du bot texte, et ils ne glissent pas.**
     * « Payer » dépend de l'interrupteur du dashboard : quand le service est
     * fermé la ligne disparaît, mais Fermer reste 4 et Retour reste 5.
     * Renuméroter aurait fait pointer la liste tappable vers une autre action
     * que celle annoncée par le texte — exactement le genre d'écart qui envoie
     * de l'argent au mauvais endroit.
     *
     * L'état vient de la session (`menu_marchand_actif`), posé par le bot au
     * moment où il a rendu le menu texte. Le relire ici depuis la base serait
     * une seconde lecture, qui pourrait donner un autre résultat que celle du
     * texte et désaligner les deux rendus du MÊME message.
     *
     * Le nom de la cagnotte reste dans le corps, via le texte nettoyé du bot.
     *
     * @param array<string, mixed> $contexte Données de session.
     */
    private static function menuCagnotte(array $contexte = []): array
    {
        $lignes = [
            ['id' => '1', 'titre' => 'Historique', 'desc' => 'Qui a payé, combien'],
            ['id' => '2', 'titre' => 'Transférer', 'desc' => 'Envoyer à une personne'],
        ];

        if ($contexte['menu_marchand_actif'] ?? false) {
            $lignes[] = ['id' => '3', 'titre' => 'Payer', 'desc' => 'Régler un commerce'];
        }

        $lignes[] = ['id' => '4', 'titre' => 'Fermer la cagnotte'];

        // Numéro de retrait : identifiant 6, affiché AVANT le retour.
        //
        // 6 et non 3 : les identifiants ne glissent jamais (voir plus haut),
        // et 3 reste réservé à « Payer » même quand le service est fermé.
        // L'ordre d'AFFICHAGE, lui, garde « Retour » en dernier — convention
        // de tous les autres menus du bot, et une liste tappable se lit par
        // ses libellés, pas par ses numéros.
        //
        // La ligne DISPARAÎT quand le dispositif est éteint au niveau du
        // projet : ce n'est pas un verrou momentané sur cette collecte, c'est
        // une fonctionnalité absente. La barrer inviterait à réessayer demain.
        if ($contexte['menu_modif_numero_actif'] ?? false) {
            // Aucune durée ici : le délai est réglable par projet et ce fichier
            // n'a pas la configuration. Le chiffre exact est dit à l'étape
            // suivante, lu là où il est réglé.
            $lignes[] = ['id' => '6', 'titre' => 'Numéro de retrait', 'desc' => 'En changer · avec délai'];
        }

        $lignes[] = ['id' => '5', 'titre' => '◀️ Retour à la liste'];

        return [
            'type'     => 'liste',
            'bouton'   => 'Actions',
            'sections' => [[
                'titre'  => 'Cette cagnotte',
                'lignes' => $lignes,
            ]],
        ];
    }

    /** Fermer la cagnotte → Oui (1) / Non (2). Boutons. */
    private static function confirmationFermeture(): array
    {
        return [
            'type'    => 'boutons',
            'boutons' => [
                ['id' => '1', 'titre' => '✅ Oui, fermer'],
                ['id' => '2', 'titre' => '↩️ Non, annuler'],
            ],
        ];
    }

    /**
     * Retire d'un texte de menu le bloc des options numérotées et les lignes
     * d'invite « Tapez… », pour en faire le CORPS d'un message interactif.
     *
     * Supprime, ligne par ligne :
     *   - les options en chiffre-emoji (1️⃣ 2️⃣ …) ;
     *   - la ligne de retour « #️⃣ … » ;
     *   - toute ligne contenant « Tapez … ».
     * Le reste (intro, récap, avertissements) est conservé tel quel — c'est ce
     * qui préserve le contenu dynamique. Les sauts de ligne multiples sont réduits.
     *
     * @param  string $texte  Réponse texte brute du bot.
     * @return string         Corps nettoyé (peut être vide si le texte n'était que des options).
     */
    public static function corpsSansOptions(string $texte): string
    {
        $gardees = [];
        foreach (preg_split('/\r?\n/', $texte) as $ligne) {
            $t = trim($ligne);
            // Option en chiffre-emoji (« 1️⃣ … ») ou ligne de retour « #️⃣ … ».
            if (preg_match('/^\s*[0-9]\x{FE0F}?\x{20E3}/u', $t)) {
                continue;
            }
            if (preg_match('/^\s*#\x{FE0F}?\x{20E3}/u', $t)) {
                continue;
            }
            // Ligne d'invite « Tapez le numéro… », « _Tapez *1* pour…_ », « ⚠️ Tapez… ».
            // NB : pas de \b — le « _ » de formatage WhatsApp compte comme un
            // caractère de mot et ferait échouer la frontière avant « Tapez ».
            if (preg_match('/tapez/iu', $t)) {
                continue;
            }
            $gardees[] = $ligne;
        }

        // Réduit les trous laissés par les lignes supprimées.
        return trim(preg_replace('/\n{3,}/', "\n\n", implode("\n", $gardees)));
    }
}
