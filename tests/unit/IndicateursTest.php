<?php

use App\Libraries\Indicateurs;
use CodeIgniter\Test\CIUnitTestCase;

/** Phrases d'évolution et moyenne de référence (App\Libraries\Indicateurs). */
final class IndicateursTest extends CIUnitTestCase
{
    public function testEvolutionAnnonceLeNombreDeJoursEnMoins(): void
    {
        $phrase = Indicateurs::evolution('jours_gel', 10.0, 4.0, 'jours');

        $this->assertStringStartsWith('Environ 6 jours de gel de moins par an', $phrase);
    }

    public function testEvolutionStableQuandLEcartEstInferieurAUnJour(): void
    {
        $phrase = Indicateurs::evolution('jours_gel', 10.0, 10.4, 'jours');

        $this->assertStringContainsString('resterait globalement stable', $phrase);
    }

    public function testEvolutionNonCalculableSansValeurFuture(): void
    {
        $phrase = Indicateurs::evolution('jours_gel', 10.0, null);

        $this->assertStringStartsWith('Évolution non calculable', $phrase);
    }

    public function testMoyenneDeReferenceIgnoreLesAnneesManquantesEtLesProjections(): void
    {
        $periodes = [
            ['type' => 'reference', 'annees' => [2000 => 2.0, 2001 => null, 2002 => 4.0]],
            ['type' => 'projection', 'annees' => [2040 => 100.0]],
        ];

        $this->assertSame(3.0, Indicateurs::moyenneDesAnnees($periodes, 'reference'));
    }
}
