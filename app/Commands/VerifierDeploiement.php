<?php

namespace App\Commands;

use App\Libraries\ClimateApi;
use App\Libraries\ModuleCalcul;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

/**
 * Vérifie en une commande que le serveur peut faire tourner l'application :
 *
 *     php spark deploiement:verifier
 *
 * À lancer en SSH sur Alwaysdata après chaque déploiement (voir docs/deploiement.md).
 * Chaque ligne teste UNE chose : en cas d'échec, on sait tout de suite où chercher.
 */
class VerifierDeploiement extends BaseCommand
{
    protected $group       = 'Équipe 04';
    protected $name        = 'deploiement:verifier';
    protected $description = 'Vérifie PHP, Python, le module de calcul, la base et l\'API Open-Meteo.';

    private int $echecs = 0;

    public function run(array $params)
    {
        CLI::write('Vérification du déploiement (environnement : ' . ENVIRONMENT . ')', 'yellow');

        $this->verifier('PHP ≥ 8.2', static fn () => version_compare(PHP_VERSION, '8.2', '>=') ? PHP_VERSION : false);
        foreach (['intl', 'mbstring', 'curl', 'mysqli'] as $ext) {
            $this->verifier("Extension PHP {$ext}", static fn () => extension_loaded($ext));
        }
        $this->verifier('Dossier writable/ accessible en écriture', static fn () => is_writable(WRITEPATH));
        $this->verifier('proc_open autorisé (appel du module Python)', static fn () => function_exists('proc_open')
            && ! in_array('proc_open', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true));

        $this->verifier('Module de calcul DATA (calcul/calculer.py)', static function () {
            // Deux jours de 2015, dont un à -5 °C : la culture (seuil de gel 0 °C) a 1 jour de gel cette année-là.
            $series = [
                ['id_commune' => 0, 'date' => '2015-01-01', 't_min' => -5.0, 't_max' => 2.0, 't_moy' => -1.5, 'precip' => 0.0, 'et0' => null],
                ['id_commune' => 0, 'date' => '2015-07-01', 't_min' => 18.0, 't_max' => 30.0, 't_moy' => 24.0, 'precip' => 2.0, 'et0' => null],
            ];
            $res = (new ModuleCalcul())->calculer(
                ['nom' => 'contrôle', 'seuil_gel_c' => 0, 'seuil_stress_thermique_c' => 35, 't_base_c' => 6,
                    't_opt_min_c' => 20, 't_opt_max_c' => 25],
                [['id_temps' => 1, 'libelle' => 'contrôle', 'annee_debut' => 2015, 'annee_fin' => 2015, 'series' => $series]]
            );
            $gel = $res['jours_gel']['periodes']['1']['moyenne'] ?? null;

            return $gel == 1 ? count($res) . ' indicateurs, jours de gel = 1 (attendu)' : false;
        });

        $this->verifier('Base de données : référentiels peuplés', static function () {
            $db     = db_connect();
            $compte = [];
            foreach (['dim_commune', 'dim_culture', 'dim_temps', 'dim_modele'] as $table) {
                $compte[] = $table . ' = ' . $db->table($table)->countAllResults();
            }
            $db->table('fact_indicateur')->countAllResults(); // la table de faits doit exister
            $db->table('fact_indicateur_annuel')->countAllResults(); // et celle des valeurs année par année

            return implode(', ', $compte);
        });

        $this->verifier('API Open-Meteo joignable depuis le serveur', static function () {
            $reponse = (new ClimateApi())->fetch(43.6, 1.44, '2015-01-01', '2015-01-07');

            return count($reponse['daily']['time'] ?? []) === 7 ? '7 jours reçus' : false;
        });

        CLI::newLine();
        if ($this->echecs > 0) {
            CLI::error("{$this->echecs} vérification(s) en échec : voir docs/deploiement.md, « Quand ça ne marche pas ».");

            return EXIT_ERROR;
        }
        CLI::write('Tout est prêt.', 'green');

        return EXIT_SUCCESS;
    }

    /** @param callable(): (bool|string) $test vrai, ou un détail à afficher ; faux = échec */
    private function verifier(string $libelle, callable $test): void
    {
        try {
            $resultat = $test();
        } catch (Throwable $e) {
            $resultat = false;
            $libelle .= ' — ' . $e->getMessage();
        }

        if ($resultat === false) {
            $this->echecs++;
            CLI::write('  ✗ ' . $libelle, 'red');

            return;
        }
        CLI::write('  ✓ ' . $libelle . (is_string($resultat) ? " ({$resultat})" : ''), 'green');
    }
}
