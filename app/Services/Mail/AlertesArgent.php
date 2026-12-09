<?php

namespace App\Services\Mail;

use Illuminate\Support\Facades\Log;

/**
 * Les alertes qui portent sur de l'argent bloqué.
 *
 * ── Pourquoi ce service existe ──────────────────────────────────────────────
 *
 * Ces trois alertes partaient par la façade `Mail` de Laravel. Or la
 * production a `MAIL_MAILER=log` : elles étaient **écrites dans
 * `storage/logs/laravel.log` au lieu d'être envoyées**. Vérifié sur place le
 * 2026-12-09 : 22 courriels avalés entre le 2026-06-03 et le 2026-08-31, aux
 * objets « [TONDO ALERTE] Échec disbursement » et « [TONDO] Retrait
 * suspendu ». Personne ne les a reçus.
 *
 * Le plus mauvais rapport possible : les seuls usages de `Mail::` dans tout le
 * code étaient précisément les alertes d'argent bloqué, et c'étaient les seules
 * à ne pas arriver. Tout le reste — sonde de santé, rapport d'activité,
 * invitations — passe par {@see MailgunSender}, en HTTP direct, qui ignore
 * `MAIL_MAILER` et fonctionne depuis toujours.
 *
 * Le remède n'est donc pas de réparer le transport de Laravel : `MAIL_MAILER=
 * mailgun` ne marcherait pas, `symfony/mailgun-mailer` n'est pas installé et
 * `config/mail.php` ne déclare aucun mailer `mailgun`. Le remède est d'emprunter
 * le chemin qui marche.
 *
 * ── Ce que le service garantit ──────────────────────────────────────────────
 *
 *  - Les administrateurs reçoivent via {@see AdminNotifier}, donc leurs
 *    préférences (`notif_prefs`, catégorie « problemes ») sont respectées et
 *    le garde-fou hors production s'applique.
 *  - Le gérant d'une tontine reste destinataire de l'alerte qui le concerne :
 *    c'est lui qui doit relancer ses participants. `AdminNotifier` n'écrit
 *    qu'aux admins, donc cet envoi passe en direct — avec LE MÊME garde-fou
 *    hors production, recopié ici volontairement (voir `envoyerAuGerant()`).
 *  - Aucun appelant ne cherche plus la liste des destinataires lui-même : les
 *    trois sites le faisaient chacun à sa façon.
 */
class AlertesArgent
{
    /** Catégorie de préférence : ces alertes sont des problèmes d'exploitation. */
    private const CATEGORIE = 'problemes';

    public function __construct(
        private readonly AdminNotifier $admins,
        private readonly MailgunSender $sender,
    ) {}

    /**
     * Un décaissement a échoué APRÈS que le solde a été débité.
     *
     * Le cas le plus grave du produit : l'argent est sorti du compteur de la
     * collecte sans que le transfert opérateur soit confirmé. Rien ne doit être
     * corrigé automatiquement — d'où une alerte humaine, et un message qui dit
     * quoi vérifier avant quoi.
     *
     * @return int Nombre de courriels acceptés par Mailgun.
     */
    public function decaissementEchoue(
        string $projectId,
        string $cagnotteReference,
        string $payoutId,
        string $transId,
        int    $montant,
        string $numeroBeneficiaire,
        string $idempotencyKey,
        string $errorMessage,
    ): int {
        // Les noms de tables viennent du helper, PAS en dur.
        //
        // L'ancien gabarit écrivait « tondo_payout » et « tondo_cagnottes » :
        // le préfixe de la RECETTE. En production, un administrateur qui
        // suivait ces instructions à la lettre interrogeait des tables
        // inexistantes — une consigne de réparation fausse, dans le message
        // même qui demande de réparer à la main.
        $tPayout    = project_table('payout');
        $tCagnottes = project_table('cagnottes');

        $montantFmt = number_format($montant, 0, ',', ' ');
        $corps = <<<HTML
        <p>Un transfert <strong>Paynala</strong> a échoué <strong>après</strong> que le solde de la
        collecte a été débité. Les fonds sont réservés, mais le transfert opérateur n'est pas confirmé.</p>

        <p style="color:#A04434;"><strong>Ne rien corriger automatiquement.</strong> Vérifiez d'abord
        chez Paynala si la transaction a été traitée.</p>

        <h3 style="margin:18px 0 6px;font-size:15px;">Détails</h3>
        <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="font-size:14px;">
          <tr><td style="padding:2px 0;width:170px;">Payout&nbsp;ID</td><td><code>{$payoutId}</code></td></tr>
          <tr><td style="padding:2px 0;">Trans&nbsp;ID</td><td><code>{$transId}</code></td></tr>
          <tr><td style="padding:2px 0;">Collecte</td><td><strong>{$cagnotteReference}</strong></td></tr>
          <tr><td style="padding:2px 0;">Montant</td><td><strong>{$montantFmt} FCFA</strong></td></tr>
          <tr><td style="padding:2px 0;">Bénéficiaire</td><td>{$numeroBeneficiaire}</td></tr>
          <tr><td style="padding:2px 0;">Clé d'idempotence</td><td><code>{$idempotencyKey}</code></td></tr>
        </table>

        <h3 style="margin:18px 0 6px;font-size:15px;">Erreur rendue par Paynala</h3>
        <p style="font-family:monospace;font-size:13px;">{$errorMessage}</p>

        <h3 style="margin:18px 0 6px;font-size:15px;">Ce qu'il faut faire</h3>
        <ol style="font-size:14px;padding-left:20px;">
          <li>Vérifier chez Paynala si <code>{$idempotencyKey}</code> a été exécutée.</li>
          <li><strong>Si oui</strong> (l'argent est parti) :
              <code>UPDATE {$tPayout} SET statut='succes' WHERE id='{$payoutId}'</code></li>
          <li><strong>Si non</strong> (rien n'est parti) : remettre le solde —
              <code>UPDATE {$tCagnottes} SET montant_collecte = montant_collecte + {$montant} WHERE reference = '{$cagnotteReference}'</code>
              puis <code>UPDATE {$tPayout} SET statut='echec' WHERE id='{$payoutId}'</code></li>
        </ol>
        HTML;

        return $this->admins->notifier(
            projectId: $projectId,
            categorie: self::CATEGORIE,
            subject:   '[TONJI ALERTE] Échec de décaissement — intervention manuelle requise',
            titre:     'Échec de décaissement',
            corpsHtml: $corps,
            ctaLabel:  'Ouvrir la réconciliation',
            ctaUrl:    $this->lienReconciliation(),
        );
    }

    /**
     * Le retrait d'une tontine est suspendu : tous n'ont pas cotisé.
     *
     * Deux publics, un seul message. Les administrateurs pour la surveillance,
     * et le GÉRANT parce que c'est lui qui peut agir — relancer ses
     * participants. Perdre le gérant en chemin viderait l'alerte de son sens :
     * l'administrateur, lui, n'a personne à relancer.
     *
     * @param  list<array{prenom?: string, nom?: string, numero_masque?: string}> $nonPayes
     * @return int Nombre de courriels acceptés par Mailgun, gérant compris.
     */
    public function retraitTontineImpossible(
        string  $projectId,
        string  $cagnotteReference,
        string  $cagnotteTitre,
        int     $cycle,
        int     $nombrePayes,
        int     $nombreTotal,
        array   $nonPayes,
        string  $dateRetrait,
        ?string $emailGerant = null,
    ): int {
        $liste = '';
        foreach ($nonPayes as $p) {
            $nom = trim(($p['prenom'] ?? '').' '.($p['nom'] ?? ''));
            $liste .= '<li>'.e($nom !== '' ? $nom : 'participant').
                ' <span style="color:#4A5568;">('.e((string) ($p['numero_masque'] ?? '—')).')</span></li>';
        }
        if ($liste === '') {
            $liste = '<li style="color:#4A5568;">liste indisponible</li>';
        }

        $titreSafe = e($cagnotteTitre);
        $corps = <<<HTML
        <p>Le retrait automatique du <strong>{$dateRetrait}</strong> pour la tontine
        « {$titreSafe} » (réf. <strong>{$cagnotteReference}</strong>) a été <strong>suspendu</strong>.</p>

        <p style="font-size:14px;">Cycle concerné : <strong>{$cycle}</strong> ·
        Cotisations reçues : <strong>{$nombrePayes} / {$nombreTotal}</strong></p>

        <h3 style="margin:18px 0 6px;font-size:15px;">Participants qui n'ont pas encore cotisé</h3>
        <ul style="font-size:14px;padding-left:20px;">{$liste}</ul>

        <h3 style="margin:18px 0 6px;font-size:15px;">Ce qu'il faut faire</h3>
        <ol style="font-size:14px;padding-left:20px;">
          <li>Relancer les participants en retard.</li>
          <li>Une fois tous cotisés, le retrait partira à la prochaine échéance.</li>
          <li>Pour débloquer à la main, passer par le back-office.</li>
        </ol>
        HTML;

        $sujet = '[TONJI] Retrait de tontine suspendu — cotisations incomplètes';
        $titre = 'Retrait suspendu';

        $envoyes = $this->admins->notifier(
            projectId: $projectId,
            categorie: self::CATEGORIE,
            subject:   $sujet,
            titre:     $titre,
            corpsHtml: $corps,
        );

        return $envoyes + $this->envoyerAuGerant($emailGerant, $sujet, $titre, $corps);
    }

    /**
     * Le même message au gérant, hors du circuit des administrateurs.
     *
     * ⚠️ Le garde-fou hors production est RECOPIÉ ici, et ce n'est pas un
     * oubli de factorisation. {@see AdminNotifier::notifier()} porte le sien
     * parce qu'il est le seul passage des alertes admin ; cet envoi-ci ne passe
     * pas par lui. Et {@see MailgunSender} ne détourne les adresses que si
     * `MAIL_DESTINATAIRE_FORCE` est renseigné — « vide » signifie « aucun
     * détournement ». Sans ce contrôle, un essai de recette écrirait donc à un
     * vrai gérant, puisque la base de recette contient des copies de fiches
     * réelles.
     */
    private function envoyerAuGerant(?string $email, string $sujet, string $titre, string $corps): int
    {
        if ($email === null || trim($email) === '') {
            return 0;
        }

        if (! app()->environment('production')
            && ! config('services.admin_alertes.hors_prod', false)) {
            Log::info('Alerte gérant retenue hors production', ['sujet' => $sujet]);

            return 0;
        }

        return $this->sender->envoyer($email, $sujet, EmailLayout::render($titre, $corps, null, null, $sujet))
            ? 1
            : 0;
    }

    /**
     * Lien vers l'écran de réconciliation, ou null si le dashboard n'est pas
     * configuré.
     *
     * Null plutôt qu'une URL fabriquée : {@see EmailLayout::render()} omet
     * alors le bouton. Un bouton qui mène ailleurs qu'au dashboard est pire que
     * pas de bouton — c'est la raison pour laquelle le défaut
     * `services.admin_dashboard_url` a été retiré de la configuration.
     */
    private function lienReconciliation(): ?string
    {
        $base = trim((string) config('services.admin_dashboard_url'));

        return $base === '' ? null : rtrim($base, '/').'/reconciliation';
    }
}
