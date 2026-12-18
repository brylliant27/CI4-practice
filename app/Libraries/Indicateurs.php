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
 * Champs : libelle    = nom affiché dans le menu de l'accueil (le même que le « libelle » du Python)
 *          theme      = groupe du menu, clé de THEMES
 *          seuils     = colonnes de dim_culture affichées en étiquette [colonne => libellé]
 *          regle      = ce qu'on compte ou additionne chaque jour (suite de « Pour chaque année, »)
 *          agregation = 'compter' (phrase « X jours de plus par an ») ou 'additionner' (phrase en %)
 *          note       = précision affichée sous le résultat (facultatif)
 */
final class Indicateurs
{
    public const DEFINITIONS = [
        'jours_gel' => [
            'libelle'    => 'Jours de gel',
            'theme'      => 'froid',
            'nom_court'  => 'jour de gel',
            'pluriel'    => 'jours de gel',
            'seuils'     => ['seuil_gel_c' => 'Seuil de gel de la culture'],
            'regle'      => 'on compte les jours où la température minimale descend au seuil de gel de la culture ou en dessous',
            'agregation' => 'compter',
        ],
        'jours_stress' => [
            'libelle'    => 'Jours de stress thermique',
            'theme'      => 'chaleur',
            'nom_court'  => 'jour de stress thermique',
            'pluriel'    => 'jours de stress thermique',
            'seuils'     => ['seuil_stress_thermique_c' => 'Seuil de stress thermique de la culture'],
            'regle'      => 'on compte les jours où la température maximale atteint ou dépasse le seuil de stress thermique de la culture',
            'agregation' => 'compter',
        ],
        'echaudage' => [
            'libelle'    => "Jours d'échaudage (avril-juin)",
            'theme'      => 'chaleur',
            'nom_court'  => 'jour d\'échaudage',
            'pluriel'    => 'jours d\'échaudage',
            'seuils'     => ['seuil_stress_thermique_c' => 'Seuil de stress thermique de la culture'],
            'regle'      => 'on compte, du 1er avril au 30 juin (remplissage du grain), les jours où la température maximale dépasse strictement le seuil de stress thermique de la culture',
            'agregation' => 'compter',
            'note'       => 'Pertinent surtout pour les céréales (blé, orge).',
        ],
        'avortement_floral' => [
            'libelle'    => "Jours à risque d'avortement floral (1er juil.-15 août)",
            'theme'      => 'chaleur',
            'nom_court'  => 'jour à risque d\'avortement floral',
            'pluriel'    => 'jours à risque d\'avortement floral',
            'seuils'     => ['seuil_stress_thermique_c' => 'Seuil de stress thermique de la culture'],
            'regle'      => 'on compte, du 1er juillet au 15 août (floraison), les jours où la température maximale dépasse strictement le seuil de stress thermique de la culture',
            'agregation' => 'compter',
            'note'       => 'Pertinent surtout pour le maïs et le tournesol.',
        ],
        'jours_temp_opti' => [
            'libelle'    => 'Jours à température optimale',
            'theme'      => 'croissance',
            'nom_court'  => 'jour à température optimale',
            'pluriel'    => 'jours à température optimale',
            'seuils'     => ['t_opt_min_c' => 'Température optimale minimale', 't_opt_max_c' => 'Température optimale maximale'],
            'regle'      => 'on compte les jours où la température moyenne est comprise entre les températures optimales minimale et maximale de la culture (bornes incluses)',
            'agregation' => 'compter',
        ],
        'gdd' => [
            'libelle'    => 'Cumul de chaleur (GDD, 1er avril-31 oct.)',
            'theme'      => 'croissance',
            'nom_court'  => 'degré-jour',
            'pluriel'    => 'degrés-jours',
            'seuils'     => ['t_base_c' => 'Température de base de la culture'],
            'regle'      => 'on additionne, du 1er avril au 31 octobre, max(0, (température max + température min) / 2 − température de base)',
            'agregation' => 'additionner',
            'note'       => 'Calculé sur une saison fixe (1er avril-31 octobre), pas sur le cycle réel de la culture : il sert à comparer les périodes, pas à prédire la date de maturité. Pour les cultures semées en automne (blé, orge, colza), la saison ne couvre qu\'une partie du cycle.',
        ],
        'jours_pluie' => [
            'libelle'    => 'Jours de pluie (≥ 1 mm)',
            'theme'      => 'eau',
            'nom_court'  => 'jour de pluie',
            'pluriel'    => 'jours de pluie',
            'seuils'     => [],
            'regle'      => 'on compte les jours avec au moins 1 mm de pluie (seuil Météo-France)',
            'agregation' => 'compter',
        ],
    ];

    /** Groupes du menu des indicateurs, dans l'ordre d'affichage [clé => titre]. */
    public const THEMES = [
        'froid'      => 'Froid',
        'chaleur'    => 'Chaleur',
        'croissance' => 'Croissance',
        'eau'        => 'Eau',
    ];

    /**
     * Indicateurs proposés dans le menu de l'accueil, rangés par thème : [titre du thème => [code => libellé]].
     * Seuls les indicateurs décrits ici sont proposés : un indicateur ajouté par DATA apparaît dans
     * le menu quand on lui ajoute une entrée dans DEFINITIONS.
     *
     * @return array<string, array<string, string>>
     */
    public static function pourFormulaire(): array
    {
        $groupes = [];
        foreach (self::THEMES as $theme => $titre) {
            foreach (self::DEFINITIONS as $code => $definition) {
                if ($definition['theme'] === $theme) {
                    $groupes[$titre][$code] = $definition['libelle'];
                }
            }
        }

        return $groupes;
    }

    /** Ordre d'affichage : ceux décrits ici d'abord, puis ceux que DATA aurait ajoutés. */
    public static function ordre(array $codes): array
    {
        $connus = array_values(array_intersect(array_keys(self::DEFINITIONS), $codes));

        return [...$connus, ...array_values(array_diff($codes, $connus))];
    }

    /**
     * Moyenne de toutes les valeurs annuelles des périodes d'un type ('reference' ou 'projection'),
     * périodes confondues (par exemple 2000-2019), ou null s'il n'y en a aucune.
     * C'est la même moyenne de référence que celle de la correction (docs/contrat-interface.md, section 3).
     *
     * @param list<array<string, mixed>> $periodes périodes d'un indicateur de la clé « resultats »
     */
    public static function moyenneDesAnnees(array $periodes, string $type): ?float
    {
        $valeurs = [];
        foreach ($periodes as $p) {
            if ($p['type'] === $type) {
                $valeurs = [...$valeurs, ...array_filter(array_values($p['annees']), static fn ($v) => $v !== null)];
            }
        }

        return $valeurs === [] ? null : array_sum($valeurs) / count($valeurs);
    }

    /**
     * Fourchette des modèles corrigés pour une projection : « entre 21,5 et 23,9 jours/an ».
     * C'est l'écart entre les modèles (min et max de leurs moyennes de période), PAS un intervalle
     * de confiance (D12). null s'il n'y a pas d'ensemble (projection non corrigée) ou un seul modèle :
     * une fourchette à un modèle ne dirait rien.
     *
     * @param array<string, mixed>|null $ensemble clé « ensemble » d'une projection de « resultats »
     */
    public static function fourchette(?array $ensemble, string $unite): ?string
    {
        if ($ensemble === null || ($ensemble['nb_modeles'] ?? 0) < 2
            || ($ensemble['min'] ?? null) === null || ($ensemble['max'] ?? null) === null) {
            return null;
        }

        $min = fr_nombre($ensemble['min']);
        $max = fr_nombre($ensemble['max']);

        // Deux modèles qui donnent la même valeur (à l'arrondi près) : pas de « entre 3 et 3 »
        return $min === $max
            ? "{$min} {$unite} pour les {$ensemble['nb_modeles']} modèles"
            : "entre {$min} et {$max} {$unite}";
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
            'libelle'    => $code,
            'theme'      => null,
            'nom_court'  => $code,
            'pluriel'    => $code,
            'seuils'     => [],
            'regle'      => null,
            'agregation' => 'additionner',
        ]) + ['note' => null];
    }
}
