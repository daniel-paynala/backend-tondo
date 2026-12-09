<?php

namespace Tests\Feature;

use App\Support\Registre;
use App\Support\Sante;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * L'audit doit rester vert sur la branche.
 *
 * Ce test est le garde-fou du garde-fou : si quelqu'un réintroduit un préfixe
 * banni, désaligne un drapeau ou retire une tâche du planificateur, la suite
 * de tests échoue avant la revue.
 */
class AuditIntegriteTest extends TestCase
{
    public function test_l_audit_statique_ne_releve_aucune_anomalie(): void
    {
        // Mode non strict : les avertissements (clés absentes d'un poste de
        // développement) ne doivent pas faire échouer la suite.
        $this->artisan('tonji:audit')->assertSuccessful();
    }

    public function test_aucun_prefixe_banni_n_est_emis_par_le_code(): void
    {
        $emis = [];
        foreach (['app', 'routes'] as $dossier) {
            $iterateur = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($dossier)),
            );
            foreach ($iterateur as $fichier) {
                if (! $fichier->isFile() || $fichier->getExtension() !== 'php') {
                    continue;
                }
                $chemin = ltrim(str_replace(base_path(), '', $fichier->getPathname()), '/');
                if (in_array($chemin, Registre::FICHIERS_EXCLUS, true)) {
                    continue;
                }
                foreach (Registre::PREFIXES_BANNIS as $banni) {
                    if (str_contains(file_get_contents($fichier->getPathname()) ?: '', "'{$banni}")) {
                        $emis[] = "{$banni} dans {$chemin}";
                    }
                }
            }
        }

        $this->assertSame([], $emis, "Préfixes bannis encore présents :\n" . implode("\n", $emis));
    }

    public function test_chaque_tache_planifiee_est_declaree_au_registre(): void
    {
        $planifiees = [];
        foreach (app(Schedule::class)->events() as $evenement) {
            if (preg_match('/artisan[\'"]? ([a-z0-9:_-]+)/i', $evenement->command ?? '', $m)) {
                $planifiees[] = $m[1];
            }
        }

        $this->assertNotEmpty($planifiees, 'Aucune tâche planifiée détectée — le contrôle ne vérifierait rien.');
        $this->assertSame(
            [],
            array_values(array_diff($planifiees, array_keys(Registre::TACHES))),
            'Des tâches tournent sans être déclarées dans le registre.',
        );
        $this->assertSame(
            [],
            array_values(array_diff(array_keys(Registre::TACHES), $planifiees)),
            'Des tâches déclarées ne sont plus planifiées.',
        );
    }

    /**
     * Le lien du dashboard admin : vide est aussi faux que faux.
     *
     * Le défaut fabriqué (`https://api.tonji.ga`) a été retiré de la
     * configuration : il envoyait les invitations d'administrateur vers un
     * bouton qui ouvrait du JSON. Mais une correction qui se contente de vider
     * le réglage éteindrait le contrôle qui le surveillait — le registre porte
     * donc `vide_aussi`, et ce test interdit que les deux formes du défaut
     * redeviennent silencieuses.
     */
    public function test_le_lien_du_dashboard_est_signale_vide_comme_errone(): void
    {
        // `reglages()` est privée : elle ne lit que la configuration, aucune
        // base, donc on l'exerce directement plutôt que de faire tourner la
        // sonde entière pour une section.
        $sonde   = (new \ReflectionClass(Sante::class))->newInstanceWithoutConstructor();
        $methode = new \ReflectionMethod(Sante::class, 'reglages');

        $section = function () use ($sonde, $methode): array {
            foreach ($methode->invoke($sonde) as $s) {
                if ($s['cle'] === 'reglages_suspects') {
                    return $s;
                }
            }

            $this->fail('La section « reglages_suspects » a disparu de la sonde.');
        };

        $cas = [
            'absent'        => null,
            'chaîne vide'   => '',
            'URL de l\'API' => 'https://api.tonji.ga',
        ];

        foreach ($cas as $libelle => $valeur) {
            config(['services.admin_dashboard_url' => $valeur]);
            $vu = $section();

            $this->assertSame(
                Sante::ALERTE, $vu['etat'],
                "Réglage {$libelle} : la sonde devrait alerter, elle dit « {$vu['etat']} ».",
            );
            $this->assertStringContainsString('admin_dashboard_url', $vu['detail']);
        }

        // Et une valeur plausible redevient silencieuse : un contrôle qui crie
        // toujours ne vaut pas mieux qu'un contrôle qui se taît toujours.
        config(['services.admin_dashboard_url' => 'https://dashboard.example/']);
        $this->assertSame(Sante::OK, $section()['etat']);
    }
}
