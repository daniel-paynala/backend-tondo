<?php

namespace Tests\Feature;

use App\Console\Commands\TraiterReversementsAutoCagnottes as Cron;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * À l'échéance, la cagnotte est fermée — sans exception.
 *
 * Le cron de 18 h ne regardait que les cagnottes au reversement automatique
 * et au solde positif. Une cagnotte arrivée au bout de sa durée mais dont le
 * gérant avait coupé le reversement, ou dont le solde était vide, lui
 * échappait : elle serait restée ouverte indéfiniment, ce que la durée
 * maximale est justement censée empêcher.
 */
class ClotureEcheanceTest extends TestCase
{
    private string $aujourdhui;

    protected function setUp(): void
    {
        parent::setUp();

        $this->aujourdhui = now()->timezone('Africa/Libreville')->toDateString();

        Schema::create('tondo_cagnottes', function ($t) {
            $t->string('id')->primary();
            $t->string('project_id');
            $t->string('reference');
            $t->string('type');
            $t->string('statut');
            $t->string('numero_retrait')->nullable();
            $t->boolean('reversement_auto')->default(true);
            $t->bigInteger('montant_collecte')->default(0);
            $t->date('date_echeance')->nullable();
        });

        // La requête du cron consulte désormais les modifications en attente
        // pour savoir si elle doit passer son tour. Sans cette table, les tests
        // échouent sur « no such table » — et c'est heureux : une fixture
        // silencieusement incomplète aurait rendu la nouvelle clause invisible
        // au vert, exactement le piège des tolérances SQLite.
        //
        // Réduite à ce que la requête lit réellement. Une fixture qui invente
        // des colonnes ment autant qu'une fixture qui en oublie.
        Schema::create('tondo_cagnotte_modifications', function ($t) {
            $t->string('id')->primary();
            $t->string('project_id');
            $t->string('cagnotte_id');
            $t->string('champ');
            $t->string('statut');
        });
    }

    /**
     * Pose une demande de modification sur une collecte.
     *
     * @param  string $statut  'en_attente' suspend ; 'appliquee' et 'annulee' non.
     */
    private function modification(string $cagnotteId, string $statut = 'en_attente'): void
    {
        DB::table('tondo_cagnotte_modifications')->insert([
            'id'          => (string) Str::uuid(),
            'project_id'  => (string) Str::uuid(),
            'cagnotte_id' => $cagnotteId,
            'champ'       => 'numero_retrait',
            'statut'      => $statut,
        ]);
    }

    private function cagnotte(array $attributs = []): string
    {
        $id = (string) Str::uuid();

        DB::table('tondo_cagnottes')->insert(array_merge([
            'id' => $id, 'project_id' => (string) Str::uuid(),
            'reference' => (string) random_int(100000, 999999),
            'type' => 'cagnotte_ouverte', 'statut' => 'active',
            'numero_retrait' => '077607752',
            'reversement_auto' => true, 'montant_collecte' => 5000,
            'date_echeance' => null,
        ], $attributs));

        return $id;
    }

    /** @return string[] références retenues par la requête du cron */
    private function retenues(): array
    {
        return Cron::eligibles($this->aujourdhui)->pluck('id')->all();
    }

    public function test_le_cas_habituel_reste_retenu(): void
    {
        $id = $this->cagnotte();

        $this->assertContains($id, $this->retenues());
    }

    public function test_une_cagnotte_a_echeance_est_retenue_malgre_le_reversement_coupe(): void
    {
        // Le gérant a désactivé le reversement automatique. Sa cagnotte arrive
        // au bout de sa durée : elle doit quand même se fermer.
        $id = $this->cagnotte([
            'reversement_auto' => false,
            'date_echeance'    => $this->aujourdhui,
        ]);

        $this->assertContains($id, $this->retenues());
    }

    public function test_une_cagnotte_a_echeance_est_retenue_malgre_un_solde_vide(): void
    {
        // Rien à rapatrier, mais c'est sa DURÉE qui expire, pas sa collecte.
        $id = $this->cagnotte([
            'montant_collecte' => 0,
            'date_echeance'    => $this->aujourdhui,
        ]);

        $this->assertContains($id, $this->retenues());
    }

    public function test_une_echeance_encore_lointaine_ne_declenche_rien(): void
    {
        $id = $this->cagnotte([
            'reversement_auto' => false,
            'montant_collecte' => 0,
            'date_echeance'    => now()->addDays(10)->toDateString(),
        ]);

        $this->assertNotContains($id, $this->retenues());
    }

    public function test_une_cagnotte_deja_cloturee_n_est_pas_reprise(): void
    {
        $id = $this->cagnotte([
            'statut'        => 'cloturee',
            'date_echeance' => $this->aujourdhui,
        ]);

        $this->assertNotContains($id, $this->retenues());
    }

    public function test_une_tontine_n_est_jamais_reprise_par_ce_cron(): void
    {
        $id = $this->cagnotte([
            'type'          => 'tontine_periodique',
            'date_echeance' => $this->aujourdhui,
        ]);

        $this->assertNotContains($id, $this->retenues());
    }

    // ── Suspension pendant une modification de paramètre ─────────────────────
    //
    // Décision de Daniel (2026-12-07) : tant qu'un changement de numéro de
    // retrait attend son délai, le retrait automatique est suspendu. Verser
    // pendant que l'organisateur peut encore annuler créerait un mouvement
    // irréversible au pire moment.

    public function test_une_modification_en_attente_suspend_le_retrait_auto(): void
    {
        $id = $this->cagnotte();

        // Sans demande, la collecte est bien retenue : c'est ce qui rend le
        // reste du test concluant. Sans cette ligne, un `assertNotContains`
        // passerait même si la collecte n'était jamais éligible.
        $this->assertContains($id, $this->retenues());

        $this->modification($id);

        $this->assertNotContains($id, $this->retenues());
    }

    public function test_la_suspension_vaut_aussi_a_l_echeance(): void
    {
        // La branche échéance « ferme dans tous les cas » — mais une clôture
        // déplace de l'argent, elle est donc concernée au même titre. La
        // collecte se fermera au passage suivant.
        $id = $this->cagnotte([
            'reversement_auto' => false,
            'date_echeance'    => $this->aujourdhui,
        ]);

        $this->assertContains($id, $this->retenues());

        $this->modification($id);

        $this->assertNotContains($id, $this->retenues());
    }

    public function test_une_modification_resolue_ne_suspend_plus(): void
    {
        // Le pendant indispensable : si `appliquee` et `annulee` suspendaient
        // aussi, la première modification de la vie d'une collecte gèlerait son
        // retrait automatique pour toujours. La suspension doit durer le délai,
        // pas davantage.
        foreach (['appliquee', 'annulee'] as $statut) {
            $id = $this->cagnotte();
            $this->modification($id, $statut);

            $this->assertContains(
                $id,
                $this->retenues(),
                "Une modification « {$statut} » ne doit plus suspendre le retrait automatique.",
            );
        }
    }
}
