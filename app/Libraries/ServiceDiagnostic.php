<?php

namespace App\Libraries;

use App\Models\CommuneModel;
use App\Models\CultureModel;
use App\Models\FactIndicateurAnnuelModel;
use App\Models\FactIndicateurModel;
use App\Models\ModeleModel;
use App\Models\TempsModel;
use InvalidArgumentException;
use RuntimeException;

/**
 * Le diagnostic d'une culture dans une commune, de bout en bout :
 *
 *   sélection ─► API Open-Meteo ─► séries (contrat v1.0) ─► module de calcul DATA (Python)
 *                     pôle DEV                                       │ indicateurs
 *   page de résultat ◄── relecture (étoile) ◄── fact_indicateur ◄────┘ (session du visiteur)
 *  
 * Partage des rôles (énoncé §4) : DEV produit les séries, DATA produit les faits.
 * Les séries brutes ne sont pas stockées ; seuls les indicateurs (les faits) le sont,
 * et uniquement pour la session du visiteur.
 */
class ServiceDiagnostic
{
    /** Valeur de dim_temps.type_periode qui désigne les périodes de référence (les autres sont des projections). */
    private const TYPE_REFERENCE = 'reference';
    private ClimateApi $api;
    private ModuleCalcul $calcul;

    public function __construct(?ClimateApi $api = null, ?ModuleCalcul $calcul = null)
    {
        $this->api    = $api ?? service('climateApi');
        $this->calcul = $calcul ?? new ModuleCalcul();
    }

    /**
     * @return array<string, mixed> les données de la page de résultat
     *
     * @throws InvalidArgumentException commune ou culture inconnue
     * @throws RuntimeException         API ou module de calcul indisponible, base non initialisée
     */
    public function executer(string $idSession, int $idCommune, int $idCulture): array
    {
        $commune = model(CommuneModel::class)->find($idCommune);
        $culture = model(CultureModel::class)->find($idCulture);
        if ($commune === null || $culture === null) {
            throw new InvalidArgumentException('Commune ou culture inconnue.');
        }

        $modele   = model(ModeleModel::class)->parCode(ClimateApi::MODELE_DEFAUT);
        $horizons = model(TempsModel::class)->horizons();
        if ($modele === null || count($horizons) < 2) {
            throw new RuntimeException('Base non initialisée : lancez « php spark db:seed ReferentielSeeder ».');
        }

        // 1-2 (DEV) : une série par horizon, au format du contrat d'interface
        $periodes = [];
        foreach ($horizons as $horizon) {
            $reponse    = $this->api->fetch(
                (float) $commune['latitude'],
                (float) $commune['longitude'],
                $horizon['annee_debut'] . '-01-01',
                $horizon['annee_fin'] . '-12-31',
                $modele['code']
            );
            $periodes[] = [
                'id_temps'    => (int) $horizon['id_temps'],
                'libelle'     => $horizon['libelle'],
                'annee_debut' => (int) $horizon['annee_debut'],
                'annee_fin'   => (int) $horizon['annee_fin'],
                'series'      => SeriesClimat::depuisApi($idCommune, $reponse),
            ];
        }

        // 3-4 (DATA) : moyenne de chaque indicateur par horizon
        $calcules = $this->calcul->calculer($culture, $periodes);

        // 5 : écriture des faits de CETTE session pour CETTE sélection
        //     (un indicateur non calculable, faute de seuil, ne produit aucun fait)
        $faits = [];
        foreach ($calcules as $code => $indicateur) {
            foreach ($indicateur['calculable'] ? $indicateur['periodes'] : [] as $idTemps => $periode) {
                $faits[] = ['id_temps' => (int) $idTemps, 'code_indicateur' => $code, 'valeur' => $periode['moyenne']];
            }
        }
        $table = model(FactIndicateurModel::class);
        $table->remplacer($idSession, $idCommune, $idCulture, $modele['id_modele'], $faits);

        // 5 bis : les mêmes indicateurs, année par année (fact_indicateur_annuel), pour MRI
        model(FactIndicateurAnnuelModel::class)->remplacer(
            $idSession,
            $idCommune,
            $idCulture,
            $modele['id_modele'],
            $this->valeursAnnuelles($calcules)
        );

        // 6 : relecture de la table de faits jointe à Dim_Temps (c'est elle qu'on affiche)
        $lus = $table->lire($idSession, $idCommune, $idCulture, $modele['id_modele']);
         // 7 (en plus, ERA5) : indicateurs des périodes de référence calculés sur les observations.
        //     Rien n'est affiché pour l'instant ; en cas d'échec, le diagnostic continue avec MRI seul.
        $this->enregistrerObservations($idSession, $commune, $culture, $horizons);

        return [
            'commune'     => $commune,
            'culture'     => $culture,
            'modele'      => $modele,
            'horizons'    => $horizons,
            'indicateurs' => $this->assembler($lus, $calcules, $culture),
        ];
    }

    /**
     * Met à plat les valeurs année par année de la réponse du module de calcul, au format
     * attendu par FactIndicateurAnnuelModel::remplacer(). Même règle que pour les moyennes :
     * un indicateur non calculable (seuil absent) ne produit aucune ligne.
     *
     * @param array<string, array<string, mixed>> $calcules réponse du module (periodes[id_temps] = {moyenne, annees})
     *
     * @return list<array{id_temps: int, code_indicateur: string, annee: int, valeur: float|int|null}>
     */
    private function valeursAnnuelles(array $calcules): array
    {
        $valeurs = [];
        foreach ($calcules as $code => $indicateur) {
            foreach ($indicateur['calculable'] ? $indicateur['periodes'] : [] as $idTemps => $periode) {
                foreach ($periode['annees'] ?? [] as $annee => $valeur) {
                    $valeurs[] = [
                        'id_temps'        => (int) $idTemps,
                        'code_indicateur' => $code,
                        'annee'           => (int) $annee,
                        'valeur'          => $valeur,
                    ];
                }
            }
        }

        return $valeurs;
    }

    /**
     * Calcule et enregistre les indicateurs des périodes de référence à partir des observations ERA5.
     * Toute erreur est écrite dans les logs et n'interrompt pas le diagnostic (MRI seul).
     *
     * @param array<string, mixed>       $commune  ligne de dim_commune
     * @param array<string, mixed>       $culture  ligne de dim_culture
     * @param list<array<string, mixed>> $horizons toutes les lignes de dim_temps
     */
    
    private function enregistrerObservations(string $idSession, array $commune, array $culture, array $horizons): void
    {
        $references = array_values(array_filter(
            $horizons,
            static fn (array $h) => $h['type_periode'] === self::TYPE_REFERENCE
        ));
        if ($references === []) {
            return; // aucune période de référence en base : rien à observer
        }

        try {
            // id d'ERA5 retrouvé par son code, jamais écrit en dur
            $modele = model(ModeleModel::class)->parCode(ClimateApi::MODELE_OBSERVATIONS);
            if ($modele === null) {
                throw new RuntimeException('modèle « ' . ClimateApi::MODELE_OBSERVATIONS . ' » absent de dim_modele (lancez le seeder).');
            }

            // UN SEUL appel, du 1er janvier de la 1re année au 31 décembre de la dernière
            $debut   = min(array_column($references, 'annee_debut')) . '-01-01';
            $fin     = max(array_column($references, 'annee_fin')) . '-12-31';
            $reponse = $this->api->fetchObservations(
                (float) $commune['latitude'],
                (float) $commune['longitude'],
                $debut,
                $fin
            );

            // Même traitement que MRI : une série au format du contrat par période de référence
            $periodes = [];
            foreach ($references as $horizon) {
                $morceau    = self::decouperParPeriode(
                    $reponse,
                    $horizon['annee_debut'] . '-01-01',
                    $horizon['annee_fin'] . '-12-31'
                );
                $periodes[] = [
                    'id_temps'    => (int) $horizon['id_temps'],
                    'libelle'     => $horizon['libelle'],
                    'annee_debut' => (int) $horizon['annee_debut'],
                    'annee_fin'   => (int) $horizon['annee_fin'],
                    'series'      => SeriesClimat::depuisApi((int) $commune['id_commune'], $morceau),
                ];
            }

            $calcules = $this->calcul->calculer($culture, $periodes);

            $faits = [];
            foreach ($calcules as $code => $indicateur) {
                foreach ($indicateur['calculable'] ? $indicateur['periodes'] : [] as $idTemps => $periode) {
                    $faits[] = ['id_temps' => (int) $idTemps, 'code_indicateur' => $code, 'valeur' => $periode['moyenne']];
                }
            }
            model(FactIndicateurModel::class)->remplacer(
                $idSession,
                (int) $commune['id_commune'],
                (int) $culture['id_culture'],
                $modele['id_modele'],
                $faits
            );
            // et les valeurs année par année des périodes de référence, sous le modèle ERA5
            model(FactIndicateurAnnuelModel::class)->remplacer(
                $idSession,
                (int) $commune['id_commune'],
                (int) $culture['id_culture'],
                $modele['id_modele'],
                $this->valeursAnnuelles($calcules)
            );
        } catch (RuntimeException $e) {
            log_message('error', "Observations ERA5 ignorées pour la commune {$commune['id_commune']} (MRI seul) : " . $e->getMessage());
        }
    }  
    
    /**
     * Ne garde que les jours compris entre deux dates (incluses), en conservant la forme de la réponse :
     * le bloc "daily" garde "time" et chaque variable, raccourcis aux mêmes positions.
     *
     * @param array<string, mixed> $reponse réponse d'Open-Meteo (avec son bloc "daily")
     *
     * @return array<string, mixed> la même réponse, avec un bloc "daily" réduit
     *
     * @throws RuntimeException si le bloc "daily" est absent ou incohérent
     */
    public static function decouperParPeriode(array $reponse, string $debut, string $fin): array
    {
        $daily = $reponse['daily'] ?? null;
        if (! is_array($daily) || ! is_array($daily['time'] ?? null)) {
            throw new RuntimeException('Réponse sans bloc « daily.time » : découpage impossible.');
        }

        // Positions des jours à garder : des dates AAAA-MM-JJ se comparent comme du texte
        $positions = [];
        foreach ($daily['time'] as $position => $jour) {
            if ($jour >= $debut && $jour <= $fin) {
                $positions[] = $position;
            }
        }

        $nbJours = count($daily['time']);
        foreach ($daily as $nom => $valeurs) {
            if (! is_array($valeurs) || count($valeurs) !== $nbJours) {
                throw new RuntimeException("La variable {$nom} n'a pas autant de valeurs que de jours.");
            }
            $daily[$nom] = array_map(static fn (int $p) => $valeurs[$p], $positions);
        }
        $reponse['daily'] = $daily;

        return $reponse;
    }

    /**
     * @param list<array<string, mixed>>           $lus      faits relus en base
     * @param array<string, array<string, mixed>>  $calcules réponse du module (libellé, unité, calculable)
     *
     * @return array<string, array<string, mixed>>
     */
    private function assembler(array $lus, array $calcules, array $culture): array
    {
        $resultat = [];
        foreach (Indicateurs::ordre(array_keys($calcules)) as $code) {
            $calcule    = $calcules[$code];
            $definition = Indicateurs::definition($code);
            $lignes     = array_values(array_filter($lus, static fn (array $l) => $l['code_indicateur'] === $code));

            // Seuils de la culture affichés en étiquette : [libellé => valeur]
            $seuils = [];
            foreach ($definition['seuils'] as $colonne => $libelle) {
                $seuils[$libelle] = $culture[$colonne] ?? null;
            }

            // Les valeurs calculées ici passent avant la définition (« + » garde la clé de gauche) :
            // 'seuils' devient [libellé => valeur de la culture] au lieu de [colonne => libellé].
            $indicateur = [
                'code'       => $code,
                'libelle'    => $calcule['libelle'],
                'unite'      => $calcule['unite'],
                'calculable' => $lignes !== [],
                'message'    => $calcule['message'] ?? null,
                'seuils'     => $seuils,
                'periodes'   => [],
                'evolution'  => null,
            ] + $definition;

            foreach ($lignes as $ligne) {
                $indicateur['periodes'][] = [
                    'libelle'      => $ligne['libelle'],
                    'annee_debut'  => (int) $ligne['annee_debut'],
                    'annee_fin'    => (int) $ligne['annee_fin'],
                    'type_periode' => $ligne['type_periode'],
                    'valeur'       => $ligne['valeur'] === null ? null : (float) $ligne['valeur'],
                ];
            }

            if ($indicateur['calculable']) {
                $reference = $indicateur['periodes'][0]['valeur'];
                $futur     = $indicateur['periodes'][count($indicateur['periodes']) - 1]['valeur'];

                $indicateur['evolution'] = Indicateurs::evolution($code, $reference, $futur, $indicateur['unite']);
            }

            $resultat[$code] = $indicateur;
        }

        return $resultat;
    }
}
