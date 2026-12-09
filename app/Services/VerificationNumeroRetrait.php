<?php

namespace App\Services;

/**
 * Définit ce qu'est un numéro de retrait acceptable — pour TOUS les canaux.
 *
 * Il existait auparavant autant de réponses que de canaux : l'application
 * vérifiait le compte Mobile Money, le web aussi, et le bot WhatsApp pas du
 * tout — il se contentait de valider le format. Or le numéro de retrait devient
 * immuable dès la création de la cagnotte (RÈGLE 3) : un numéro sans compte
 * Airtel Money actif s'y gravait définitivement, et le reversement échouait des
 * semaines plus tard, sans recours.
 *
 * Cette classe rend les FAITS ; la formulation des messages reste à chaque
 * canal, parce qu'un message WhatsApp et une réponse JSON ne se rédigent pas de
 * la même façon. Seule exception assumée : {@see pourWhatsApp()}, qui fournit la
 * formulation commune aux deux chemins WhatsApp (texte et Flow), afin qu'un
 * refus ne soit pas dit de deux manières différentes selon le parcours.
 */
class VerificationNumeroRetrait
{
    /**
     * Établit l'opérateur, sa capacité à décaisser, l'état du compte Mobile
     * Money et le titulaire.
     *
     * @param  string $numero     +241XXXXXXXX ou 0XXXXXXXX.
     * @param  string $projectId  Projet, pour la détection d'opérateur.
     *
     * @return array{operateur:string, pays:?string, payoutOk:bool, kycOk:?bool, titulaire:?string}
     *         `payoutOk` : l'opérateur sait-il envoyer de l'argent vers ce
     *         numéro ? Lu dans les capacités du couple opérateur/pays.
     *         `kycOk` : true vérifié · false pas de compte · null indisponible
     *         ou non applicable.
     */
    public function verifier(string $numero, string $projectId): array
    {
        $e164  = $this->versE164($numero);
        $local = '0' . substr($e164, 4);

        $detection = app(TondoConfigService::class)->detectOperateur($e164, $projectId);
        $operateur = strtolower((string) ($detection['operateur'] ?? 'inconnu')) ?: 'inconnu';
        $pays      = $detection['pays'] ?? null;

        // ── Sait-on seulement ENVOYER de l'argent vers ce numéro ? ───────────
        //
        // Question posée avant le KYC, parce qu'elle le rend sans objet : un
        // numéro dont l'opérateur ne sait pas décaisser ne peut pas être un
        // numéro de retrait, même avec un compte parfaitement vérifié. La
        // collecte deviendrait inencaissable, et le numéro est immuable dès
        // qu'elle est active (RÈGLE 3) — donc irrattrapable.
        //
        // La réponse est directe : Airtel est le SEUL opérateur pour lequel
        // nous disposions d'une API de décaissement. Moov n'en a pas — d'où le
        // refus, qui n'est pas un jugement sur le compte du destinataire mais
        // un aveu sur nos moyens.
        //
        // ⚠️ Sur la branche `develop`, cette même question passe par le
        // registre des capacités (`App\Services\CapacitesOperateur`), qui
        // permet de basculer un opérateur depuis la configuration sans toucher
        // au code. Ce registre est du travail d'octobre, délibérément absent de
        // cette branche destinée à la production. La règle produit est
        // IDENTIQUE ; seul le mécanisme diffère. Le jour où le registre arrive
        // en production, remplacer cette ligne par l'appel aux capacités.
        //
        // `detectOperateur()` ne retient que les lignes de configuration
        // ACTIVES : un opérateur éteint au dashboard ressort donc « inconnu »
        // et tombe du bon côté sans contrôle supplémentaire.
        $payoutOk = $operateur === self::OPERATEUR_DECAISSEUR;

        if ($operateur !== 'airtel') {
            // Moov ne propose pas de KYC, et un opérateur inconnu n'a rien à
            // interroger : dans les deux cas on ne sait pas, on ne prétend pas.
            return [
                'operateur' => $operateur,
                'pays'      => $pays,
                'payoutOk'  => $payoutOk,
                'kycOk'     => null,
                'titulaire' => null,
            ];
        }

        // Format local : c'est sous cette forme que l'inscription et
        // l'application mettent le KYC en cache pour 24 h. Interroger en E.164
        // manquerait le cache et rappellerait l'API pour rien.
        $kyc = app(PaynalaPaymentService::class)->checkKycData($local);

        if ($kyc === null) {
            return ['operateur' => 'airtel', 'pays' => $pays, 'payoutOk' => $payoutOk, 'kycOk' => null, 'titulaire' => null];
        }

        if (($kyc['ok'] ?? false) !== true) {
            return ['operateur' => 'airtel', 'pays' => $pays, 'payoutOk' => $payoutOk, 'kycOk' => false, 'titulaire' => null];
        }

        return [
            'operateur' => 'airtel',
            'pays'      => $pays,
            'payoutOk'  => $payoutOk,
            'kycOk'     => true,
            'titulaire' => self::composerTitulaire($kyc),
        ];
    }

    /**
     * Traduit les faits en verdict et message pour les parcours WhatsApp.
     *
     * @return array{ok:bool, titulaire:?string, message:string}
     *         `ok` à false : la création doit s'arrêter ; `message` est destiné
     *         à être renvoyé tel quel à l'utilisateur.
     */
    public function pourWhatsApp(string $numero, string $projectId): array
    {
        return self::verdictWhatsApp($this->verifier($numero, $projectId));
    }

    /**
     * Le seul opérateur vers lequel nous savons décaisser aujourd'hui.
     *
     * Sert UNIQUEMENT à formuler les messages et à distinguer « ton numéro est
     * chez un opérateur qu'on ne sait pas payer » de « notre configuration est
     * incomplète ». La DÉCISION, elle, se lit toujours dans la capacité
     * `payout` du couple opérateur/pays — jamais dans cette constante.
     */
    public const OPERATEUR_DECAISSEUR = 'airtel';

    /** Motifs de refus, dans l'ordre où ils sont évalués. */
    public const REFUS_PAYOUT = 'payout_indisponible';
    public const REFUS_OPERATEUR = 'operateur_inconnu';
    public const REFUS_VERIFICATION = 'verification_indisponible';
    public const REFUS_SANS_COMPTE = 'sans_compte';

    /**
     * Ce numéro peut-il devenir numéro de retrait ? **La question unique.**
     *
     * Deux conditions, toutes deux nécessaires :
     *
     *  1. **L'opérateur sait décaisser** (`payoutOk`). Sans cela, la collecte
     *     serait inencaissable — et comme le numéro est immuable dès qu'elle
     *     est active (RÈGLE 3), irrattrapable. C'est le cas de Moov : nous
     *     n'avons pas d'API de décaissement chez lui (décision de Daniel,
     *     2026-12-07). La condition se lit dans les capacités du couple
     *     opérateur/pays, jamais dans une liste d'opérateurs écrite en dur.
     *
     *  2. **Le compte est vérifié** (`kycOk === true`). Un numéro sans compte
     *     actif ne recevrait rien.
     *
     * Toute clé absente vaut « non » : une exigence oubliée ne doit pas ouvrir
     * la porte.
     *
     * @param  array{operateur?:string, payoutOk?:bool, kycOk?:?bool} $faits
     */
    public static function accepte(array $faits): bool
    {
        return ($faits['payoutOk'] ?? false) === true
            && ($faits['kycOk'] ?? null) === true;
    }

    /**
     * Pourquoi c'est refusé, en un mot-clé neutre — à charge de chaque canal
     * de le formuler. Null si le numéro est acceptable.
     *
     * @param  array{operateur?:string, payoutOk?:bool, kycOk?:?bool} $faits
     */
    public static function motifRefus(array $faits): ?string
    {
        // L'incapacité à décaisser passe AVANT tout le reste : elle rend le
        // KYC sans objet. Un compte Moov parfaitement actif reste inutilisable
        // comme destination.
        if (($faits['payoutOk'] ?? false) !== true) {
            $operateur = $faits['operateur'] ?? 'inconnu';

            // Aucun opérateur reconnu : c'est le numéro qu'il faut corriger.
            if ($operateur === 'inconnu' || $operateur === '') {
                return self::REFUS_OPERATEUR;
            }

            // Opérateur reconnu ET capable de KYC, mais déclaré incapable de
            // décaisser : c'est une configuration incomplète de notre côté, pas
            // une faute de l'utilisateur. Lui répondre « indiquez un numéro
            // Airtel » alors qu'il en a saisi un serait absurde — et l'enverrait
            // corriger un numéro parfaitement bon. On le traite donc comme une
            // indisponibilité, qui est réessayable.
            if ($operateur === self::OPERATEUR_DECAISSEUR) {
                return self::REFUS_VERIFICATION;
            }

            return self::REFUS_PAYOUT;
        }

        return match ($faits['kycOk'] ?? null) {
            true    => null,
            false   => self::REFUS_SANS_COMPTE,
            default => self::REFUS_VERIFICATION,
        };
    }

    /**
     * Traduit des faits déjà établis en verdict WhatsApp — sans aucun appel
     * réseau ni accès base, afin d'être éprouvée directement par les tests.
     *
     * @param  array{operateur:string, payoutOk?:bool, kycOk:?bool, titulaire:?string} $faits
     * @return array{ok:bool, titulaire:?string, message:string}
     */
    public static function verdictWhatsApp(array $faits): array
    {
        $motif = self::motifRefus($faits);

        // Un SEUL aiguillage, sur le motif. La version précédente enchaînait
        // des `if` sur `payoutOk` puis sur `kycOk`, et un chemin échappait à
        // tous : opérateur capable de KYC mais déclaré incapable de décaisser,
        // avec un compte vérifié, retombait sur « ok ». Le refus de
        // décaissement était purement et simplement contourné. Dériver le
        // message du motif, et lui seul, rend cette retombée impossible.
        if ($motif === null) {
            return ['ok' => true, 'titulaire' => $faits['titulaire'] ?? null, 'message' => ''];
        }

        return [
            'ok'        => false,
            // Aucun titulaire n'accompagne un refus : un nom affiché sous un
            // numéro refusé inviterait à insister.
            'titulaire' => null,
            'message'   => match ($motif) {
                // Le compte existe peut-être très bien : ce n'est pas ce qu'on
                // lui reproche. On le dit, pour que l'utilisateur ne s'épuise
                // pas à revérifier un numéro qui marche.
                self::REFUS_PAYOUT => sprintf(
                    "⚠️ Nous ne pouvons pas encore envoyer d'argent vers un numéro %s.\n"
                    . "Indique un numéro Airtel Money : c'est sur lui que la collecte sera reversée, "
                    . 'et ce numéro ne sera plus modifiable après la création.',
                    ucfirst((string) ($faits['operateur'] ?? '')),
                ),

                self::REFUS_OPERATEUR => "⚠️ Opérateur non reconnu pour ce numéro.\n"
                    . 'Indique un numéro Airtel Money.',

                self::REFUS_SANS_COMPTE => "⚠️ Ce numéro n'a pas de compte Airtel Money actif.\n"
                    . 'Le transfert ne pourrait pas aboutir, et ce numéro ne sera '
                    . "plus modifiable après la création.\n\nIndique un autre numéro.",

                // Service injoignable, ou notre configuration incomplète. On
                // bloque plutôt que de laisser passer : un numéro gravé sans
                // vérification est irrattrapable, quelques minutes d'attente ne
                // le sont pas.
                default => "⏳ Vérification indisponible pour l'instant.\n"
                    . 'Réessaie dans quelques minutes.',
            },
        ];
    }

    /**
     * Compose le nom affichable du titulaire.
     *
     * Airtel renvoie prénom et nom séparément, et l'un des deux est parfois
     * vide. On renvoie null plutôt qu'une chaîne vide : un libellé vide sous le
     * numéro laisserait croire à une vérification qui n'aurait rien appris.
     *
     * @param  array<string, mixed> $kyc
     */
    public static function composerTitulaire(array $kyc): ?string
    {
        $nom = trim(
            trim((string) ($kyc['prenom'] ?? '')) . ' ' . trim((string) ($kyc['nom'] ?? ''))
        );

        return $nom === '' ? null : $nom;
    }

    /** Ramène un numéro gabonais au format E.164, quel que soit celui d'entrée. */
    private function versE164(string $numero): string
    {
        $chiffres = preg_replace('/\D/', '', $numero) ?? '';

        if (str_starts_with($chiffres, '241')) {
            return '+' . $chiffres;
        }

        return '+241' . ltrim($chiffres, '0');
    }
}
