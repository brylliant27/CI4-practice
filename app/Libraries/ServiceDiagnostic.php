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

    /** Valeur de dim_temps.type_periode des périodes de projection. */
    private const TYPE_PROJECTION = 'projection';

    /** Code, dans dim_modele, de MRI corrigé par les anomalies d'ERA5 (voir calcul/correction.py). */
    public const MODELE_CORRIGE = 'MRI_anomalie_corrige';

    private ClimateApi $api;
    private ModuleCalcul $calcul;

    public function __construct(?ClimateApi $api = null, ?ModuleCalcul $calcul = null)
    {
        $this->api    = $api ?? service('climateApi');
        $this->calcul = $calcul ?? new ModuleCalcul();
    }

    /**
     * @return array<string, mixed> les données de la page de résultat. La clé « resultats » donne, pour
     *     chaque indicateur, ses périodes avec leur type, leur source, leur moyenne et leurs valeurs année
     *     par année : références ERA5 et projections corrigées par les anomalies d'ERA5 si la correction a
     *     pu être faite (« corrige » : true), sinon MRI brut partout (voir assemblerResultats()).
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

        // 5 : écriture des faits de CETTE session pour CETTE sélection, moyennes puis années
        //     (un indicateur non calculable, faute de seuil, ne produit aucun fait)
        $this->enregistrer($idSession, $commune, $culture, $modele['id_modele'], $calcules);

        // 6 : relecture de la table de faits jointe à Dim_Temps (c'est elle qu'on affiche)
        $lus = model(FactIndicateurModel::class)->lire($idSession, $idCommune, $idCulture, $modele['id_modele']);

        // 7 (en plus) : observations ERA5 des périodes de référence, puis correction des projections.
        //     À faire AVANT de préparer le retour, qui en a besoin. Si une étape échoue, le diagnostic
        //     continue avec MRI brut : $correction vaut alors null.
        $correction = $this->appliquerCorrection($idSession, $commune, $culture, $horizons, $calcules);

        return [
            'commune'     => $commune,
            'culture'     => $culture,
            'modele'      => $modele,
            'horizons'    => $horizons,
            'indicateurs' => $this->assembler($lus, $calcules, $culture),
            'resultats'   => $this->assemblerResultats($horizons, $calcules, $modele['code'], $correction),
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
     * Enregistre, pour UN modèle, les moyennes de période (fact_indicateur) puis les valeurs année par
     * année (fact_indicateur_annuel) de la session. Un indicateur non calculable ne produit aucune ligne.
     * Une liste vide efface les lignes précédentes de ce modèle pour cette sélection.
     *
     * @param array<string, mixed>                $commune  ligne de dim_commune
     * @param array<string, mixed>                $culture  ligne de dim_culture
     * @param array<string, array<string, mixed>> $calcules indicateurs au format du module de calcul : periodes[id_temps] = {moyenne, annees, ...}
     */
    private function enregistrer(string $idSession, array $commune, array $culture, int $idModele, array $calcules): void
    {
        $idCommune = (int) $commune['id_commune'];
        $idCulture = (int) $culture['id_culture'];

        $faits = [];
        foreach ($calcules as $code => $indicateur) {
            foreach ($indicateur['calculable'] ? $indicateur['periodes'] : [] as $idTemps => $periode) {
                $faits[] = ['id_temps' => (int) $idTemps, 'code_indicateur' => $code, 'valeur' => $periode['moyenne']];
            }
        }
        model(FactIndicateurModel::class)->remplacer($idSession, $idCommune, $idCulture, $idModele, $faits);
        model(FactIndicateurAnnuelModel::class)->remplacer($idSession, $idCommune, $idCulture, $idModele, $this->valeursAnnuelles($calcules));
    }

    /**
     * Calcule les indicateurs des périodes de référence sur les observations ERA5 : UN SEUL appel à l'API,
     * du 1er janvier de la 1re année au 31 décembre de la dernière, puis découpage par période. Les
     * périodes de référence sont lues dans dim_temps (type_periode), jamais écrites en dur.
     *
     * @param array<string, mixed>       $commune  ligne de dim_commune
     * @param array<string, mixed>       $culture  ligne de dim_culture
     * @param list<array<string, mixed>> $horizons toutes les lignes de dim_temps
     *
     * @return array<string, array<string, mixed>> la réponse du module de calcul, comme pour MRI
     *
     * @throws RuntimeException API ou module de calcul en échec, ou aucune période de référence
     */
    private function calculerObservations(array $commune, array $culture, array $horizons): array
    {
        $references = array_values(array_filter(
            $horizons,
            static fn (array $h) => $h['type_periode'] === self::TYPE_REFERENCE
        ));
        if ($references === []) {
            throw new RuntimeException('aucune période de type « ' . self::TYPE_REFERENCE . ' » dans dim_temps.');
        }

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

        return $this->calcul->calculer($culture, $periodes);
    }

    /**
     * Observations ERA5 (calcul et enregistrement), puis correction des projections par la méthode des
     * anomalies (enregistrée sous « MRI corrigé »). Toute erreur (API, module, modèle absent de dim_modele,
     * écriture) est écrite dans les logs : le diagnostic continue avec MRI brut, et les valeurs corrigées
     * d'un diagnostic précédent de cette sélection sont effacées pour ne pas contredire le résultat.
     *
     * @param array<string, mixed>                $commune  ligne de dim_commune
     * @param array<string, mixed>                $culture  ligne de dim_culture
     * @param list<array<string, mixed>>          $horizons toutes les lignes de dim_temps
     * @param array<string, array<string, mixed>> $calcules indicateurs MRI, toutes périodes
     *
     * @return array{era5: array<string, array<string, mixed>>, corriges: array<string, array<string, mixed>>}|null
     *         la réponse du module pour ERA5 et pour la correction (ce qui est en base) ; null si la
     *         correction n'a pas pu être faite et enregistrée en entier
     */
    private function appliquerCorrection(string $idSession, array $commune, array $culture, array $horizons, array $calcules): ?array
    {
        $modeleCorrige = null;

        try {
            // Les deux modèles sont retrouvés par leur code, jamais par un id écrit en dur.
            $modeleEra5    = model(ModeleModel::class)->parCode(ClimateApi::MODELE_OBSERVATIONS);
            $modeleCorrige = model(ModeleModel::class)->parCode(self::MODELE_CORRIGE);
            if ($modeleEra5 === null) {
                throw new RuntimeException('modèle « ' . ClimateApi::MODELE_OBSERVATIONS . ' » absent de dim_modele (lancez le seeder).');
            }

            // ERA5 : enregistré même si la correction échoue ensuite
            $era5 = $this->calculerObservations($commune, $culture, $horizons);
            $this->enregistrer($idSession, $commune, $culture, $modeleEra5['id_modele'], $era5);

            // Correction : projections de MRI + (ERA5 - MRI sur la référence), voir calcul/correction.py
            if ($modeleCorrige === null) {
                throw new RuntimeException('modèle « ' . self::MODELE_CORRIGE . ' » absent de dim_modele (lancez le seeder).');
            }
            $corriges = $this->calcul->corriger($calcules, $era5, $horizons);
            $this->enregistrer($idSession, $commune, $culture, $modeleCorrige['id_modele'], $corriges);

            return ['era5' => $era5, 'corriges' => $corriges];
        } catch (RuntimeException $e) {
            log_message('error', "Correction des projections ignorée pour la commune {$commune['id_commune']} (MRI brut) : " . $e->getMessage());
        }

        // Pas de correction : on efface d'éventuelles valeurs corrigées périmées (liste vide = suppression)
        if ($modeleCorrige !== null) {
            try {
                $this->enregistrer($idSession, $commune, $culture, $modeleCorrige['id_modele'], []);
            } catch (RuntimeException $e) {
                log_message('error', "Valeurs corrigées périmées non effacées (commune {$commune['id_commune']}) : " . $e->getMessage());
            }
        }

        return null;
    }

    /**
     * Le retour « resultats » de executer(), pour l'affichage. Par indicateur : libellé, unité, calculable,
     * corrige (true si les valeurs affichées sont corrigées), delta et la liste de ses périodes, chacune avec
     * type (reference ou projection), source (code du modèle), moyenne et annees.
     *   - corrigé : références = valeurs ERA5 ; projections = valeurs corrigées, avec « brut » (MRI seul)
     *     et « evolution » (moyenne corrigée - moyenne ERA5 de la référence) ;
     *   - sinon (ERA5 ou correction indisponible, indicateur non corrigeable) : MRI brut partout, sans
     *     « brut », avec « evolution » = projection MRI - référence MRI.
     *
     * @param list<array<string, mixed>>          $horizons   toutes les lignes de dim_temps
     * @param array<string, array<string, mixed>> $calcules   indicateurs MRI, toutes périodes
     * @param string                              $codeMri    code du modèle MRI brut
     * @param array<string, mixed>|null           $correction résultat de appliquerCorrection()
     *
     * @return array{correction: array<string, mixed>, indicateurs: array<string, array<string, mixed>>}
     */
    private function assemblerResultats(array $horizons, array $calcules, string $codeMri, ?array $correction): array
    {
        $indicateurs = [];
        $nbCorriges  = 0;

        foreach ($calcules as $code => $calcule) {
            $corriges = $correction['corriges'][$code] ?? null;
            $corrige  = $calcule['calculable'] && ($corriges['calculable'] ?? false);
            $nbCorriges += $corrige ? 1 : 0;

            if (! $calcule['calculable']) {
                $periodes = [];
            } elseif ($corrige) {
                $periodes = $this->periodesCorrigees($horizons, $codeMri, $correction['era5'][$code], $corriges);
            } else {
                $periodes = $this->periodesBrutes($horizons, $codeMri, $calcule);
            }

            $indicateurs[$code] = [
                'libelle'    => $calcule['libelle'],
                'unite'      => $calcule['unite'],
                'calculable' => (bool) $calcule['calculable'],
                'corrige'    => $corrige,
                'delta'      => $corrige ? $corriges['delta'] : null,
                'periodes'   => $periodes,
            ];
        }

        $references = array_filter($horizons, static fn (array $h) => $h['type_periode'] === self::TYPE_REFERENCE);

        return [
            'correction'  => [
                'corrige'   => $nbCorriges > 0,
                'reference' => $nbCorriges > 0 && $references !== []
                    ? ['annee_debut' => (int) min(array_column($references, 'annee_debut')), 'annee_fin' => (int) max(array_column($references, 'annee_fin'))]
                    : null,
                'modele'    => $nbCorriges > 0 ? self::MODELE_CORRIGE : null,
            ],
            'indicateurs' => $indicateurs,
        ];
    }

    /**
     * Périodes d'un indicateur corrigé : références ERA5, projections corrigées avec leur « brut ».
     *
     * @param list<array<string, mixed>> $horizons
     * @param array<string, mixed>       $era5     réponse du module pour cet indicateur, ERA5
     * @param array<string, mixed>       $corriges réponse de correction.py pour cet indicateur
     *
     * @return list<array<string, mixed>>
     */
    private function periodesCorrigees(array $horizons, string $codeMri, array $era5, array $corriges): array
    {
        $periodes = [];
        foreach ($horizons as $h) {
            $id   = (int) $h['id_temps'];
            $base = [
                'id_temps'    => $id,
                'libelle'     => $h['libelle'],
                'type'        => $h['type_periode'],
                'annee_debut' => (int) $h['annee_debut'],
                'annee_fin'   => (int) $h['annee_fin'],
            ];

            if ($h['type_periode'] === self::TYPE_REFERENCE && isset($era5['periodes'][$id])) {
                $p          = $era5['periodes'][$id];
                $periodes[] = $base + ['source' => ClimateApi::MODELE_OBSERVATIONS, 'moyenne' => $p['moyenne'], 'annees' => $p['annees']];
            } elseif ($h['type_periode'] === self::TYPE_PROJECTION && isset($corriges['periodes'][$id])) {
                $p          = $corriges['periodes'][$id];
                $periodes[] = $base + [
                    'source'    => self::MODELE_CORRIGE,
                    'moyenne'   => $p['moyenne'],
                    'annees'    => $p['annees'],
                    'brut'      => ['source' => $codeMri, 'moyenne' => $p['brut']['moyenne'], 'annees' => $p['brut']['annees']],
                    'evolution' => $p['evolution'],
                ];
            }
        }

        return $periodes;
    }

    /**
     * Périodes d'un indicateur sans correction : MRI brut partout. L'évolution d'une projection est
     * sa moyenne moins la moyenne MRI de toutes les périodes de référence.
     *
     * @param list<array<string, mixed>> $horizons
     * @param array<string, mixed>       $calcule  réponse du module pour cet indicateur, MRI
     *
     * @return list<array<string, mixed>>
     */
    private function periodesBrutes(array $horizons, string $codeMri, array $calcule): array
    {
        $moyenneReference = $this->moyenneReference($horizons, $calcule['periodes']);

        $periodes = [];
        foreach ($horizons as $h) {
            $id = (int) $h['id_temps'];
            if (! isset($calcule['periodes'][$id])) {
                continue;
            }
            $p       = $calcule['periodes'][$id];
            $periode = [
                'id_temps'    => $id,
                'libelle'     => $h['libelle'],
                'type'        => $h['type_periode'],
                'annee_debut' => (int) $h['annee_debut'],
                'annee_fin'   => (int) $h['annee_fin'],
                'source'      => $codeMri,
                'moyenne'     => $p['moyenne'],
                'annees'      => $p['annees'],
            ];
            if ($h['type_periode'] === self::TYPE_PROJECTION && $moyenneReference !== null) {
                $periode['evolution'] = round($p['moyenne'] - $moyenneReference, 1);
            }
            $periodes[] = $periode;
        }

        return $periodes;
    }

    /**
     * Moyenne de toutes les valeurs annuelles des périodes de référence (périodes confondues, par
     * exemple 2000-2019), ou null s'il n'y en a aucune.
     *
     * @param list<array<string, mixed>>         $horizons
     * @param array<int|string, array<string, mixed>> $periodes periodes[id_temps] = {moyenne, annees} d'un indicateur
     */
    private function moyenneReference(array $horizons, array $periodes): ?float
    {
        $valeurs = [];
        foreach ($horizons as $h) {
            if ($h['type_periode'] === self::TYPE_REFERENCE) {
                foreach ($periodes[(int) $h['id_temps']]['annees'] ?? [] as $valeur) {
                    $valeurs[] = $valeur;
                }
            }
        }

        return $valeurs === [] ? null : array_sum($valeurs) / count($valeurs);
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
