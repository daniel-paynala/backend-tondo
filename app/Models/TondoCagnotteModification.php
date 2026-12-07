<?php

namespace App\Models;

use App\Models\Concerns\HasProjectTable;
use App\Models\Concerns\UuidPrimary;
use Illuminate\Database\Eloquent\Model;

/**
 * Une modification de paramètre de cagnotte qui attend son délai.
 *
 * Validée par OTP au moment de la demande, elle ne s'applique qu'à
 * `effectif_le`. Entre les deux, l'organisateur peut revenir en arrière — et
 * le retrait AUTOMATIQUE de la collecte est suspendu, pour qu'aucun mouvement
 * irréversible ne parte pendant que l'annulation est encore ouverte.
 *
 * Un seul champ est ouvert pour l'instant (`numero_retrait`), contraint par un
 * CHECK en base : élargir est un geste conscient, pas un effet de bord.
 *
 * @property string  $id
 * @property string  $project_id        Isolation multi-tenant.
 * @property string  $cagnotte_id       La collecte dont un paramètre change.
 * @property string  $demande_par       Qui a signé la demande.
 * @property string  $champ             'numero_retrait'
 * @property string  $valeur            Valeur demandée (E.164 pour un numéro).
 * @property ?string $valeur_precedente Ce qu'elle remplace, pour le dossier.
 * @property string  $statut            'en_attente' | 'appliquee' | 'annulee'
 * @property ?string $canal             'app' | 'web' | 'whatsapp'
 */
class TondoCagnotteModification extends Model
{
    use UuidPrimary;
    use HasProjectTable;

    /** Modifications de paramètres de cagnotte en attente de leur délai. */
    protected string $tableSuffix = 'cagnotte_modifications';

    /** Toutes les colonnes sont mass-assignables sauf la PK. */
    protected $guarded = ['id'];

    protected $casts = [
        'effectif_le'   => 'datetime',
        'statut_le'     => 'datetime',
        'date_creation' => 'datetime',
    ];

    /** Le seul paramètre modifiable pour le moment. */
    public const CHAMP_NUMERO_RETRAIT = 'numero_retrait';

    /** La demande court : rien n'est appliqué, l'annulation est ouverte,
     *  et le retrait automatique de la collecte est suspendu. */
    public const STATUT_EN_ATTENTE = 'en_attente';

    /** Le délai est écoulé et la valeur a été écrite sur la collecte. */
    public const STATUT_APPLIQUEE = 'appliquee';

    /** L'organisateur a renoncé avant l'échéance. */
    public const STATUT_ANNULEE = 'annulee';
}
