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
5. **Source unique** : Open-Meteo Climate API, modèle `MRI_AGCM3_2_S`, correction de biais par défaut d'Open-Meteo (jamais désactivée). Un seul scénario d'émissions est disponible, proche du plus pessimiste.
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

## 3. Décisions de l'équipe associées

Elles sont détaillées dans [`decisions.md`](decisions.md) :

- **journée au seuil** : règles du pôle DATA, `≤` pour le gel et `≥` pour le stress thermique (D2) ;
- **valeur manquante** : journée ignorée, jamais remplacée par 0 (D3) ;
- **horizons** : 2011-2020 (référence) et 2041-2050 (projection), 10 ans chacun (D4, point ouvert avec le pôle DATA).

## 4. Historique

| Version | Date | Changement |
|---|---|---|
| 1.0 | 2026-11-24 | Première version versionnée : colonnes du schéma en étoile, `id_commune`, dates ISO, valeurs manquantes vides, échantillon réel régénéré, jeu d'essais. |
| 1.0 (révision) | 2026-11-27 | **Format des séries inchangé.** Les séries sont désormais transmises au module de calcul Python du pôle DATA. Résultats attendus du jeu d'essais recalculés avec les règles du pôle DATA : gel strict (2015 : 3 → 2 jours, moyenne 2011-2020 : 1,5 → 1,0), GDD à partir de `(t_max + t_min) / 2`. |
| 1.0 (révision) | 2026-11-30 | **Format des séries inchangé.** Module de calcul remplacé par `calcul/calculer.py` (code du pôle DATA). Jeu d'essais et tests automatiques retirés. |

Toute modification du format passe par une nouvelle version de ce document (1.1, 2.0…), annoncée aux deux pôles, et par la mise à jour de `SeriesClimat::VERSION_CONTRAT`.
