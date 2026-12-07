<?php

namespace Tests\Feature;

use App\Services\EcheanceCagnotte;
use App\Services\TondoConfigService;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * La durée de vie d'une cagnotte ouverte.
 *
 * Tout tient dans un service, et ces tests en sont le contrat : l'échéance est
 * dérivée de la date de création, elle s'allonge quand le réglage s'allonge,
 * et une cagnotte déjà trop vieille n'est jamais fermée le soir même.
 */
class EcheanceCagnotteTest extends TestCase
{
    private Carbon $aujourdhui;

    protected function setUp(): void
    {
        parent::setUp();
        $this->aujourdhui = Carbon::parse('2026-10-19')->startOfDay();
    }

    /** Le service, avec une durée réglée (ou aucune). */
    private function service(?int $jours): EcheanceCagnotte
    {
        return new EcheanceCagnotte(new class($jours) extends TondoConfigService {
            public function __construct(private ?int $jours) {}

            public function getOperatorConfig(string $projectId, ?string $operateur = null, ?string $pays = null): array
            {
                return ['duree_max_cagnotte_jours' => $this->jours];
            }
        });
    }

    private function cagnotte(string $creation, ?string $echeance = null, ?string $fin = null, string $type = 'cagnotte_ouverte'): object
    {
        return (object) [
            'type'          => $type,
            'date_creation' => $creation,
            'date_echeance' => $echeance,
            'date_fin'      => $fin,
        ];
    }

    public function test_sans_reglage_aucune_echeance(): void
    {
        // Poser la colonne ne doit fermer aucune cagnotte tant que personne
        // n'a décidé d'une durée. L'absence ne vaut pas zéro.
        $this->assertNull(
            $this->service(null)->calculer($this->cagnotte('2026-01-01'), null, $this->aujourdhui),
        );
    }

    public function test_l_echeance_se_compte_depuis_la_creation(): void
    {
        $service = $this->service(180);

        $this->assertSame(
            '2026-12-28',
            $service->calculer($this->cagnotte('2026-07-01'), 180, $this->aujourdhui),
        );
    }

    public function test_allonger_le_reglage_allonge_les_cagnottes_existantes(): void
    {
        // La demande explicite du 2026-10-19 : passer de six mois à un an doit
        // rallonger le parc existant, sans toucher une ligne à la main. C'est
        // ce que donne un calcul dérivé plutôt qu'une date figée.
        $creee = '2026-07-01';

        $aSixMois = $this->service(180)->calculer($this->cagnotte($creee), 180, $this->aujourdhui);
        $aUnAn    = $this->service(365)->calculer($this->cagnotte($creee, $aSixMois), 365, $this->aujourdhui);

        $this->assertSame('2026-12-28', $aSixMois);
        $this->assertSame('2027-07-01', $aUnAn);
        $this->assertGreaterThan($aSixMois, $aUnAn, 'La cagnotte doit avoir gagné du temps.');
    }

    public function test_une_cagnotte_deja_trop_vieille_obtient_un_repit(): void
    {
        // Le jour où la durée est fixée, une cagnotte plus ancienne ne doit pas
        // disparaître le soir même : elle reçoit trente jours, le temps que la
        // série de rappels se déroule.
        $echeance = $this->service(30)->calculer(
            $this->cagnotte('2026-01-01'), 30, $this->aujourdhui,
        );

        $this->assertSame('2026-11-18', $echeance);
    }

    public function test_le_repit_ne_se_repousse_pas_chaque_jour(): void
    {
        // Le piège de la dérivation : recalculer aveuglément redonnerait
        // trente jours à chaque passage, et la cagnotte ne se fermerait
        // JAMAIS. Une fois posé, le répit est collant.
        $service = $this->service(30);
        $vieille = $this->cagnotte('2026-01-01');

        $premier = $service->calculer($vieille, 30, $this->aujourdhui);
        $second  = $service->calculer(
            $this->cagnotte('2026-01-01', $premier), 30, $this->aujourdhui->copy()->addDays(10),
        );

        $this->assertSame($premier, $second, 'Le répit doit rester à sa date.');
    }

    public function test_une_tontine_n_est_pas_concernee(): void
    {
        // Sa durée tient au nombre de participants multiplié par la
        // périodicité. La couper fermerait un cycle en cours.
        $this->assertNull(
            $this->service(30)->calculer(
                $this->cagnotte('2026-01-01', type: 'tontine_periodique'), 30, $this->aujourdhui,
            ),
        );
    }

    public function test_la_duree_plafonne_mais_ne_prolonge_pas(): void
    {
        // L'organisateur s'est donné trois semaines : il les garde, même si le
        // réglage autorise un an.
        $service = $this->service(365);

        $this->assertSame(
            '2026-11-09',
            $service->effective($this->cagnotte('2026-10-19', echeance: '2027-10-19', fin: '2026-11-09')),
        );
    }

    public function test_l_echeance_ferme_quand_elle_precede_la_date_choisie(): void
    {
        $service = $this->service(30);

        $this->assertSame(
            '2026-11-18',
            $service->effective($this->cagnotte('2026-10-19', echeance: '2026-11-18', fin: '2027-01-01')),
        );
    }

    public function test_la_date_s_affiche_avant_meme_que_le_cron_soit_passe(): void
    {
        // Le défaut trouvé le 2026-10-19 : la durée était réglée, et l'app
        // n'affichait rien — la colonne n'est écrite que par le passage de 8 h.
        $service = $this->service(365);

        $this->assertSame(
            '2027-07-01',
            $service->pourAffichage($this->cagnotte('2026-07-01'), 365, $this->aujourdhui),
            'La date montrée doit être celle que le prochain passage écrira.',
        );
    }

    public function test_l_affichage_respecte_le_repit(): void
    {
        // Même avec rien en base, une cagnotte trop vieille montre la date de
        // grâce — pas une date passée qui laisserait croire à une fermeture
        // imminente.
        $service = $this->service(30);

        $this->assertSame(
            '2026-11-18',
            $service->pourAffichage($this->cagnotte('2026-01-01'), 30, $this->aujourdhui),
        );
    }

    public function test_changer_le_reglage_change_ce_qui_est_affiche(): void
    {
        // Le défaut du 2026-10-19 : l'écran préférait la colonne dès qu'elle
        // existait, et une durée changée dans le back-office n'apparaissait
        // jamais — la colonne gardant la valeur du dernier passage, qui sur un
        // environnement sans planificateur peut ne jamais revenir.
        $service = $this->service(117);

        $this->assertSame(
            '2026-10-26',
            $service->pourAffichage(
                // Colonne écrite lors d'un passage à 365 jours.
                $this->cagnotte('2026-07-01', echeance: '2027-07-01'),
                117,
                $this->aujourdhui,
            ),
            'L\'écran doit annoncer ce que le prochain passage écrira.',
        );
    }

    public function test_l_affichage_garde_le_repit_deja_accorde(): void
    {
        // Recalculer ne doit pas effacer le répit : une cagnotte trop vieille
        // garde la date qu'on lui a accordée, sur l'écran comme en base.
        $service = $this->service(30);

        $this->assertSame(
            '2026-11-18',
            $service->pourAffichage(
                $this->cagnotte('2026-01-01', echeance: '2026-11-18'),
                30,
                $this->aujourdhui,
            ),
        );
    }

    public function test_la_duree_se_dit_dans_l_unite_qui_a_du_sens(): void
    {
        // L'unité suit la DIVISIBILITÉ, pas la taille : « 1 mois » pour 45
        // jours serait faux de moitié. Même règle que le web et l'app — trois
        // formulations du même réglage feraient croire qu'il a changé.
        $this->assertSame('1 an', EcheanceCagnotte::dureeEnClair(365));
        $this->assertSame('2 ans', EcheanceCagnotte::dureeEnClair(730));
        $this->assertSame('6 mois', EcheanceCagnotte::dureeEnClair(180));
        $this->assertSame('45 jours', EcheanceCagnotte::dureeEnClair(45));
        $this->assertSame('1 jour', EcheanceCagnotte::dureeEnClair(1));
    }

    public function test_le_bot_annonce_la_validite_d_une_cagnotte(): void
    {
        // Réglé à six mois, le plafond depuis le 2026-12-07. Un essai à un an
        // ne décrirait plus rien : le service ramènerait la valeur à 180.
        $ligne = $this->service(180)->ligneValidite($this->cagnotte('2026-10-19'), 'p');

        $this->assertStringContainsString('Valable 6 mois', $ligne);
        $this->assertStringContainsString('transférés sur le numéro de retrait', $ligne);
    }

    public function test_un_reglage_au_dela_de_six_mois_est_ramene_au_plafond(): void
    {
        // Le plafond ne vit pas qu'en base : une valeur arrivée par un chemin
        // oublié — écriture SQL directe, migration mal rejouée — serait suivie
        // telle quelle si le service lui faisait confiance. Il la borne.
        $this->assertSame(180, $this->service(3650)->dureeMax('p'));
        $this->assertStringContainsString(
            'Valable 6 mois',
            $this->service(3650)->ligneValidite($this->cagnotte('2026-10-19'), 'p'),
        );
    }

    public function test_le_bot_ne_promet_rien_a_une_tontine(): void
    {
        // Sa durée tient au nombre de participants. Annoncer une échéance qui
        // ne s'applique pas serait pire que de se taire.
        $this->assertSame('', $this->service(365)->ligneValidite(
            $this->cagnotte('2026-10-19', type: 'tontine_periodique'), 'p',
        ));
    }

    public function test_sans_reglage_la_duree_vaut_six_mois(): void
    {
        // Remplace `test_sans_reglage_le_bot_se_tait` (2026-12-07). Le bot se
        // taisait parce qu'une colonne vide valait « aucune limite » — et
        // c'est précisément ce que la conformité Airtel interdit : un réglage
        // qu'on peut vider n'est pas une obligation. L'absence de réglage vaut
        // désormais six mois, et le bot l'annonce.
        $this->assertSame(180, $this->service(null)->dureeMax('p'));
        $this->assertStringContainsString(
            'Valable 6 mois',
            $this->service(null)->ligneValidite($this->cagnotte('2026-10-19'), 'p'),
        );
    }

    public function test_un_reglage_a_zero_ne_supprime_pas_la_limite(): void
    {
        // Zéro est falsy en PHP : avant le 2026-12-07 il valait « pas de
        // limite », au même titre que null. Ce n'était pas une durée courte,
        // c'était la suppression de la protection par une valeur que l'API
        // refuse mais qu'une écriture SQL laissait passer.
        $this->assertSame(180, $this->service(0)->dureeMax('p'));
    }

    public function test_une_tontine_reste_hors_du_dispositif(): void
    {
        // Rappelé ici parce que le plafond pourrait faire croire le contraire :
        // la durée de vie ne s'applique qu'aux cagnottes ouvertes. Question
        // encore ouverte vis-à-vis d'Airtel, non tranchée par ce chantier.
        $this->assertSame('', $this->service(180)->ligneValidite(
            $this->cagnotte('2026-10-19', type: 'tontine_periodique'), 'p',
        ));
    }

    public function test_les_paliers_tombent_sur_le_jour_exact(): void
    {
        $service = $this->service(30);

        $this->assertSame(7, $service->palierDuJour('2026-10-26', $this->aujourdhui));
        $this->assertSame(1, $service->palierDuJour('2026-10-20', $this->aujourdhui));
        $this->assertNull($service->palierDuJour('2026-10-25', $this->aujourdhui), 'J-6 n\'est pas un palier.');
        $this->assertNull($service->palierDuJour(null, $this->aujourdhui));
    }

    public function test_le_courriel_ne_double_le_push_qu_a_partir_d_une_semaine(): void
    {
        // À un mois, l'échéance n'est pas une urgence et un courriel de plus
        // se range sans être lu.
        $this->assertNotContains(30, EcheanceCagnotte::PALIERS_AVEC_EMAIL);
        $this->assertNotContains(14, EcheanceCagnotte::PALIERS_AVEC_EMAIL);
        $this->assertSame([7, 3, 1], EcheanceCagnotte::PALIERS_AVEC_EMAIL);
    }
}
