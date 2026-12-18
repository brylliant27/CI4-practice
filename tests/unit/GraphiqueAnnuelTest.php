<?php

use App\Libraries\GraphiqueAnnuel;
use CodeIgniter\Test\CIUnitTestCase;

/** Graphique SVG année par année (App\Libraries\GraphiqueAnnuel). */
final class GraphiqueAnnuelTest extends CIUnitTestCase
{
    public function testGraduationsRondes(): void
    {
        // maximum 37 : pas de 10, axe jusqu'à 40
        $this->assertSame([10.0, 40.0], GraphiqueAnnuel::graduations(37));
        // que des zéros : axe de 0 à 1
        $this->assertSame([1.0, 1.0], GraphiqueAnnuel::graduations(0));
    }

    public function testRienADessinerSansPeriode(): void
    {
        $this->assertSame('', GraphiqueAnnuel::dessiner([], 'jours', 'Titre', 'Description'));
    }

    public function testSvgAccessibleEtTitreEchappe(): void
    {
        $periodes = [[
            'type'        => 'reference',
            'annee_debut' => 2000,
            'annee_fin'   => 2001,
            'moyenne'     => 5.0,
            'annees'      => [2000 => 4.0, 2001 => 6.0],
        ]];

        $svg = GraphiqueAnnuel::dessiner($periodes, 'jours', '<script>Gel</script>', 'Description');

        $this->assertStringContainsString('role="img"', $svg);
        $this->assertStringContainsString('&lt;script&gt;Gel&lt;/script&gt;', $svg);
        $this->assertStringNotContainsString('<script>', $svg);
    }

    public function testCourbeDuSecondModeleSeulementSiElleExiste(): void
    {
        $projection = [
            'type'        => 'projection',
            'annee_debut' => 2040,
            'annee_fin'   => 2041,
            'moyenne'     => 5.0,
            'source'      => 'MRI_anomalie_corrige',
            'annees'      => [2040 => 4.0, 2041 => 6.0],
        ];
        $sansSecond = GraphiqueAnnuel::dessiner([$projection], 'jours', 'Titre', 'Description');

        // EC-Earth à 30 jours : l'axe monte jusqu'à 30, même si sa courbe est cachée au départ
        $projection['modeles'] = [
            'MRI_AGCM3_2_S' => ['source' => 'MRI_anomalie_corrige', 'annees' => [2040 => 4.0, 2041 => 6.0]],
            'EC_Earth3P_HR' => ['source' => 'EC_Earth_anomalie_corrige', 'annees' => [2040 => 30.0, 2041 => 28.0]],
        ];
        $avecSecond = GraphiqueAnnuel::dessiner([$projection], 'jours', 'Titre', 'Description');

        $this->assertStringNotContainsString('autre-modele', $sansSecond);
        $this->assertSame(1, substr_count($avecSecond, 'class="courbe autre-modele"'));
        $this->assertStringContainsString('>30</text>', $avecSecond);
        // Les points et bulles de MRI corrigé portent la classe de leur série (pour les filtres)
        $this->assertStringContainsString('class="point-groupe fut"', $avecSecond);
    }
}
