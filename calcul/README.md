# Module de calcul des indicateurs (pôle DATA)

Ce dossier contient le module de calcul du pôle DATA. Le pôle DATA en est propriétaire : c'est lui qui le modifie et le valide.

L'application PHP (pôle DEV) l'appelle pour chaque diagnostic :

```
ClimateApi (DEV) ─► séries du contrat v1.0 ─► calculer.py (DATA) ─► moyennes par période ─► fact_indicateur (session)
                     (MRI, EC-Earth, ERA5)     une fois par source
                                               └─► correction.py (DATA) ─► chaque modèle corrigé + leur ensemble
```

Le module ne se connecte ni à la base ni à l'API. Il reçoit des séries et renvoie des nombres. Il n'a besoin que de la bibliothèque standard de Python 3.

| Fichier | Rôle | Qui le modifie |
|---|---|---|
| `indicateurs.py` | Une fonction par indicateur et la liste `INDICATEURS` | DATA (c'est le seul fichier à modifier pour ajouter un indicateur) |
| `calculer.py` | Lit le JSON envoyé par le PHP, applique `calculer_indicateur` (jours rangés par année, une valeur par année, moyenne par période) à chaque indicateur, répond en JSON | DATA et DEV ensemble (l'entrée et la sortie sont le contrat entre les deux pôles) |
| `correction.py` | Corrige les projections de chaque modèle par la méthode des anomalies (ERA5 − modèle sur la référence, valeurs annuelles bornées à 0), séparément pour chaque modèle, puis calcule leur ensemble (moyenne, min, max). Marche pour n'importe quel modèle. Python pur, même échange JSON sur stdin/stdout. Appelé par `ModuleCalcul::corrigerModeles()` (plusieurs modèles, utilisé par le diagnostic) ou `ModuleCalcul::corriger()` (MRI seul, forme historique) | DATA et DEV ensemble |
| `test_correction.py` | Tests unitaires de `correction.py` (15 tests, dont l'ensemble de deux modèles et le repli à un modèle) : `python calcul/test_correction.py` | DATA et DEV ensemble |

`indicateurs.py` et `calculer.py` viennent du dossier de travail du pôle DATA. `indicateurs.py` est repris tel quel. Dans `calculer.py`, la fonction de calcul `calculer_indicateur` est reprise sans changement. Seuls l'entrée et la sortie ont été remplacées : le module reçoit les séries du PHP au lieu d'appeler la base et l'API lui-même.

## Contrat d'échange entre le PHP et le Python

**Entrée** (le PHP l'écrit sur l'entrée standard) :

```json
{"culture": {"nom": "Maïs grain", "seuil_gel_c": 0, "seuil_stress_thermique_c": 35, "t_base_c": 6, "...": "..."},
 "periodes": [{"id_temps": 1, "libelle": "Référence 2000-2009", "annee_debut": 2000, "annee_fin": 2009,
               "series": [{"id_commune": 13, "date": "2000-01-01", "t_min": -1.2, "t_max": 8.4,
                           "t_moy": 3.5, "precip": 0.0, "et0": 0.6}]}]}
```

Les séries suivent le contrat d'interface v1.0 (`docs/contrat-interface.md`). Une valeur manquante vaut `null`. Le module convertit les noms de colonnes du contrat (`t_max`, etc.) en noms Open-Meteo (`temperature_2m_max`, etc.), parce que ce sont ces noms que lisent les fonctions de `indicateurs.py`.

**Sortie** (une seule ligne JSON sur la sortie standard) :

```json
{"statut": "ok", "indicateurs": {"jours_gel": {"libelle": "Jours de gel", "unite": "jours/an",
  "calculable": true, "message": null,
  "periodes": {"1": {"moyenne": 15.0, "annees": {"2000": 14, "2001": 16, "2002": 15}}}}}}
```

- Si une culture n'a pas le seuil dont un indicateur a besoin, cet indicateur répond `"calculable": false` avec un `message`. Les autres indicateurs sont calculés normalement.
- La moyenne d'une période porte sur les années présentes dans la série. Une journée où la variable manque n'est pas comptée. Une année sans gel vaut `0` et entre dans la moyenne.
- `annees` donne la valeur de chaque année de la période (clé = l'année en texte, valeur arrondie à 1 décimale). `moyenne` est calculée sur les valeurs non arrondies et ne change pas. Détail, source des valeurs et stockage : `docs/contrat-interface.md`, section 3.
- Si l'entrée est inutilisable, le module répond `{"statut": "erreur", "message": "..."}` et se termine avec le code 1.

**Règle à respecter : aucun `print()` dans `indicateurs.py`.** Tout ce qui est écrit sur la sortie standard part vers le PHP et casserait le JSON. Pour déboguer, écrire sur la sortie d'erreur : `print(..., file=sys.stderr)`. Le PHP enregistre ces messages dans `writable/logs`.

Le PHP récupère les sorties de Python dans des fichiers temporaires, il n'y a donc pas de limite de taille. Il arrête le module au bout de 30 s.

## Correction des projections (`correction.py`)

Même échange que `calculer.py` : JSON sur l'entrée standard, une ligne JSON en sortie. Le PHP envoie la clé `indicateurs` des réponses de `calculer.py`, et la liste des périodes avec leur `type_periode` (`dim_temps`). La forme de l'entrée est reconnue à sa clé :

**Plusieurs modèles** (celle du diagnostic) :

```json
{"modeles": {"MRI_AGCM3_2_S": {"jours_gel": {"calculable": true, "periodes": {"1": {"moyenne": 24.0, "annees": {"2000": 25}}}}},
             "EC_Earth3P_HR": {"jours_gel": {"...": "..."}}},
 "era5": {"jours_gel": {"...": "même forme, périodes de référence seulement"}},
 "periodes": [{"id_temps": 1, "type_periode": "reference"}, {"id_temps": 3, "type_periode": "projection"}]}
```

```json
{"statut": "ok", "indicateurs": {"jours_gel": {
  "calculable": true, "message": null, "nb_modeles": 2, "modeles_absents": [],
  "modeles": {"MRI_AGCM3_2_S": {"calculable": true, "message": null,
                                "delta": {"era5": 31.9, "modele": 24.2, "valeur": 7.7},
                                "periodes": {"3": {"moyenne": 23.9, "annees": {"2030": 22.4},
                                                   "brut": {"moyenne": 16.2, "annees": {"2030": 14.7}}, "evolution": -7.9}}},
              "EC_Earth3P_HR": {"...": "même forme"}},
  "ensemble": {"periodes": {"3": {"moyenne": 22.7, "min": 21.5, "max": 23.9, "evolution": -9.1,
                                  "nb_modeles": 2, "annees": {"2030": 21.9}}}}}}}
```

- Chaque modèle est corrigé séparément, avec la même référence ERA5 : `corrigé = max(0, valeur du modèle + delta)`, année par année.
- `ensemble` : chaque année est la moyenne des modèles corrigés ; `moyenne` est la moyenne de ces années ; `min` et `max` sont la plus petite et la plus grande moyenne de période des modèles ; `evolution` = moyenne − moyenne ERA5 de la référence.
- Un modèle non corrigeable pour un indicateur (seuil absent, indicateur absent de ce modèle) est dans `modeles_absents` et n'entre pas dans l'ensemble. Si aucun modèle n'est corrigé : `"calculable": false`, `"nb_modeles": 0`, `"ensemble": null`.

**MRI seul** (forme historique, `{"mri": ..., "era5": ..., "periodes": ...}`) : sortie inchangée, `delta` vaut `{era5, mri, valeur}` et il n'y a pas d'ensemble.

Le PHP enregistre chaque modèle corrigé dans la base (`MRI_anomalie_corrige`, `EC_Earth_anomalie_corrige`). L'ensemble n'est pas enregistré : il se recalcule à chaque diagnostic. Méthode, format du résultat et repli : `docs/contrat-interface.md`, section 3, et `docs/decisions.md`, D8 et D12.

## Ajouter un indicateur

1. Écrire la fonction `calcul_xxx(jours, culture)` dans `indicateurs.py` et l'ajouter dans `INDICATEURS`.
2. L'indicateur apparaît automatiquement sur la page de diagnostic, dans sa propre carte, avec son libellé, son unité et ses moyennes par période.
3. Pour afficher les seuils de la culture, la règle du jour et une phrase d'évolution adaptée (« jours de … de plus par an »), le pôle DEV ajoute une entrée dans `app/Libraries/Indicateurs.php`.

## Déploiement (Alwaysdata)

Rien à installer : le module n'utilise que la bibliothèque standard. Dans le `.env` du serveur, `calcul.python` doit contenir le chemin absolu de Python, donné par `command -v python` en SSH. La procédure complète est dans `docs/deploiement.md`, et `php spark deploiement:verifier` vérifie que le module répond sur le serveur.
