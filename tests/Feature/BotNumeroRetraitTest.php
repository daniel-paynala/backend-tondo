<?php

namespace Tests\Feature;

use App\Services\VerificationNumeroRetrait;
use App\Services\WhatsApp\BotService;
use App\Services\WhatsApp\BotUiMenus;
use Tests\TestCase;

/**
 * Changer le numéro de retrait depuis WhatsApp — le contrat du parcours.
 *
 * Décision de Daniel du 2026-12-07 : l'option existe aussi sur le bot, OTP
 * saisi dans la conversation comprise (réserve consignée dans
 * `claude-link/decisions.md`).
 *
 * Ce que ces tests protègent, et pourquoi :
 *
 *  1. **Les deux rendus du MÊME message disent la même chose.** Le menu d'une
 *     cagnotte existe en liste tappable ({@see BotUiMenus::menuCagnotte}) et
 *     en texte numéroté ({@see BotService::optionsMenuCagnotte}), écrits dans
 *     deux fichiers séparés. Qu'un numéro glisse d'un côté et pas de l'autre,
 *     et la ligne « Fermer la cagnotte » déclenche « Transférer ». C'est la
 *     panne que ce fichier existe pour empêcher.
 *  2. **Un handler non routé.** Trois étapes nouvelles : écrites sans être
 *     branchées, le bot retomberait sur le menu principal en avalant la saisie
 *     sans un mot.
 *  3. **Les messages de refus.** Ils sont dérivés du service partagé, mais
 *     rédigés pour CE parcours : les phrases de la création parlent d'un
 *     numéro qui « ne sera plus modifiable après la création », ce qui est
 *     faux quand on est précisément en train de le modifier.
 */
class BotNumeroRetraitTest extends TestCase
{
    /**
     * Une instance sans constructeur.
     *
     * Les méthodes éprouvées ici sont pures — elles ne touchent ni la session,
     * ni le réseau, ni la base. Monter les six dépendances du bot pour les
     * appeler n'apporterait rien et rendrait le test fragile.
     */
    private function bot(): BotService
    {
        return (new \ReflectionClass(BotService::class))->newInstanceWithoutConstructor();
    }

    /** @param array<int, mixed> $args */
    private function appeler(string $methode, array $args): mixed
    {
        $m = new \ReflectionMethod(BotService::class, $methode);
        $m->setAccessible(true);

        return $m->invokeArgs($this->bot(), $args);
    }

    /**
     * Les numéros annoncés par le texte, dans l'ordre d'affichage.
     *
     * @return list<string>
     */
    private function numerosDuTexte(string $texte): array
    {
        preg_match_all('/(\d)\x{FE0F}?\x{20E3}/u', $texte, $m);

        return $m[1];
    }

    /**
     * Les identifiants de la liste tappable, dans l'ordre d'affichage.
     *
     * @param  array<string, mixed> $contexte
     * @return list<string>
     */
    private function idsDeLaListe(array $contexte): array
    {
        $spec = BotUiMenus::pour('gerer.cagnotte', $contexte);

        return array_column($spec['sections'][0]['lignes'], 'id');
    }

    // ── 1 · Les deux rendus s'accordent ──────────────────────────────────────

    public function test_l_option_apparait_dans_les_deux_rendus(): void
    {
        $ids = $this->idsDeLaListe(['menu_modif_numero_actif' => true]);
        $this->assertContains('6', $ids, "La liste tappable n'offre pas le changement de numéro.");

        $texte = $this->appeler('optionsMenuCagnotte', [
            ['transfert' => true, 'marchand' => false, 'marchand_actif' => false],
            true,
        ]);
        $this->assertStringContainsString('Numéro de retrait', $texte);
        $this->assertContains('6', $this->numerosDuTexte($texte));
    }

    public function test_les_deux_rendus_annoncent_exactement_les_memes_numeros(): void
    {
        // Quatre configurations : service marchand ouvert ou non, dispositif de
        // modification allumé ou non. Les deux rendus doivent coïncider dans
        // les quatre, ORDRE COMPRIS — un même numéro à deux rangs différents
        // ferait taper sur une ligne pour en déclencher une autre.
        foreach ([true, false] as $marchandActif) {
            foreach ([true, false] as $modifNumero) {
                $sorties = [
                    'transfert'      => true,
                    'marchand'       => true,
                    'marchand_actif' => $marchandActif,
                ];

                $texte = $this->appeler('optionsMenuCagnotte', [$sorties, $modifNumero]);
                $ids   = $this->idsDeLaListe([
                    'menu_marchand_actif'     => $marchandActif,
                    'menu_modif_numero_actif' => $modifNumero,
                ]);

                $cas = sprintf(
                    'marchand=%s, modif=%s',
                    var_export($marchandActif, true),
                    var_export($modifNumero, true),
                );

                $this->assertSame(
                    $ids,
                    $this->numerosDuTexte($texte),
                    "Le texte et la liste tappable divergent ({$cas}) — "
                    . 'une ligne tapée déclencherait une autre action que celle annoncée.',
                );
            }
        }
    }

    public function test_les_numeros_existants_ne_glissent_pas(): void
    {
        // « Payer » fermé ET le changement de numéro ouvert : la configuration
        // où un décalage serait le plus tentant. Fermer reste 4, Retour reste 5.
        $ids = $this->idsDeLaListe(['menu_modif_numero_actif' => true]);

        $this->assertSame(['1', '2', '4', '6', '5'], $ids);
        $this->assertSame('5', end($ids), 'Le retour doit rester la dernière ligne affichée.');
    }

    public function test_sans_le_drapeau_l_option_est_absente_et_non_barree(): void
    {
        // Absente, pas barrée : le dispositif éteint au projet n'est pas un
        // verrou momentané sur cette collecte. Une ligne barrée inviterait à
        // réessayer demain, pour rien.
        $this->assertSame(['1', '2', '4', '5'], $this->idsDeLaListe([]));

        $texte = $this->appeler('optionsMenuCagnotte', [
            ['transfert' => true, 'marchand' => false, 'marchand_actif' => false],
            false,
        ]);

        $this->assertStringNotContainsString('Numéro de retrait', $texte);
        $this->assertNotContains('6', $this->numerosDuTexte($texte));
    }

    // ── 2 · Les étapes sont branchées ────────────────────────────────────────

    public function test_les_trois_etapes_sont_routees(): void
    {
        $source  = file_get_contents(app_path('Services/WhatsApp/BotService.php')) ?: '';
        $routeur = new \ReflectionMethod(BotService::class, 'routerGerer');
        $corps   = implode("\n", array_slice(
            explode("\n", $source),
            $routeur->getStartLine() - 1,
            $routeur->getEndLine() - $routeur->getStartLine() + 1,
        ));

        foreach (['gerer.retrait.numero', 'gerer.retrait.otp', 'gerer.retrait.encours'] as $etape) {
            $this->assertStringContainsString(
                "'{$etape}'",
                $corps,
                "L'étape {$etape} n'est pas routée : la saisie de l'utilisateur serait avalée "
                . 'et il retomberait au menu principal sans explication.',
            );
        }

        foreach (['handleGererRetraitNumero', 'handleGererRetraitOtp', 'handleGererRetraitEnCours'] as $methode) {
            $this->assertTrue(
                method_exists(BotService::class, $methode),
                "{$methode} est routée mais n'existe pas.",
            );
        }
    }

    public function test_le_parcours_passe_par_le_service_partage(): void
    {
        // Le bot ne doit pas réécrire la règle : ni le délai, ni la suspension
        // du reversement automatique, ni l'écriture de la demande. Trois
        // canaux ont déjà divergé une fois sur le décaissement.
        $source = file_get_contents(app_path('Services/WhatsApp/BotService.php')) ?: '';

        $this->assertStringContainsString('ModificationCagnotte::class)->demander(', $source);
        $this->assertStringContainsString("canal:     'whatsapp'", $source);
        $this->assertStringContainsString('VerificationNumeroRetrait::accepte($faits)', $source);
    }

    // ── 3 · Le même numéro n'est pas un changement ───────────────────────────

    public function test_un_meme_abonne_ecrit_autrement_n_est_pas_un_changement(): void
    {
        // Les écritures d'un même abonné. Boucle plutôt que fournisseur de
        // données : PHPUnit 12 ignore `@dataProvider` en commentaire, et aucun
        // test du dépôt n'utilise d'attribut.
        $equivalents = [
            'local vs E.164' => ['074123456', '+24174123456'],
            'espaces'        => ['+241 74 12 34 56', '+24174123456'],
            'sans indicatif' => ['74123456', '+24174123456'],
        ];

        // Sinon on enregistre une demande sans objet, et le reversement
        // automatique est suspendu 48 h pour rien.
        foreach ($equivalents as $cas => [$saisi, $enPlace]) {
            $this->assertTrue(
                $this->appeler('memeNumeroRetrait', [$saisi, $enPlace]),
                "{$cas} : {$saisi} et {$enPlace} désignent le même abonné.",
            );
        }
    }

    public function test_deux_abonnes_differents_sont_un_changement(): void
    {
        $this->assertFalse($this->appeler('memeNumeroRetrait', ['074123456', '+24174123457']));
        // Un vide ne vaut pas « identique » : une collecte sans numéro de
        // retrait doit pouvoir en recevoir un.
        $this->assertFalse($this->appeler('memeNumeroRetrait', ['074123456', '']));
    }

    // ── 4 · Les refus disent la vérité ───────────────────────────────────────

    public function test_moov_est_refuse_sans_parler_de_creation(): void
    {
        $message = $this->appeler('refusNumeroRetrait', [[
            'operateur' => 'moov',
            'pays'      => 'GA',
            'payoutOk'  => false,
            'kycOk'     => null,
            'titulaire' => null,
        ]]);

        $this->assertStringContainsString('Moov', $message);
        $this->assertStringContainsString('Airtel Money', $message);
        // Le piège : les phrases de la CRÉATION parlent d'un numéro qui « ne
        // sera plus modifiable après la création ». Les réutiliser ici dirait
        // le contraire de ce que l'utilisateur est en train de faire.
        $this->assertStringNotContainsString('création', $message);
    }

    public function test_un_compte_moov_meme_verifie_reste_refuse(): void
    {
        $faits = ['operateur' => 'moov', 'pays' => 'GA', 'payoutOk' => false, 'kycOk' => true, 'titulaire' => 'X Y'];

        $this->assertFalse(VerificationNumeroRetrait::accepte($faits));
        $this->assertStringContainsString('Moov', $this->appeler('refusNumeroRetrait', [$faits]));
    }

    public function test_airtel_sans_capacite_de_decaissement_ne_blame_pas_l_utilisateur(): void
    {
        // Notre configuration est incomplète, pas son numéro. Lui répondre
        // « indiquez un numéro Airtel Money » alors qu'il vient d'en donner un
        // le laisserait sans issue.
        $message = $this->appeler('refusNumeroRetrait', [[
            'operateur' => 'airtel',
            'pays'      => 'GA',
            'payoutOk'  => false,
            'kycOk'     => true,
            'titulaire' => 'X Y',
        ]]);

        $this->assertStringContainsString('indisponible', $message);
        $this->assertStringNotContainsString('Indiquez un numéro Airtel Money', $message);
    }

    public function test_un_numero_sans_compte_est_refuse(): void
    {
        $message = $this->appeler('refusNumeroRetrait', [[
            'operateur' => 'airtel',
            'pays'      => 'GA',
            'payoutOk'  => true,
            'kycOk'     => false,
            'titulaire' => null,
        ]]);

        $this->assertStringContainsString('pas de compte', $message);
    }

    public function test_une_verification_indisponible_bloque_au_lieu_de_passer(): void
    {
        // Laisser passer graverait un numéro non vérifié. Quelques minutes
        // d'attente se rattrapent ; une collecte inencaissable beaucoup moins.
        $faits = ['operateur' => 'airtel', 'pays' => 'GA', 'payoutOk' => true, 'kycOk' => null, 'titulaire' => null];

        $this->assertFalse(VerificationNumeroRetrait::accepte($faits));
        $this->assertStringContainsString('indisponible', $this->appeler('refusNumeroRetrait', [$faits]));
    }
}
