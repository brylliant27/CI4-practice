<?php

namespace App\Controllers;

use App\Libraries\Indicateurs;
use App\Models\CommuneModel;
use App\Models\CultureModel;
use App\Models\TempsModel;

/** Page d'accueil : choix d'une commune, d'une culture et d'un indicateur. */
class Accueil extends BaseController
{
    public function index(): string
    {
        $efface = $this->request->getGet('efface');

        return view('accueil', [
            'communes'    => model(CommuneModel::class)->pourFormulaire(),
            'cultures'    => model(CultureModel::class)->pourFormulaire(),
            'indicateurs' => Indicateurs::pourFormulaire(),
            'horizons'    => model(TempsModel::class)->horizons(),
            'efface'      => ctype_digit((string) $efface) ? (int) $efface : null,
        ]);
    }
}
