<?php

namespace App\Libraries;

/**
 * AFFICHAGE des indicateurs agro-climatiques (pôle DEV).
 *
 * Le CALCUL n'est pas ici : il appartient au pôle DATA (calcul/indicateurs.py), appelé
 * par ModuleCalcul. Cette classe ne fait que présenter les résultats : seuils de la culture
 * à afficher, règle du jour expliquée à l'utilisateur, phrase d'évolution.
 *
 * Les codes sont ceux de calcul/indicateurs.py (stockés dans fact_indicateur.code_indicateur),
 * et chaque « regle » doit décrire exactement la fonction Python correspondante.
 * Un indicateur ajouté par DATA sans entrée ici s'affiche quand même, avec son libellé et
 * son unité venus du Python (voir definition()).
 *
 * Champs : seuils     = colonnes de dim_culture affichées en étiquette [colonne => libellé]
 *          regle      = ce qu'on compte ou additionne chaque jour (suite de « Pour chaque année, »)
 *          agregation = 'compter' (phrase « X jours de plus par an ») ou 'additionner' (phrase en %)
 *          note       = précision affichée sous le résultat (facultatif)
 */
final class Indicateurs
{
    public const DEFINITIONS = [
        'jours_gel' => [
            'nom_court'  => 'jour de gel',
            'pluriel'    => 'jours de gel',
            'seuils'     => ['seuil_gel_c' => 'Seuil de gel de la culture'],
            'regle'      => 'on compte les jours où la température minimale descend au seuil de gel de la culture ou en dessous',
            'agregation' => 'compter',
        ],
        'jours_stress' => [
            'nom_court'  => 'jour de stress thermique',
            'pluriel'    => 'jours de stress thermique',
            'seuils'     => ['seuil_stress_thermique_c' => 'Seuil de stress thermique de la culture'],
            'regle'      => 'on compte les jours où la température maximale atteint ou dépasse le seuil de stress thermique de la culture',
            'agregation' => 'compter',
        ],
        'echaudage' => [
            'nom_court'  => 'jour d\'échaudage',
            'pluriel'    => 'jours d\'échaudage',
            'seuils'     => ['seuil_stress_thermique_c' => 'Seuil de stress thermique de la culture'],
            'regle'      => 'on compte, du 1er avril au 30 juin (remplissage du grain), les jours où la température maximale dépasse strictement le seuil de stress thermique de la culture',
            'agregation' => 'compter',
            'note'       => 'Pertinent surtout pour les céréales (blé, orge).',
        ],
        'avortement_floral' => [
            'nom_court'  => 'jour à risque d\'avortement floral',
            'pluriel'    => 'jours à risque d\'avortement floral',
            'seuils'     => ['seuil_stress_thermique_c' => 'Seuil de stress thermique de la culture'],
            'regle'      => 'on compte, du 1er juillet au 15 août (floraison), les jours où la température maximale dépasse strictement le seuil de stress thermique de la culture',
            'agregation' => 'compter',
            'note'       => 'Pertinent surtout pour le maïs et le tournesol.',
        ],
        'jours_temp_opti' => [
            'nom_court'  => 'jour à température optimale',
            'pluriel'    => 'jours à température optimale',
            'seuils'     => ['t_opt_min_c' => 'Température optimale minimale', 't_opt_max_c' => 'Température optimale maximale'],
            'regle'      => 'on compte les jours où la température moyenne est comprise entre les températures optimales minimale et maximale de la culture (bornes incluses)',
            'agregation' => 'compter',
        ],
        'gdd' => [
            'nom_court'  => 'degré-jour',
            'pluriel'    => 'degrés-jours',
            'seuils'     => ['t_base_c' => 'Température de base de la culture'],
            'regle'      => 'on additionne chaque jour max(0, (température max + température min) / 2 − température de base)',
            'agregation' => 'additionner',
            'note'       => 'Calculé sur l\'année civile, pas sur le cycle de la culture : il sert à comparer les périodes, pas à prédire la date de maturité.',
        ],
        'jours_pluie' => [
            'nom_court'  => 'jour de pluie',
            'pluriel'    => 'jours de pluie',
            'seuils'     => [],
            'regle'      => 'on compte les jours avec au moins 1 mm de pluie (seuil Météo-France)',
            'agregation' => 'compter',
        ],
    ];

    /** Ordre d'affichage : ceux décrits ici d'abord, puis ceux que DATA aurait ajoutés. */
    public static function ordre(array $codes): array
    {
        $connus = array_values(array_intersect(array_keys(self::DEFINITIONS), $codes));

        return [...$connus, ...array_values(array_diff($codes, $connus))];
    }

    /**
     * Phrase d'évolution entre la référence et l'horizon.
     * On annonce l'ÉVOLUTION, seule information fiable (les nombres bruts d'un modèle sont biaisés).
     */
    public static function evolution(string $code, ?float $reference, ?float $futur, string $unite = ''): string
    {
        if ($reference === null || $futur === null) {
            return 'Évolution non calculable : données manquantes sur une des deux périodes.';
        }

        $definition = self::definition($code);
        $unite      = $unite !== '' ? $unite : ($definition['unite'] ?? '');
        $delta      = round($futur - $reference, 1);

        if ($definition['agregation'] === 'compter') {
            if (abs($delta) < 1) {
                return "Le nombre de {$definition['pluriel']} resterait globalement stable d'ici 2050 "
                    . '(' . fr_nombre($reference) . ' → ' . fr_nombre($futur) . ' ' . $unite . ' selon le modèle).';
            }
            $n    = (int) round(abs($delta));
            $nom  = $n > 1 ? $definition['pluriel'] : $definition['nom_court'];
            $sens = $delta < 0 ? 'de moins' : 'de plus';

            return "Environ {$n} {$nom} {$sens} par an d'ici 2050 "
                . '(' . fr_nombre($reference) . ' → ' . fr_nombre($futur) . ' ' . $unite . ' selon le modèle).';
        }

        $pourcent = $reference == 0 ? null : round(($futur - $reference) / abs($reference) * 100);

        return fr_nombre($reference) . ' → ' . fr_nombre($futur) . ' ' . $unite
            . ($pourcent === null ? '' : ' (' . ($pourcent > 0 ? '+' : '') . fr_nombre($pourcent, 0) . ' %)')
            . ' selon le modèle.';
    }

    /**
     * Présentation d'un indicateur. Code inconnu (ajouté par DATA, pas encore décrit ici) :
     * présentation neutre plutôt qu'une erreur.
     *
     * @return array<string, string|null>
     */
    public static function definition(string $code): array
    {
        return (self::DEFINITIONS[$code] ?? [
            'nom_court'  => $code,
            'pluriel'    => $code,
            'seuils'     => [],
            'regle'      => null,
            'agregation' => 'additionner',
        ]) + ['note' => null];
    }
}
