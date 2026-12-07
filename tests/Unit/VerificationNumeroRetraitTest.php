<?php

namespace Tests\Unit;

use App\Services\VerificationNumeroRetrait;
use PHPUnit\Framework\TestCase;

/**
 * Le numéro de retrait devient IMMUABLE à la création (RÈGLE 3). Ce qui se joue
 * ici n'est donc pas un confort d'affichage : c'est la dernière occasion
 * d'empêcher qu'un numéro erroné soit gravé définitivement.
 *
 * Seule la partie décisionnelle est éprouvée — l'appel KYC et la détection
 * d'opérateur passent par le réseau et la base, et sont écartés par conception
 * via {@see VerificationNumeroRetrait::accepte()} et
 * {@see VerificationNumeroRetrait::verdictWhatsApp()}.
 *
 * ── Deux conditions depuis le 2026-12-07 ────────────────────────────────────
 *
 * Il ne suffit plus que le compte soit vérifié : l'opérateur doit aussi savoir
 * DÉCAISSER (`payoutOk`). Décision de Daniel — nous n'avons pas d'API de
 * décaissement Moov, donc un numéro Moov gravé comme numéro de retrait rendrait
 * la collecte inencaissable, définitivement.
 *
 * Avant ce changement, Moov était explicitement accepté ici. Et il n'était
 * bloqué en pratique que par accident : aucune ligne Moov n'était ACTIVE en
 * configuration, donc la détection rendait « inconnu ». Le jour où quelqu'un
 * aurait activé Moov pour laisser ses numéros cotiser, Moov serait devenu
 * accepté comme destination de reversement, en silence.
 *
 * ⚠️ Toute clé absente des faits vaut « non ». C'est voulu : plusieurs tests
 * ci-dessous passent des faits SANS `payoutOk` pour vérifier que l'oubli
 * ferme la porte au lieu de l'ouvrir.
 */
class VerificationNumeroRetraitTest extends TestCase
{
    /** @param array{operateur:string, payoutOk?:bool, kycOk:?bool, titulaire:?string} $faits */
    private function verdict(array $faits): array
    {
        return VerificationNumeroRetrait::verdictWhatsApp($faits);
    }

    /**
     * Faits d'un opérateur qui sait décaisser — le cas nominal.
     *
     * @return array{operateur:string, payoutOk:bool, kycOk:?bool, titulaire:?string}
     */
    private function faitsAirtel(?bool $kycOk, ?string $titulaire = null): array
    {
        return [
            'operateur' => 'airtel',
            'pays'      => 'GA',
            'payoutOk'  => true,
            'kycOk'     => $kycOk,
            'titulaire' => $titulaire,
        ];
    }

    public function test_compte_airtel_verifie_passe_avec_son_titulaire(): void
    {
        $v = $this->verdict($this->faitsAirtel(true, 'Daniel DOVIAKON'));

        $this->assertTrue($v['ok']);
        $this->assertSame('Daniel DOVIAKON', $v['titulaire']);
        $this->assertSame('', $v['message']);
    }

    public function test_numero_sans_compte_airtel_money_est_refuse(): void
    {
        $v = $this->verdict($this->faitsAirtel(false));

        $this->assertFalse($v['ok']);
        $this->assertStringContainsString('Airtel Money', $v['message']);
        // Le message doit dire POURQUOI cela compte : après création, plus rien
        // n'est modifiable. Sans cette phrase, l'utilisateur ressaisit le même
        // numéro en pensant à une erreur passagère.
        $this->assertStringContainsString('plus modifiable', $v['message']);
    }

    /**
     * Service KYC injoignable : on bloque.
     *
     * Laisser passer serait le mauvais arbitrage — un numéro gravé sans
     * vérification est irrattrapable, quelques minutes d'attente ne le sont pas.
     */
    public function test_service_indisponible_bloque_plutot_que_de_laisser_passer(): void
    {
        $v = $this->verdict($this->faitsAirtel(null));

        $this->assertFalse($v['ok']);
        $this->assertStringContainsString('indisponible', $v['message']);
    }

    /**
     * Moov est REFUSÉ comme numéro de retrait : nous ne savons pas y envoyer
     * d'argent. Il passait auparavant, au motif qu'il ne propose aucun KYC.
     *
     * Le message ne doit pas accuser le numéro — le compte Moov est peut-être
     * parfaitement actif. C'est nous qui ne savons pas le payer.
     */
    public function test_moov_est_refuse_faute_de_decaissement(): void
    {
        $v = $this->verdict([
            'operateur' => 'moov', 'pays' => 'GA',
            'payoutOk'  => false, 'kycOk' => null, 'titulaire' => null,
        ]);

        $this->assertFalse($v['ok']);
        $this->assertNull($v['titulaire']);
        $this->assertStringContainsString('Moov', $v['message']);
        $this->assertStringContainsString('Airtel Money', $v['message']);
    }

    /**
     * Un compte Moov parfaitement vérifié reste refusé : la capacité à
     * décaisser se juge AVANT le KYC, parce qu'elle le rend sans objet.
     */
    public function test_un_compte_moov_meme_verifie_reste_refuse(): void
    {
        $v = $this->verdict([
            'operateur' => 'moov', 'pays' => 'GA',
            'payoutOk'  => false, 'kycOk' => true, 'titulaire' => 'Daniel DOVIAKON',
        ]);

        $this->assertFalse($v['ok']);
        $this->assertSame(
            VerificationNumeroRetrait::REFUS_PAYOUT,
            VerificationNumeroRetrait::motifRefus([
                'operateur' => 'moov', 'payoutOk' => false, 'kycOk' => true,
            ]),
        );
    }

    /**
     * RÉGRESSION — l'oubli doit fermer la porte.
     *
     * Un appelant qui construit des faits sans `payoutOk` ne doit pas obtenir
     * un passe-droit. C'est la leçon de `CapacitesOperateur` : une exigence
     * oubliée vaut « non ».
     */
    public function test_des_faits_sans_capacite_de_decaissement_sont_refuses(): void
    {
        $v = $this->verdict(['operateur' => 'airtel', 'kycOk' => true, 'titulaire' => 'Daniel DOVIAKON']);

        $this->assertFalse($v['ok'], "L'absence de payoutOk doit refuser, pas laisser passer.");
    }

    /**
     * Airtel déclaré incapable de décaisser : c'est notre configuration qui est
     * incomplète, pas le numéro. Le message ne doit donc PAS envoyer
     * l'utilisateur saisir « un numéro Airtel » alors qu'il vient d'en saisir
     * un — ce serait absurde et il corrigerait un numéro juste.
     */
    public function test_airtel_sans_capacite_est_traite_comme_une_indisponibilite(): void
    {
        $motif = VerificationNumeroRetrait::motifRefus([
            'operateur' => 'airtel', 'payoutOk' => false, 'kycOk' => true,
        ]);

        $this->assertSame(VerificationNumeroRetrait::REFUS_VERIFICATION, $motif);

        $v = $this->verdict([
            'operateur' => 'airtel', 'pays' => 'GA',
            'payoutOk'  => false, 'kycOk' => true, 'titulaire' => null,
        ]);
        $this->assertFalse($v['ok']);
        $this->assertStringContainsString('indisponible', $v['message']);
        $this->assertStringNotContainsString('Indique un numéro Airtel Money', $v['message']);
    }

    public function test_operateur_inconnu_est_refuse(): void
    {
        $v = $this->verdict([
            'operateur' => 'inconnu', 'pays' => null,
            'payoutOk'  => false, 'kycOk' => null, 'titulaire' => null,
        ]);

        $this->assertFalse($v['ok']);
        $this->assertStringContainsString('non reconnu', $v['message']);
    }

    // ── accepte() : la question unique ───────────────────────────────────────

    public function test_accepte_exige_les_deux_conditions(): void
    {
        $cas = [
            'decaissement + verifie'        => [['payoutOk' => true,  'kycOk' => true],  true],
            'decaissement, pas verifie'     => [['payoutOk' => true,  'kycOk' => false], false],
            'decaissement, verif indispo'   => [['payoutOk' => true,  'kycOk' => null],  false],
            'verifie mais sans decaissement'=> [['payoutOk' => false, 'kycOk' => true],  false],
            'ni l un ni l autre'            => [['payoutOk' => false, 'kycOk' => false], false],
            'faits vides'                   => [[], false],
        ];

        foreach ($cas as $nom => [$faits, $attendu]) {
            $this->assertSame(
                $attendu,
                VerificationNumeroRetrait::accepte($faits),
                "Cas « {$nom} »",
            );
        }
    }

    // ── Composition du nom ───────────────────────────────────────────────────

    public function test_titulaire_assemble_prenom_et_nom(): void
    {
        $this->assertSame(
            'Daniel DOVIAKON',
            VerificationNumeroRetrait::composerTitulaire(['prenom' => 'Daniel', 'nom' => 'DOVIAKON']),
        );
    }

    /** Airtel laisse parfois l'un des deux champs vide : on ne veut pas d'espace parasite. */
    public function test_titulaire_tolere_un_champ_manquant(): void
    {
        $this->assertSame(
            'DOVIAKON',
            VerificationNumeroRetrait::composerTitulaire(['prenom' => '  ', 'nom' => 'DOVIAKON']),
        );
        $this->assertSame(
            'Daniel',
            VerificationNumeroRetrait::composerTitulaire(['prenom' => 'Daniel']),
        );
    }

    /**
     * Deux champs vides donnent null, jamais la chaîne vide : un libellé vide
     * sous le numéro laisserait croire à une vérification faite alors qu'elle
     * n'aurait rien appris.
     */
    public function test_titulaire_vide_vaut_null(): void
    {
        $this->assertNull(VerificationNumeroRetrait::composerTitulaire([]));
        $this->assertNull(VerificationNumeroRetrait::composerTitulaire(['prenom' => '', 'nom' => '   ']));
    }
}
