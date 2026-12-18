<?php

namespace App\Libraries;

use CodeIgniter\HTTP\Exceptions\HTTPException;
use RuntimeException;

/**
 * Client de l'API Open-Meteo Climate (pôle DEV).
 *
 * Toujours appelé CÔTÉ SERVEUR, jamais depuis le navigateur. Il :
 *  - demande les 5 variables journalières du contrat d'interface, et refuse une réponse
 *    où il en manque une (avant de la mettre en cache) ;
 *  - met chaque réponse en cache 30 jours (les projections ne changent pas, et le
 *    quota gratuit est partagé par toute l'IUT) ;
 *  - réessaie deux fois si l'API répond 429 (trop de requêtes) ;
 *  - attend au plus 10 s la connexion et 30 s la réponse, puis abandonne avec un message clair ;
 *  - utilise la clé de la promo si OPENMETEO_API_KEY est définie dans .env
 *    (jamais dans le code), et revient à l'API gratuite si la clé est refusée.
 *
 * Open-Meteo applique par défaut une correction de biais : on ne la désactive pas.
 */
class ClimateApi
{
    public const URL           = 'https://climate-api.open-meteo.com/v1/climate';
    public const MODELE_DEFAUT = 'MRI_AGCM3_2_S';
    /** Second modèle climatique, pour la fourchette d'incertitude (vérifié : il renvoie les 5 variables). */
    public const MODELE_SECOND = 'EC_Earth3P_HR';
    public const URL_ARCHIVE         = 'https://archive-api.open-meteo.com/v1/archive';
    public const MODELE_OBSERVATIONS = 'era5_seamless';

    /** Variables journalières demandées : celles du contrat d'interface v1.0. */
    public const VARIABLES = [
        'temperature_2m_min',
        'temperature_2m_max',
        'temperature_2m_mean',
        'precipitation_sum',
        'et0_fao_evapotranspiration_sum',
    ];

    private const DUREE_CACHE  = 30 * DAY;
    private const ATTENTES_429 = [2, 5]; // secondes d'attente avant chaque nouvel essai
    private const DUREE_CACHE_OBS = 365 * DAY; // le passé ne change pas

    /**
     * @return array<string, mixed> la réponse JSON décodée (avec son bloc "daily")
     *
     * @throws RuntimeException si l'API ne répond pas correctement ou si une variable manque
     */
    public function fetch(
        float $latitude,
        float $longitude,
        string $startDate,
        string $endDate,
        string $model = self::MODELE_DEFAUT
    ): array {
        $params = [
            'latitude'   => $latitude,
            'longitude'  => $longitude,
            'start_date' => $startDate,
            'end_date'   => $endDate,
            'models'     => $model,
            'daily'      => implode(',', self::VARIABLES),
            'timezone'   => 'Europe/Paris',
        ];

        // La clé API n'entre pas dans la clé du cache : la réponse est la même.
        $cleCache = 'openmeteo_' . md5(json_encode($params));
        $enCache  = cache($cleCache);
        if (is_array($enCache)) {
            return $enCache;
        }

        $data = $this->appeler($params);

        // Même contrôle que pour ERA5 : une variable absente deviendrait une colonne vide sans erreur
        // (SeriesClimat::depuisApi), et le calcul porterait alors sur des journées « manquantes ».
        self::verifierVariables($data, "Modèle {$model}");
        cache()->save($cleCache, $data, self::DUREE_CACHE);

        return $data;
    }

    /**
     * Observations passées (réanalyse ERA5), au MÊME format de réponse que fetch() :
     * un bloc "daily" avec les mêmes variables, donc SeriesClimat::depuisApi() les lit sans changement.
     *
     * @return array<string, mixed> la réponse JSON décodée (avec son bloc "daily")
     *
     * @throws RuntimeException si l'API ne répond pas correctement ou si une variable manque
     */
    public function fetchObservations(
        float $latitude,
        float $longitude,
        string $startDate,
        string $endDate
    ): array {
        $params = [
            'latitude'   => $latitude,
            'longitude'  => $longitude,
            'start_date' => $startDate,
            'end_date'   => $endDate,
            'models'     => self::MODELE_OBSERVATIONS,
            'daily'      => implode(',', self::VARIABLES),
            'timezone'   => 'Europe/Paris', // même fuseau que fetch() : mêmes limites de journée
        ];

        // Clé SANS modèle : les observations ne dépendent d'aucun modèle climatique.
        // Elle ne dépend que du lieu, de la période et des variables.
        $cleCache = 'openmeteo_obs_' . md5(json_encode([$latitude, $longitude, $startDate, $endDate, self::VARIABLES]));
        $enCache  = cache($cleCache);
        if (is_array($enCache)) {
            return $enCache;
        }

        $data = $this->appeler($params, self::URL_ARCHIVE);

        // depuisApi() transforme une variable absente en colonne vide, sans erreur :
        // on refuse ici, AVANT de mettre en cache, une réponse qui n'aurait pas le même format que MRI.
        self::verifierVariables($data, 'Observations ERA5');

        cache()->save($cleCache, $data, self::DUREE_CACHE_OBS);

        return $data;
    }

    /**
     * Vérifie que la réponse contient les 5 variables du contrat (VARIABLES) dans son bloc "daily".
     *
     * @param array<string, mixed> $data    réponse décodée d'Open-Meteo
     * @param string               $origine début du message d'erreur (« Modèle EC_Earth3P_HR », « Observations ERA5 »)
     *
     * @throws RuntimeException si une variable est absente
     */
    private static function verifierVariables(array $data, string $origine): void
    {
        foreach (self::VARIABLES as $variable) {
            if (! is_array($data['daily'][$variable] ?? null)) {
                throw new RuntimeException("{$origine} : la variable « {$variable} » est absente de la réponse.");
            }
        }
    }


    /** @return array<string, mixed> */
    protected function appeler(array $params, string $urlBase = self::URL): array
    {
        $cleApi  = env('OPENMETEO_API_KEY') ?: null;
        $essais  = [0, ...self::ATTENTES_429];
        $dernier = '';

        while ($essais !== []) {
            $attente = array_shift($essais);
            if ($attente > 0) {
                sleep($attente);
            }

            // Avec la clé : serveurs réservés « customer- », sans limite par adresse IP.
                        $url   = $cleApi ? str_replace('https://', 'https://customer-', $urlBase) : $urlBase;
            $query = $cleApi ? $params + ['apikey' => $cleApi] : $params;

            try {
                $response = single_service('curlrequest', [
                    'timeout'         => 30,
                    'connect_timeout' => 10,
                    'http_errors'     => false,
                    'verify'          => env('CURL_CA_BUNDLE', true),
                ])->get($url, ['query' => $query]);
            } catch (HTTPException $e) {
                // Pas de réponse du tout (délai dépassé, serveur injoignable) : pas de nouvel essai,
                // l'attente serait trop longue. Le message de cURL ne va que dans les logs.
                log_message('error', 'Open-Meteo injoignable : ' . $e->getMessage());

                throw new RuntimeException('L\'API Open-Meteo ne répond pas (délai dépassé ou connexion impossible).', 0, $e);
            }

            $code  = $response->getStatusCode();
            $corps = (string) $response->getBody();

            if ($code === 200) {
                $data = json_decode($corps, true);
                if (! is_array($data) || ! isset($data['daily']['time'])) {
                    throw new RuntimeException('Réponse inattendue de l\'API Open-Meteo (pas de bloc « daily »).');
                }

                return $data;
            }

            $raison  = json_decode($corps, true)['reason'] ?? substr($corps, 0, 200);
            $dernier = "HTTP {$code} : {$raison}";

            if ($code === 429) {
                continue; // quota momentanément dépassé : on patiente puis on réessaie
            }

            if ($cleApi !== null && in_array($code, [400, 401, 403], true) && stripos($raison, 'api key') !== false) {
                log_message('warning', 'Clé Open-Meteo refusée : retour à l\'API gratuite.');
                $cleApi = null;
                array_unshift($essais, 0); // nouvel essai immédiat, sans la clé

                continue;
            }

            break; // autre erreur (paramètres, panne) : inutile d'insister
        }

        throw new RuntimeException("L'API Open-Meteo n'a pas répondu correctement ({$dernier}).");
    }
}
