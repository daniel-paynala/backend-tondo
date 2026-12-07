<?php

namespace Tests\Feature;

use App\Services\CaissePaynala;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Le registre des commissions Paynala.
 *
 * ── Pourquoi ces tests existent sous cette forme ─────────────────────────────
 *
 * `CaissePaynala::enregistrer()` est volontairement incapable de lever : elle
 * attrape `Throwable` pour ne jamais faire échouer le crédit d'une cotisation
 * réellement payée. Cette qualité a un revers redoutable en test : tant que
 * personne ne vérifie qu'une ligne est VRAIMENT écrite, une table absente, une
 * colonne manquante ou une contrainte violée passent inaperçues et la suite
 * reste verte. C'est exactement ce qui s'est produit au premier jet — les 384
 * tests passaient alors que `tondo_payout_paynala` n'existait dans aucune
 * fixture, donc que pas une ligne n'avait jamais pu s'écrire.
 *
 * Chaque test ci-dessous assertionne donc sur le CONTENU de la table, jamais
 * sur l'absence d'exception.
 */
class CaissePaynalaTest extends TestCase
{
    private string $projectId  = 'proj-test';
    private string $cagnotteId = 'cag-test';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tondo_payin', function ($t) {
            $t->uuid('id')->primary();
            $t->string('project_id');
            $t->string('cagnotte_id');
            $t->string('trans_id')->unique();
            $t->bigInteger('montant');
            $t->bigInteger('montant_net')->nullable();
            $t->bigInteger('montant_penalite')->nullable()->default(0);
            $t->string('canal')->nullable();
            $t->string('statut');
            $t->timestamps();
        });

        Schema::create('tondo_payout_paynala', function ($t) {
            $t->uuid('id')->primary();
            $t->string('project_id');
            $t->string('cagnotte_id');
            // L'UNIQUE est le cœur de l'idempotence : sans lui, le test
            // d'idempotence ne prouverait rien.
            $t->string('trans_id')->unique();
            $t->string('operateur_id')->nullable();
            $t->bigInteger('montant');
            $t->string('statut');
            $t->text('request')->nullable();
            $t->text('response')->nullable();
            $t->timestamp('date_creation')->nullable();
            $t->timestamps();
        });
    }

    /** Pose une ligne de payin et retourne l'objet tel que le lirait le code. */
    private function payin(
        int $montant,
        ?int $net,
        int $penalite = 0,
        string $statut = 'succes',
        string $transId = 'TONJIPAYIN001',
    ): object {
        DB::table('tondo_payin')->insert([
            'id'               => (string) Str::uuid(),
            'project_id'       => $this->projectId,
            'cagnotte_id'      => $this->cagnotteId,
            'trans_id'         => $transId,
            'montant'          => $montant,
            'montant_net'      => $net,
            'montant_penalite' => $penalite,
            'canal'            => 'app',
            'statut'           => $statut,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        return DB::table('tondo_payin')->where('trans_id', $transId)->first();
    }

    private function caisse(): CaissePaynala
    {
        return app(CaissePaynala::class);
    }

    private function lignes(): \Illuminate\Support\Collection
    {
        return DB::table('tondo_payout_paynala')->get();
    }

    // ── Le calcul ────────────────────────────────────────────────────────────

    public function test_la_commission_est_le_brut_moins_le_net_moins_la_penalite(): void
    {
        // 3060 débités, 3000 crédités à la cagnotte : 60 de commission.
        $payin = $this->payin(montant: 3060, net: 3000);

        $this->assertSame(60, $this->caisse()->montantCommission($payin));
    }

    public function test_la_penalite_de_tontine_n_est_pas_de_la_commission(): void
    {
        // La pénalité est incluse dans `montant` mais revient à la cagnotte,
        // pas à Paynala. La compter serait surévaluer le revenu.
        $payin = $this->payin(montant: 3560, net: 3000, penalite: 500);

        $this->assertSame(60, $this->caisse()->montantCommission($payin));
    }

    public function test_sans_montant_net_la_commission_est_inconnue_et_non_nulle(): void
    {
        // Ligne antérieure à l'introduction de la colonne. On refuse de
        // déduire la commission d'un taux dont on n'a aucun historique.
        $payin = $this->payin(montant: 51000, net: null);

        $this->assertSame(0, $this->caisse()->montantCommission($payin));
        $this->assertFalse($this->caisse()->enregistrer($payin));
        $this->assertCount(0, $this->lignes());
    }

    // ── L'écriture ───────────────────────────────────────────────────────────

    public function test_une_cotisation_commissionnee_produit_une_ligne_de_registre(): void
    {
        $payin = $this->payin(montant: 102, net: 100, transId: 'TONJIPAYINAAA');

        $this->assertTrue($this->caisse()->enregistrer($payin));

        $lignes = $this->lignes();
        $this->assertCount(1, $lignes);

        $ligne = $lignes->first();
        $this->assertSame('COM-TONJIPAYINAAA', $ligne->trans_id);
        $this->assertSame(2, (int) $ligne->montant);
        // `succes` et non `initie` : la commission est acquise immédiatement,
        // il n'y a aucun appel opérateur à attendre.
        $this->assertSame('succes', $ligne->statut);
        $this->assertNull($ligne->operateur_id);

        // Le détail du calcul est figé dans la ligne : c'est ce qui la rend
        // auditable même après un changement de taux.
        $detail = json_decode($ligne->request, true);
        $this->assertSame('TONJIPAYINAAA', $detail['payin_trans_id']);
        $this->assertSame(102, $detail['montant_brut']);
        $this->assertSame(100, $detail['montant_net']);
    }

    public function test_une_tontine_sans_supplement_n_ecrit_aucune_ligne(): void
    {
        // Taux à 0 sur les tontines : brut = net. La table interdit
        // `montant = 0`, donc l'absence de ligne EST l'information.
        $payin = $this->payin(montant: 100, net: 100);

        $this->assertFalse($this->caisse()->enregistrer($payin));
        $this->assertCount(0, $this->lignes());
    }

    public function test_un_net_superieur_au_brut_n_ecrit_rien(): void
    {
        // Incohérence de données : on ne pose pas une ligne négative, la
        // réconciliation la signalera comme écart.
        $payin = $this->payin(montant: 100, net: 120);

        $this->assertFalse($this->caisse()->enregistrer($payin));
        $this->assertCount(0, $this->lignes());
    }

    public function test_deux_enregistrements_du_meme_payin_ne_font_qu_une_ligne(): void
    {
        // Le terrain du double-crédit du 2026-08-31 : deux confirmations
        // concurrentes du même paiement. Ici c'est l'index UNIQUE qui arbitre,
        // pas une lecture préalable.
        $payin = $this->payin(montant: 102, net: 100);

        $this->assertTrue($this->caisse()->enregistrer($payin));
        $this->assertFalse($this->caisse()->enregistrer($payin));

        $this->assertCount(1, $this->lignes());
        $this->assertSame(2, (int) DB::table('tondo_payout_paynala')->sum('montant'));
    }

    public function test_l_insertion_delegue_le_conflit_a_la_base(): void
    {
        // Ce test porte sur le SQL ÉMIS, et pas sur le résultat observé, parce
        // que le résultat ne distingue pas les deux implémentations sous
        // SQLite. Avec un `insert` nu, le doublon lève, le `catch` de
        // `enregistrer()` l'avale, et le compte de lignes reste le même : le
        // test d'idempotence passe quand même. Une mutation l'a vérifié.
        //
        // En Postgres la différence est tout sauf cosmétique. Une violation de
        // contrainte à l'intérieur d'une transaction AVORTE la transaction
        // entière — et `enregistrer()` est appelée dans la transaction qui
        // crédite la cotisation. Un `insert` nu transformerait donc un
        // deuxième appel inoffensif en annulation du crédit d'un paiement
        // réellement encaissé. C'est précisément l'accident du 2026-08-31,
        // retourné.
        //
        // On exige donc que la requête porte la clause qui laisse la base
        // arbitrer : `insert or ignore` sous SQLite, `on conflict do nothing`
        // sous Postgres.
        $payin = $this->payin(montant: 102, net: 100);

        $requetes = [];
        DB::listen(function ($q) use (&$requetes) {
            $requetes[] = strtolower($q->sql);
        });

        $this->caisse()->enregistrer($payin);

        $insertions = array_values(array_filter(
            $requetes,
            fn (string $sql) => str_contains($sql, 'tondo_payout_paynala')
                && str_contains($sql, 'insert'),
        ));

        $this->assertCount(1, $insertions, 'une seule insertion attendue');
        $this->assertTrue(
            str_contains($insertions[0], 'or ignore')
            || str_contains($insertions[0], 'on conflict'),
            "L'insertion doit déléguer le conflit à la base, pas au catch. SQL émis : {$insertions[0]}",
        );
    }

    public function test_l_enregistrement_depuis_le_trans_id_retrouve_la_ligne(): void
    {
        $this->payin(montant: 1030, net: 1000, transId: 'TONJIPAYINBBB');

        $this->assertTrue($this->caisse()->enregistrerDepuisTransId('TONJIPAYINBBB'));
        $this->assertSame(30, (int) DB::table('tondo_payout_paynala')->sum('montant'));
    }

    public function test_un_trans_id_inconnu_ne_casse_rien(): void
    {
        $this->assertFalse($this->caisse()->enregistrerDepuisTransId('NEXISTEPAS'));
        $this->assertCount(0, $this->lignes());
    }

    // ── La commande de réconciliation ────────────────────────────────────────

    public function test_la_commande_rattrape_les_cotisations_sans_ligne(): void
    {
        // Trois cotisations réussies, aucune ligne de registre : le cas du
        // premier passage en production, où tout l'historique est à poser.
        $this->payin(montant: 102,  net: 100,  transId: 'TONJIPAYIN1');
        $this->payin(montant: 1030, net: 1000, transId: 'TONJIPAYIN2');
        $this->payin(montant: 103,  net: 100,  transId: 'TONJIPAYIN3');

        $this->artisan('tonji:reconcilier-caisse')->assertExitCode(0);

        $this->assertCount(3, $this->lignes());
        $this->assertSame(2 + 30 + 3, (int) DB::table('tondo_payout_paynala')->sum('montant'));
    }

    public function test_la_commande_ignore_les_payins_non_reussis(): void
    {
        $this->payin(montant: 102, net: 100, statut: 'initie', transId: 'TONJIPAYIN1');
        $this->payin(montant: 102, net: 100, statut: 'echec',  transId: 'TONJIPAYIN2');

        $this->artisan('tonji:reconcilier-caisse')->assertExitCode(0);

        $this->assertCount(0, $this->lignes());
    }

    public function test_un_second_passage_n_ajoute_rien(): void
    {
        $this->payin(montant: 102, net: 100, transId: 'TONJIPAYIN1');

        $this->artisan('tonji:reconcilier-caisse')->assertExitCode(0);
        $this->artisan('tonji:reconcilier-caisse')->assertExitCode(0);

        $this->assertCount(1, $this->lignes());
    }

    public function test_le_dry_run_n_ecrit_rien(): void
    {
        $this->payin(montant: 102, net: 100, transId: 'TONJIPAYIN1');

        $this->artisan('tonji:reconcilier-caisse', ['--dry-run' => true])
            ->assertExitCode(0);

        $this->assertCount(0, $this->lignes());
    }

    public function test_une_ligne_orpheline_fait_echouer_la_commande(): void
    {
        // Une commission acquise sur un paiement qui n'est plus en succès :
        // retour, correction manuelle, ou ligne écrite à la main. La commande
        // n'efface rien — elle signale, et sort en échec pour que le
        // planificateur le remonte.
        $this->payin(montant: 102, net: 100, statut: 'echec', transId: 'TONJIPAYIN1');

        DB::table('tondo_payout_paynala')->insert([
            'id'            => (string) Str::uuid(),
            'project_id'    => $this->projectId,
            'cagnotte_id'   => $this->cagnotteId,
            'trans_id'      => 'COM-TONJIPAYIN1',
            'montant'       => 2,
            'statut'        => 'succes',
            'request'       => '{}',
            'date_creation' => now(),
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        $this->artisan('tonji:reconcilier-caisse')->assertExitCode(1);

        // Rien n'a été supprimé : la commande ne fait qu'insérer.
        $this->assertCount(1, $this->lignes());
    }

    public function test_un_ecart_de_montant_fait_echouer_la_commande(): void
    {
        // Ligne de registre dont le montant ne correspond pas au payin :
        // quelqu'un a écrit ou modifié à la main. Le rattrapage ne peut pas
        // la corriger (le trans_id existe déjà), donc l'écart subsiste et
        // doit être signalé plutôt que masqué.
        $this->payin(montant: 102, net: 100, transId: 'TONJIPAYIN1');

        DB::table('tondo_payout_paynala')->insert([
            'id'            => (string) Str::uuid(),
            'project_id'    => $this->projectId,
            'cagnotte_id'   => $this->cagnotteId,
            'trans_id'      => 'COM-TONJIPAYIN1',
            'montant'       => 999,
            'statut'        => 'succes',
            'request'       => '{}',
            'date_creation' => now(),
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        $this->artisan('tonji:reconcilier-caisse')->assertExitCode(1);
    }

    public function test_une_caisse_a_jour_sort_en_succes(): void
    {
        $this->payin(montant: 102, net: 100, transId: 'TONJIPAYIN1');
        $this->artisan('tonji:reconcilier-caisse')->assertExitCode(0);

        // Le contrôle qui compte : après rattrapage, registre == recalcul.
        $this->artisan('tonji:reconcilier-caisse')
            ->expectsOutputToContain('Caisse cohérente.')
            ->assertExitCode(0);
    }
}
