<?php

namespace App\Libraries;

/**
 * Schéma SVG de l'incertitude entre modèles (D12), pour la page de résultat (pôle DEV).
 *
 * Deux lignes sur une même échelle horizontale :
 *  - en haut, la moyenne du passé (un point bleu) ;
 *  - en bas, la moyenne de chaque modèle corrigé sur l'horizon (un point par modèle), et entre
 *    le plus bas et le plus haut une bande : la fourchette, c'est-à-dire l'écart entre les modèles.
 * Un trait pointillé descend du point du passé : on voit d'un coup d'œil si l'évolution annoncée
 * est plus grande ou plus petite que le désaccord entre les modèles.
 *
 * Rien n'est calculé ici : les valeurs viennent de « resultats » (moyennes de période du pôle DATA).
 * Sortie : une balise <svg> sans JavaScript, comme GraphiqueAnnuel (D9).
 */
final class EchelleFourchette
{
    private const LARGEUR = 720;
    private const HAUTEUR = 112;

    // La zone de l'échelle laisse de la place à gauche et à droite pour écrire les valeurs
    private const X_DEBUT = 70;
    private const X_FIN   = 650;

    // Hauteur de chaque ligne (passé, puis horizon)
    private const Y_PASSE   = 34;
    private const Y_HORIZON = 88;

    /** Numéro du schéma dans la page, pour des identifiants uniques (title, desc). */
    private static int $numero = 0;

    /**
     * Le SVG, ou '' s'il faut moins de deux modèles (une fourchette à un modèle ne dirait rien).
     *
     * @param float|null                                                    $passe       moyenne de la période de référence
     * @param list<array{libelle: string, valeur: float|null, classe: string}> $modeles moyenne de chaque modèle corrigé sur l'horizon
     */
    public static function dessiner(?float $passe, string $anneesPasse, string $anneesHorizon, array $modeles, string $unite): string
    {
        $modeles = array_values(array_filter($modeles, static fn (array $m) => $m['valeur'] !== null));
        if ($passe === null || count($modeles) < 2) {
            return '';
        }
        usort($modeles, static fn (array $a, array $b) => $a['valeur'] <=> $b['valeur']);
        $bas  = $modeles[0];
        $haut = $modeles[count($modeles) - 1];

        // Échelle : de la plus petite à la plus grande des valeurs dessinées
        $min = min($passe, $bas['valeur']);
        $max = max($passe, $haut['valeur']);
        $x   = static fn (float $v): float => $max === $min
            ? (self::X_DEBUT + self::X_FIN) / 2
            : self::X_DEBUT + ($v - $min) / ($max - $min) * (self::X_FIN - self::X_DEBUT);

        $id    = 'echelle-' . ++self::$numero;
        $texte = 'Passé ' . $anneesPasse . ' : ' . fr_nombre($passe) . ' ' . $unite . '. ' . $anneesHorizon . ' : '
            . implode(', ', array_map(static fn (array $m) => $m['libelle'] . ' ' . fr_nombre($m['valeur']), $modeles))
            . ' ' . $unite . '. Écart entre les modèles : ' . fr_nombre($haut['valeur'] - $bas['valeur']) . ' ' . $unite . '.';

        $xPasse = $x($passe);
        $xBas   = $x($bas['valeur']);
        $xHaut  = $x($haut['valeur']);

        $svg = '<svg class="echelle" viewBox="0 0 ' . self::LARGEUR . ' ' . self::HAUTEUR . '" role="img" '
            . 'aria-labelledby="' . $id . '-titre ' . $id . '-desc">'
            . '<title id="' . $id . '-titre">Fourchette des modèles</title>'
            . '<desc id="' . $id . '-desc">' . esc($texte) . '</desc>';

        // Pistes grises de chaque ligne et nom de la ligne au-dessus
        foreach ([[self::Y_PASSE, 'Passé observé ' . $anneesPasse], [self::Y_HORIZON, $anneesHorizon . ' : un point par modèle']] as [$y, $nom]) {
            $svg .= '<line class="piste" x1="' . self::X_DEBUT . '" x2="' . self::X_FIN . '" y1="' . $y . '" y2="' . $y . '"/>'
                . '<text class="nom-ligne" x="' . self::X_DEBUT . '" y="' . ($y - 14) . '">' . esc($nom) . '</text>';
        }

        // Fourchette : bande entre le modèle le plus bas et le plus haut (4 unités au moins, pour rester visible)
        $largeur = max(4.0, $xHaut - $xBas);
        $svg .= '<rect class="plage" x="' . self::n(($xBas + $xHaut - $largeur) / 2) . '" y="' . (self::Y_HORIZON - 9)
            . '" width="' . self::n($largeur) . '" height="18" rx="9"/>';

        // Repère du passé, prolongé jusqu'à la ligne de l'horizon (par-dessus la bande)
        $svg .= '<line class="repere" x1="' . self::n($xPasse) . '" x2="' . self::n($xPasse) . '" y1="' . self::Y_PASSE
            . '" y2="' . (self::Y_HORIZON + 12) . '"/>';

        // Points et valeurs : le passé, puis chaque modèle
        $svg .= '<circle class="point-passe" cx="' . self::n($xPasse) . '" cy="' . self::Y_PASSE . '" r="7"/>'
            . self::valeur($xPasse, self::Y_PASSE, $passe, $xPasse > (self::X_DEBUT + self::X_FIN) / 2);
        foreach ($modeles as $m) {
            $svg .= '<circle class="point-modele ' . esc($m['classe'], 'attr') . '" cx="' . self::n($x($m['valeur'])) . '" cy="'
                . self::Y_HORIZON . '" r="7"/>';
        }
        // Valeur du plus bas à gauche de la bande, du plus haut à droite : elles ne se chevauchent jamais
        $svg .= self::valeur($xBas, self::Y_HORIZON, $bas['valeur'], true)
            . self::valeur($xHaut, self::Y_HORIZON, $haut['valeur'], false);

        return $svg . '</svg>';
    }

    /** Valeur écrite à côté d'un point : à gauche (alignée à droite) ou à droite (alignée à gauche). */
    private static function valeur(float $x, int $y, float $valeur, bool $aGauche): string
    {
        return '<text class="valeur" x="' . self::n($aGauche ? $x - 14 : $x + 14) . '" y="' . ($y + 4) . '" text-anchor="'
            . ($aGauche ? 'end' : 'start') . '">' . esc(fr_nombre($valeur)) . '</text>';
    }

    /** Nombre écrit dans un attribut SVG : point décimal, 1 décimale. */
    private static function n(float $valeur): string
    {
        return number_format($valeur, 1, '.', '');
    }
}
