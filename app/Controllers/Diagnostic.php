<?php

namespace App\Controllers;

use App\Libraries\Indicateurs;
use App\Libraries\ServiceDiagnostic;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use RuntimeException;

/** Résultat du diagnostic : /diagnostic?commune=13&culture=4&indicateur=jours_gel */
class Diagnostic extends BaseController
{
    public function index(): ResponseInterface|string
    {
        $entrees = [
            'commune'    => $this->request->getGet('commune'),
            'culture'    => $this->request->getGet('culture'),
            'indicateur' => $this->request->getGet('indicateur'),
        ];

        // Les paramètres viennent de l'URL, que n'importe qui peut modifier :
        // on n'accepte que des entiers positifs (et le Query Builder échappe le reste),
        // et un code d'indicateur qui figure dans la liste de Indicateurs.php.
        if (! $this->validateData($entrees, [
            'commune'    => 'required|is_natural_no_zero',
            'culture'    => 'required|is_natural_no_zero',
            'indicateur' => 'required|in_list[' . implode(',', array_keys(Indicateurs::DEFINITIONS)) . ']',
        ])) {
            return $this->pageErreur(400, 'Choisissez une commune, une culture et un indicateur dans la liste.');
        }

        try {
            $resultat = (new ServiceDiagnostic())->executer(
                $this->idVisiteur(),
                (int) $entrees['commune'],
                (int) $entrees['culture']
            );
        } catch (InvalidArgumentException $e) {
            return $this->pageErreur(404, $e->getMessage());
        } catch (RuntimeException $e) {
            // Le détail (chemins du serveur, sortie de Python, réponse de l'API) aide l'équipe
            // mais ne doit pas être montré aux visiteurs : il ne va que dans writable/logs/.
            log_message('error', 'Diagnostic impossible : ' . $e->getMessage());

            return $this->pageErreur(502, 'Le diagnostic n\'a pas pu être calculé : les données climatiques'
                . ' ou le module de calcul sont momentanément indisponibles. Réessayez dans quelques instants.');
        }

        // L'indicateur est dans la liste du pôle DEV, mais le module DATA doit aussi l'avoir calculé
        $code = $entrees['indicateur'];
        if (! isset($resultat['resultats']['indicateurs'][$code])) {
            return $this->pageErreur(404, 'Cet indicateur n\'est pas calculé par le module de calcul.');
        }

        return view('diagnostic', $resultat + ['code' => $code]);
    }
}
