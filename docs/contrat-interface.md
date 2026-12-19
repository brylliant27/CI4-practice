# Contrat d'interface DEV → DATA — séries climatiques

| | |
|---|---|
| **Version** | **1.0** |
| **Date** | 24 novembre 2026 |
| **Équipe** | 04 — SAÉ 3.01 « Climat & Cultures » |
| **Produit par** | pôle DEV (`app/Libraries/SeriesClimat.php`) |
| **Utilisé par** | pôle DATA : module de calcul `calcul/calculer.py`, qui reçoit ces séries de l'application (format d'échange : `calcul/README.md`) |
| **Remplace** | l'échantillon de J2 (`writable/series_echantillons/`), retiré : longitude erronée (16,44 au lieu de 1,44) et dates réécrites par Excel (`10/1/2026`) |

**Frontière des rôles** : le pôle DEV livre les **séries** (une ligne par commune et par jour). Le pôle DATA en tire les **faits** (les indicateurs). Le test de ce contrat : le pôle DATA doit pouvoir calculer les jours de gel sur l'échantillon ci-dessous **sans poser de question au pôle DEV**.

---

## 1. Format d'une série

Une ligne = **une commune, un jour**. Les colonnes, dans cet ordre exact :

| Colonne | Type | Unité | Variable Open-Meteo d'origine | Peut être vide ? |
|---|---|---|---|---|
| `id_commune` | entier | identifiant de `dim_commune` | — | non |
| `date` | texte `AAAA-MM-JJ` | jour | `time` | non |
| `t_min` | décimal | °C | `temperature_2m_min` | oui |
| `t_max` | décimal | °C | `temperature_2m_max` | oui |
| `t_moy` | décimal | °C | `temperature_2m_mean` | oui |
| `precip` | décimal | mm/jour | `precipitation_sum` | oui |
| `et0` | décimal | mm/jour | `et0_fao_evapotranspiration_sum` | oui |

### Règles

1. **Dates au format ISO** `AAAA-MM-JJ` uniquement. Une autre forme (`1/10/2026`…) est refusée par le code.
2. **Valeur manquante = cellule vide** en CSV, `null` en JSON. Elle n'est **jamais remplacée par 0** : sinon un jour sans mesure deviendrait un jour de gel.
3. **CSV** : UTF-8 sans BOM, séparateur **virgule**, décimales avec un **point**, une ligne d'en-tête.
4. **Une série couvre une période continue** : un jour par ligne, dans l'ordre chronologique, années bissextiles comprises (29 février).
5. **Trois sources, un seul format** : l'Open-Meteo Climate API, modèles `MRI_AGCM3_2_S` et `EC_Earth3P_HR` (toutes les périodes ; correction de biais par défaut d'Open-Meteo, jamais désactivée ; un seul scénario d'émissions, proche du plus pessimiste) et, pour les périodes de **référence** seulement, les observations ERA5 de l'Open-Meteo Historical Weather API (`models=era5_seamless`). Les trois sources donnent **les mêmes colonnes et les mêmes unités** : le module de calcul reçoit des séries sans savoir d'où elles viennent. Une réponse de l'API où manque l'une des 5 variables est refusée (`ClimateApi`) et n'est pas mise en cache.
6. **Point de calcul** : latitude et longitude du centre de la commune, lues dans `dim_commune`.

> ⚠️ **`et0`** : le champ `et0_fao_evapotranspiration_sum` renvoie bien des millimètres (ce que la fiche d'amorçage niait). Mais les valeurs paraissent élevées : 2,01 mm le 1er janvier 2015 à Toulouse. Le retour du prof les juge nettement supérieures à un calcul de Hargreaves. La colonne est livrée, mais **elle n'est affichée nulle part** tant que le pôle DATA ne l'a pas contrôlée.

### Changements depuis le format de J2

| Avant (J2) | v1.0 | Pourquoi |
|---|---|---|
| `time`, `temperature_2m_min`… (noms de l'API) | `date`, `t_min`… | Noms du schéma en étoile (`Serie_Climat`) et du kit |
| pas d'`id_commune` | `id_commune` en 1ʳᵉ colonne | Le pôle DATA doit savoir de quelle commune vient chaque ligne |
| `rain_sum`, `shortwave_radiation_sum` | retirées | Aucun indicateur ne les utilise |
| latitude/longitude libres | commune choisie dans `dim_commune` | Plus de faute de frappe possible sur les coordonnées |

---

## 2. Échantillon réel

Produits par le code (route `/series`), **jamais retouchés à la main** :

- [`contrat-interface/echantillon-toulouse-2015.csv`](contrat-interface/echantillon-toulouse-2015.csv) : Toulouse (`id_commune` 13), du 1er janvier au 31 décembre 2015, 365 lignes, aucune valeur manquante ;
- [`contrat-interface/echantillon-toulouse-2015.json`](contrat-interface/echantillon-toulouse-2015.json) : les mêmes séries, avec les métadonnées (version du contrat, source, commune, unités).

```csv
id_commune,date,t_min,t_max,t_moy,precip,et0
13,2015-01-01,-0.1,7,3.1,0,2.01
13,2015-01-02,1.4,10.8,4.3,0,2.22
```

**Contrôle** : sur cet échantillon, avec un seuil de gel de 0 °C, on compte **8 jours de gel en 2015**. L'application affiche la même valeur pour 2015 (Toulouse × maïs grain).

> Ne pas ouvrir ni enregistrer ces fichiers avec Excel : il réécrit les dates et les décimales. Utiliser un éditeur de texte, ou dans Excel *Données → À partir d'un fichier texte/CSV*.

### Produire un autre échantillon

Application lancée (`php spark serve`), ouvrir `/series`, choisir une commune et une période (10 ans au plus), puis « Télécharger le CSV ». Ou directement :

```
http://localhost:8080/series/csv?commune=13&debut=2011-01-01&fin=2020-12-31
http://localhost:8080/series/json?commune=13&debut=2011-01-01&fin=2020-12-31
```

---

## 3. Résultat du module de calcul (DATA → DEV)

Le module `calcul/calculer.py` répond par **une ligne JSON**. Un appel traite les périodes d'**une seule source** : l'application le lance une fois pour MRI (toutes les périodes), une fois pour EC-Earth (toutes les périodes), puis une fois pour ERA5 (les périodes de référence). Un second module, `calcul/correction.py`, corrige ensuite les projections de chaque modèle et calcule leur ensemble (voir « Correction des projections par les anomalies »).

```json
{"statut": "ok",
 "indicateurs": {
   "<code_indicateur>": {
     "libelle": "Jours de gel", "unite": "jours/an", "calculable": true, "message": null,
     "periodes": {
       "<id_temps>": {"moyenne": 21.6,
                      "annees": {"2000": 22, "2001": 18, "...": "..."}}
     }
   }
 }}
```

| Champ | Contenu |
|---|---|
| `periodes` | Un objet par période de `dim_temps`, clé = `id_temps` (en texte). **Vide** si `calculable` vaut `false`. |
| `moyenne` | Moyenne de la période, arrondie à 1 décimale. **Inchangée** : c'est la même valeur qu'avant l'ajout de `annees`. |
| `annees` | Valeur de l'indicateur pour **chaque année de la période**, clé = l'année en texte (`"2010"`), arrondie à 1 décimale. |

### Règles

1. **La moyenne est calculée sur les valeurs annuelles non arrondies**, puis arrondie une fois. La moyenne de `annees` peut donc différer de `moyenne` d'au plus 0,1.
2. **Une année absente de la série** (aucune ligne pour cette année) n'apparaît pas dans `annees` et n'entre pas dans la moyenne.
3. **Une journée où la variable manque** n'est pas comptée : la valeur de l'année porte sur les journées disponibles. Le module ne signale pas le nombre de journées manquantes.
4. **Une année dont toutes les valeurs sont `null`** n'a pas de traitement particulier : elle reçoit ce que donne la fonction sur zéro journée exploitable (`0` pour un comptage ou un cumul) et **entre dans la moyenne**. À corriger côté DATA si l'équipe retient la règle D3 (« exclue de la moyenne »).
5. **Une période sans aucune journée** rend tous les indicateurs non calculables (`calculable` : `false` et `message`).

### La source n'est pas dans le JSON

Le module ne connaît pas la source de ses séries. **La source est celle de l'appel** : le PHP sait quel appel (MRI, EC-Earth ou ERA5) a produit quelle réponse. Il l'enregistre dans la colonne `id_modele` de la base et l'écrit dans le champ `source` de chaque période de la clé `resultats` de `ServiceDiagnostic::executer()` (voir plus bas).

| Source | `dim_modele.code` | Périodes | Où lire les valeurs |
|---|---|---|---|
| MRI (brut) | `MRI_AGCM3_2_S` | toutes (référence et projection) | la base ; champ `brut` des projections de `resultats` |
| EC-Earth (brut) | `EC_Earth3P_HR` | toutes (référence et projection) | la base ; `modeles.EC_Earth3P_HR.brut` des projections de `resultats` |
| ERA5 | `era5_seamless` | références seulement | la base ; références de `resultats` |
| MRI corrigé | `MRI_anomalie_corrige` | projections seulement | la base ; projections de `resultats` (champs principaux) |
| EC-Earth corrigé | `EC_Earth_anomalie_corrige` | projections seulement | la base ; `modeles.EC_Earth3P_HR` des projections de `resultats` |
| Ensemble des modèles corrigés | *aucun* (`source` = `ensemble_corrige`) | projections seulement | **pas dans la base** : recalculé à chaque diagnostic ; `ensemble` des projections de `resultats` |

### Correction des projections par les anomalies

Le module `calcul/correction.py` (Python pur, sans base ni réseau) recale les projections de chaque modèle sur les observations ERA5. Il reçoit les résultats de chaque modèle et d'ERA5 du module de calcul et la liste des périodes avec leur `type_periode`. Format d'échange : `calcul/README.md`.

Pour chaque modèle, **séparément**, et chaque indicateur calculable pour ce modèle et pour ERA5 :

1. `moyenne_ERA5` = moyenne de **toutes les valeurs annuelles** des périodes de type `reference` (par exemple 2000-2019), idem `moyenne_modèle` sur les mêmes périodes ;
2. `delta = moyenne_ERA5 − moyenne_modèle` (écart **additif**, pour les 7 indicateurs) ;
3. pour chaque année de projection : `valeur corrigée = max(0, valeur du modèle + delta)` (une valeur ne peut pas être négative) ;
4. la valeur d'une période = **moyenne de ses années corrigées**, arrondie à 1 décimale ;
5. `evolution` = moyenne corrigée de la projection − `moyenne_ERA5`.

Puis l'**ensemble** des modèles corrigés, pour chaque période de projection :

6. chaque année de l'ensemble = moyenne des modèles corrigés pour cette année ; `moyenne` = moyenne de ces années, arrondie à 1 décimale ;
7. `min` et `max` = la plus petite et la plus grande moyenne de période parmi les modèles corrigés ;
8. `evolution` = moyenne de l'ensemble − `moyenne_ERA5` ; `nb_modeles` = nombre de modèles corrigés pour cet indicateur.

Les périodes de référence et de projection sont lues dans `dim_temps` (`type_periode`), jamais écrites en dur. Un indicateur non calculable pour un modèle (ou pour ERA5) n'a pas de valeur corrigée pour ce modèle, et ce modèle n'entre pas dans l'ensemble. Avec un seul modèle corrigé, l'ensemble vaut ce modèle (`min` = `max` = `moyenne`).

**Limites** : le module travaille sur les valeurs déjà arrondies à 1 décimale (erreur d'au plus 0,1 par valeur). Après bornage à 0, la moyenne d'une période n'est plus « MRI + delta » : c'est la moyenne des années bornées.

### Résultat renvoyé par `executer()` : la clé `resultats`

La clé `resultats` remplace l'ancienne clé `annuel`. Elle contient un bloc `correction` et, par indicateur (même non calculable), ses périodes.

Les champs principaux (`source`, `moyenne`, `annees`, `brut`, `evolution`, `delta`) sont ceux de **MRI corrigé**, que lit la page actuelle. L'ensemble des modèles corrigés et le détail de chaque modèle sont dans des clés à part (`ensemble`, `modeles`, `nb_modeles`, `modeles_absents`), ajoutées le 18/12 (décision D12).

```json
"resultats": {
  "correction": {"corrige": true, "reference": {"annee_debut": 2000, "annee_fin": 2019}, "modele": "MRI_anomalie_corrige",
                 "nb_modeles": 2, "modeles": ["MRI_anomalie_corrige", "EC_Earth_anomalie_corrige"]},
  "indicateurs": {
    "jours_gel": {
      "libelle": "Jours de gel", "unite": "jours/an", "calculable": true,
      "corrige": true,
      "delta": {"era5": 31.9, "mri": 24.2, "valeur": 7.7},
      "nb_modeles": 2, "modeles_absents": [],
      "modeles": {
        "MRI_AGCM3_2_S": {"corrige": "MRI_anomalie_corrige", "calculable": true, "delta": {"era5": 31.9, "modele": 24.2, "valeur": 7.7}},
        "EC_Earth3P_HR": {"corrige": "EC_Earth_anomalie_corrige", "calculable": true, "delta": {"era5": 31.9, "modele": 28.4, "valeur": 3.5}}
      },
      "periodes": [
        {"id_temps": 1, "libelle": "2000-2009", "type": "reference", "annee_debut": 2000, "annee_fin": 2009,
         "source": "era5_seamless", "moyenne": 31.8, "annees": {"2000": 31, "2001": 26, "...": "..."}},
        {"id_temps": 3, "libelle": "2030-2039", "type": "projection", "annee_debut": 2030, "annee_fin": 2039,
         "source": "MRI_anomalie_corrige", "moyenne": 23.9, "annees": {"2030": 22.4, "...": "..."},
         "brut": {"source": "MRI_AGCM3_2_S", "moyenne": 16.2, "annees": {"2030": 14.7, "...": "..."}},
         "evolution": -7.9,
         "ensemble": {"source": "ensemble_corrige", "moyenne": 22.7, "min": 21.5, "max": 23.9, "evolution": -9.1,
                      "nb_modeles": 2, "annees": {"2030": 21.9, "...": "..."}},
         "modeles": {
           "MRI_AGCM3_2_S": {"source": "MRI_anomalie_corrige", "moyenne": 23.9, "evolution": -7.9, "annees": {"2030": 22.4, "...": "..."},
                             "brut": {"source": "MRI_AGCM3_2_S", "moyenne": 16.2, "annees": {"2030": 14.7, "...": "..."}}},
           "EC_Earth3P_HR": {"source": "EC_Earth_anomalie_corrige", "moyenne": 21.5, "evolution": -10.3, "annees": {"2030": 21.4, "...": "..."},
                             "brut": {"source": "EC_Earth3P_HR", "moyenne": 18.0, "annees": {"2030": 17.9, "...": "..."}}}
         }}
      ]
    }
  }
}
```

| Champ | Contenu |
|---|---|
| `corrige` (par indicateur) | `true` si les valeurs affichées sont corrigées (MRI et ERA5 calculables, correction réussie). |
| `delta` | `{era5, mri, valeur}` de la correction de MRI ; `null` si `corrige` vaut `false`. |
| `nb_modeles` (par indicateur) | Nombre de modèles corrigés utilisés pour cet indicateur ; `1` en MRI brut seul (repli), `0` si l'indicateur n'est pas calculable. |
| `modeles_absents` | Codes des modèles bruts prévus mais non utilisés pour cet indicateur (modèle en échec, indicateur non calculable avec ce modèle). |
| `modeles` (par indicateur) | Indicateurs corrigés seulement : par code de modèle brut, son code corrigé, `calculable` et son `delta` `{era5, modele, valeur}`. Vide sinon. |
| `type` | `reference` ou `projection` (`dim_temps.type_periode`). |
| `source` | Code du modèle des valeurs de cette période. |
| `brut` | Projections corrigées seulement : la valeur MRI avant correction. |
| `evolution` | Projections seulement : moyenne de la période − moyenne ERA5 de la référence. |
| `ensemble` | Projections corrigées seulement : ensemble des modèles corrigés, `source` = `ensemble_corrige`, `moyenne`, `min`, `max`, `evolution`, `nb_modeles`, `annees`. **Non stocké** : voir plus bas. |
| `modeles` (par période) | Projections corrigées seulement : par code de modèle brut **corrigé pour cet indicateur**, `source` (code corrigé), `moyenne`, `evolution`, `annees` et `brut`. |
| `correction` (bloc) | `corrige` vaut `true` si au moins un indicateur est corrigé ; `reference` donne l'intervalle d'années de la référence ; `modele` le code de MRI corrigé (`null` sans correction) ; `modeles` les codes corrigés des modèles calculés et `nb_modeles` leur nombre (`1` et `[]` sans correction). |

**Repli** :
- **EC-Earth en échec** (API, quota, modèle absent de `dim_modele`, module) : l'erreur est écrite dans les logs et le diagnostic continue avec MRI seul. `nb_modeles` vaut `1`, `modeles_absents` vaut `["EC_Earth3P_HR"]`, l'ensemble vaut MRI corrigé (`min` = `max` = `moyenne`). Les valeurs d'EC-Earth (brut et corrigé) d'un diagnostic précédent de la même sélection sont effacées.
- **ERA5 ou la correction en échec** (API, module, modèle corrigé absent de `dim_modele`, écriture) : l'erreur est écrite dans les logs et le diagnostic continue avec MRI brut : `corrige` vaut `false`, toutes les périodes ont `source` = `MRI_AGCM3_2_S`, pas de `brut` ni d'`ensemble` ni de `modeles`, `nb_modeles` vaut `1`, et `evolution` = projection MRI − moyenne MRI de la référence. Rien n'est enregistré sous les modèles corrigés et les valeurs corrigées d'un diagnostic précédent de la même sélection sont effacées.
- **MRI** reste obligatoire : s'il échoue, le diagnostic échoue.

Aucun message d'erreur technique n'apparaît dans `resultats` : le détail ne va que dans les logs.

Les valeurs de `resultats` sont celles qui viennent d'être enregistrées dans `fact_indicateur_annuel` et `fact_indicateur` : le JSON ne contient jamais une valeur absente de la base, **sauf `ensemble`**. L'ensemble n'a pas de ligne dans `dim_modele` : il est recalculé à chaque diagnostic à partir des valeurs des modèles corrigés, qui, elles, sont en base. `annee` et `id_temps` sont des entiers ; les valeurs sont arrondies à 1 décimale.

### Utilisation par la page de résultat (pôle DEV)

La page `/diagnostic?commune=…&culture=…&indicateur=…` affiche **un seul indicateur**, celui choisi à l'accueil. Le paramètre `indicateur` est obligatoire et doit être un code décrit dans `app/Libraries/Indicateurs.php` (sinon erreur 400) ; s'il est absent de `resultats` (non renvoyé par le module), erreur 404. Le calcul ne change pas : les 7 indicateurs sont toujours calculés et enregistrés, et des onglets mènent aux autres.

| Élément de la page | Lu dans `resultats.indicateurs.<code>` |
|---|---|
| Graphique année par année | `periodes[].annees` (couleur selon `type`), `periodes[].brut.annees` (projection avant correction), `periodes[].moyenne` (trait de la décennie), `periodes[].modeles[].annees` des modèles autres que celui affiché (courbe EC-Earth, cachée par défaut) |
| Phrase d'évolution | moyenne de **toutes** les valeurs `annees` des périodes `reference`, comparée à la `moyenne` de la dernière projection |
| Chiffres clés sous la phrase d'évolution | moyenne des périodes `reference` (comme la phrase), `moyenne` et `evolution` de la dernière projection |
| Encadré « Incertitude » (phrase et schéma de la fourchette) | `ensemble` (`min`, `max`, `nb_modeles`) et `modeles[].moyenne` de la dernière projection ; `modeles_absents` pour signaler un second modèle indisponible |
| Tableau par décennie | `source`, `moyenne`, `evolution`, `brut.moyenne`, et `ensemble` (`min`, `max`, `nb_modeles`) des projections |
| Tableau année par année | `annees` et `brut.annees` de chaque période |
| Encadré « Comment lire ces valeurs ? » | `corrige`, `delta` (`mri`, `era5`, `valeur`) et `nb_modeles` |
| Encadré « D'où viennent ces données ? » | `nb_modeles` (un ou deux modèles nommés) |

La présentation (seuils de la culture, règle de calcul, note) vient toujours de la clé `indicateurs` (`ServiceDiagnostic::assembler()`). Si `corrige` vaut `false`, la page affiche les valeurs MRI brutes avec un avertissement.

Depuis le 18/12 (D12), la page affiche la **fourchette** des deux modèles corrigés (`ensemble.min` à `ensemble.max`) dans un encadré « Incertitude » sous la phrase d'évolution (avec un schéma depuis le 19/12) et dans le tableau par décennie, seulement si `nb_modeles` vaut au moins 2 (`Indicateurs::fourchette()`). La phrase d'évolution, le tableau et le graphique par défaut restent ceux de MRI corrigé (champs principaux). Le graphique dessine aussi la courbe d'EC-Earth corrigé (`modeles[].annees`), affichée seulement si on coche sa case (D12). La page n'utilise ni `ensemble.moyenne` ni `ensemble.annees`.

### Stockage

| Table | Une ligne = | Clé primaire |
|---|---|---|
| `fact_indicateur` | la moyenne d'une période | session, commune, culture, période, modèle, indicateur |
| `fact_indicateur_annuel` | la valeur d'**une année** | session, commune, culture, modèle, indicateur, **année** |

Les valeurs corrigées sont enregistrées dans les deux tables sous le modèle corrigé de chaque modèle, `MRI_anomalie_corrige` et `EC_Earth_anomalie_corrige` (projections seulement) ; MRI brut, EC-Earth brut et ERA5 sont enregistrés de la même façon. L'ensemble des modèles corrigés n'est enregistré dans aucune table.

`fact_indicateur_annuel` porte aussi `id_temps` (la période de l'année) et `date_calcul`. Elle est créée par la migration `2026-12-07-100000_CreateFactIndicateurAnnuel`. Elle est rattachée à la session du visiteur : l'effacement de ses données et la purge RGPD la vident comme `fact_indicateur`.

### Exemple : `jours_gel`, période 2000-2009

Valeurs d'illustration (pas issues d'un vrai appel), pour montrer la forme :

```json
{
 "statut": "ok",
 "indicateurs": {
  "jours_gel": {
   "libelle": "Jours de gel",
   "unite": "jours/an",
   "calculable": true,
   "message": null,
   "periodes": {
    "1": {
     "moyenne": 21.6,
     "annees": {
      "2000": 22,
      "2001": 18,
      "2002": 25,
      "2003": 21,
      "2004": 27,
      "2005": 19,
      "2006": 17,
      "2007": 23,
      "2008": 20,
      "2009": 24
     }
    }
   }
  }
 }
}
```

Le même indicateur lu sur les observations ERA5, même forme, mêmes clés, autres valeurs (la source est l'appel, voir plus haut) :

```json
{
 "statut": "ok",
 "indicateurs": {
  "jours_gel": {
   "libelle": "Jours de gel",
   "unite": "jours/an",
   "calculable": true,
   "message": null,
   "periodes": {
    "1": {
     "moyenne": 28.3,
     "annees": {
      "2000": 31,
      "2001": 26,
      "2002": 35,
      "2003": 28,
      "2004": 33,
      "2005": 24,
      "2006": 22,
      "2007": 30,
      "2008": 25,
      "2009": 29
     }
    }
   }
  }
 }
}
```

---

## 4. Décisions de l'équipe associées

Elles sont détaillées dans [`decisions.md`](decisions.md) :

- **journée au seuil** : règles du pôle DATA, `≤` pour le gel et `≥` pour le stress thermique (D2) ;
- **valeur manquante** : journée ignorée, jamais remplacée par 0 (D3) ;
- **périodes** : 2000-2009 et 2010-2019 (référence), 2030-2039 et 2040-2049 (projection), 10 ans chacune, lues dans `dim_temps` (D4) ;
- **correction des projections** : méthode des anomalies avec ERA5 (D8) ;
- **deux modèles** : MRI et EC-Earth, corrigés séparément, et leur ensemble (moyenne, min, max) non stocké (D12).

## 5. Historique

| Version | Date | Changement |
|---|---|---|
| 1.0 | 2026-11-24 | Première version versionnée : colonnes du schéma en étoile, `id_commune`, dates ISO, valeurs manquantes vides, échantillon réel régénéré, jeu d'essais. |
| 1.0 (révision) | 2026-11-27 | **Format des séries inchangé.** Les séries sont désormais transmises au module de calcul Python du pôle DATA. Résultats attendus du jeu d'essais recalculés avec les règles du pôle DATA : gel strict (2015 : 3 → 2 jours, moyenne 2011-2020 : 1,5 → 1,0), GDD à partir de `(t_max + t_min) / 2`. |
| 1.0 (révision) | 2026-11-30 | **Format des séries inchangé.** Module de calcul remplacé par `calcul/calculer.py` (code du pôle DATA). Jeu d'essais et tests automatiques retirés. |
| 1.0 (révision) | 2026-12-07 | **Format des séries inchangé.** Ajout de la section 3 : le résultat du module contient désormais `annees` (valeur de chaque année) à côté de `moyenne`, qui ne change pas. Règle 5 : les périodes de référence viennent aussi des observations ERA5, au même format. |
| 1.0 (révision) | 2026-12-08 | **Format des séries inchangé.** Correction des projections par la méthode des anomalies (`calcul/correction.py`, modèle `MRI_anomalie_corrige`). La clé `annuel` de `executer()` est remplacée par `resultats` (périodes avec `type`, `source`, `moyenne`, `annees`, `brut`, `evolution`). |
| 1.0 (révision) | 2026-12-18 | **Format des séries inchangé.** Second modèle `EC_Earth3P_HR` (règle 5 : trois sources ; réponse sans l'une des 5 variables refusée). Chaque modèle est corrigé séparément (`EC_Earth_anomalie_corrige` en base) et leur ensemble est recalculé sans être stocké. Clés ajoutées à `resultats` : `nb_modeles`, `modeles_absents`, `modeles`, `ensemble`, et `nb_modeles`, `modeles` dans le bloc `correction`. Les clés existantes ne changent pas. |

Toute modification du format passe par une nouvelle version de ce document (1.1, 2.0…), annoncée aux deux pôles, et par la mise à jour de `SeriesClimat::VERSION_CONTRAT`.
