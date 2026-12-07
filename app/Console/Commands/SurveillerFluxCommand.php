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
 * ── Les trois motifs ────────────────────────────────────────────────────────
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
 * 3. ENTRÉE MASSIVE, SORTIE IMMÉDIATE — l'argent entre et repart dans la
 *    foulée. Le motif le plus signalant d'une collecte qui ne collecte pas
 *    mais fait transiter.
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

        $this->volumeParPayeur();
        $this->volumeParCollecte();
        $this->fractionnement();
        $this->entreeSortie();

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

            $lignes[] = sprintf(
                'compte %s — %s FCFA en %d cotisation(s)',
                $g->user_id,
                number_format((int) $g->total, 0, ',', ' '),
                (int) $g->n,
            );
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

            $lignes[] = sprintf(
                'collecte %s — %s FCFA en %d cotisation(s)',
                $this->referenceCollecte($g->cagnotte_id),
                number_format((int) $g->total, 0, ',', ' '),
                (int) $g->n,
            );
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

            $pic = $this->picGlissant($lignes, $fenetreMin);

            $decrit = sprintf(
                '%s → collecte %s — %d versements, %s FCFA en %d min',
                $numero,
                $this->referenceCollecte($cagnotteId),
                $pic['nombre'],
                number_format($pic['cumul'], 0, ',', ' '),
                $fenetreMin,
            );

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
     * La fenêtre la plus chargée d'une suite de versements triés par date.
     *
     * @param  array<int, object> $lignes      Triés par `date_creation` croissante.
     * @param  int                $fenetreMin  Largeur de la fenêtre, en minutes.
     * @return array{nombre: int, cumul: int}
     */
    private function picGlissant(array $lignes, int $fenetreMin): array
    {
        $meilleur = ['nombre' => 0, 'cumul' => 0];
        $n        = count($lignes);

        // Horodatages en secondes, calculés une fois. On ne passe PAS par
        // `diffInMinutes` : sa valeur est signée depuis Carbon 3, donc
        // l'écart serait négatif dans ce sens de comparaison et la fenêtre ne
        // se fermerait jamais — tous les versements tomberaient dans le même
        // groupe. Une soustraction d'entiers ne dépend d'aucune version.
        $secondes = [];
        $montants = [];
        foreach ($lignes as $k => $ligne) {
            $secondes[$k] = Carbon::parse($ligne->date_creation)->getTimestamp();
            $montants[$k] = (int) ($ligne->montant_net ?? $ligne->montant);
        }

        $largeur = $fenetreMin * 60;

        for ($i = 0; $i < $n; $i++) {
            $cumul  = 0;
            $compte = 0;

            for ($j = $i; $j < $n; $j++) {
                if ($secondes[$j] - $secondes[$i] > $largeur) {
                    break;
                }

                $compte++;
                $cumul += $montants[$j];
            }

            // On retient la fenêtre la plus NOMBREUSE, et à nombre égal la
            // plus chargée : c'est le découpage qui nous intéresse, pas le
            // montant seul (déjà couvert par le motif « volume »).
            if ($compte > $meilleur['nombre']
                || ($compte === $meilleur['nombre'] && $cumul > $meilleur['cumul'])) {
                $meilleur = ['nombre' => $compte, 'cumul' => $cumul];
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

            $lignes[] = sprintf(
                'collecte %s — %s FCFA entrés en %d h, %s FCFA ressortis (%s)',
                $this->referenceCollecte($payout->cagnotte_id),
                number_format($entre, 0, ',', ' '),
                $fenetreH,
                number_format((int) $payout->montant, 0, ',', ' '),
                $payout->trans_id,
            );
        }

        $this->signaler('Entrée massive suivie d\'une sortie immédiate', 'fort', $lignes);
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

    /** @param array<int, string> $lignes */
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
                foreach ($motif['lignes'] as $ligne) {
                    $this->line('      ' . $ligne);
                }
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

        if ($this->option('alerter')) {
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

        $corps = '<p>La surveillance des flux a relevé des motifs à examiner. '
            . 'Aucun n\'est une preuve : chacun a une explication honnête au '
            . 'moins aussi probable que l\'autre. Rien n\'a été bloqué.</p><ul>';

        foreach ($this->motifs as $motif) {
            $nombre = count($motif['lignes']);
            $corps .= "<li><strong>{$motif['titre']}</strong> : {$nombre}</li>";
        }

        $corps .= '</ul><p>Détail : <code>php artisan tonji:surveiller-flux --details</code></p>';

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
