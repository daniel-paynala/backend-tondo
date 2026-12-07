<?php

namespace App\Console\Commands;

use App\Services\Mail\AdminNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Surveillance des flux : trois motifs qui méritent un œil humain.
 *
 * ── Ce que cette commande est, et ce qu'elle n'est pas ──────────────────────
 *
 * Elle SIGNALE. Elle ne bloque rien, ne suspend rien, ne refuse rien. Aucun
 * des trois motifs n'est une preuve de fraude : chacun a une explication
 * parfaitement honnête au moins aussi fréquente que la malhonnête. Une
 * collecte qui atteint son objectif et se reverse aussitôt ressemble trait
 * pour trait à un compte-tuyau. Trancher automatiquement reviendrait à geler
 * l'argent de gens honnêtes sur une coïncidence.
 *
 * Elle est donc strictement en LECTURE : aucun `INSERT`, aucun `UPDATE`,
 * aucun `DELETE`, nulle part. Le pire qu'un bug puisse produire est une
 * alerte de trop.
 *
 * ── Les motifs, côté ENTRÉE ─────────────────────────────────────────────────
 *
 * 1. VOLUME ANORMAL — un compte qui cotise au-delà du plafond journalier
 *    opérateur (donc en l'ayant contourné), ou une collecte qui encaisse une
 *    somme inhabituelle en vingt-quatre heures.
 *
 * 2. COTISATIONS FRACTIONNÉES — un même numéro qui découpe en plusieurs
 *    versements rapprochés ce qu'il aurait dû verser en un. Deux gravités :
 *    « beaucoup de petits versements » (faible, souvent un automate ou un
 *    doigt nerveux) et « un cumul qui dépasse le plafond PAR TRANSACTION sans
 *    qu'aucune transaction ne l'atteigne » (fort — c'est la définition du
 *    contournement : le plafond n'a pas été franchi, il a été évité).
 *
 * ── La charnière ────────────────────────────────────────────────────────────
 *
 * 3. ENTRÉE MASSIVE, SORTIE IMMÉDIATE — l'argent entre et repart dans la
 *    foulée. Le motif le plus signalant d'une collecte qui ne collecte pas
 *    mais fait transiter.
 *
 * ── Les motifs, côté SORTIE ─────────────────────────────────────────────────
 *
 * 4. DÉCAISSEMENTS EN CHAÎNE — plusieurs reversements successifs sur une même
 *    collecte, ÉTALÉS dans le temps. L'étalement n'est pas un détail : au-delà
 *    du plafond par envoi, le produit découpe lui-même un reversement en
 *    plusieurs envois partis d'un bloc. Les compter signalerait le
 *    fonctionnement normal à chaque gros reversement.
 *
 * 5. RETRAITS ÉLEVÉS RÉCURRENTS — un même numéro bénéficiaire qui encaisse
 *    gros plusieurs jours de suite. Un gros retrait isolé est une cagnotte qui
 *    aboutit ; répété, c'est un rythme, et un rythme n'est pas un événement.
 *
 * 6. UN NUMÉRO AU SERVICE DE PLUSIEURS COLLECTES — le numéro de retrait étant
 *    immuable, c'est un montage durable, pas une faute de frappe. Faible si un
 *    seul créateur est derrière (un organisateur actif), FORT si les créateurs
 *    diffèrent : plusieurs personnes collectent, une seule touche.
 *
 * 7. COLLECTE ÉCLAIR — créée, remplie et vidée dans la journée. Faible : une
 *    collecte urgente honnête a exactement cette forme.
 *
 * 8. ÉCHECS DE REVERSEMENT RÉPÉTÉS vers un même numéro — numéro mort, ou
 *    quelqu'un qui teste des numéros.
 *
 * Les motifs 5, 6 et 8 portent leur PROPRE fenêtre, en jours : une récurrence
 * sur trois jours serait invisible si le passage quotidien ne regardait qu'un
 * jour. `--jours` ne peut qu'élargir ces fenêtres, jamais les rétrécir.
 *
 * Les seuils vivent dans `config/surveillance.php`, ancrés sur les plafonds
 * opérateur réels plutôt que posés arbitrairement.
 *
 * ── Pourquoi pas de détection statistique ───────────────────────────────────
 *
 * Il n'y a pas de base de référence : 81 cotisations réussies en production
 * au 2026-12-07. Un écart-type calculé là-dessus alerterait sur du bruit en
 * se donnant l'air rigoureux. Seuils absolus, révisables, assumés comme tels.
 */
class SurveillerFluxCommand extends Command
{
    protected $signature = 'tonji:surveiller-flux
                            {--jours= : Nombre de jours à balayer (défaut : config surveillance.jours_par_defaut)}
                            {--details : Liste les lignes concernées, pas seulement leur nombre}
                            {--alerter : Écrit aux administrateurs si un motif est trouvé}';

    protected $description = 'Signale les motifs de flux à examiner : volume anormal, cotisations fractionnées, entrée massive suivie d\'une sortie immédiate.';

    /** @var array<int, array{titre: string, gravite: string, lignes: array<int, string>}> */
    private array $motifs = [];

    private Carbon $depuis;

    /** Lignes de détail reprises par motif dans le courriel d'alerte. */
    private const LIGNES_PAR_COURRIEL = 20;

    /** Références des collectes, résolues une fois pour toutes. */
    private ?array $references = null;

    public function handle(AdminNotifier $notifier): int
    {
        // Surtout pas `?:` ici : l'option arrive en chaîne, et « 0 » est
        // falsy en PHP. `--jours=0` serait donc silencieusement remplacé par
        // la valeur par défaut au lieu d'être refusé — une saisie fautive
        // passerait pour un réglage normal.
        $brut  = $this->option('jours');
        $jours = ($brut === null || $brut === '')
            ? (int) config('surveillance.jours_par_defaut', 1)
            : (int) $brut;

        if ($jours < 1) {
            $this->error('--jours doit valoir au moins 1.');

            return self::FAILURE;
        }

        $this->depuis = now()->subDays($jours);

        // ── Côté entrée ─────────────────────────────────────────────────────
        $this->volumeParPayeur();
        $this->volumeParCollecte();
        $this->fractionnement();

        // ── La charnière ────────────────────────────────────────────────────
        $this->entreeSortie();

        // ── Côté sortie ─────────────────────────────────────────────────────
        $this->decaissementsEnChaine();
        $this->retraitsRecurrents();
        $this->numeroPartage();
        $this->collecteEclair();
        $this->echecsRepetes();

        return $this->restituer($notifier, $jours);
    }

    // ── 1. Volume anormal ───────────────────────────────────────────────────

    /**
     * Un compte dont le cumul cotisé dépasse le plafond journalier opérateur.
     *
     * Volontairement groupé sur `user_id` et non sur le numéro : un numéro ne
     * peut pas dépasser son propre plafond journalier, l'opérateur le refuse.
     * Dépasser suppose donc plusieurs numéros derrière un même compte — ce
     * qui est précisément ce qu'on veut voir.
     */
    private function volumeParPayeur(): void
    {
        $seuil = (int) config('surveillance.volume.par_payeur');
        $debut = $this->debutFenetre((int) config('surveillance.volume.fenetre_h'));

        $lignes = [];

        $groupes = DB::table(project_table('payin'))
            ->where('statut', 'succes')
            ->whereNotNull('user_id')
            ->where('date_creation', '>=', $debut)
            ->groupBy('user_id')
            ->selectRaw('user_id, COUNT(*) AS n, SUM(COALESCE(montant_net, montant)) AS total')
            ->get();

        foreach ($groupes as $g) {
            if ((int) $g->total < $seuil) {
                continue;
            }

            $lignes[] = [
                'compte ' . $g->user_id,
                sprintf(
                    '%s FCFA en %d cotisation(s)',
                    number_format((int) $g->total, 0, ',', ' '),
                    (int) $g->n,
                ),
            ];
        }

        $this->signaler('Volume anormal par compte', 'fort', $lignes);
    }

    /** Une collecte qui encaisse une somme inhabituelle sur la fenêtre. */
    private function volumeParCollecte(): void
    {
        $seuil = (int) config('surveillance.volume.par_collecte');
        $debut = $this->debutFenetre((int) config('surveillance.volume.fenetre_h'));

        $lignes = [];

        $groupes = DB::table(project_table('payin'))
            ->where('statut', 'succes')
            ->where('date_creation', '>=', $debut)
            ->groupBy('cagnotte_id')
            ->selectRaw('cagnotte_id, COUNT(*) AS n, SUM(COALESCE(montant_net, montant)) AS total')
            ->get();

        foreach ($groupes as $g) {
            if ((int) $g->total < $seuil) {
                continue;
            }

            $lignes[] = [
                'collecte ' . $this->referenceCollecte($g->cagnotte_id),
                sprintf(
                    '%s FCFA en %d cotisation(s)',
                    number_format((int) $g->total, 0, ',', ' '),
                    (int) $g->n,
                ),
            ];
        }

        $this->signaler('Volume anormal par collecte', 'faible', $lignes);
    }

    // ── 2. Cotisations fractionnées ─────────────────────────────────────────

    /**
     * Un même numéro qui découpe ses versements vers une même collecte.
     *
     * La fenêtre est GLISSANTE et calculée en PHP, pas en SQL. Une requête
     * groupée par heure civile manquerait le découpage qui enjambe deux
     * heures — 11 h 55 à 12 h 05 — c'est-à-dire exactement ce qu'on cherche.
     * Le volume en jeu (les cotisations d'une journée) rend le coût
     * négligeable.
     */
    private function fractionnement(): void
    {
        $fenetreMin = (int) config('surveillance.fractionnement.fenetre_min');
        $nombre     = (int) config('surveillance.fractionnement.nombre');
        $nombreFort = (int) config('surveillance.fractionnement.nombre_fort');
        $cumulFort  = (int) config('surveillance.fractionnement.cumul_fort');

        $payins = DB::table(project_table('payin'))
            ->where('statut', 'succes')
            ->whereNotNull('numero_tel')
            ->where('date_creation', '>=', $this->depuis)
            ->orderBy('numero_tel')
            ->orderBy('cagnotte_id')
            ->orderBy('date_creation')
            ->get(['numero_tel', 'cagnotte_id', 'montant', 'montant_net', 'date_creation']);

        // Regroupe par (numéro, collecte) : c'est le couple qui caractérise le
        // découpage. Un même numéro qui cotise à dix collectes différentes
        // n'est pas suspect, c'est un généreux.
        $groupes = [];
        foreach ($payins as $p) {
            $groupes[$p->numero_tel . '|' . $p->cagnotte_id][] = $p;
        }

        $faibles = [];
        $forts   = [];

        foreach ($groupes as $cle => $lignes) {
            [$numero, $cagnotteId] = explode('|', $cle, 2);

            $pic = $this->meilleureFenetre($lignes, $fenetreMin * 60);

            $decrit = [
                $numero . ' → collecte ' . $this->referenceCollecte($cagnotteId),
                sprintf(
                    '%d versements, %s FCFA en %d min',
                    $pic['nombre'],
                    number_format($pic['cumul'], 0, ',', ' '),
                    $fenetreMin,
                ),
            ];

            if ($pic['nombre'] >= $nombreFort && $pic['cumul'] >= $cumulFort) {
                // Le cumul franchit le plafond par transaction alors
                // qu'aucune transaction ne l'atteint : contournement
                // caractérisé, pas coïncidence.
                $forts[] = $decrit;
                continue;
            }

            if ($pic['nombre'] >= $nombre) {
                $faibles[] = $decrit;
            }
        }

        $this->signaler('Fractionnement caractérisé (cumul au-delà du plafond par transaction)', 'fort', $forts);
        $this->signaler('Versements rapprochés répétés', 'faible', $faibles);
    }

    /**
     * La fenêtre la plus chargée d'une suite de mouvements triés par date.
     *
     * ── Pourquoi une VRAIE fenêtre glissante, et pas la plage balayée ───────
     *
     * La première version du motif « décaissements en chaîne » se contentait
     * de compter les reversements rapportés par la requête. Sur les données
     * réelles, avec `--jours=400`, elle a produit ceci : « 3 reversements en
     * 24 h, étalés sur 139 172 min » — soit quatre-vingt-seize jours. La
     * borne de balayage avait avalé la fenêtre du motif, et « trois
     * reversements rapprochés » était devenu « trois reversements dans toute
     * l'histoire de la collecte ». À peu près toute collecte un peu active
     * aurait fini par être signalée.
     *
     * La largeur du motif est donc appliquée ICI, indépendamment de la plage
     * lue en base. `--jours` élargit ce qu'on va CHERCHER, jamais ce que le
     * motif considère comme « rapproché ».
     *
     * @param  array<int, object> $lignes            Triés par `date_creation` croissante.
     * @param  int                $largeurSecondes   Largeur de la fenêtre.
     * @return array{nombre: int, cumul: int, etalement: int}  Étalement en secondes.
     */
    private function meilleureFenetre(array $lignes, int $largeurSecondes): array
    {
        $meilleur = ['nombre' => 0, 'cumul' => 0, 'etalement' => 0];
        $n        = count($lignes);

        // Horodatages en secondes, calculés une fois. On ne passe PAS par
        // `diffInMinutes` : sa valeur est signée depuis Carbon 3, donc
        // l'écart serait négatif dans ce sens de comparaison et la fenêtre ne
        // se fermerait jamais — tous les mouvements tomberaient dans le même
        // groupe. Une soustraction d'entiers ne dépend d'aucune version.
        $secondes = [];
        $montants = [];
        foreach (array_values($lignes) as $k => $ligne) {
            $secondes[$k] = Carbon::parse($ligne->date_creation)->getTimestamp();
            $montants[$k] = (int) ($ligne->montant_net ?? $ligne->montant);
        }

        for ($i = 0; $i < $n; $i++) {
            $cumul   = 0;
            $compte  = 0;
            $dernier = $secondes[$i];

            for ($j = $i; $j < $n; $j++) {
                if ($secondes[$j] - $secondes[$i] > $largeurSecondes) {
                    break;
                }

                $compte++;
                $cumul  += $montants[$j];
                $dernier = $secondes[$j];
            }

            // On retient la fenêtre la plus NOMBREUSE, et à nombre égal la
            // plus chargée : c'est le découpage qui nous intéresse, pas le
            // montant seul (déjà couvert par le motif « volume »).
            if ($compte > $meilleur['nombre']
                || ($compte === $meilleur['nombre'] && $cumul > $meilleur['cumul'])) {
                $meilleur = [
                    'nombre'    => $compte,
                    'cumul'     => $cumul,
                    'etalement' => $dernier - $secondes[$i],
                ];
            }
        }

        return $meilleur;
    }

    // ── 3. Entrée massive, sortie immédiate ─────────────────────────────────

    /**
     * Un reversement qui emporte l'essentiel de ce qui vient juste d'entrer.
     *
     * On part des reversements, pas des entrées : ils sont bien moins
     * nombreux, et c'est la sortie qui donne son sens au motif. Une grosse
     * entrée qui reste en place n'est pas un transit.
     */
    private function entreeSortie(): void
    {
        $fenetreH   = (int) config('surveillance.entree_sortie.fenetre_h');
        $entreeMin  = (int) config('surveillance.entree_sortie.entree_min');
        $partSortie = (float) config('surveillance.entree_sortie.part_sortie');

        $lignes = [];

        $payouts = DB::table(project_table('payout'))
            ->where('statut', 'succes')
            ->where('date_creation', '>=', $this->depuis)
            ->get(['cagnotte_id', 'montant', 'date_creation', 'trans_id']);

        foreach ($payouts as $payout) {
            $sortieLe = Carbon::parse($payout->date_creation);

            $entre = (int) DB::table(project_table('payin'))
                ->where('statut', 'succes')
                ->where('cagnotte_id', $payout->cagnotte_id)
                ->whereBetween('date_creation', [$sortieLe->copy()->subHours($fenetreH), $sortieLe])
                ->sum(DB::raw('COALESCE(montant_net, montant)'));

            if ($entre < $entreeMin) {
                continue;
            }

            if ((int) $payout->montant < (int) round($partSortie * $entre)) {
                continue;
            }

            $lignes[] = [
                'collecte ' . $this->referenceCollecte($payout->cagnotte_id),
                sprintf(
                    '%s FCFA entrés en %d h, %s FCFA ressortis · %s',
                    number_format($entre, 0, ',', ' '),
                    $fenetreH,
                    number_format((int) $payout->montant, 0, ',', ' '),
                    $payout->trans_id,
                ),
            ];
        }

        $this->signaler('Entrée massive suivie d\'une sortie immédiate', 'fort', $lignes);
    }

    // ── 4. Décaissements en chaîne ──────────────────────────────────────────

    /**
     * Plusieurs reversements successifs sur une même collecte.
     *
     * ⚠️ Tout ce motif tient à l'ÉCART MINIMUM. Au-delà du plafond par envoi,
     * le produit découpe lui-même un reversement en plusieurs envois, qui
     * partent en quelques secondes. Les compter serait signaler le
     * fonctionnement normal à chaque gros reversement, et le signal
     * deviendrait inaudible. Ce qu'on cherche, c'est une suite de retraits
     * DÉCIDÉS SÉPARÉMENT : d'où l'exigence d'un étalement dans le temps.
     */
    private function decaissementsEnChaine(): void
    {
        $fenetreH = (int) config('surveillance.chaine.fenetre_h');
        $nombre   = (int) config('surveillance.chaine.nombre');
        $ecartMin = (int) config('surveillance.chaine.ecart_min');

        $debut  = $this->debutFenetre($fenetreH);
        $lignes = [];

        $payouts = DB::table(project_table('payout'))
            ->where('statut', 'succes')
            ->where('date_creation', '>=', $debut)
            ->orderBy('cagnotte_id')
            ->orderBy('date_creation')
            ->get(['cagnotte_id', 'montant', 'date_creation']);

        $groupes = [];
        foreach ($payouts as $p) {
            $groupes[$p->cagnotte_id][] = $p;
        }

        foreach ($groupes as $cagnotteId => $suite) {
            // La largeur du motif s'applique ICI, pas dans la requête : sinon
            // `--jours=400` transformerait « trois reversements en 24 h » en
            // « trois reversements dans toute l'histoire de la collecte ».
            $pic = $this->meilleureFenetre($suite, $fenetreH * 3600);

            if ($pic['nombre'] < $nombre) {
                continue;
            }

            // Tout est parti d'un bloc : c'est le découpage automatique d'un
            // montant au-delà du plafond, pas une chaîne de décisions.
            if ($pic['etalement'] < $ecartMin * 60) {
                continue;
            }

            $lignes[] = [
                'collecte ' . $this->referenceCollecte((string) $cagnotteId),
                sprintf(
                    '%d reversements en %d h, %s FCFA, étalés sur %d min',
                    $pic['nombre'],
                    $fenetreH,
                    number_format($pic['cumul'], 0, ',', ' '),
                    (int) round($pic['etalement'] / 60),
                ),
            ];
        }

        $this->signaler('Décaissements en chaîne sur une même collecte', 'fort', $lignes);
    }

    // ── 5. Retraits élevés récurrents ───────────────────────────────────────

    /**
     * Un même numéro bénéficiaire qui encaisse gros, jour après jour.
     *
     * Un gros retrait isolé est banal : c'est une cagnotte qui aboutit. Le
     * même gros retrait répété sur plusieurs jours est un rythme, et un
     * rythme n'est pas un événement.
     *
     * Le découpage par jour se fait en PHP et non en SQL : `DATE(...)` n'a
     * pas la même syntaxe partout, et surtout la journée doit se compter à
     * l'heure de Libreville — un retrait à 23 h appartient au bon jour.
     */
    private function retraitsRecurrents(): void
    {
        $montantJour = (int) config('surveillance.recurrence.montant_jour');
        $joursSeuil  = (int) config('surveillance.recurrence.jours');
        $debut       = $this->debutFenetreJours((int) config('surveillance.recurrence.fenetre_j'));

        $payouts = DB::table(project_table('payout'))
            ->where('statut', 'succes')
            ->whereNotNull('numero_tel')
            ->where('date_creation', '>=', $debut)
            ->get(['numero_tel', 'montant', 'date_creation']);

        // [numéro][jour] => cumul
        $parNumero = [];
        foreach ($payouts as $p) {
            $jour = Carbon::parse($p->date_creation)
                ->setTimezone(config('retrait.fuseau', 'Africa/Libreville'))
                ->toDateString();

            $parNumero[$p->numero_tel][$jour] = ($parNumero[$p->numero_tel][$jour] ?? 0) + (int) $p->montant;
        }

        $lignes = [];

        foreach ($parNumero as $numero => $jours) {
            $joursCharges = array_filter($jours, static fn (int $cumul) => $cumul >= $montantJour);

            if (count($joursCharges) < $joursSeuil) {
                continue;
            }

            $lignes[] = [
                (string) $numero,
                sprintf(
                    '%d jours à %s FCFA ou plus · total %s FCFA',
                    count($joursCharges),
                    number_format($montantJour, 0, ',', ' '),
                    number_format(array_sum($joursCharges), 0, ',', ' '),
                ),
            ];
        }

        $this->signaler('Retraits élevés répétés sur plusieurs jours', 'fort', $lignes);
    }

    // ── 6. Un numéro de retrait au service de plusieurs collectes ───────────

    /**
     * Un même numéro bénéficiaire pour beaucoup de collectes.
     *
     * Le numéro de retrait est immuable une fois la collecte active : ce
     * n'est donc pas un accident de saisie mais un montage durable.
     *
     * La diversité des CRÉATEURS fait toute la différence de gravité. Un seul
     * créateur derrière dix collectes, c'est un organisateur actif. Dix
     * créateurs différents qui versent tous vers le même numéro, c'est un
     * faisceau : plusieurs personnes collectent, une seule touche.
     */
    private function numeroPartage(): void
    {
        $seuilCollectes = (int) config('surveillance.numero_partage.collectes');
        $seuilCreateurs = (int) config('surveillance.numero_partage.createurs');
        $debut          = $this->debutFenetreJours((int) config('surveillance.numero_partage.fenetre_j'));

        $payouts = DB::table(project_table('payout'))
            ->where('statut', 'succes')
            ->whereNotNull('numero_tel')
            ->where('date_creation', '>=', $debut)
            ->get(['numero_tel', 'cagnotte_id']);

        $parNumero = [];
        foreach ($payouts as $p) {
            $parNumero[$p->numero_tel][$p->cagnotte_id] = true;
        }

        $createurs = DB::table(project_table('cagnottes'))->pluck('user_id', 'id')->all();

        $faibles = [];
        $forts   = [];

        foreach ($parNumero as $numero => $collectes) {
            if (count($collectes) < $seuilCollectes) {
                continue;
            }

            $auteurs = [];
            foreach (array_keys($collectes) as $cagnotteId) {
                $auteur = $createurs[$cagnotteId] ?? null;
                if ($auteur !== null) {
                    $auteurs[$auteur] = true;
                }
            }

            $decrit = [
                (string) $numero,
                sprintf(
                    'bénéficiaire de %d collectes, %d créateur(s) distinct(s)',
                    count($collectes),
                    count($auteurs),
                ),
            ];

            if (count($auteurs) >= $seuilCreateurs) {
                $forts[] = $decrit;
            } else {
                $faibles[] = $decrit;
            }
        }

        $this->signaler('Un numéro encaisse pour des collectes de créateurs différents', 'fort', $forts);
        $this->signaler('Un numéro encaisse pour plusieurs collectes', 'faible', $faibles);
    }

    // ── 7. Collecte éclair ──────────────────────────────────────────────────

    /**
     * Créée, remplie et vidée dans la journée.
     *
     * Gravité faible, et ce n'est pas de la timidité : une collecte urgente
     * — un deuil, un accident, une hospitalisation — a exactement cette
     * forme. C'est l'usage le plus légitime qui soit, et il est fréquent.
     */
    private function collecteEclair(): void
    {
        $heures     = (int) config('surveillance.eclair.heures');
        $montantMin = (int) config('surveillance.eclair.montant_min');

        $lignes = [];

        $payouts = DB::table(project_table('payout'))
            ->where('statut', 'succes')
            ->where('montant', '>=', $montantMin)
            ->where('date_creation', '>=', $this->depuis)
            ->get(['cagnotte_id', 'montant', 'date_creation']);

        if ($payouts->isEmpty()) {
            return;
        }

        $naissances = DB::table(project_table('cagnottes'))
            ->whereIn('id', $payouts->pluck('cagnotte_id')->unique()->all())
            ->pluck('date_creation', 'id')
            ->all();

        $vues = [];

        foreach ($payouts as $payout) {
            $naissance = $naissances[$payout->cagnotte_id] ?? null;
            if ($naissance === null || isset($vues[$payout->cagnotte_id])) {
                continue;
            }

            $ecart = Carbon::parse($payout->date_creation)->getTimestamp()
                - Carbon::parse($naissance)->getTimestamp();

            if ($ecart < 0 || $ecart > $heures * 3600) {
                continue;
            }

            $vues[$payout->cagnotte_id] = true;

            $lignes[] = [
                'collecte ' . $this->referenceCollecte($payout->cagnotte_id),
                sprintf(
                    '%s FCFA reversés %d h après sa création',
                    number_format((int) $payout->montant, 0, ',', ' '),
                    (int) round($ecart / 3600),
                ),
            ];
        }

        $this->signaler('Collecte créée et vidée dans la foulée', 'faible', $lignes);
    }

    // ── 8. Échecs de décaissement répétés ───────────────────────────────────

    /**
     * Beaucoup de reversements échoués vers un même numéro.
     *
     * Autant un signal opérationnel qu'un signal de sécurité : un numéro mort
     * qu'on s'obstine à servir, ou quelqu'un qui teste des numéros. Dans les
     * deux cas quelqu'un doit regarder, dans aucun ce n'est une urgence.
     */
    private function echecsRepetes(): void
    {
        $seuil = (int) config('surveillance.echecs.nombre');
        $debut = $this->debutFenetreJours((int) config('surveillance.echecs.fenetre_j'));

        $lignes = [];

        $groupes = DB::table(project_table('payout'))
            ->where('statut', 'echec')
            ->whereNotNull('numero_tel')
            ->where('date_creation', '>=', $debut)
            ->groupBy('numero_tel')
            ->selectRaw('numero_tel, COUNT(*) AS n')
            ->get();

        foreach ($groupes as $g) {
            if ((int) $g->n < $seuil) {
                continue;
            }

            $lignes[] = [
                (string) $g->numero_tel,
                sprintf('%d reversements en échec', (int) $g->n),
            ];
        }

        $this->signaler('Échecs de reversement répétés vers un même numéro', 'faible', $lignes);
    }

    // ── Outillage ───────────────────────────────────────────────────────────

    /**
     * Début de la fenêtre d'un motif, borné par `--jours`.
     *
     * Un motif réglé sur 24 h ne doit pas regarder au-delà de ce que
     * l'opérateur a demandé de balayer, et inversement un `--jours=30` ne doit
     * pas rétrécir une fenêtre de 24 h. On prend donc la borne la plus
     * ancienne des deux.
     */
    private function debutFenetre(int $heures): Carbon
    {
        $fenetre = now()->subHours($heures);

        return $fenetre->lt($this->depuis) ? $fenetre : $this->depuis;
    }

    /**
     * Idem, pour les motifs dont la fenêtre se compte en jours.
     *
     * Ceux-là dépassent volontairement le balayage quotidien par défaut : une
     * récurrence sur trois jours serait invisible si on ne regardait qu'un
     * jour. Le motif garde donc sa fenêtre, et `--jours` ne peut que
     * l'élargir.
     */
    private function debutFenetreJours(int $jours): Carbon
    {
        return $this->debutFenetre($jours * 24);
    }

    /**
     * La référence à 6 chiffres d'une collecte, pour que le signalement soit
     * actionnable sans aller chercher un uuid dans la base.
     */
    private function referenceCollecte(string $cagnotteId): string
    {
        if ($this->references === null) {
            $this->references = DB::table(project_table('cagnottes'))
                ->pluck('reference', 'id')
                ->all();
        }

        return (string) ($this->references[$cagnotteId] ?? $cagnotteId);
    }

    /**
     * Enregistre un motif.
     *
     * Chaque ligne est un couple **(information, aperçu)** : à gauche l'entité
     * concernée — un numéro, un compte, une collecte — à droite ce qu'on a
     * mesuré sur elle. La séparation n'est pas cosmétique : elle permet de
     * balayer une colonne du regard pour repérer un numéro qui revient d'un
     * motif à l'autre, ce qu'une phrase continue rendait pénible.
     *
     * @param array<int, array{0: string, 1: string}> $lignes
     */
    private function signaler(string $titre, string $gravite, array $lignes): void
    {
        if ($lignes === []) {
            return;
        }

        $this->motifs[] = ['titre' => $titre, 'gravite' => $gravite, 'lignes' => $lignes];
    }

    private function restituer(AdminNotifier $notifier, int $jours): int
    {
        $this->info('Surveillance des flux — ' . now()->format('d/m/Y H:i')
            . " (sur {$jours} jour(s))");
        $this->newLine();

        if ($this->motifs === []) {
            $this->info('Aucun motif à examiner.');

            return self::SUCCESS;
        }

        $total = 0;
        $forts = 0;

        foreach ($this->motifs as $motif) {
            $nombre = count($motif['lignes']);
            $total += $nombre;

            if ($motif['gravite'] === 'fort') {
                $forts += $nombre;
                $this->error("  {$motif['titre']} : {$nombre}");
            } else {
                $this->warn("  {$motif['titre']} : {$nombre}");
            }

            if ($this->option('details')) {
                $this->table(['Information', 'Aperçu'], $motif['lignes']);
            }
        }

        $this->newLine();
        $this->line("{$total} motif(s) à examiner, dont {$forts} sérieux.");

        if (! $this->option('details')) {
            $this->line('Relancez avec --details pour voir lesquels.');
        }

        Log::warning('[surveillance] motifs de flux à examiner', [
            'jours'  => $jours,
            'total'  => $total,
            'forts'  => $forts,
            'motifs' => array_map(
                fn (array $m) => ['titre' => $m['titre'], 'nombre' => count($m['lignes'])],
                $this->motifs,
            ),
        ]);

        // Écrire aux administrateurs, mais pas tous les matins pour rien.
        //
        // Le courriel ne part que s'il y a au moins un motif SÉRIEUX. Les
        // motifs faibles — versements rapprochés, collecte éclair, échecs de
        // reversement — sont fréquents et bénins ; en faire une alerte
        // quotidienne n'apprendrait qu'une chose aux admins : à archiver le
        // message sans l'ouvrir. Ils restent visibles dans la sortie de la
        // commande et dans le journal, et le courriel les liste QUAND il
        // part : une alerte qui arrive doit porter le tableau complet.
        //
        // `surveillance.alerter_si_faible` lève cette retenue pour qui veut
        // tout recevoir.
        $alerterFaibles = (bool) config('surveillance.alerter_si_faible', false);

        if ($this->option('alerter') && ($forts > 0 || $alerterFaibles)) {
            $this->alerter($notifier, $total, $forts);
        }

        // Seuls les motifs SÉRIEUX font sortir en échec. Les versements
        // rapprochés sont trop fréquents pour faire hurler le planificateur
        // tous les matins : les signaler suffit, les transformer en incident
        // apprendrait seulement à ignorer l'alerte.
        return $forts > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function alerter(AdminNotifier $notifier, int $total, int $forts): void
    {
        $projectId = DB::table(project_table('cagnottes'))->value('project_id');
        if ($projectId === null) {
            return;
        }

        // Le détail part DANS le courriel, pas une invitation à lancer une
        // commande : un administrateur n'a pas accès au serveur. Une alerte
        // qu'on ne peut pas instruire depuis sa boîte n'est pas une alerte,
        // c'est une notification.
        $corps = '<p>La surveillance des flux a relevé des motifs à examiner. '
            . 'Aucun n\'est une preuve : chacun a une explication honnête au '
            . 'moins aussi probable que l\'autre. <strong>Rien n\'a été '
            . 'bloqué ni suspendu.</strong></p>';

        foreach ($this->motifs as $motif) {
            $nombre  = count($motif['lignes']);
            $gravite = $motif['gravite'] === 'fort' ? 'Sérieux' : 'À noter';
            $titre   = e($motif['titre']);

            $corps .= "<p style=\"margin:18px 0 6px\"><strong>{$titre}</strong> "
                . "— {$nombre} ({$gravite})</p>"
                . '<table cellpadding="6" cellspacing="0" border="0" '
                . 'style="border-collapse:collapse;width:100%;font-size:14px">';

            // Plafonné : un courriel de mille lignes ne se lit pas, et
            // au-delà de ce nombre le motif relève d'une investigation, pas
            // d'une lecture matinale.
            foreach (array_slice($motif['lignes'], 0, self::LIGNES_PAR_COURRIEL) as $ligne) {
                [$info, $apercu] = $ligne;

                $corps .= '<tr>'
                    . '<td style="border-top:1px solid #e6e0d6;white-space:nowrap">'
                    . '<strong>' . e($info) . '</strong></td>'
                    . '<td style="border-top:1px solid #e6e0d6">' . e($apercu) . '</td>'
                    . '</tr>';
            }

            if ($nombre > self::LIGNES_PAR_COURRIEL) {
                $reste = $nombre - self::LIGNES_PAR_COURRIEL;
                $corps .= '<tr><td colspan="2" style="border-top:1px solid #e6e0d6">'
                    . "<em>… et {$reste} autre(s).</em></td></tr>";
            }

            $corps .= '</table>';
        }

        $envoyes = $notifier->notifier(
            $projectId,
            'problemes',
            "Tonji — {$total} motif(s) de flux à examiner, dont {$forts} sérieux",
            'Surveillance des flux',
            $corps,
        );

        $this->line("  {$envoyes} administrateur(s) notifié(s).");
    }
}
