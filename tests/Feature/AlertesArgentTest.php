<?php

namespace Tests\Feature;

use App\Services\Mail\AlertesArgent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Les alertes d'argent bloqué arrivent vraiment.
 *
 * ── Ce que ce fichier protège ───────────────────────────────────────────────
 *
 * En production, `MAIL_MAILER=log` : les trois seules alertes qui passaient par
 * la façade `Mail` de Laravel étaient écrites dans
 * `storage/logs/laravel.log` au lieu d'être envoyées. Vérifié sur le serveur le
 * 2026-12-09 : 22 courriels avalés entre le 2026-06-03 et le 2026-08-31.
 * Et c'étaient précisément les alertes d'échec de décaissement — le pire
 * message à perdre.
 *
 * Les tests ci-dessous valent donc par ce qu'ils interdisent : que ces alertes
 * repassent un jour par un transport que la configuration de production coupe.
 * Chacun pose `mail.default = log` explicitement, pour reproduire la
 * production plutôt que l'environnement de test.
 */
class AlertesArgentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Reproduit la production : le pilote de messagerie de Laravel est
        // mort, et ces alertes doivent partir quand même.
        config([
            'mail.default'                      => 'log',
            'services.mailgun.secret'           => 'cle-de-test',
            'services.mailgun.domain'           => 'exemple.test',
            'services.mailgun.endpoint'         => 'api.eu.mailgun.net',
            'services.mailgun.destinataire_force' => '',
            // Lève le garde-fou hors production : sans lui, tout retourne 0 et
            // les tests ne vérifieraient que le garde-fou.
            'services.admin_alertes.hors_prod'  => true,
        ]);

        Schema::create(project_table('admins'), function ($t) {
            $t->string('id')->primary();
            $t->string('project_id');
            $t->string('email');
            $t->boolean('actif')->default(true);
            // `notif_prefs` est la colonne du SQL 052 : elle existe en
            // production depuis le 2026-12-09.
            $t->text('notif_prefs')->nullable();
        });

        Schema::create('users', function ($t) {
            $t->string('id')->primary();
            $t->string('email')->nullable();
        });

        // Toute tentative d'appel sortant est interceptée : aucun test n'écrit
        // réellement à Mailgun.
        Http::fake(['*' => Http::response(['id' => '<test>'], 200)]);
        Mail::fake();
    }

    private string $projectId = 'proj-alertes';

    private function admin(string $email, ?array $prefs = null): void
    {
        DB::table(project_table('admins'))->insert([
            'id'          => (string) Str::uuid(),
            'project_id'  => $this->projectId,
            'email'       => $email,
            'actif'       => true,
            'notif_prefs' => $prefs === null ? null : json_encode($prefs),
        ]);
    }

    /** Les destinataires réellement appelés chez Mailgun, dans l'ordre. */
    private function destinataires(): array
    {
        $vus = [];
        foreach (Http::recorded() as [$requete]) {
            $vus[] = $requete->data()['to'] ?? null;
        }

        return array_values(array_filter($vus));
    }

    /** Le corps HTML du premier message envoyé. */
    private function premierCorps(): string
    {
        foreach (Http::recorded() as [$requete]) {
            return (string) ($requete->data()['html'] ?? '');
        }

        $this->fail('Aucun appel sortant : rien n\'a été envoyé.');
    }

    public function test_l_alerte_de_decaissement_part_malgre_mail_mailer_log(): void
    {
        $this->admin('admin@exemple.test');

        $envoyes = app(AlertesArgent::class)->decaissementEchoue(
            projectId:          $this->projectId,
            cagnotteReference:  '123456',
            payoutId:           'pay-1',
            transId:            'trans-1',
            montant:            50000,
            numeroBeneficiaire: '+24107760775',
            idempotencyKey:     'idem-1',
            errorMessage:       'solde insuffisant',
        );

        $this->assertSame(1, $envoyes);
        $this->assertSame(['admin@exemple.test'], $this->destinataires());

        // Et surtout : RIEN n'est passé par la façade Mail, celle que la
        // production coupe.
        Mail::assertNothingSent();
    }

    public function test_le_message_porte_les_faits_qui_permettent_d_agir(): void
    {
        $this->admin('admin@exemple.test');

        app(AlertesArgent::class)->decaissementEchoue(
            projectId: $this->projectId, cagnotteReference: '123456',
            payoutId: 'pay-1', transId: 'trans-1', montant: 50000,
            numeroBeneficiaire: '+24107760775', idempotencyKey: 'idem-1',
            errorMessage: 'solde insuffisant',
        );

        $corps = $this->premierCorps();

        foreach (['pay-1', 'trans-1', '123456', 'idem-1', 'solde insuffisant', '50 000'] as $attendu) {
            $this->assertStringContainsString($attendu, $corps, "Le message devrait citer « {$attendu} ».");
        }
    }

    public function test_les_tables_citees_suivent_le_prefixe_du_projet(): void
    {
        // L'ancien gabarit écrivait « tondo_payout » EN DUR : le préfixe de la
        // recette. En production, l'administrateur qui suivait ces consignes
        // interrogeait des tables inexistantes.
        //
        // On force un préfixe inhabituel : si le message le reprend, c'est que
        // le nom est calculé et non recopié.
        config(['project.table_prefix' => 'prefixe_inedit_']);

        // La table de `setUp()` porte l'ancien préfixe : on en crée une sous le
        // nouveau, puisque c'est elle que le modèle lira désormais.
        Schema::create(project_table('admins'), function ($t) {
            $t->string('id')->primary();
            $t->string('project_id');
            $t->string('email');
            $t->boolean('actif')->default(true);
            $t->text('notif_prefs')->nullable();
        });
        $this->admin('admin@exemple.test');

        app(AlertesArgent::class)->decaissementEchoue(
            projectId: $this->projectId, cagnotteReference: '123456',
            payoutId: 'pay-1', transId: 'trans-1', montant: 50000,
            numeroBeneficiaire: '+24107760775', idempotencyKey: 'idem-1',
            errorMessage: 'erreur',
        );

        $corps = $this->premierCorps();

        $this->assertStringContainsString('prefixe_inedit_payout', $corps);
        $this->assertStringContainsString('prefixe_inedit_cagnottes', $corps);
        $this->assertStringNotContainsString('tondo_payout', $corps);
    }

    public function test_un_admin_qui_a_coupe_la_categorie_ne_recoit_rien(): void
    {
        $this->admin('attentif@exemple.test');
        $this->admin('silencieux@exemple.test', ['problemes' => false]);

        app(AlertesArgent::class)->decaissementEchoue(
            projectId: $this->projectId, cagnotteReference: '123456',
            payoutId: 'pay-1', transId: 'trans-1', montant: 1000,
            numeroBeneficiaire: '+24107760775', idempotencyKey: 'idem-1',
            errorMessage: 'erreur',
        );

        $this->assertSame(['attentif@exemple.test'], $this->destinataires());
    }

    public function test_le_gerant_reste_destinataire_du_retrait_suspendu(): void
    {
        // Le point le plus facile à perdre en passant par AdminNotifier, qui
        // n'écrit qu'aux administrateurs. Or le gérant est le SEUL qui puisse
        // relancer ses participants.
        $this->admin('admin@exemple.test');
        DB::table('users')->insert(['id' => 'u1', 'email' => 'gerant@exemple.test']);

        $envoyes = app(AlertesArgent::class)->retraitTontineImpossible(
            projectId:         $this->projectId,
            cagnotteReference: '654321',
            cagnotteTitre:     'Tontine du quartier',
            cycle:             3,
            nombrePayes:       4,
            nombreTotal:       6,
            nonPayes:          [['prenom' => 'Awa', 'nom' => 'N.', 'numero_masque' => '07****75']],
            dateRetrait:       '2026-12-15',
            emailGerant:       'gerant@exemple.test',
        );

        $this->assertSame(2, $envoyes);
        $this->assertEqualsCanonicalizing(
            ['admin@exemple.test', 'gerant@exemple.test'],
            $this->destinataires(),
        );
        $this->assertStringContainsString('Awa', $this->premierCorps());
    }

    public function test_sans_gerant_connu_seuls_les_admins_sont_servis(): void
    {
        $this->admin('admin@exemple.test');

        $envoyes = app(AlertesArgent::class)->retraitTontineImpossible(
            projectId: $this->projectId, cagnotteReference: '654321',
            cagnotteTitre: 'Tontine', cycle: 1, nombrePayes: 0, nombreTotal: 2,
            nonPayes: [], dateRetrait: '2026-12-15', emailGerant: null,
        );

        $this->assertSame(1, $envoyes);
        $this->assertSame(['admin@exemple.test'], $this->destinataires());
    }

    public function test_hors_production_et_sans_derogation_le_gerant_ne_recoit_rien(): void
    {
        // Le garde-fou : la base de recette contient des copies de fiches
        // réelles, et MailgunSender ne détourne les adresses que si
        // MAIL_DESTINATAIRE_FORCE est renseigné — ce qui n'est pas le cas.
        config(['services.admin_alertes.hors_prod' => false]);
        $this->admin('admin@exemple.test');

        $envoyes = app(AlertesArgent::class)->retraitTontineImpossible(
            projectId: $this->projectId, cagnotteReference: '654321',
            cagnotteTitre: 'Tontine', cycle: 1, nombrePayes: 0, nombreTotal: 2,
            nonPayes: [], dateRetrait: '2026-12-15',
            emailGerant: 'gerant@exemple.test',
        );

        $this->assertSame(0, $envoyes);
        $this->assertSame([], $this->destinataires());
    }

    public function test_sans_dashboard_configure_le_message_n_a_pas_de_bouton_mort(): void
    {
        config(['services.admin_dashboard_url' => null]);
        $this->admin('admin@exemple.test');

        app(AlertesArgent::class)->decaissementEchoue(
            projectId: $this->projectId, cagnotteReference: '123456',
            payoutId: 'pay-1', transId: 'trans-1', montant: 1000,
            numeroBeneficiaire: '+24107760775', idempotencyKey: 'idem-1',
            errorMessage: 'erreur',
        );

        $this->assertStringNotContainsString('Ouvrir la réconciliation', $this->premierCorps());
    }

    /**
     * Aucune alerte ne repasse par la façade `Mail`.
     *
     * C'est le garde-fou qui compte vraiment. Les tests ci-dessus appellent le
     * service en direct : ils ne diraient rien si quelqu'un rebranchait une
     * commande sur `Mail::to()`. Or c'est exactement l'erreur d'origine, et
     * elle est invisible en recette — `MAIL_MAILER` y vaut autre chose que
     * `log`, donc le courriel part et tout semble marcher. Le défaut
     * n'apparaît qu'en production.
     *
     * Le contrôle est donc statique, sur le code lui-même.
     */
    public function test_aucun_envoi_ne_passe_plus_par_la_facade_mail(): void
    {
        $fautifs = [];

        $fichiers = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($fichiers as $fichier) {
            if ($fichier->getExtension() !== 'php') {
                continue;
            }

            $code = (string) file_get_contents($fichier->getPathname());

            if (preg_match('/Mail::(to|send|raw|queue|later)\s*\(/', $code, $m)) {
                $fautifs[] = str_replace(base_path() . '/', '', $fichier->getPathname()) . ' → Mail::' . $m[1] . '()';
            }
        }

        $this->assertSame([], $fautifs, implode(PHP_EOL, array_merge(
            ['La façade Mail est coupée en production (MAIL_MAILER=log).'],
            ['Passer par App\Services\Mail\AlertesArgent ou AdminNotifier. Fautifs :'],
            $fautifs,
        )));
    }
}
