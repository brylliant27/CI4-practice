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
5. **Deux sources, un seul format** : l'Open-Meteo Climate API, modèle `MRI_AGCM3_2_S` (toutes les périodes ; correction de biais par défaut d'Open-Meteo, jamais désactivée ; un seul scénario d'émissions, proche du plus pessimiste) et, pour les périodes de **référence** seulement, les observations ERA5 de l'Open-Meteo Historical Weather API (`models=era5_seamless`). Les deux sources donnent **les mêmes colonnes et les mêmes unités** : le module de calcul reçoit des séries sans savoir d'où elles viennent.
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

Le module `calcul/calculer.py` répond par **une ligne JSON**. Un appel traite les périodes d'**une seule source** : l'application le lance une fois pour MRI (toutes les périodes), puis une fois pour ERA5 (les périodes de référence).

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

Le module ne connaît pas la source de ses séries. **La source est celle de l'appel** : le PHP sait quel appel (MRI ou ERA5) a produit quelle réponse. Il l'enregistre dans la colonne `id_modele` de la base et l'ajoute à chaque valeur de la clé `annuel` du résultat de `ServiceDiagnostic::executer()` (voir plus bas).

| Source | `dim_modele.code` | Périodes | Où lire les valeurs |
|---|---|---|---|
| MRI | `MRI_AGCM3_2_S` | toutes (référence et projection) | la clé `annuel` de `executer()` ; la base |
| ERA5 | `era5_seamless` | références seulement | la clé `annuel` de `executer()` ; la base (`id_modele` d'ERA5) |

### Valeurs année par année renvoyées par `executer()`

Le tableau renvoyé par `ServiceDiagnostic::executer()` contient une clé `annuel` : pour **chaque indicateur** (même non calculable, alors sa liste est vide), la liste des valeurs de chaque année, **MRI d'abord puis ERA5**, avec le code du modèle sur chaque ligne.

```json
"annuel": {
  "jours_gel": [
    {"modele": "MRI_AGCM3_2_S", "id_temps": 1, "annee": 2000, "valeur": 22},
    {"modele": "MRI_AGCM3_2_S", "id_temps": 1, "annee": 2001, "valeur": 18},
    {"modele": "era5_seamless", "id_temps": 1, "annee": 2000, "valeur": 31},
    {"modele": "era5_seamless", "id_temps": 1, "annee": 2001, "valeur": 26}
  ]
}
```

- Ces lignes sont **exactement celles qui viennent d'être enregistrées** dans `fact_indicateur_annuel` : le JSON ne contient jamais une valeur absente de la base.
- Si les observations ERA5 n'ont pas pu être obtenues (API indisponible, modèle absent de `dim_modele`), la liste ne contient que MRI et l'erreur est écrite dans les logs. Le diagnostic n'échoue pas.
- `annee` et `id_temps` sont des entiers. `valeur` est arrondie à 1 décimale, comme dans le JSON du module.
- La page de résultat n'utilise pas cette clé : `assembler()` et la vue sont inchangés.

### Stockage

| Table | Une ligne = | Clé primaire |
|---|---|---|
| `fact_indicateur` | la moyenne d'une période | session, commune, culture, période, modèle, indicateur |
| `fact_indicateur_annuel` | la valeur d'**une année** | session, commune, culture, modèle, indicateur, **année** |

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
- **horizons** : 2011-2020 (référence) et 2041-2050 (projection), 10 ans chacun (D4, point ouvert avec le pôle DATA).

## 5. Historique

| Version | Date | Changement |
|---|---|---|
| 1.0 | 2026-11-24 | Première version versionnée : colonnes du schéma en étoile, `id_commune`, dates ISO, valeurs manquantes vides, échantillon réel régénéré, jeu d'essais. |
| 1.0 (révision) | 2026-11-27 | **Format des séries inchangé.** Les séries sont désormais transmises au module de calcul Python du pôle DATA. Résultats attendus du jeu d'essais recalculés avec les règles du pôle DATA : gel strict (2015 : 3 → 2 jours, moyenne 2011-2020 : 1,5 → 1,0), GDD à partir de `(t_max + t_min) / 2`. |
| 1.0 (révision) | 2026-11-30 | **Format des séries inchangé.** Module de calcul remplacé par `calcul/calculer.py` (code du pôle DATA). Jeu d'essais et tests automatiques retirés. |
| 1.0 (révision) | 2026-12-07 | **Format des séries inchangé.** Ajout de la section 3 : le résultat du module contient désormais `annees` (valeur de chaque année) à côté de `moyenne`, qui ne change pas. Règle 5 : les périodes de référence viennent aussi des observations ERA5, au même format. |

Toute modification du format passe par une nouvelle version de ce document (1.1, 2.0…), annoncée aux deux pôles, et par la mise à jour de `SeriesClimat::VERSION_CONTRAT`.
