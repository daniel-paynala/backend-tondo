<?php

namespace App\Console\Commands;

use App\Services\ModificationCagnotte;
use Illuminate\Console\Command;

/**
 * Applique les modifications de paramètres dont le délai est écoulé.
 *
 * Le pendant du délai posé par {@see ModificationCagnotte::demander()} : sans
 * ce passage, une demande validée par OTP resterait éternellement en attente,
 * et le retrait automatique de sa collecte resterait éternellement suspendu.
 * C'est l'inverse de l'effet voulu — la suspension doit durer le délai, pas
 * pour toujours.
 *
 * No-op instantané quand rien n'est échu : la commande peut donc tourner
 * souvent sans coûter, comme `tonji:verifier-paiements`.
 *
 * Volontairement SANS `--alerter` : rien ici ne justifie un courriel. Une
 * modification qui s'applique est le cours normal des choses.
 */
class AppliquerModificationsCommand extends Command
{
    protected $signature = 'tonji:appliquer-modifications';

    protected $description = 'Applique les modifications de paramètres de cagnotte dont le délai est écoulé';

    public function handle(ModificationCagnotte $modifications): int
    {
        $appliquees = $modifications->appliquerEchues();

        if ($appliquees === 0) {
            // Silencieux : la commande passe toutes les quinze minutes, et une
            // ligne « rien à faire » par passage noierait le journal.
            return self::SUCCESS;
        }

        $this->info("{$appliquees} modification(s) appliquée(s).");

        return self::SUCCESS;
    }
}
