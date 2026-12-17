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
}
