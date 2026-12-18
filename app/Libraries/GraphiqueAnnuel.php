<?php

namespace App\Libraries;

/**
 * Graphique SVG des valeurs année par année d'un indicateur (pôle DEV).
 *
 * Entrée : les périodes d'un indicateur, telles que les donne la clé « resultats » de
 * ServiceDiagnostic::executer() (type, annee_debut, annee_fin, moyenne, annees, brut, source, modeles).
 * Sortie : une balise <svg> écrite dans la page, sans JavaScript ni bibliothèque.
 *
 * Repère : les années vont de gauche à droite, les valeurs de bas en haut, à partir de 0.
 * Chaque année occupe une « case » d'une unité de large. x(2000) est le bord gauche de la
 * case de 2000, et le point de 2000 est placé au milieu de sa case, en x(2000.5).
 *
 * Filtres de courbes (D12) : chaque série a sa classe CSS (« fut », « brut », « autre-modele ») sur
 * sa courbe, ses points, ses bulles et ses moyennes. Les cases à cocher de la page les affichent ou
 * les cachent en CSS. La courbe des autres modèles corrigés (EC-Earth) est cachée par défaut.
 */
final class GraphiqueAnnuel
{
    // Taille du dessin, en unités du viewBox : le navigateur l'étire à la largeur de la page
    private const LARGEUR = 720;
    private const HAUTEUR = 300;

    // Marges autour de la zone de tracé : place pour l'unité, les graduations et les années
    private const MARGE_GAUCHE = 56;
    private const MARGE_DROITE = 12;
    private const MARGE_HAUT   = 28;
    private const MARGE_BAS    = 32;

    /** Nombre de graduations visé sur l'axe des valeurs. */
    private const NB_GRADUATIONS = 5;

    /** Numéro du graphique dans la page, pour des identifiants uniques (title, desc). */
    private static int $numero = 0;

    private int $anneeMin;  // début de l'axe des années (bord gauche de la première case)
    private int $anneeMax;  // fin de l'axe (bord droit de la dernière case)
    private float $pas;     // écart entre deux graduations de l'axe des valeurs
    private float $haut;    // valeur du haut de l'axe, un multiple du pas

    /**
     * Point d'entrée : le SVG d'un indicateur, ou '' s'il n'y a aucune valeur à dessiner.
     *
     * @param list<array<string, mixed>> $periodes    périodes d'un indicateur de la clé « resultats »
     * @param string                     $titre       nom court du graphique (lu par les lecteurs d'écran)
     * @param string                     $description ce que montre le graphique, en une ou deux phrases
     */
    public static function dessiner(array $periodes, string $unite, string $titre, string $description): string
    {
        if ($periodes === []) {
            return '';
        }

        return (new self($periodes, $unite))->svg($titre, $description);
    }

    /**
     * Pas « rond » (1, 2 ou 5 fois une puissance de 10) qui donne environ NB_GRADUATIONS graduations,
     * et haut de l'axe = premier multiple du pas qui atteint le maximum.
     * Exemple : maximum 37 → pas brut 7,4 → pas 10 → haut 40 (graduations 0, 10, 20, 30, 40).
     *
     * @return array{0: float, 1: float} [pas, haut]
     */
    public static function graduations(float $maximum): array
    {
        if ($maximum <= 0) {
            return [1.0, 1.0]; // que des zéros : axe de 0 à 1
        }

        $pasBrut   = $maximum / self::NB_GRADUATIONS;
        $puissance = 10 ** floor(log10($pasBrut));
        $pas       = 10 * $puissance;
        foreach ([1, 2, 5] as $multiple) {
            if ($multiple * $puissance >= $pasBrut) {
                $pas = $multiple * $puissance;
                break;
            }
        }

        return [(float) $pas, ceil($maximum / $pas) * $pas];
    }

    /**
     * @param list<array<string, mixed>> $periodes
     */
    private function __construct(private array $periodes, private string $unite)
    {
        $this->anneeMin = (int) min(array_column($periodes, 'annee_debut'));
        $this->anneeMax = (int) max(array_column($periodes, 'annee_fin')) + 1;

        [$this->pas, $this->haut] = self::graduations(max([0, ...$this->valeurs()]));
    }

    private function svg(string $titre, string $description): string
    {
        $id = 'graphique-' . ++self::$numero;

        $elements = [
            ...$this->bandes(),
            ...$this->axeValeurs(),
            ...$this->axeAnnees(),
            ...$this->moyennes(),
            ...$this->courbes(),
        ];

        return '<svg class="graphique" viewBox="0 0 ' . self::LARGEUR . ' ' . self::HAUTEUR . '"'
            . ' role="img" aria-labelledby="' . $id . '-titre ' . $id . '-desc">' . "\n"
            . '<title id="' . $id . '-titre">' . esc($titre) . '</title>' . "\n"
            . '<desc id="' . $id . '-desc">' . esc($description) . '</desc>' . "\n"
            . implode("\n", $elements) . "\n"
            . '</svg>';
    }

    /** Fond coloré de chaque période (bleu : référence, orange : projection) et mention des années sans calcul. */
    private function bandes(): array
    {
        $elements = [];
        $finPrecedente = null;

        foreach ($this->periodes as $p) {
            $debut = (int) $p['annee_debut'];
            $fin   = (int) $p['annee_fin'] + 1;
            $type  = $p['type'] === 'reference' ? 'ref' : 'fut';

            $elements[] = '<rect class="bande ' . $type . '" x="' . self::n($this->x($debut)) . '" y="' . self::MARGE_HAUT
                . '" width="' . self::n($this->x($fin) - $this->x($debut)) . '" height="' . self::n($this->y(0) - self::MARGE_HAUT) . '"/>';

            // Trou entre deux périodes (par exemple 2020-2029) : on l'écrit au lieu de le laisser vide
            if ($finPrecedente !== null && $debut > $finPrecedente) {
                $elements[] = '<text class="trou" x="' . self::n($this->x(($finPrecedente + $debut) / 2)) . '" y="'
                    . self::n($this->y($this->haut / 2)) . '" text-anchor="middle">pas de calcul</text>';
            }
            $finPrecedente = $fin;
        }

        return $elements;
    }

    /** Axe vertical : unité, lignes de graduation et leurs valeurs. */
    private function axeValeurs(): array
    {
        $decimales = $this->pas < 1 ? 1 : 0;
        $elements  = ['<text class="unite" x="4" y="14">' . esc($this->unite) . '</text>'];

        // On compte les graduations avec un entier : additionner 0,1 dix fois ne donne pas exactement 1
        $nombre = (int) round($this->haut / $this->pas);
        for ($i = 0; $i <= $nombre; $i++) {
            $valeur = $i * $this->pas;
            $y      = self::n($this->y($valeur));

            $elements[] = '<line class="grille" x1="' . self::MARGE_GAUCHE . '" y1="' . $y
                . '" x2="' . (self::LARGEUR - self::MARGE_DROITE) . '" y2="' . $y . '"/>';
            $elements[] = '<text x="' . (self::MARGE_GAUCHE - 6) . '" y="' . self::n($this->y($valeur) + 4)
                . '" text-anchor="end">' . fr_nombre($valeur, $decimales) . '</text>';
        }
        $elements[] = '<line class="axe" x1="' . self::MARGE_GAUCHE . '" y1="' . self::MARGE_HAUT
            . '" x2="' . self::MARGE_GAUCHE . '" y2="' . self::n($this->y(0)) . '"/>';

        return $elements;
    }

    /** Axe horizontal : la ligne du zéro et une graduation tous les 10 ans (2000, 2010…). */
    private function axeAnnees(): array
    {
        $y0       = $this->y(0);
        $elements = ['<line class="axe" x1="' . self::MARGE_GAUCHE . '" y1="' . self::n($y0)
            . '" x2="' . (self::LARGEUR - self::MARGE_DROITE) . '" y2="' . self::n($y0) . '"/>'];

        for ($annee = (int) ceil($this->anneeMin / 10) * 10; $annee <= $this->anneeMax; $annee += 10) {
            $x          = self::n($this->x($annee));
            $elements[] = '<line class="axe" x1="' . $x . '" y1="' . self::n($y0) . '" x2="' . $x . '" y2="' . self::n($y0 + 5) . '"/>';
            $elements[] = '<text x="' . $x . '" y="' . self::n($y0 + 20) . '" text-anchor="middle">' . $annee . '</text>';
        }

        return $elements;
    }

    /** Moyenne de chaque période : un trait horizontal sur toute la largeur de la période. */
    private function moyennes(): array
    {
        $elements = [];
        foreach ($this->periodes as $p) {
            $y          = self::n($this->y((float) $p['moyenne']));
            $elements[] = '<line class="moyenne ' . ($p['type'] === 'reference' ? 'ref' : 'fut') . '"'
                . ' x1="' . self::n($this->x((int) $p['annee_debut'])) . '" y1="' . $y
                . '" x2="' . self::n($this->x((int) $p['annee_fin'] + 1)) . '" y2="' . $y . '">'
                . '<title>Moyenne ' . $p['annee_debut'] . '-' . $p['annee_fin'] . ' : '
                . fr_nombre($p['moyenne']) . ' ' . esc($this->unite) . '</title></line>';
        }

        return $elements;
    }

    /**
     * Les courbes : MRI avant correction en pointillés (dessous), les autres modèles corrigés
     * (EC-Earth, sans points), puis les valeurs affichées, et un point par année. Survoler un point
     * affiche une bulle avec l'année et sa valeur (voir survol()).
     */
    private function courbes(): array
    {
        $affichees = []; // [année, valeur, 'ref' ou 'fut']
        $brutes    = [];
        $autres    = [];
        foreach ($this->periodes as $p) {
            $type = $p['type'] === 'reference' ? 'ref' : 'fut';
            foreach ($p['annees'] as $annee => $valeur) {
                $affichees[] = [(int) $annee, $valeur, $type];
            }
            foreach ($p['brut']['annees'] ?? [] as $annee => $valeur) {
                $brutes[] = [(int) $annee, $valeur, 'brut'];
            }
            foreach (self::autresModeles($p) as $modele) {
                foreach ($modele['annees'] as $annee => $valeur) {
                    $autres[] = [(int) $annee, $valeur, 'autre-modele'];
                }
            }
        }

        $elements = [];
        foreach ([...self::morceaux($brutes), ...self::morceaux($autres), ...self::morceaux($affichees)] as $morceau) {
            $coordonnees = array_map(fn (array $point) => self::n($this->x($point[0] + 0.5)) . ',' . self::n($this->y((float) $point[1])), $morceau);
            $elements[]  = '<polyline class="courbe ' . $morceau[0][2] . '" points="' . implode(' ', $coordonnees) . '"/>';
        }

        $points = array_filter($affichees, static fn (array $point) => $point[1] !== null);

        // Deux couches : les points visibles, puis les zones de survol avec leur bulle. En SVG, ce qui est
        // écrit après passe devant : ainsi aucun point ne recouvre une bulle (les zones sont transparentes).
        foreach ($points as [$annee, $valeur, $type]) {
            $elements[] = '<circle class="point ' . $type . '" cx="' . self::n($this->x($annee + 0.5))
                . '" cy="' . self::n($this->y((float) $valeur)) . '" r="3"/>';
        }
        foreach ($points as [$annee, $valeur, $type]) {
            $elements[] = $this->survol($annee, (float) $valeur, $type);
        }

        return $elements;
    }

    /**
     * Zone de survol d'un point (un cercle transparent plus grand que le point) et sa bulle (année et valeur).
     * La bulle est cachée ; le CSS l'affiche dès que la souris entre dans la zone (.point-groupe:hover),
     * sans le délai d'une infobulle <title> et sans JavaScript.
     */
    private function survol(int $annee, float $valeur, string $type): string
    {
        $x     = $this->x($annee + 0.5);
        $y     = $this->y($valeur);
        $texte = $annee . ' : ' . fr_nombre($valeur) . ' ' . $this->unite;

        // Taille de la bulle estimée d'après le nombre de caractères (environ 7 unités par caractère)
        $largeur = mb_strlen($texte) * 7 + 12;
        $hauteur = 20;

        // Au-dessus du point, ou en dessous s'il n'y a pas la place ; sans dépasser à gauche ni à droite
        $gauche = min(max($x - $largeur / 2, self::MARGE_GAUCHE), self::LARGEUR - self::MARGE_DROITE - $largeur);
        $haut   = $y - 10 - $hauteur >= 0 ? $y - 10 - $hauteur : $y + 10;

        return '<g class="point-groupe ' . $type . '">'
            . '<circle class="zone" cx="' . self::n($x) . '" cy="' . self::n($y) . '" r="7"/>'
            . '<g class="bulle">'
            . '<rect x="' . self::n($gauche) . '" y="' . self::n($haut) . '" width="' . self::n($largeur) . '" height="' . $hauteur . '" rx="4"/>'
            . '<text x="' . self::n($gauche + $largeur / 2) . '" y="' . self::n($haut + 14) . '" text-anchor="middle">' . esc($texte) . '</text>'
            . '</g></g>';
    }

    /**
     * Coupe une suite de points en morceaux continus : on ne relie pas deux années séparées par un trou
     * (2019 et 2030, ou une valeur manquante), ni une référence à une projection.
     *
     * @param list<array{0: int, 1: float|int|null, 2: string}> $points triés par année
     *
     * @return list<list<array{0: int, 1: float|int, 2: string}>>
     */
    private static function morceaux(array $points): array
    {
        $morceaux = [];
        $courant  = [];
        foreach ($points as $point) {
            $precedent = $courant === [] ? null : $courant[count($courant) - 1];
            if ($point[1] === null || ($precedent !== null && ($point[0] !== $precedent[0] + 1 || $point[2] !== $precedent[2]))) {
                $morceaux[] = $courant;
                $courant    = [];
            }
            if ($point[1] !== null) {
                $courant[] = $point;
            }
        }
        $morceaux[] = $courant;

        // Une courbe a besoin d'au moins deux points (une année isolée garde son point, sans trait)
        return array_values(array_filter($morceaux, static fn (array $m) => count($m) >= 2));
    }

    /**
     * Modèles corrigés d'une projection autres que celui des valeurs affichées (clé « modeles » de
     * « resultats », reconnus par leur « source ») : EC-Earth quand l'affichage est MRI corrigé.
     *
     * @param array<string, mixed> $periode
     *
     * @return list<array<string, mixed>>
     */
    private static function autresModeles(array $periode): array
    {
        return array_values(array_filter(
            $periode['modeles'] ?? [],
            static fn (array $m) => ($m['source'] ?? null) !== ($periode['source'] ?? null) && is_array($m['annees'] ?? null)
        ));
    }

    /**
     * Toutes les valeurs dessinées (MRI avant correction et autres modèles compris, même cachés) :
     * l'échelle doit toutes les contenir, et elle ne change pas quand on coche ou décoche une courbe.
     */
    private function valeurs(): array
    {
        $valeurs = [];
        foreach ($this->periodes as $p) {
            $autres = array_merge([], ...array_map(static fn (array $m) => array_values($m['annees']), self::autresModeles($p)));
            foreach ([...array_values($p['annees']), ...array_values($p['brut']['annees'] ?? []), ...$autres] as $valeur) {
                if ($valeur !== null) {
                    $valeurs[] = (float) $valeur;
                }
            }
        }

        return $valeurs;
    }

    /** Abscisse d'une année : bord gauche de sa case (ajouter 0,5 pour le milieu). */
    private function x(float $annee): float
    {
        $largeurTrace = self::LARGEUR - self::MARGE_GAUCHE - self::MARGE_DROITE;

        return self::MARGE_GAUCHE + ($annee - $this->anneeMin) / ($this->anneeMax - $this->anneeMin) * $largeurTrace;
    }

    /** Ordonnée d'une valeur : 0 en bas de la zone de tracé, $this->haut en haut (le SVG compte y vers le bas). */
    private function y(float $valeur): float
    {
        $hauteurTrace = self::HAUTEUR - self::MARGE_HAUT - self::MARGE_BAS;

        return self::MARGE_HAUT + $hauteurTrace * (1 - $valeur / $this->haut);
    }

    /** Nombre écrit dans un attribut SVG : point décimal, 1 décimale (number_format ne dépend pas de la langue). */
    private static function n(float $valeur): string
    {
        return number_format($valeur, 1, '.', '');
    }
}
