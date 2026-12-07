<?php

namespace Tests\Feature;

use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * La trace des tâches planifiées doit dire la vérité.
 *
 * ── Pourquoi ces tests existent ──────────────────────────────────────────────
 *
 * Le 2026-12-06, `queue:work` a été lancée à 15:30:56 puis tuée quatre
 * secondes plus tard par systemd (unité `Type=oneshot`, `KillMode` par défaut,
 * qui nettoie tout son cgroup dès que `schedule:run` rend la main). Le
 * `schedule:finish` enchaîné derrière — seul à libérer le verrou
 * `withoutOverlapping` — n'a jamais tourné : la file est restée sautée 21 h.
 *
 * Le pire n'est pas la panne, c'est que la trace a affiché « succes ». Pour une
 * tâche `runInBackground()`, Laravel émet `ScheduledTaskFinished` dès le
 * LANCEMENT : le `runtime` mesuré n'est que le temps de démarrage du processus
 * enfant. `tonji:resume-quotidien` avait ainsi une trace « succes » à 19:01:01
 * alors que son processus avait été tué sans rien produire.
 *
 * Une sonde de santé qui confond « lancée » et « terminée » ne protège de rien.
 * Ces tests verrouillent la distinction.
 */
class TracerTachePlanifieeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // La table `taches` ne vit pas dans les migrations — elle est créée à
        // la main côté Supabase (database/supabase/032). Elle n'existe donc
        // dans aucune fixture tant qu'on ne la crée pas ici, et sans elle
        // l'écouteur avale l'erreur en silence (il attrape Throwable pour ne
        // jamais faire tomber la tâche qu'il observe). Même piège que
        // `payout_paynala` : la suite resterait verte sans rien prouver.
        Schema::create('tondo_taches', function ($t) {
            $t->string('commande', 80)->primary();
            $t->dateTime('derniere_execution');
            $t->integer('duree_ms')->nullable();
            $t->string('statut', 10)->default('succes');
            $t->text('message')->nullable();
            $t->bigInteger('passages')->default(1);
            $t->bigInteger('echecs')->default(0);
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('tondo_taches');

        parent::tearDown();
    }

    /** Construit un vrai évènement planifié, au premier plan. */
    private function tache(string $commande): \Illuminate\Console\Scheduling\Event
    {
        return (new Schedule)->command($commande);
    }

    /** Le même, mais lancé en arrière-plan. */
    private function tacheDeFond(string $commande): \Illuminate\Console\Scheduling\Event
    {
        return $this->tache($commande)->runInBackground();
    }

    private function ligne(string $commande): ?object
    {
        return DB::table('tondo_taches')->where('commande', $commande)->first();
    }

    // ── Premier plan : rien ne change ────────────────────────────────────────

    public function test_une_tache_au_premier_plan_laisse_une_trace_avec_sa_duree(): void
    {
        Event::dispatch(new ScheduledTaskFinished($this->tache('tondo:verifier-paiements'), 1.5));

        $ligne = $this->ligne('tondo:verifier-paiements');

        $this->assertNotNull($ligne, 'Une tâche au premier plan doit être tracée.');
        $this->assertSame('succes', $ligne->statut);
        $this->assertSame(1500, (int) $ligne->duree_ms);
    }

    // ── Arrière-plan : le lancement ne vaut pas une fin ──────────────────────

    public function test_le_lancement_d_une_tache_de_fond_ne_laisse_aucune_trace(): void
    {
        // RÉGRESSION — c'est le test qui échoue sans le correctif.
        //
        // 0.109 s est le temps de démarrage réellement observé dans le journal
        // du 2026-12-06 : « Running [queue:work ...] in background 98.48ms ».
        // Prendre cela pour une exécution réussie est précisément le bogue.
        Event::dispatch(new ScheduledTaskFinished($this->tacheDeFond('queue:work'), 0.109));

        $this->assertNull(
            $this->ligne('queue:work'),
            "Le lancement d'une tâche de fond ne doit RIEN écrire : "
            .'une tâche tuée juste après passerait pour un succès.',
        );
    }

    public function test_une_tache_de_fond_n_est_tracee_qu_a_sa_vraie_fin(): void
    {
        $tache = $this->tacheDeFond('queue:work');

        // Le lancement : rien.
        Event::dispatch(new ScheduledTaskFinished($tache, 0.109));
        $this->assertNull($this->ligne('queue:work'));

        // La vraie fin, émise par `artisan schedule:finish`.
        $tache->exitCode = 0;
        Event::dispatch(new ScheduledBackgroundTaskFinished($tache));

        $ligne = $this->ligne('queue:work');
        $this->assertNotNull($ligne, 'La fin réelle doit être tracée.');
        $this->assertSame('succes', $ligne->statut);
        $this->assertNull($ligne->duree_ms, "La durée n'est pas connue : on ne l'invente pas.");
    }

    public function test_un_code_de_sortie_non_nul_est_trace_comme_un_echec(): void
    {
        $tache = $this->tacheDeFond('tonji:resume-quotidien');
        $tache->exitCode = 1;

        Event::dispatch(new ScheduledBackgroundTaskFinished($tache));

        $ligne = $this->ligne('tonji:resume-quotidien');
        $this->assertNotNull($ligne);
        $this->assertSame('echec', $ligne->statut);
        $this->assertSame(1, (int) $ligne->echecs);
        $this->assertStringContainsString('1', (string) $ligne->message);
    }

    public function test_une_tache_de_fond_tuee_laisse_la_trace_vieillir(): void
    {
        // Le scénario exact du 2026-12-06 : la tâche est lancée, puis le
        // processus est tué avant d'atteindre `schedule:finish`. Aucun
        // évènement de fin n'a lieu. La table doit rester vide pour que
        // l'horodatage vieillisse et que `tonji:sante` finisse par le dire —
        // c'est tout l'intérêt de la sonde.
        Event::dispatch(new ScheduledTaskFinished($this->tacheDeFond('tonji:resume-quotidien'), 0.109));

        $this->assertSame(
            0,
            DB::table('tondo_taches')->count(),
            'Une tâche tronquée ne doit laisser aucune trace de succès.',
        );
    }

    // ── Garde-fou conservé ───────────────────────────────────────────────────

    public function test_une_commande_absente_du_registre_n_est_pas_tracee(): void
    {
        $tache = $this->tacheDeFond('inspire');
        $tache->exitCode = 0;

        Event::dispatch(new ScheduledBackgroundTaskFinished($tache));

        $this->assertSame(0, DB::table('tondo_taches')->count());
    }
}
