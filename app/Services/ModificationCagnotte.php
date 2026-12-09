<?php

namespace App\Services;

use App\Models\TondoCagnotte;
use App\Models\TondoCagnotteModification;
use App\Models\TondoUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Changer un paramètre de cagnotte : preuve, puis délai, puis effet.
 *
 * **Un seul endroit décide** — quatrième service de cette famille, après
 * {@see SortiesAutorisees}, {@see CollecteAutorisee} et {@see PlafondCollecte},
 * et pour la même raison : trois canaux (app, web, bot WhatsApp) peuvent
 * demander la modification, et chacun porterait sinon sa copie de la règle,
 * avec son propre message. Corriger l'un laisserait les autres mentir.
 *
 * ── Amendement à RÈGLE 3 (Daniel, 2026-12-07) ───────────────────────────────
 *
 * RÈGLE 3 posait le numéro de retrait comme immuable après création.
 * L'intention était anti-fraude, mais l'immuabilité créait un piège sans
 * issue — déjà décrit dans {@see VerificationNumeroRetrait} : un numéro sans
 * compte Airtel actif s'y gravait définitivement, et le reversement échouait
 * des semaines plus tard, sans recours. Le seul recours restant était une
 * intervention administrateur à la main, non tracée.
 *
 * Un changement encadré est donc PLUS sûr que l'immuabilité : il exige une
 * preuve, il laisse une trace, et il se rétracte.
 *
 * ── Les trois temps ─────────────────────────────────────────────────────────
 *
 *  1. **La preuve** — OTP sur le numéro de l'ORGANISATEUR. Ce service ne la
 *     porte pas : l'authentification reste au contrôleur, comme partout
 *     ailleurs. Ici ne vit que la règle de délai.
 *  2. **Le délai** — 48 h par défaut, réglables. L'organisateur peut annuler.
 *     PENDANT CE TEMPS, LE RETRAIT AUTOMATIQUE DE LA COLLECTE EST SUSPENDU
 *     ({@see retraitAutoSuspendu()}).
 *  3. **L'effet** — {@see appliquerEchues()}, appelée par le planificateur,
 *     écrit la valeur sur la collecte.
 *
 * Le retrait automatique, lui, ne demande JAMAIS d'OTP : il verse sur le
 * numéro de retrait sans humain dans la boucle, il n'y aurait personne à
 * élever. Et depuis le 2026-12-07, pas d'OTP non plus sur un reversement
 * amorcé — l'OTP est réservé aux modifications de paramètres.
 */
class ModificationCagnotte
{
    /** Délai par défaut entre la demande validée et son effet. */
    public const DELAI_HEURES_DEFAUT = 48;

    public function __construct(private readonly TondoConfigService $config) {}

    /**
     * Le dispositif est-il allumé pour ce projet ?
     *
     * Éteint par défaut, et consulté ICI seulement : le SQL joué et le code
     * déployé ne changent donc rien tant que personne n'a basculé le réglage.
     * Tant qu'il est éteint, aucune modification n'est possible — on retrouve
     * exactement le comportement d'avant, l'immuabilité de RÈGLE 3.
     */
    public function active(string $projectId): bool
    {
        return (bool) ($this->config->getOperatorConfig($projectId)['modification_cagnotte_controlee'] ?? false);
    }

    /** Heures entre la demande validée et son entrée en vigueur. */
    public function delaiHeures(string $projectId): int
    {
        $heures = $this->config->getOperatorConfig($projectId)['modification_cagnotte_delai_heures'] ?? null;

        // `null` et `0` valent tous deux « rien de réglé ». Un délai nul
        // rendrait le changement immédiat, ce qui n'est pas un réglage mais la
        // suppression de la protection — et pour ça il y a le drapeau.
        return $heures ? (int) $heures : self::DELAI_HEURES_DEFAUT;
    }

    /**
     * La demande vivante sur ce champ de cette collecte, ou `null`.
     */
    public function enAttente(
        string $cagnotteId,
        string $champ = TondoCagnotteModification::CHAMP_NUMERO_RETRAIT,
    ): ?TondoCagnotteModification {
        return TondoCagnotteModification::query()
            ->where('cagnotte_id', $cagnotteId)
            ->where('champ', $champ)
            ->where('statut', TondoCagnotteModification::STATUT_EN_ATTENTE)
            ->first();
    }

    /**
     * Le retrait automatique de cette collecte doit-il passer son tour ?
     *
     * Consulté à chaque passage du cron de reversement (18 h) et de la clôture
     * à l'échéance. Vrai dès qu'une modification quelconque est en attente :
     * on ne cherche pas à savoir laquelle, parce qu'aucun paramètre en cours
     * de changement ne justifie de déplacer de l'argent maintenant.
     *
     * Une suspension n'est PAS un refus : la collecte reprendra au passage
     * suivant, une fois la modification appliquée ou annulée. Rien n'est perdu,
     * tout est différé.
     */
    public function retraitAutoSuspendu(string $cagnotteId): bool
    {
        return TondoCagnotteModification::query()
            ->where('cagnotte_id', $cagnotteId)
            ->where('statut', TondoCagnotteModification::STATUT_EN_ATTENTE)
            ->exists();
    }

    /**
     * Les identifiants des collectes dont le retrait auto est suspendu.
     *
     * Rendu en bloc pour le cron, qui traite un lot : poser la question
     * collecte par collecte ferait une requête par ligne, et le planificateur
     * tourne sur tout le parc.
     *
     * @return list<string>
     */
    public function collectesSuspendues(string $projectId): array
    {
        return TondoCagnotteModification::query()
            ->where('project_id', $projectId)
            ->where('statut', TondoCagnotteModification::STATUT_EN_ATTENTE)
            ->pluck('cagnotte_id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Enregistre une demande de modification, avec sa date d'effet.
     *
     * L'appelant a DÉJÀ vérifié l'OTP. Deux appels concurrents sont arbitrés
     * par l'index unique partiel de la table, pas par une lecture préalable —
     * sans quoi la seconde demande repousserait en silence l'échéance de la
     * première (leçon de la double-cotisation du 2026-08-31).
     *
     * @param  string $valeur  Nouvelle valeur. Pour un numéro : E.164.
     */
    public function demander(
        TondoCagnotte $cagnotte,
        TondoUser $demandeur,
        string $champ,
        string $valeur,
        ?string $canal = null,
    ): TondoCagnotteModification {
        // Une demande vivante existe déjà sur ce champ : on la rend telle
        // quelle. Redemander ne doit pas repousser la date d'effet, sinon il
        // suffirait de redemander en boucle pour que le délai ne soit jamais
        // franchi — ni jamais purgé.
        if ($existante = $this->enAttente($cagnotte->id, $champ)) {
            return $existante;
        }

        // Instancier puis affecter, au lieu de `create()` : la PK est dans
        // `$guarded`, donc l'affectation en masse l'écarterait SANS RIEN DIRE.
        //
        // Et la clé doit être générée ici, pas laissée au DEFAULT Postgres :
        // `UuidPrimary` pose `incrementing = false`, si bien qu'Eloquent ne
        // relit pas la valeur produite par la base. Le modèle rendu sortirait
        // avec un `id` vide — y compris en Postgres — et l'app recevrait un
        // identifiant nul pour son bouton « annuler ». Le DEFAULT reste en
        // place et ne gêne pas : Postgres utilise la valeur fournie.
        $demande = new TondoCagnotteModification();

        $demande->id          = (string) Str::uuid();
        $demande->project_id  = $cagnotte->project_id;
        $demande->cagnotte_id = $cagnotte->id;
        $demande->demande_par = $demandeur->id;
        $demande->champ       = $champ;
        $demande->valeur      = $valeur;
        // On fige l'ancienne valeur maintenant, pas à l'application : si elle
        // changeait entre-temps par un autre chemin, le dossier doit dire ce
        // que l'organisateur croyait remplacer.
        $demande->valeur_precedente = $cagnotte->{$champ} ?? null;
        $demande->effectif_le = Carbon::now()->addHours($this->delaiHeures($cagnotte->project_id));
        $demande->statut      = TondoCagnotteModification::STATUT_EN_ATTENTE;
        $demande->canal       = $canal;

        $demande->save();

        return $demande;
    }

    /**
     * L'organisateur renonce avant l'échéance.
     *
     * Seule une demande `en_attente` s'annule : une demande déjà appliquée ne
     * se « dé-applique » pas — il faudrait en déposer une nouvelle, avec son
     * propre OTP et son propre délai. C'est voulu : un retour en arrière
     * silencieux serait un second changement non prouvé.
     */
    public function annuler(string $id, string $demandeurId): bool
    {
        $lignes = TondoCagnotteModification::query()
            ->where('id', $id)
            ->where('demande_par', $demandeurId)
            ->where('statut', TondoCagnotteModification::STATUT_EN_ATTENTE)
            ->update([
                'statut'    => TondoCagnotteModification::STATUT_ANNULEE,
                'statut_le' => Carbon::now(),
            ]);

        return $lignes > 0;
    }

    /**
     * Applique les demandes dont le délai est écoulé.
     *
     * Appelée par le planificateur. Le passage de `en_attente` à `appliquee`
     * est un **claim atomique** : l'`update` conditionné sur le statut sert de
     * verrou, et deux exécutions concurrentes du cron n'écriront pas deux fois
     * la même valeur. Le claim précède l'écriture sur la collecte — si le
     * processus meurt entre les deux, la demande est perdue plutôt
     * qu'appliquée deux fois, et l'organisateur la redéposera. L'inverse
     * (écrire puis claim) risquerait un double mouvement de paramètre.
     *
     * @return int Nombre de demandes appliquées.
     */
    public function appliquerEchues(): int
    {
        // ⚠️ Rien à faire tant que la table n'est pas là.
        //
        // Cette commande passe toutes les quinze minutes, SANS regarder le
        // drapeau du dispositif : elle doit finir les demandes déjà prises,
        // même si on vient d'éteindre la fonctionnalité. Elle tourne donc aussi
        // pendant la fenêtre qui sépare le déploiement du code et le jeu du SQL
        // de production — et sans ce contrôle, elle y échouerait quatre fois
        // par heure, en remplissant le journal d'une erreur qui n'en est pas
        // une.
        //
        // Sans table, aucune demande ne peut être échue : zéro est la bonne
        // réponse, pas un repli.
        if (! Schema::hasTable(project_table('cagnotte_modifications'))) {
            return 0;
        }

        $echues = TondoCagnotteModification::query()
            ->where('statut', TondoCagnotteModification::STATUT_EN_ATTENTE)
            ->where('effectif_le', '<=', Carbon::now())
            ->get();

        $appliquees = 0;

        foreach ($echues as $demande) {
            // Claim atomique : seul le processus qui fait passer la ligne de
            // 'en_attente' à 'appliquee' a le droit d'écrire la valeur.
            $gagne = TondoCagnotteModification::query()
                ->where('id', $demande->id)
                ->where('statut', TondoCagnotteModification::STATUT_EN_ATTENTE)
                ->update([
                    'statut'    => TondoCagnotteModification::STATUT_APPLIQUEE,
                    'statut_le' => Carbon::now(),
                ]);

            if ($gagne === 0) {
                continue;
            }

            // L'écriture passe par une requête ciblée plutôt que par le modèle :
            // on ne touche QUE la colonne demandée, sans risquer de réécrire au
            // passage un champ lu avant le délai (le solde, par exemple, a
            // bougé depuis).
            DB::table(project_table('cagnottes'))
                ->where('id', $demande->cagnotte_id)
                ->update([$demande->champ => $demande->valeur]);

            // Le masque suit le numéro : c'est lui que voient les cotisants, et
            // le laisser sur l'ancienne valeur afficherait une destination qui
            // n'existe plus.
            if ($demande->champ === TondoCagnotteModification::CHAMP_NUMERO_RETRAIT) {
                DB::table(project_table('cagnottes'))
                    ->where('id', $demande->cagnotte_id)
                    ->update(['numero_retrait_masque' => self::masquer($demande->valeur)]);
            }

            $appliquees++;
        }

        return $appliquees;
    }

    /**
     * Masque un numéro pour l'affichage : indicatif + opérateur, puis des
     * étoiles, puis les deux derniers chiffres.
     *
     * Reproduit `CagnottesController::maskPhone()` — dupliqué à regret, mais
     * la méthode y est privée et ce service n'a pas à dépendre d'un
     * contrôleur. À factoriser le jour où un troisième appelant apparaît.
     */
    public static function masquer(string $numero): string
    {
        $clean = preg_replace('/\s+/', '', $numero) ?? '';

        if (strlen($clean) <= 4) {
            return $clean;
        }

        $prefix = substr($clean, 0, strlen($clean) - 6);
        $last2  = substr($clean, -2);

        return $prefix . str_repeat('*', strlen($clean) - strlen($prefix) - 2) . $last2;
    }
}
