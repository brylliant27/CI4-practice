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

    public function testFourchetteDesDeuxModeles(): void
    {
        $ensemble = ['moyenne' => 22.7, 'min' => 21.5, 'max' => 23.9, 'nb_modeles' => 2];

        $this->assertSame('entre 21,5 et 23,9 jours/an', Indicateurs::fourchette($ensemble, 'jours/an'));
    }

    public function testFourchetteAbsenteAvecUnSeulModele(): void
    {
        // Repli : EC-Earth en échec, l'ensemble vaut MRI corrigé (min = max = moyenne)
        $ensemble = ['moyenne' => 23.9, 'min' => 23.9, 'max' => 23.9, 'nb_modeles' => 1];

        $this->assertNull(Indicateurs::fourchette($ensemble, 'jours/an'));
    }

    public function testFourchetteAbsenteSansEnsemble(): void
    {
        // Projection non corrigée (MRI brut) : pas de clé « ensemble »
        $this->assertNull(Indicateurs::fourchette(null, 'jours/an'));
    }

    public function testFourchetteQuandLesDeuxModelesSAccordent(): void
    {
        $ensemble = ['moyenne' => 3.0, 'min' => 3.0, 'max' => 3.0, 'nb_modeles' => 2];

        $this->assertSame('3 jours/an pour les 2 modèles', Indicateurs::fourchette($ensemble, 'jours/an'));
    }
}
