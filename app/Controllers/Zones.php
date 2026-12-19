<?php

namespace App\Controllers;

use CodeIgniter\HTTP\ResponseInterface;

/** Décalage des zones de culture : /zones?culture=9 */
class Zones extends BaseController
{
    /** Écrit par calcul/zones/calculer_zones.py */
    private const RESULTATS = ROOTPATH . 'calcul/zones/resultats.json';

    /** Culture affichée en arrivant sur la page : la vigne. */
    private const CULTURE_DEFAUT = 9;

    public function index(): ResponseInterface|string
    {
        $donnees = is_file(self::RESULTATS) ? json_decode(file_get_contents(self::RESULTATS), true) : null;
        if (! is_array($donnees)) {
            return $this->pageErreur(500, 'Les zones de culture n\'ont pas encore été calculées.');
        }

        // La culture vient de l'URL : on n'accepte que celles du fichier
        $cultures = array_column($donnees['cultures'], null, 'id');
        $choix    = $this->request->getGet('culture') ?? self::CULTURE_DEFAUT;
        if (! is_scalar($choix) || ! isset($cultures[$choix])) {
            return $this->pageErreur(404, 'Cette culture n\'est pas disponible sur la carte.');
        }

        return view('zones', ['donnees' => $donnees, 'cultures' => $cultures, 'culture' => $cultures[$choix]]);
    }
}
