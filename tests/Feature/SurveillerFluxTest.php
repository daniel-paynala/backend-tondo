<?php

namespace Tests\Feature;

use App\Services\Mail\AdminNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * La surveillance des flux.
 *
 * Un détecteur se juge sur deux qualités, et la seconde est la plus dure :
 * il doit voir ce qu'il cherche, et surtout **ne pas voir ce qu'il ne
 * cherche pas**. Un détecteur qui signale tout n'apprend qu'une chose à ceux
 * qui le lisent : à ne plus le lire.
 *
 * Chaque motif est donc éprouvé deux fois — un cas qui doit déclencher, un
 * cas voisin qui ne doit pas.
 */
class SurveillerFluxTest extends TestCase
{
    private string $projectId = 'proj-test';
    private string $cagnotteA = 'cag-aaa';
    private string $cagnotteB = 'cag-bbb';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tondo_cagnottes', function ($t) {
            $t->uuid('id')->primary();
            $t->string('project_id');
            $t->string('reference')->nullable();
            $t->string('user_id')->nullable();
            $t->timestamp('date_creation')->nullable();
            $t->timestamps();
        });

        Schema::create('tondo_payin', function ($t) {
            $t->uuid('id')->primary();
            $t->string('project_id');
            $t->string('cagnotte_id');
            $t->string('user_id')->nullable();
            $t->string('numero_tel')->nullable();
            $t->string('trans_id')->unique();
            $t->bigInteger('montant');
            $t->bigInteger('montant_net')->nullable();
            $t->string('statut');
            $t->timestamp('date_creation')->nullable();
            $t->timestamps();
        });

        Schema::create('tondo_payout', function ($t) {
            $t->uuid('id')->primary();
            $t->string('project_id');
            $t->string('cagnotte_id');
            $t->string('trans_id')->unique();
            $t->string('numero_tel')->nullable();
            $t->bigInteger('montant');
            $t->string('statut');
            $t->timestamp('date_creation')->nullable();
            $t->timestamps();
        });

        foreach ([[$this->cagnotteA, '100001'], [$this->cagnotteB, '100002']] as [$id, $ref]) {
            DB::table('tondo_cagnottes')->insert([
                'id' => $id, 'project_id' => $this->projectId, 'reference' => $ref,
                'user_id' => 'createur-1',
                // Nées il y a longtemps : le motif « collecte éclair » ne doit
                // pas se déclencher sur les collectes de décor.
                'date_creation' => now()->subDays(60),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Seuils explicites : les tests ne doivent pas dépendre d'un `.env`
        // ni d'un réglage de production qui changerait sous eux.
        config([
            'surveillance.jours_par_defaut'           => 1,
            'surveillance.volume.fenetre_h'           => 24,
            'surveillance.volume.par_payeur'          => 2_500_000,
            'surveillance.volume.par_collecte'        => 2_000_000,
            'surveillance.fractionnement.fenetre_min' => 60,
            'surveillance.fractionnement.nombre'      => 5,
            'surveillance.fractionnement.nombre_fort' => 3,
            'surveillance.fractionnement.cumul_fort'  => 500_000,
            'surveillance.entree_sortie.fenetre_h'    => 24,
            'surveillance.entree_sortie.entree_min'   => 500_000,
            'surveillance.entree_sortie.part_sortie'  => 0.8,
            'surveillance.chaine.fenetre_h'           => 24,
            'surveillance.chaine.nombre'              => 3,
            'surveillance.chaine.ecart_min'           => 15,
            'surveillance.recurrence.fenetre_j'       => 7,
            'surveillance.recurrence.montant_jour'    => 500_000,
            'surveillance.recurrence.jours'           => 3,
            'surveillance.numero_partage.fenetre_j'   => 30,
            'surveillance.numero_partage.collectes'   => 5,
            'surveillance.numero_partage.createurs'   => 3,
            'surveillance.eclair.heures'              => 24,
            'surveillance.eclair.montant_min'         => 500_000,
            'surveillance.echecs.fenetre_j'           => 7,
            'surveillance.echecs.nombre'              => 5,
        ]);
    }

    /** Crée une collecte supplémentaire, avec son créateur. */
    private function collecte(string $id, string $reference, string $createur, ?string $creeeLe = null): void
    {
        DB::table('tondo_cagnottes')->insert([
            'id'            => $id,
            'project_id'    => $this->projectId,
            'reference'     => $reference,
            'user_id'       => $createur,
            'date_creation' => Carbon::parse($creeeLe ?? now()->subDays(60)->toDateTimeString()),
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }

    private function reversementEchoue(string $quand, string $numero, string $cagnotte = 'cag-aaa'): void
    {
        DB::table('tondo_payout')->insert([
            'id'            => (string) Str::uuid(),
            'project_id'    => $this->projectId,
            'cagnotte_id'   => $cagnotte,
            'trans_id'      => 'S' . Str::random(16),
            'numero_tel'    => $numero,
            'montant'       => 1_000,
            'statut'        => 'echec',
            'date_creation' => Carbon::parse($quand),
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }

    private function cotisation(
        int $montant,
        string $quand,
        string $cagnotte = 'cag-aaa',
        string $numero = '+24177000001',
        string $user = 'user-1',
        string $statut = 'succes',
    ): void {
        DB::table('tondo_payin')->insert([
            'id'            => (string) Str::uuid(),
            'project_id'    => $this->projectId,
            'cagnotte_id'   => $cagnotte,
            'user_id'       => $user,
            'numero_tel'    => $numero,
            'trans_id'      => 'P' . Str::random(16),
            'montant'       => $montant,
            'montant_net'   => $montant,
            'statut'        => $statut,
            'date_creation' => Carbon::parse($quand),
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }

    private function reversement(
        int $montant,
        string $quand,
        string $cagnotte = 'cag-aaa',
        string $numero = '+24166000001',
    ): void {
        DB::table('tondo_payout')->insert([
            'id'            => (string) Str::uuid(),
            'project_id'    => $this->projectId,
            'cagnotte_id'   => $cagnotte,
            'trans_id'      => 'S' . Str::random(16),
            'numero_tel'    => $numero,
            'montant'       => $montant,
            'statut'        => 'succes',
            'date_creation' => Carbon::parse($quand),
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }

    /** Horodatage relatif à maintenant, pour rester dans la fenêtre balayée. */
    private function ilYA(int $minutes): string
    {
        return now()->subMinutes($minutes)->toDateTimeString();
    }

    // ── Le cas de base ───────────────────────────────────────────────────────

    public function test_une_activite_ordinaire_ne_declenche_rien(): void
    {
        $this->cotisation(1_000, $this->ilYA(300));
        $this->cotisation(2_000, $this->ilYA(200), numero: '+24177000002', user: 'user-2');
        $this->reversement(3_000, $this->ilYA(10));

        $this->artisan('tonji:surveiller-flux')
            ->expectsOutputToContain('Aucun motif à examiner.')
            ->assertExitCode(0);
    }

    public function test_la_commande_n_ecrit_rien(): void
    {
        // Le motif le plus bruyant possible, pour maximiser les chances
        // qu'une écriture involontaire se produise.
        for ($i = 0; $i < 6; $i++) {
            $this->cotisation(200_000, $this->ilYA(50 - $i));
        }
        $this->reversement(1_200_000, $this->ilYA(5));

        $avant = [
            'payin'     => DB::table('tondo_payin')->count(),
            'payout'    => DB::table('tondo_payout')->count(),
            'cagnottes' => DB::table('tondo_cagnottes')->count(),
        ];

        $this->artisan('tonji:surveiller-flux');

        $this->assertSame($avant, [
            'payin'     => DB::table('tondo_payin')->count(),
            'payout'    => DB::table('tondo_payout')->count(),
            'cagnottes' => DB::table('tondo_cagnottes')->count(),
        ], 'la surveillance doit être strictement en lecture');
    }

    // ── 1. Volume anormal ────────────────────────────────────────────────────

    public function test_un_compte_au_dela_du_plafond_journalier_est_signale(): void
    {
        // 2 600 000 cotisés par un même compte : au-delà du plafond
        // journalier opérateur, donc nécessairement en l'ayant contourné.
        // Réparti sur deux collectes pour ne pas déclencher le fractionnement.
        $this->cotisation(1_300_000, $this->ilYA(300));
        $this->cotisation(1_300_000, $this->ilYA(100), cagnotte: $this->cagnotteB);

        $this->artisan('tonji:surveiller-flux', ['--details' => true])
            ->expectsOutputToContain('Volume anormal par compte')
            ->assertExitCode(1);
    }

    public function test_un_compte_sous_le_plafond_n_est_pas_signale(): void
    {
        $this->cotisation(1_200_000, $this->ilYA(300));
        $this->cotisation(1_200_000, $this->ilYA(100), cagnotte: $this->cagnotteB);

        $this->artisan('tonji:surveiller-flux')
            ->doesntExpectOutputToContain('Volume anormal par compte')
            ->assertExitCode(0);
    }

    public function test_un_volume_de_collecte_eleve_est_signale_sans_faire_echouer(): void
    {
        // Plusieurs cotisants distincts, donc aucun compte au-delà du
        // plafond : seul le volume de la collecte ressort. Gravité faible —
        // une collecte qui marche n'est pas un incident.
        for ($i = 1; $i <= 4; $i++) {
            $this->cotisation(
                600_000,
                $this->ilYA(500 - $i * 60),
                numero: '+2417700000' . $i,
                user: 'user-' . $i,
            );
        }

        $this->artisan('tonji:surveiller-flux')
            ->expectsOutputToContain('Volume anormal par collecte')
            ->assertExitCode(0);
    }

    // ── 2. Cotisations fractionnées ──────────────────────────────────────────

    public function test_un_cumul_au_dela_du_plafond_par_transaction_est_un_fractionnement_caracterise(): void
    {
        // Trois versements de 200 000 en vingt minutes : aucun n'atteint le
        // plafond de 500 000, leur somme le dépasse. Le plafond n'a pas été
        // franchi, il a été contourné.
        $this->cotisation(200_000, $this->ilYA(40));
        $this->cotisation(200_000, $this->ilYA(30));
        $this->cotisation(200_000, $this->ilYA(20));

        $this->artisan('tonji:surveiller-flux', ['--details' => true])
            ->expectsOutputToContain('Fractionnement caractérisé')
            ->assertExitCode(1);
    }

    public function test_la_fenetre_glissante_attrape_le_decoupage_a_cheval_sur_deux_heures(): void
    {
        // 11 h 55, 12 h 00, 12 h 05 : un regroupement par heure civile
        // couperait ce découpage en deux et ne verrait rien. C'est
        // exactement la forme qu'on cherche. Daté d'hier pour que les trois
        // horodatages soient certainement dans le passé, quelle que soit
        // l'heure à laquelle la suite tourne.
        $base = now()->subDay();
        $this->cotisation(200_000, $base->copy()->setTime(11, 55)->toDateTimeString());
        $this->cotisation(200_000, $base->copy()->setTime(12, 0)->toDateTimeString());
        $this->cotisation(200_000, $base->copy()->setTime(12, 5)->toDateTimeString());

        $this->artisan('tonji:surveiller-flux', ['--jours' => 2, '--details' => true])
            ->expectsOutputToContain('Fractionnement caractérisé')
            ->assertExitCode(1);
    }

    public function test_des_versements_trop_espaces_ne_sont_pas_un_fractionnement(): void
    {
        // Mêmes montants, mais étalés sur la journée : ce n'est plus un
        // découpage, c'est quelqu'un qui cotise plusieurs fois.
        $this->cotisation(200_000, $this->ilYA(600));
        $this->cotisation(200_000, $this->ilYA(400));
        $this->cotisation(200_000, $this->ilYA(200));

        $this->artisan('tonji:surveiller-flux')
            ->doesntExpectOutputToContain('Fractionnement caractérisé')
            ->assertExitCode(0);
    }

    public function test_des_versements_vers_des_collectes_differentes_ne_se_cumulent_pas(): void
    {
        // Un même numéro généreux envers deux collectes n'est pas suspect.
        $this->cotisation(200_000, $this->ilYA(40), cagnotte: $this->cagnotteA);
        $this->cotisation(200_000, $this->ilYA(30), cagnotte: $this->cagnotteB);
        $this->cotisation(200_000, $this->ilYA(20), cagnotte: $this->cagnotteA);

        $this->artisan('tonji:surveiller-flux')
            ->doesntExpectOutputToContain('Fractionnement caractérisé')
            ->assertExitCode(0);
    }

    public function test_beaucoup_de_petits_versements_sont_signales_sans_faire_echouer(): void
    {
        // Cinq versements de 100 FCFA en une heure : un automate, un doigt
        // nerveux, ou rien du tout. On le dit, on n'en fait pas un incident.
        for ($i = 0; $i < 5; $i++) {
            $this->cotisation(100, $this->ilYA(50 - $i * 5));
        }

        $this->artisan('tonji:surveiller-flux')
            ->expectsOutputToContain('Versements rapprochés répétés')
            ->assertExitCode(0);
    }

    public function test_les_cotisations_en_echec_sont_ignorees(): void
    {
        $this->cotisation(200_000, $this->ilYA(40), statut: 'echec');
        $this->cotisation(200_000, $this->ilYA(30), statut: 'echec');
        $this->cotisation(200_000, $this->ilYA(20), statut: 'initie');

        $this->artisan('tonji:surveiller-flux')
            ->expectsOutputToContain('Aucun motif à examiner.')
            ->assertExitCode(0);
    }

    // ── 3. Entrée massive, sortie immédiate ──────────────────────────────────

    public function test_une_entree_massive_qui_ressort_aussitot_est_signalee(): void
    {
        // 600 000 entrés depuis quatre cotisants, 580 000 ressortis dans la
        // foulée : la collecte n'a pas collecté, elle a fait transiter.
        for ($i = 1; $i <= 4; $i++) {
            $this->cotisation(
                150_000,
                $this->ilYA(200 + $i),
                numero: '+2417700000' . $i,
                user: 'user-' . $i,
            );
        }
        $this->reversement(580_000, $this->ilYA(30));

        $this->artisan('tonji:surveiller-flux', ['--details' => true])
            ->expectsOutputToContain('sortie immédiate')
            ->assertExitCode(1);
    }

    public function test_un_reversement_partiel_n_est_pas_un_transit(): void
    {
        // La moitié seulement repart : l'organisateur retire une part et
        // laisse le reste. Ce n'est pas le motif.
        for ($i = 1; $i <= 4; $i++) {
            $this->cotisation(
                150_000,
                $this->ilYA(200 + $i),
                numero: '+2417700000' . $i,
                user: 'user-' . $i,
            );
        }
        $this->reversement(300_000, $this->ilYA(30));

        $this->artisan('tonji:surveiller-flux')
            ->doesntExpectOutputToContain('sortie immédiate')
            ->assertExitCode(0);
    }

    public function test_une_entree_ancienne_suivie_d_un_reversement_n_est_pas_un_transit(): void
    {
        // L'argent a dormi trois jours avant de repartir : c'est une
        // collecte normale qui arrive à son terme, pas un tuyau.
        for ($i = 1; $i <= 4; $i++) {
            $this->cotisation(
                150_000,
                now()->subDays(3)->toDateTimeString(),
                numero: '+2417700000' . $i,
                user: 'user-' . $i,
            );
        }
        $this->reversement(580_000, $this->ilYA(30));

        $this->artisan('tonji:surveiller-flux')
            ->doesntExpectOutputToContain('sortie immédiate')
            ->assertExitCode(0);
    }

    // ── Garde-fous de la commande ────────────────────────────────────────────

    public function test_un_nombre_de_jours_invalide_est_refuse(): void
    {
        $this->artisan('tonji:surveiller-flux', ['--jours' => 0])
            ->assertExitCode(1);
    }

    public function test_la_fenetre_elargie_voit_plus_loin(): void
    {
        // Le fractionnement a eu lieu il y a trois jours : invisible sur la
        // fenêtre par défaut d'un jour, visible avec --jours=7. C'est ce qui
        // permet de répondre à une demande portant sur une période passée.
        $quand = now()->subDays(3);
        foreach ([40, 30, 20] as $decalage) {
            $this->cotisation(200_000, $quand->copy()->subMinutes($decalage)->toDateTimeString());
        }

        $this->artisan('tonji:surveiller-flux')
            ->expectsOutputToContain('Aucun motif à examiner.')
            ->assertExitCode(0);

        $this->artisan('tonji:surveiller-flux', ['--jours' => 7, '--details' => true])
            ->expectsOutputToContain('Fractionnement caractérisé')
            ->assertExitCode(1);
    }

    // ── 4. Décaissements en chaîne ───────────────────────────────────────────

    public function test_des_reversements_en_chaine_sont_signales(): void
    {
        // Trois retraits espacés de vingt minutes : trois décisions
        // successives, pas un découpage automatique.
        $this->reversement(10_000, $this->ilYA(60));
        $this->reversement(10_000, $this->ilYA(40));
        $this->reversement(10_000, $this->ilYA(20));

        $this->artisan('tonji:surveiller-flux', ['--details' => true])
            ->expectsOutputToContain('Décaissements en chaîne')
            ->assertExitCode(1);
    }

    public function test_un_decoupage_automatique_n_est_pas_une_chaine(): void
    {
        // Les trois envois partent en deux minutes : c'est le produit qui
        // découpe un montant au-delà du plafond par envoi. Le signaler
        // reviendrait à alerter sur le fonctionnement normal à chaque gros
        // reversement, et plus personne ne lirait l'alerte.
        $this->reversement(10_000, $this->ilYA(32));
        $this->reversement(10_000, $this->ilYA(31));
        $this->reversement(10_000, $this->ilYA(30));

        $this->artisan('tonji:surveiller-flux')
            ->doesntExpectOutputToContain('Décaissements en chaîne')
            ->assertExitCode(0);
    }

    public function test_une_fenetre_de_balayage_large_n_elargit_pas_la_notion_de_chaine(): void
    {
        // RÉGRESSION. La première version comptait simplement les
        // reversements rapportés par la requête. Sur les données réelles de
        // la recette, avec --jours=400, elle a annoncé « 3 reversements en
        // 24 h, étalés sur 139 172 min » — quatre-vingt-seize jours. La borne
        // de balayage avait avalé la fenêtre du motif, et à peu près toute
        // collecte un peu active aurait fini par être signalée.
        //
        // Trois reversements espacés de plusieurs semaines ne sont PAS une
        // chaîne, quelle que soit la largeur du balayage demandé.
        $this->reversement(10_000, now()->subDays(90)->toDateTimeString());
        $this->reversement(10_000, now()->subDays(60)->toDateTimeString());
        $this->reversement(10_000, now()->subDays(30)->toDateTimeString());

        $this->artisan('tonji:surveiller-flux', ['--jours' => 400])
            ->doesntExpectOutputToContain('Décaissements en chaîne')
            ->assertExitCode(0);
    }

    // ── 5. Retraits élevés récurrents ────────────────────────────────────────

    public function test_des_retraits_eleves_repetes_sur_plusieurs_jours_sont_signales(): void
    {
        // Même bénéficiaire, 600 000 par jour, trois jours. Réparti sur trois
        // collectes distinctes pour isoler le motif de la chaîne.
        $this->collecte('cag-ccc', '100003', 'createur-1');
        $this->collecte('cag-ddd', '100004', 'createur-1');

        $this->reversement(600_000, now()->subDays(1)->toDateTimeString(), 'cag-aaa', '+24166000009');
        $this->reversement(600_000, now()->subDays(2)->toDateTimeString(), 'cag-ccc', '+24166000009');
        $this->reversement(600_000, now()->subDays(3)->toDateTimeString(), 'cag-ddd', '+24166000009');

        $this->artisan('tonji:surveiller-flux', ['--details' => true])
            ->expectsOutputToContain('Retraits élevés répétés')
            ->assertExitCode(1);
    }

    public function test_un_gros_retrait_isole_n_est_pas_un_rythme(): void
    {
        // Une cagnotte qui aboutit. C'est l'usage même du produit.
        $this->reversement(600_000, now()->subDays(1)->toDateTimeString(), 'cag-aaa', '+24166000009');

        $this->artisan('tonji:surveiller-flux')
            ->doesntExpectOutputToContain('Retraits élevés répétés')
            ->assertExitCode(0);
    }

    // ── 6. Un numéro au service de plusieurs collectes ───────────────────────

    public function test_un_numero_qui_encaisse_pour_des_createurs_differents_est_serieux(): void
    {
        // Cinq collectes, trois créateurs, un seul bénéficiaire : plusieurs
        // personnes collectent, une seule touche.
        $createurs = ['createur-1', 'createur-2', 'createur-3', 'createur-2', 'createur-3'];
        foreach ($createurs as $i => $createur) {
            $id = 'cag-p' . $i;
            $this->collecte($id, '20000' . $i, $createur);
            $this->reversement(10_000, $this->ilYA(100 + $i), $id, '+24166000009');
        }

        $this->artisan('tonji:surveiller-flux', ['--details' => true])
            ->expectsOutputToContain('créateurs différents')
            ->assertExitCode(1);
    }

    public function test_un_organisateur_avec_plusieurs_collectes_reste_un_signal_faible(): void
    {
        // Cinq collectes, un seul créateur, qui encaisse sur son numéro :
        // c'est un organisateur actif, pas un montage.
        for ($i = 0; $i < 5; $i++) {
            $id = 'cag-q' . $i;
            $this->collecte($id, '30000' . $i, 'createur-1');
            $this->reversement(10_000, $this->ilYA(100 + $i), $id, '+24166000009');
        }

        $this->artisan('tonji:surveiller-flux')
            ->expectsOutputToContain('encaisse pour plusieurs collectes')
            ->doesntExpectOutputToContain('créateurs différents')
            ->assertExitCode(0);
    }

    // ── 7. Collecte éclair ───────────────────────────────────────────────────

    public function test_une_collecte_creee_et_videe_dans_la_foulee_est_signalee(): void
    {
        $this->collecte('cag-eee', '100005', 'createur-9', now()->subHours(3)->toDateTimeString());
        $this->reversement(600_000, $this->ilYA(30), 'cag-eee');

        $this->artisan('tonji:surveiller-flux', ['--details' => true])
            ->expectsOutputToContain('créée et vidée dans la foulée')
            // Gravité faible : une collecte urgente honnête — un deuil, un
            // accident — a exactement cette forme.
            ->assertExitCode(0);
    }

    public function test_une_collecte_ancienne_qui_se_reverse_n_est_pas_un_eclair(): void
    {
        // cag-aaa est née il y a soixante jours.
        $this->reversement(600_000, $this->ilYA(30));

        $this->artisan('tonji:surveiller-flux')
            ->doesntExpectOutputToContain('créée et vidée dans la foulée')
            ->assertExitCode(0);
    }

    // ── 8. Échecs de reversement répétés ─────────────────────────────────────

    public function test_des_echecs_de_reversement_repetes_sont_signales(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->reversementEchoue($this->ilYA(100 + $i * 10), '+24166000009');
        }

        $this->artisan('tonji:surveiller-flux', ['--details' => true])
            ->expectsOutputToContain('Échecs de reversement répétés')
            ->assertExitCode(0);
    }

    public function test_quelques_echecs_ne_declenchent_rien(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->reversementEchoue($this->ilYA(100 + $i * 10), '+24166000009');
        }

        $this->artisan('tonji:surveiller-flux')
            ->expectsOutputToContain('Aucun motif à examiner.')
            ->assertExitCode(0);
    }

    // ── L'alerte aux administrateurs ─────────────────────────────────────────

    /** Remplace le notifieur par un espion et rend ses appels. */
    private function espionnerLesAlertes(): object
    {
        $espion = new class extends AdminNotifier {
            /** @var array<int, array<string, string>> */
            public array $appels = [];

            // Pas d'appel au parent : on ne veut ni MailgunSender ni réseau.
            public function __construct() {}

            public function notifier(
                string $projectId,
                string $categorie,
                string $subject,
                string $titre,
                string $corpsHtml,
                ?string $ctaLabel = null,
                ?string $ctaUrl = null,
            ): int {
                $this->appels[] = [
                    'categorie' => $categorie,
                    'sujet'     => $subject,
                    'corps'     => $corpsHtml,
                ];

                return 1;
            }
        };

        $this->app->instance(AdminNotifier::class, $espion);

        return $espion;
    }

    public function test_un_motif_serieux_ecrit_aux_administrateurs(): void
    {
        $espion = $this->espionnerLesAlertes();

        $this->cotisation(200_000, $this->ilYA(40));
        $this->cotisation(200_000, $this->ilYA(30));
        $this->cotisation(200_000, $this->ilYA(20));

        $this->artisan('tonji:surveiller-flux', ['--alerter' => true])->assertExitCode(1);

        $this->assertCount(1, $espion->appels);
        $this->assertSame('problemes', $espion->appels[0]['categorie']);
        $this->assertStringContainsString('sérieux', $espion->appels[0]['sujet']);
    }

    public function test_le_courriel_porte_le_detail_et_pas_une_invitation_a_lancer_une_commande(): void
    {
        // Un administrateur n'a pas accès au serveur. Une alerte qu'il ne peut
        // pas instruire depuis sa boîte n'est pas une alerte, c'est une
        // notification.
        $espion = $this->espionnerLesAlertes();

        $this->cotisation(200_000, $this->ilYA(40));
        $this->cotisation(200_000, $this->ilYA(30));
        $this->cotisation(200_000, $this->ilYA(20));

        $this->artisan('tonji:surveiller-flux', ['--alerter' => true]);

        $corps = $espion->appels[0]['corps'];

        // L'information à gauche, l'aperçu à droite.
        $this->assertStringContainsString('+24177000001', $corps);
        $this->assertStringContainsString('collecte 100001', $corps);
        $this->assertStringContainsString('3 versements', $corps);

        // Et la mention qui évite la panique : rien n'a été bloqué.
        $this->assertStringContainsString('bloqué', $corps);
    }

    public function test_des_motifs_faibles_seuls_n_ecrivent_a_personne(): void
    {
        // Versements rapprochés, collecte éclair, échecs de reversement : tous
        // fréquents et bénins. En faire un courriel quotidien n'apprendrait
        // aux admins qu'à archiver sans ouvrir — et le jour où un motif
        // sérieux tombe, il se perdrait dans le bruit.
        $espion = $this->espionnerLesAlertes();

        for ($i = 0; $i < 5; $i++) {
            $this->cotisation(100, $this->ilYA(50 - $i * 5));
        }

        $this->artisan('tonji:surveiller-flux', ['--alerter' => true])
            ->expectsOutputToContain('Versements rapprochés répétés')
            ->assertExitCode(0);

        $this->assertSame([], $espion->appels);
    }

    public function test_la_retenue_sur_les_motifs_faibles_se_leve_par_configuration(): void
    {
        config(['surveillance.alerter_si_faible' => true]);
        $espion = $this->espionnerLesAlertes();

        for ($i = 0; $i < 5; $i++) {
            $this->cotisation(100, $this->ilYA(50 - $i * 5));
        }

        $this->artisan('tonji:surveiller-flux', ['--alerter' => true])->assertExitCode(0);

        $this->assertCount(1, $espion->appels);
    }

    public function test_sans_alerter_on_n_ecrit_jamais(): void
    {
        $espion = $this->espionnerLesAlertes();

        $this->cotisation(200_000, $this->ilYA(40));
        $this->cotisation(200_000, $this->ilYA(30));
        $this->cotisation(200_000, $this->ilYA(20));

        $this->artisan('tonji:surveiller-flux')->assertExitCode(1);

        $this->assertSame([], $espion->appels);
    }
}
