<?php

namespace Tests\Feature;

use App\Console\Commands\TraiterReversementsAutoCagnottes as Cron;
use App\Services\ModificationCagnotte;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Le code survit à l'absence de la table des modifications.
 *
 * ── Pourquoi ce test existe ─────────────────────────────────────────────────
 *
 * En production, le schéma ne se joue pas par `artisan migrate` : les fichiers
 * de `database/supabase/` sont passés à la main. Le code arrive donc TOUJOURS
 * avant la table, et la fenêtre entre les deux dure le temps qu'un humain
 * ouvre une console.
 *
 * Pendant cette fenêtre, deux tâches de fond interrogent
 * `…_cagnotte_modifications` SANS regarder le drapeau du dispositif :
 *
 *   – le cron de reversement automatique, pour savoir s'il doit passer son
 *     tour sur une collecte dont un paramètre est en cours de changement ;
 *   – `tonji:appliquer-modifications`, toutes les quinze minutes.
 *
 * Sans garde, une fonctionnalité TOUTE NEUVE ET ÉTEINTE casserait donc le
 * chemin de l'argent de tout le monde — le pire rapport entre un bénéfice nul
 * et un dégât total. C'est exactement ce que ce test interdit.
 *
 * ── Ce qu'il ne dit pas ─────────────────────────────────────────────────────
 *
 * Il ne dit pas que la clause de suspension est juste : c'est le travail de
 * {@see ClotureEcheanceTest}, qui lui CRÉE la table. Ici, la table est absente
 * à dessein, et la seule question est : est-ce que ça tient debout ?
 */
class DeploiementAvantSqlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Le schéma d'AVANT le SQL 050 : les collectes, et rien de plus.
        // Ne pas créer `tondo_cagnotte_modifications` est tout l'objet du test.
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
    }

    /**
     * Garde-fou de la fixture : si la table apparaissait, le test ne prouverait
     * plus rien et passerait au vert en silence. Mieux vaut qu'il s'arrête.
     */
    public function test_la_fixture_est_bien_sans_la_table(): void
    {
        $this->assertFalse(
            Schema::hasTable('tondo_cagnotte_modifications'),
            'La table doit rester absente : sans ça, ce fichier ne teste rien.',
        );
    }

    /**
     * Le cron de reversement continue de retenir les collectes à reverser.
     *
     * L'assertion porte sur le RÉSULTAT, pas sur l'absence d'exception : une
     * requête qui tombe mais qu'on rattraperait silencieusement donnerait une
     * liste vide, et personne ne serait reversé non plus.
     */
    public function test_le_cron_de_reversement_retient_les_collectes_sans_la_table(): void
    {
        $id = (string) Str::uuid();

        DB::table('tondo_cagnottes')->insert([
            'id'               => $id,
            'project_id'       => (string) Str::uuid(),
            'reference'        => (string) random_int(100000, 999999),
            'type'             => 'cagnotte_ouverte',
            'statut'           => 'active',
            'numero_retrait'   => '077607752',
            'reversement_auto' => true,
            'montant_collecte' => 5000,
        ]);

        $retenues = Cron::eligibles(now()->timezone('Africa/Libreville')->toDateString())
            ->pluck('id')->all();

        $this->assertSame([$id], $retenues);
    }

    /**
     * `tonji:appliquer-modifications` ne fait rien, et ne se plaint pas.
     *
     * Zéro est la bonne réponse et non un repli : sans table, aucune demande ne
     * peut exister, donc aucune ne peut être échue.
     */
    public function test_appliquer_les_modifications_ne_fait_rien_sans_la_table(): void
    {
        $this->assertSame(0, app(ModificationCagnotte::class)->appliquerEchues());
    }

    /** Et la commande elle-même sort en succès, pour que le planificateur ne la marque pas en échec. */
    public function test_la_commande_sort_en_succes_sans_la_table(): void
    {
        $this->artisan('tonji:appliquer-modifications')->assertExitCode(0);
    }
}
