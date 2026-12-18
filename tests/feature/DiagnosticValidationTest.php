<?php

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Sécurité : les paramètres de l'URL sont refusés avant tout appel à la base ou à l'API
 * (App\Controllers\Diagnostic, voir docs/decisions.md D10).
 */
final class DiagnosticValidationTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    public function testCommuneQuiNEstPasUnNombre(): void
    {
        $resultat = $this->get('diagnostic?commune=abc&culture=4&indicateur=jours_gel');

        $resultat->assertStatus(400);
        $resultat->assertSee('Choisissez une commune, une culture et un indicateur');
    }

    public function testIndicateurInconnu(): void
    {
        $resultat = $this->get('diagnostic?commune=13&culture=4&indicateur=nimporte');

        $resultat->assertStatus(400);
    }
}
