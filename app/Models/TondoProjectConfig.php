<?php

namespace App\Models;

use App\Models\Concerns\HasProjectTable;
use App\Models\Concerns\UuidPrimary;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Configuration par opérateur/pays d'un projet Tondo (multi-tenant).
 *
 * Chaque ligne correspond à une combinaison (project_id, operateur, pays) et
 * définit les paramètres financiers utilisés par AirtelFeesCalculator :
 *  – commission Paynala (taux flottant, ex : 0.02 pour 2%).
 *  – tranches de frais opérateur (tableau JSON).
 *  – plafonds techniques par envoi et par jour.
 *  – préfixes valides pour la détection automatique de l'opérateur.
 *
 * Cette table est chargée au démarrage et mise en cache en mémoire pour
 * éviter une lecture par requête (voir AppServiceProvider ou le service
 * qui instancie AirtelFeesCalculator).
 *
 * @property string  $id
 * @property string  $project_id          Isolation multi-tenant.
 * @property string  $operateur           Ex : 'airtel', 'moov'.
 * @property string  $pays                Code ISO 2 (ex : 'GA' pour Gabon).
 * @property ?string $indicatif           Indicatif téléphonique sans '+' (ex : '241').
 * @property float   $commission_paynala  Taux de commission (ex : 0.02 = 2%).
 * @property float   $frais_marchand      Taux sur un paiement marchand (0.03 = 3 %).
 * @property int     $plafond_par_envoi   Montant max par transaction (FCFA).
 * @property int     $plafond_journalier  Montant max cumulé par jour (FCFA).
 * @property array   $tranches            Tableau JSON des tranches de frais opérateur.
 * @property ?array  $prefixes            Préfixes locaux valides (ex : ['077','078']).
 * @property bool    $actif               Opérateur activé pour ce projet ?
 * @property ?string $logo               Data URI de l'icône opérateur (webp/base64).
 */
class TondoProjectConfig extends Model
{
    /** Aucun verrou — l'état par défaut, et le repli quand la colonne est vide. */
    public const VERROUS_OUVERTS = [
        'particulier' => ['transfert' => false, 'marchand' => false],
        'association' => ['transfert' => false, 'marchand' => false],
    ];

    /**
     * Verrou global des COTISATIONS, par type de compte.
     *
     * Clé distincte de `sorties_bloquees` et non une troisième action dedans :
     * une cotisation est une entrée d'argent, pas une sortie. Les ranger
     * ensemble aurait demandé de migrer la configuration déjà stockée pour un
     * gain de nommage — on garde les données en place.
     *
     * Forme plus simple que les sorties : il n'y a qu'une action à verrouiller,
     * donc un booléen par type de compte suffit.
     */
    /** Collectes actives par organisateur, à défaut de réglage en base. */
    public const MAX_CAGNOTTES_ACTIVES = 5;

    public const COLLECTES_OUVERTES = [
        'particulier' => false,
        'association' => false,
    ];

    use UuidPrimary;
    use HasProjectTable;

    /** Table de configuration par opérateur/pays (une ligne = un opérateur actif). */
    protected string $tableSuffix = 'project_config';

    /** Toutes les colonnes sont mass-assignables sauf la PK. */
    protected $guarded = ['id'];

    protected $casts = [
        'commission_paynala' => 'float',
        'frais_marchand'     => 'float',
        'plafond_par_envoi'  => 'integer',
        'plafond_journalier' => 'integer',
        'plafond_cagnotte_particulier' => 'integer',
        'plafond_cagnotte_association' => 'integer',
        'frais_retrait'                => 'array',
        'plafond_frais_retrait'        => 'integer',
        'franchise_retrait'            => 'integer',
        'sorties_bloquees'             => 'array',
        'cotisations_bloquees'         => 'array',
        // Drapeau du dispositif de modification encadrée. Casté explicitement :
        // Postgres rend un booléen, SQLite (suite de tests) rend 0/1, et
        // « 0 » est vrai en PHP si on ne le dit pas.
        'modification_cagnotte_controlee'    => 'boolean',
        'modification_cagnotte_delai_heures' => 'integer',
        // Registre des capacités de l'intégration (voir CapacitesOperateur).
        'capacites'                    => 'array',
        'tranches'           => 'array',   // Tranches de frais opérateur (JSON array).
        'prefixes'           => 'array',   // Préfixes locaux valides (JSON array).
        'actif'              => 'boolean',
    ];

    /**
     * Convertit la ligne DB en tableau compatible AirtelFeesCalculator.
     *
     * Le calculateur de frais attend un tableau associatif normalisé ;
     * cette méthode garantit les valeurs par défaut pour les champs optionnels.
     *
     * @return array<string, mixed>
     */
    public function toConfigArray(): array
    {
        return [
            'operateur'          => $this->operateur,
            'pays'               => $this->pays,
            'indicatif'          => $this->indicatif,
            'prefixes'           => $this->prefixes ?? [],    // Tableau vide si non défini.
            'actif'              => (bool) ($this->actif ?? true),
            'commission_paynala' => $this->commission_paynala,
            // Taux du paiement marchand. Zéro = aucun prélèvement, et le
            // texte des conditions le dira de lui-même.
            'frais_marchand'     => (float) ($this->frais_marchand ?? 0.0),
            // Verrous des sorties d'argent, par type de compte.
            'sorties_bloquees'   => $this->sorties_bloquees ?? self::VERROUS_OUVERTS,
            'cotisations_bloquees' => $this->cotisations_bloquees ?? self::COLLECTES_OUVERTES,
            // Collectes actives par organisateur. Une limite qui ne se change
            // pas n'est pas une limite, c'est une impasse : elle vit donc en
            // base, et le code ne porte qu'un défaut.
            'max_cagnottes_actives' => (int) ($this->max_cagnottes_actives ?? self::MAX_CAGNOTTES_ACTIVES),
            // Durée de vie maximale d'une cagnotte ouverte, en jours. NULL est
            // une valeur à part entière : aucune limite. La convertir en 0
            // fermerait tout le parc le soir même.
            'duree_max_cagnotte_jours' => $this->duree_max_cagnotte_jours ?? null,
            // Modification encadrée des paramètres de cagnotte (OTP + délai +
            // retrait auto suspendu). NULL vaut « éteint » : tant que personne
            // n'a basculé le réglage, le numéro de retrait reste immuable comme
            // avant. Voir ModificationCagnotte.
            'modification_cagnotte_controlee' => (bool) ($this->modification_cagnotte_controlee ?? false),
            // Heures entre la demande validée par OTP et son effet. NULL = le
            // défaut du code (48), pas zéro : un délai nul supprimerait la
            // protection sans que le drapeau le dise.
            'modification_cagnotte_delai_heures' => $this->modification_cagnotte_delai_heures !== null
                ? (int) $this->modification_cagnotte_delai_heures
                : null,
            'plafond_par_envoi'  => $this->plafond_par_envoi,
            'plafond_journalier' => $this->plafond_journalier,
            'plafond_cagnotte_particulier' => (int) ($this->plafond_cagnotte_particulier ?? 2500000),
            'plafond_cagnotte_association' => (int) ($this->plafond_cagnotte_association ?? 10000000),
            'frais_retrait'      => $this->frais_retrait ?? [
                'cagnotte' => ['particulier' => 0, 'association' => 0],
                'tontine'  => ['particulier' => 0, 'association' => 0],
            ],
            // Plafond du prélèvement sur un reversement, et montant sous lequel
            // il est gratuit. Zéro veut dire « aucun plafond » et « aucune
            // franchise » — pas « prélèvement nul » : c'est la matrice
            // ci-dessus qui porte le taux.
            'plafond_frais_retrait' => (int) ($this->plafond_frais_retrait ?? 0),
            'franchise_retrait'     => (int) ($this->franchise_retrait ?? 0),
            'tranches'           => $this->tranches ?? [],    // Tableau vide si non défini.
            'logo'               => $this->logo,
        ];
    }

    /**
     * Insère ou met à jour la configuration d'un opérateur pour un projet.
     *
     * La clé de déduplication est (project_id, operateur, pays). Si la ligne
     * n'existe pas encore, un UUID est assigné manuellement (UuidPrimary ne
     * génère pas de valeur automatique au niveau Postgres).
     *
     * @param  string               $projectId  UUID du projet.
     * @param  string               $operateur  Identifiant de l'opérateur (ex : 'airtel').
     * @param  string               $pays       Code ISO 2 (ex : 'GA').
     * @param  array<string, mixed> $data       Paramètres financiers à enregistrer.
     * @return self                             La ligne insérée ou mise à jour.
     */
    public static function upsert(
        string $projectId,
        string $operateur,
        string $pays,
        array  $data,
    ): self {
        // Récupère la ligne existante ou crée une instance vide sans la sauvegarder.
        $row = self::firstOrNew([
            'project_id' => $projectId,
            'operateur'  => $operateur,
            'pays'       => $pays,
        ]);

        // Si c'est une nouvelle ligne (pas encore en DB), initialiser la PK et les clés.
        if (! $row->id) {
            $row->id         = (string) Str::uuid();
            $row->project_id = $projectId;
            $row->operateur  = $operateur;
            $row->pays       = $pays;
        }

        $row->commission_paynala = $data['commission_paynala'];
        $row->plafond_par_envoi  = $data['plafond_par_envoi'];
        $row->plafond_journalier = $data['plafond_journalier'];
        $row->tranches           = $data['tranches'] ?? [];
        $row->indicatif          = $data['indicatif'] ?? null;
        $row->prefixes           = $data['prefixes'] ?? null;

        // logo : data URI (data:image/webp;base64,…) ou null — on ne touche pas
        // au logo si la clé n'est pas présente dans $data (mise à jour partielle).
        if (array_key_exists('logo', $data)) {
            $row->logo = $data['logo'] ?: null;
        }

        // Capacités : même prudence que le logo — une clé absente laisse la
        // valeur en place, car tous les appelants n'envoient pas le registre.
        //
        // C'est ce qui manquait : le dashboard pouvait poster des capacités,
        // elles étaient validées, puis jetées ici. Tout opérateur créé depuis
        // l'écran naissait donc avec `capacites` à NULL — donc sans aucune
        // capacité, donc invisible pour l'application, sans qu'aucun réglage
        // ne permette d'y remédier.
        if (array_key_exists('capacites', $data)) {
            $row->capacites = $data['capacites'] ?: null;
        }

        $row->save();

        return $row;
    }
}
