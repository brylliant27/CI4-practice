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

        // Sorties de Python dans des fichiers temporaires, et non dans des tubes : sous Windows, un tube
        // lu avec stream_select() ne rend que ses 8 192 premiers octets, et une réponse plus longue
        // bloquait PHP et Python (sans que le délai ne joue). Un fichier n'est jamais « plein ».
        $fichierSortie  = tempnam(sys_get_temp_dir(), 'calcul_');
        $fichierErreurs = tempnam(sys_get_temp_dir(), 'calcul_');
        if ($fichierSortie === false || $fichierErreurs === false) {
            throw new RuntimeException('Module de calcul : impossible de créer les fichiers temporaires.');
        }

        try {
            // Tableau de commande : pas de shell, donc pas d'injection possible par les arguments.
            $processus = proc_open(
                [$this->python, $script],
                [0 => ['pipe', 'r'], 1 => ['file', $fichierSortie, 'w'], 2 => ['file', $fichierErreurs, 'w']],
                $tubes
            );
            if (! is_resource($processus)) {
                throw new RuntimeException("Impossible de lancer « {$this->python} ».");
            }

            // Le module lit TOUTE l'entrée avant d'écrire quoi que ce soit : on peut écrire d'un bloc.
            fwrite($tubes[0], $entree);
            fclose($tubes[0]);

            [$code, $delaiDepasse] = $this->attendreFin($processus);
            if ($delaiDepasse) {
                throw new RuntimeException('Module de calcul : délai de ' . self::DELAI_MAX_S . ' s dépassé.');
            }

            $sortie  = (string) file_get_contents($fichierSortie);
            $erreurs = (string) file_get_contents($fichierErreurs);
        } finally {
            @unlink($fichierSortie);
            @unlink($fichierErreurs);
        }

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
     * Attend la fin du processus Python, au plus DELAI_MAX_S secondes ; au-delà, il est arrêté.
     * Ses sorties vont dans des fichiers : il n'y a rien à lire pendant l'attente.
     *
     * @param resource $processus
     *
     * @return array{0: int, 1: bool} code de sortie, délai dépassé
     */
    private function attendreFin($processus): array
    {
        $limite = microtime(true) + self::DELAI_MAX_S;

        // Le code de sortie n'est donné qu'une fois, par le premier proc_get_status() qui voit le
        // processus terminé (proc_close() rend ensuite -1) : on le garde à ce moment-là.
        while (($etat = proc_get_status($processus))['running']) {
            if (microtime(true) >= $limite) {
                proc_terminate($processus);
                proc_close($processus);

                return [-1, true];
            }
            usleep(20_000);
        }
        proc_close($processus);

        return [(int) $etat['exitcode'], false];
    }
}
