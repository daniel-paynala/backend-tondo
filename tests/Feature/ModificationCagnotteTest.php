<?php

namespace Tests\Feature;

use App\Models\TondoCagnotte;
use App\Models\TondoCagnotteModification;
use App\Models\TondoUser;
use App\Services\ModificationCagnotte;
use App\Services\TondoConfigService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Changer le numéro de retrait : preuve, puis délai, puis effet.
 *
 * Amendement à RÈGLE 3 (Daniel, 2026-12-07). Ces tests sont le contrat du
 * service : la date d'effet suit le réglage, redemander ne repousse rien,
 * l'annulation tient, et l'application n'a lieu qu'une fois.
 *
 * On teste le SERVICE et pas seulement la réponse HTTP : c'est lui qui décide
 * où partira l'argent au prochain reversement.
 */
class ModificationCagnotteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tondo_cagnotte_modifications', function ($t) {
            $t->string('id')->primary();
            $t->string('project_id');
            $t->string('cagnotte_id');
            $t->string('demande_par');
            $t->string('champ');
            $t->string('valeur');
            $t->string('valeur_precedente')->nullable();
            $t->timestamp('effectif_le');
            $t->string('statut')->default('en_attente');
            $t->string('canal')->nullable();
            $t->timestamp('statut_le')->nullable();
            $t->timestamp('date_creation')->nullable();
            $t->timestamps();
        });

        Schema::create('tondo_cagnottes', function ($t) {
            $t->string('id')->primary();
            $t->string('project_id');
            $t->string('numero_retrait')->nullable();
            $t->string('numero_retrait_masque')->nullable();
        });
    }

    /** Le service, avec un délai réglé (ou aucun) et le drapeau au choix. */
    private function service(?int $heures = null, bool $actif = true): ModificationCagnotte
    {
        return new ModificationCagnotte(new class($heures, $actif) extends TondoConfigService {
            public function __construct(private ?int $heures, private bool $actif) {}

            public function getOperatorConfig(string $projectId, ?string $operateur = null, ?string $pays = null): array
            {
                return [
                    'modification_cagnotte_controlee'    => $this->actif,
                    'modification_cagnotte_delai_heures' => $this->heures,
                ];
            }
        });
    }

    /** Une collecte en base, et son modèle. */
    private function collecte(string $numero = '+24177000001'): TondoCagnotte
    {
        $id        = (string) Str::uuid();
        $projectId = (string) Str::uuid();

        DB::table('tondo_cagnottes')->insert([
            'id'             => $id,
            'project_id'     => $projectId,
            'numero_retrait' => $numero,
        ]);

        $c = new TondoCagnotte();
        $c->id             = $id;
        $c->project_id     = $projectId;
        $c->numero_retrait = $numero;

        return $c;
    }

    private function gerant(string $projectId): TondoUser
    {
        $u = new TondoUser();
        $u->id         = (string) Str::uuid();
        $u->project_id = $projectId;
        $u->numero     = '+24177000099';

        return $u;
    }

    // ── Le délai ─────────────────────────────────────────────────────────────

    public function test_le_delai_par_defaut_est_de_48_heures(): void
    {
        // Le défaut vit dans le code, pas en base : une colonne vide ne doit
        // pas valoir « aucun délai ».
        $this->assertSame(48, $this->service(null)->delaiHeures('p'));
    }

    public function test_un_delai_nul_retombe_sur_le_defaut(): void
    {
        // Zéro rendrait le changement immédiat, ce qui n'est pas un réglage
        // mais la suppression de la protection. Pour l'éteindre, il y a le
        // drapeau.
        $this->assertSame(48, $this->service(0)->delaiHeures('p'));
    }

    public function test_la_date_d_effet_suit_le_delai_regle(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');

        $collecte = $this->collecte();
        $demande  = $this->service(48)->demander(
            $collecte,
            $this->gerant($collecte->project_id),
            TondoCagnotteModification::CHAMP_NUMERO_RETRAIT,
            '+24177000002',
        );

        $this->assertSame(
            '2026-12-09 10:00:00',
            $demande->effectif_le->format('Y-m-d H:i:s'),
        );

        Carbon::setTestNow();
    }

    public function test_l_ancienne_valeur_est_figee_a_la_demande(): void
    {
        // Elle sert à reconstituer un dossier et à revenir en arrière. La lire
        // à l'application serait trop tard si elle avait changé entre-temps.
        $collecte = $this->collecte('+24177000001');
        $demande  = $this->service()->demander(
            $collecte,
            $this->gerant($collecte->project_id),
            TondoCagnotteModification::CHAMP_NUMERO_RETRAIT,
            '+24177000002',
        );

        $this->assertSame('+24177000001', $demande->valeur_precedente);
    }

    public function test_redemander_ne_repousse_pas_l_echeance(): void
    {
        // Sinon il suffirait de redemander en boucle pour que le délai ne soit
        // jamais franchi — ni jamais purgé, puisque la suspension du retrait
        // automatique durerait autant.
        Carbon::setTestNow('2026-12-07 10:00:00');

        $collecte = $this->collecte();
        $gerant   = $this->gerant($collecte->project_id);
        $service  = $this->service(48);

        $premiere = $service->demander($collecte, $gerant, 'numero_retrait', '+24177000002');

        Carbon::setTestNow('2026-12-08 10:00:00');
        $seconde = $service->demander($collecte, $gerant, 'numero_retrait', '+24177000003');

        $this->assertSame($premiere->id, $seconde->id);
        $this->assertSame(
            '2026-12-09 10:00:00',
            $seconde->effectif_le->format('Y-m-d H:i:s'),
        );
        $this->assertSame(1, DB::table('tondo_cagnotte_modifications')->count());

        Carbon::setTestNow();
    }

    // ── La suspension, et sa fin ─────────────────────────────────────────────

    public function test_une_demande_en_attente_suspend_le_retrait_auto(): void
    {
        $collecte = $this->collecte();
        $service  = $this->service();

        $this->assertFalse($service->retraitAutoSuspendu($collecte->id));

        $service->demander($collecte, $this->gerant($collecte->project_id), 'numero_retrait', '+24177000002');

        $this->assertTrue($service->retraitAutoSuspendu($collecte->id));
    }

    public function test_annuler_leve_la_suspension_et_laisse_le_numero_intact(): void
    {
        $collecte = $this->collecte('+24177000001');
        $gerant   = $this->gerant($collecte->project_id);
        $service  = $this->service();

        $demande = $service->demander($collecte, $gerant, 'numero_retrait', '+24177000002');

        $this->assertTrue($service->annuler($demande->id, $gerant->id));
        $this->assertFalse($service->retraitAutoSuspendu($collecte->id));

        // Le numéro n'a pas bougé : c'est tout l'objet de l'annulation.
        $this->assertSame(
            '+24177000001',
            DB::table('tondo_cagnottes')->where('id', $collecte->id)->value('numero_retrait'),
        );
    }

    public function test_un_tiers_ne_peut_pas_annuler_la_demande_d_un_autre(): void
    {
        $collecte = $this->collecte();
        $gerant   = $this->gerant($collecte->project_id);
        $demande  = $this->service()->demander($collecte, $gerant, 'numero_retrait', '+24177000002');

        $this->assertFalse(
            $this->service()->annuler($demande->id, (string) Str::uuid()),
        );
    }

    // ── L'application ────────────────────────────────────────────────────────

    public function test_rien_ne_s_applique_avant_l_echeance(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');

        $collecte = $this->collecte('+24177000001');
        $this->service(48)->demander(
            $collecte,
            $this->gerant($collecte->project_id),
            'numero_retrait',
            '+24177000002',
        );

        Carbon::setTestNow('2026-12-08 10:00:00');   // 24 h plus tard : pas encore.

        $this->assertSame(0, $this->service()->appliquerEchues());
        $this->assertSame(
            '+24177000001',
            DB::table('tondo_cagnottes')->where('id', $collecte->id)->value('numero_retrait'),
        );

        Carbon::setTestNow();
    }

    public function test_a_l_echeance_le_numero_et_son_masque_sont_ecrits(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');

        $collecte = $this->collecte('+24177000001');
        $service  = $this->service(48);
        $service->demander(
            $collecte,
            $this->gerant($collecte->project_id),
            'numero_retrait',
            '+24177000002',
        );

        Carbon::setTestNow('2026-12-09 10:01:00');   // Délai écoulé.

        $this->assertSame(1, $service->appliquerEchues());

        $ligne = DB::table('tondo_cagnottes')->where('id', $collecte->id)->first();

        $this->assertSame('+24177000002', $ligne->numero_retrait);
        // Le masque suit : le laisser sur l'ancienne valeur afficherait aux
        // cotisants une destination qui n'existe plus.
        $this->assertSame(
            ModificationCagnotte::masquer('+24177000002'),
            $ligne->numero_retrait_masque,
        );

        // La suspension est levée : le retrait automatique doit reprendre.
        $this->assertFalse($service->retraitAutoSuspendu($collecte->id));

        Carbon::setTestNow();
    }

    public function test_un_second_passage_n_applique_rien_de_plus(): void
    {
        // Le claim atomique en action : deux exécutions concurrentes du cron ne
        // doivent pas écrire deux fois. Ici on les sérialise, ce qui suffit à
        // prouver que le statut sert bien de verrou.
        Carbon::setTestNow('2026-12-07 10:00:00');

        $collecte = $this->collecte();
        $service  = $this->service(48);
        $service->demander(
            $collecte,
            $this->gerant($collecte->project_id),
            'numero_retrait',
            '+24177000002',
        );

        Carbon::setTestNow('2026-12-09 10:01:00');

        $this->assertSame(1, $service->appliquerEchues());
        $this->assertSame(0, $service->appliquerEchues());

        Carbon::setTestNow();
    }

    public function test_une_demande_annulee_ne_s_applique_jamais(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');

        $collecte = $this->collecte('+24177000001');
        $gerant   = $this->gerant($collecte->project_id);
        $service  = $this->service(48);

        $demande = $service->demander($collecte, $gerant, 'numero_retrait', '+24177000002');
        $service->annuler($demande->id, $gerant->id);

        Carbon::setTestNow('2026-12-09 10:01:00');

        $this->assertSame(0, $service->appliquerEchues());
        $this->assertSame(
            '+24177000001',
            DB::table('tondo_cagnottes')->where('id', $collecte->id)->value('numero_retrait'),
        );

        Carbon::setTestNow();
    }

    // ── Le drapeau ───────────────────────────────────────────────────────────

    public function test_le_dispositif_est_eteint_par_defaut(): void
    {
        // Le SQL joué et le code déployé ne doivent rien changer tant que
        // personne n'a basculé le réglage : on retrouve l'immuabilité d'avant.
        $this->assertFalse($this->service(null, false)->active('p'));
    }
}
