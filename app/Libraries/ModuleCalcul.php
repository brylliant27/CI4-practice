<?php

namespace App\Libraries;

use RuntimeException;

/**
 * Appelle le module de calcul du pôle DATA (calcul/calculer.py) et son module de correction
 * des projections par la méthode des anomalies (calcul/correction.py) : corriger() pour MRI seul,
 * corrigerModeles() pour plusieurs modèles et leur ensemble.
 *
 *   PHP ──(JSON sur l'entrée standard : culture + séries du contrat v1.0)──► Python
 *   PHP ◄──(une ligne JSON sur la sortie standard : indicateurs calculés)──── Python
 *
 * Le module Python ne touche ni à la base ni à l'API : le pôle DEV fournit les séries,
 * le pôle DATA renvoie les valeurs, et ServiceDiagnostic les enregistre dans fact_indicateur.
 * Format détaillé : calcul/README.md.
 *
 * Réglages (.env) :
 *   calcul.python = python      commande Python (sur Alwaysdata : chemin absolu donné par « command -v python »)
 */
class ModuleCalcul
{
    /** Au-delà, on abandonne : le calcul de 2 × 10 ans prend moins d'une seconde. */
    private const DELAI_MAX_S = 30;

    private string $python;
    private string $script;
    private string $scriptCorrection;

    public function __construct(?string $python = null, ?string $script = null, ?string $scriptCorrection = null)
    {
        $this->python           = $python ?? (string) env('calcul.python', 'python');
        $this->script           = $script ?? ROOTPATH . 'calcul' . DIRECTORY_SEPARATOR . 'calculer.py';
        $this->scriptCorrection = $scriptCorrection ?? ROOTPATH . 'calcul' . DIRECTORY_SEPARATOR . 'correction.py';
    }

    /**
     * @param array<string, mixed> $culture  ligne de dim_culture
     * @param list<array{id_temps: int, libelle: string, annee_debut: int, annee_fin: int, series: list<array<string, mixed>>}> $periodes
     *
     * @return array<string, array<string, mixed>> par code d'indicateur :
     *     libelle, unite, calculable, message, periodes[id_temps] = {moyenne, annees[annee] = valeur}
     *
     * @throws RuntimeException module introuvable, trop long, ou réponse inexploitable
     */
    public function calculer(array $culture, array $periodes): array
    {
        $entree  = json_encode(['culture' => $culture, 'periodes' => $periodes], JSON_THROW_ON_ERROR);
        $reponse = $this->executer($entree);

        if (($reponse['statut'] ?? null) !== 'ok' || ! is_array($reponse['indicateurs'] ?? null)) {
            throw new RuntimeException('Module de calcul : ' . ($reponse['message'] ?? 'réponse inattendue.'));
        }

        return $reponse['indicateurs'];
    }

    /**
     * Corrige les projections de MRI par la méthode des anomalies (calcul/correction.py) :
     * delta = moyenne ERA5 - moyenne MRI sur TOUTES les périodes de référence, puis
     * corrigé = max(0, MRI + delta) pour chaque année des périodes de projection.
     *
     * @param array<string, array<string, mixed>> $mri      indicateurs renvoyés par calculer() pour MRI (toutes les périodes)
     * @param array<string, array<string, mixed>> $era5     indicateurs renvoyés par calculer() pour ERA5 (périodes de référence)
     * @param list<array<string, mixed>>          $periodes lignes de dim_temps : seuls id_temps et type_periode servent
     *
     * @return array<string, array<string, mixed>> par code d'indicateur : calculable, message, delta {era5, mri, valeur},
     *     periodes[id_temps] = {moyenne, annees, brut {moyenne, annees}, evolution} (projections seulement)
     *
     * @throws RuntimeException module introuvable, trop long, entrée refusée (aucune période de référence ou de projection) ou réponse inexploitable
     */
    public function corriger(array $mri, array $era5, array $periodes): array
    {
        $entree = json_encode([
            'mri'      => $mri,
            'era5'     => $era5,
            'periodes' => array_map(static fn (array $p) => [
                'id_temps'     => (int) $p['id_temps'],
                'type_periode' => (string) $p['type_periode'],
            ], $periodes),
        ], JSON_THROW_ON_ERROR);
        $reponse = $this->executer($entree, $this->scriptCorrection);

        if (($reponse['statut'] ?? null) !== 'ok' || ! is_array($reponse['indicateurs'] ?? null)) {
            throw new RuntimeException('Correction des projections : ' . ($reponse['message'] ?? 'réponse inattendue.'));
        }

        return $reponse['indicateurs'];
    }

    /**
     * Corrige les projections de PLUSIEURS modèles par la méthode des anomalies (calcul/correction.py,
     * forme {"modeles": ...}) : chaque modèle est corrigé séparément avec la même référence ERA5, puis
     * les modèles corrigés sont combinés (moyenne, min, max). L'ensemble n'est pas enregistré en base.
     *
     * @param array<string, array<string, array<string, mixed>>> $modeles  [code du modèle => indicateurs renvoyés par calculer() pour ce modèle (toutes les périodes)]
     * @param array<string, array<string, mixed>>                $era5     indicateurs renvoyés par calculer() pour ERA5 (périodes de référence)
     * @param list<array<string, mixed>>                         $periodes lignes de dim_temps : seuls id_temps et type_periode servent
     *
     * @return array<string, array<string, mixed>> par code d'indicateur : calculable, message, nb_modeles,
     *     modeles_absents, modeles[code du modèle] = {calculable, message, delta {era5, modele, valeur}, periodes},
     *     ensemble = {periodes[id_temps] = {moyenne, min, max, evolution, nb_modeles, annees}} (null si non calculable)
     *
     * @throws RuntimeException module introuvable, trop long, entrée refusée (aucun modèle, aucune période de référence ou de projection) ou réponse inexploitable
     */
    public function corrigerModeles(array $modeles, array $era5, array $periodes): array
    {
        // json_encode écrit un tableau PHP vide sous la forme [] (une liste) : le Python attend un objet {}.
        $objet  = static fn (array $tableau): array|object => $tableau === [] ? new \stdClass() : $tableau;
        $entree = json_encode([
            'modeles'  => $objet(array_map($objet, $modeles)),
            'era5'     => $objet($era5),
            'periodes' => array_map(static fn (array $p) => [
                'id_temps'     => (int) $p['id_temps'],
                'type_periode' => (string) $p['type_periode'],
            ], $periodes),
        ], JSON_THROW_ON_ERROR);
        $reponse = $this->executer($entree, $this->scriptCorrection);

        if (($reponse['statut'] ?? null) !== 'ok' || ! is_array($reponse['indicateurs'] ?? null)) {
            throw new RuntimeException('Correction des projections (plusieurs modèles) : ' . ($reponse['message'] ?? 'réponse inattendue.'));
        }

        return $reponse['indicateurs'];
    }

    /**
     * @param string|null $script le script Python à lancer (calculer.py par défaut)
     *
     * @return array<string, mixed> la réponse JSON décodée
     */
    private function executer(string $entree, ?string $script = null): array
    {
        $script ??= $this->script;
        if (! is_file($script)) {
            throw new RuntimeException("Module de calcul introuvable : {$script}");
        }

        // Tableau de commande : pas de shell, donc pas d'injection possible par les arguments.
        $processus = proc_open(
            [$this->python, $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $tubes
        );
        if (! is_resource($processus)) {
            throw new RuntimeException("Impossible de lancer « {$this->python} ».");
        }

        // Le module lit TOUTE l'entrée avant d'écrire quoi que ce soit : on peut écrire d'un bloc.
        fwrite($tubes[0], $entree);
        fclose($tubes[0]);

        [$sortie, $erreurs, $delaiDepasse] = $this->lireAvecDelai($tubes[1], $tubes[2]);
        fclose($tubes[1]);
        fclose($tubes[2]);

        if ($delaiDepasse) {
            proc_terminate($processus);
            proc_close($processus);

            throw new RuntimeException('Module de calcul : délai de ' . self::DELAI_MAX_S . ' s dépassé.');
        }
        $code = proc_close($processus);

        $reponse = json_decode(trim($sortie), true);
        if (! is_array($reponse)) {
            // Python absent, erreur de syntaxe, print() parasite... : stderr dit pourquoi
            log_message('error', "Module de calcul (code {$code}) : {$erreurs}");

            throw new RuntimeException("Module de calcul : réponse illisible (code {$code}). " . mb_substr(trim($erreurs), -300));
        }
        if (trim($erreurs) !== '') {
            log_message('warning', "Module de calcul (stderr) : {$erreurs}");
        }

        return $reponse;
    }

    /**
     * Lit stdout et stderr en même temps (sinon un tube plein bloquerait les deux processus).
     *
     * @param resource $stdout
     * @param resource $stderr
     *
     * @return array{0: string, 1: string, 2: bool} sortie, erreurs, délai dépassé
     */
    private function lireAvecDelai($stdout, $stderr): array
    {
        $tampons = [(int) $stdout => '', (int) $stderr => ''];
        $ouverts = [$stdout, $stderr];
        $limite  = microtime(true) + self::DELAI_MAX_S;

        while ($ouverts !== []) {
            $reste = $limite - microtime(true);
            if ($reste <= 0) {
                return [$tampons[(int) $stdout], $tampons[(int) $stderr], true];
            }
            $lecture = $ouverts;
            $rien    = null;
            if (stream_select($lecture, $rien, $rien, (int) $reste, 200_000) === false) {
                break;
            }
            foreach ($lecture as $tube) {
                $morceau = fread($tube, 65536);
                if ($morceau === '' || $morceau === false) {
                    if (feof($tube)) {
                        $ouverts = array_values(array_filter($ouverts, static fn ($t) => $t !== $tube));
                    }

                    continue;
                }
                $tampons[(int) $tube] .= $morceau;
            }
        }

        return [$tampons[(int) $stdout], $tampons[(int) $stderr], false];
    }
}
