<?php

use App\Libraries\EchelleFourchette;
use CodeIgniter\Test\CIUnitTestCase;

/** Schéma de la fourchette des modèles (App\Libraries\EchelleFourchette, D12). */
final class EchelleFourchetteTest extends CIUnitTestCase
{
    /** Deux modèles corrigés, comme dans l'exemple du contrat d'interface. */
    private const MODELES = [
        ['libelle' => 'MRI corrigé', 'valeur' => 23.9, 'classe' => 'fut'],
        ['libelle' => 'EC-Earth corrigé', 'valeur' => 21.5, 'classe' => 'autre'],
    ];

    public function testRienSansSecondModele(): void
    {
        // Un seul modèle avec une valeur : pas de fourchette à montrer
        $modeles = [self::MODELES[0], ['libelle' => 'EC-Earth corrigé', 'valeur' => null, 'classe' => 'autre']];
        $this->assertSame('', EchelleFourchette::dessiner(30.9, '1991-2020', '2040-2049', $modeles, 'jours/an'));
        // Pas de valeur pour le passé : rien non plus
        $this->assertSame('', EchelleFourchette::dessiner(null, '1991-2020', '2040-2049', self::MODELES, 'jours/an'));
    }

    public function testSvgAccessibleAvecLesValeurs(): void
    {
        $svg = EchelleFourchette::dessiner(30.9, '1991-2020', '2040-2049', self::MODELES, 'jours/an');

        $this->assertStringStartsWith('<svg class="echelle"', $svg);
        $this->assertStringContainsString('role="img"', $svg);
        // La description lue par les lecteurs d'écran donne l'écart entre les modèles (23,9 - 21,5)
        $this->assertStringContainsString('Écart entre les modèles : 2,4 jours/an', $svg);
        // Une bande (la fourchette) et trois points : le passé et les deux modèles
        $this->assertSame(1, substr_count($svg, '<rect class="plage"'));
        $this->assertSame(3, substr_count($svg, '<circle'));
    }

    public function testModelesIdentiquesBandeVisible(): void
    {
        // Même valeur pour les deux modèles : la bande garde une largeur minimale de 4
        $modeles = [self::MODELES[0], ['libelle' => 'EC-Earth corrigé', 'valeur' => 23.9, 'classe' => 'autre']];
        $svg     = EchelleFourchette::dessiner(30.9, '1991-2020', '2040-2049', $modeles, 'jours/an');

        $this->assertStringContainsString('width="4.0"', $svg);
    }
}
