# Module de calcul des indicateurs (pôle DATA)

Ce dossier contient le module de calcul du pôle DATA. Le pôle DATA en est propriétaire : c'est lui qui le modifie et le valide.

L'application PHP (pôle DEV) l'appelle pour chaque diagnostic :

```
ClimateApi (DEV) ─► séries du contrat v1.0 ─► calculer.py (DATA) ─► moyennes par période ─► fact_indicateur (session)
```

Le module ne se connecte ni à la base ni à l'API. Il reçoit des séries et renvoie des nombres. Il n'a besoin que de la bibliothèque standard de Python 3.

| Fichier | Rôle | Qui le modifie |
|---|---|---|
| `indicateurs.py` | Une fonction par indicateur et la liste `INDICATEURS` | DATA (c'est le seul fichier à modifier pour ajouter un indicateur) |
| `calculer.py` | Lit le JSON envoyé par le PHP, applique `calculer_indicateur` (jours rangés par année, une valeur par année, moyenne par période) à chaque indicateur, répond en JSON | DATA et DEV ensemble (l'entrée et la sortie sont le contrat entre les deux pôles) |
| `correction.py` | Corrige les projections de MRI par la méthode des anomalies (ERA5 − MRI sur la référence, valeurs annuelles bornées à 0). Python pur, même échange JSON sur stdin/stdout. Appelé par `ModuleCalcul::corriger()` | DATA et DEV ensemble |
| `test_correction.py` | Tests unitaires de `correction.py` : `python calcul/test_correction.py` | DATA et DEV ensemble |

Ces deux fichiers viennent du dossier de travail du pôle DATA. `indicateurs.py` est repris tel quel. Dans `calculer.py`, la fonction de calcul `calculer_indicateur` est reprise sans changement. Seuls l'entrée et la sortie ont été remplacées : le module reçoit les séries du PHP au lieu d'appeler la base et l'API lui-même.

## Contrat d'échange entre le PHP et le Python

**Entrée** (le PHP l'écrit sur l'entrée standard) :

```json
{"culture": {"nom": "Maïs grain", "seuil_gel_c": 0, "seuil_stress_thermique_c": 35, "t_base_c": 6, "...": "..."},
 "periodes": [{"id_temps": 1, "libelle": "Référence récente", "annee_debut": 2011, "annee_fin": 2020,
               "series": [{"id_commune": 13, "date": "2011-01-01", "t_min": -1.2, "t_max": 8.4,
                           "t_moy": 3.5, "precip": 0.0, "et0": 0.6}]}]}
```

Les séries suivent le contrat d'interface v1.0 (`docs/contrat-interface.md`). Une valeur manquante vaut `null`. Le module convertit les noms de colonnes du contrat (`t_max`, etc.) en noms Open-Meteo (`temperature_2m_max`, etc.), parce que ce sont ces noms que lisent les fonctions de `indicateurs.py`.

**Sortie** (une seule ligne JSON sur la sortie standard) :

```json
{"statut": "ok", "indicateurs": {"jours_gel": {"libelle": "Jours de gel", "unite": "jours/an",
  "calculable": true, "message": null,
  "periodes": {"1": {"moyenne": 15.0, "annees": {"2011": 14, "2012": 16, "2013": 15}}}}}}
```

- Si une culture n'a pas le seuil dont un indicateur a besoin, cet indicateur répond `"calculable": false` avec un `message`. Les autres indicateurs sont calculés normalement.
- La moyenne d'une période porte sur les années présentes dans la série. Une journée où la variable manque n'est pas comptée. Une année sans gel vaut `0` et entre dans la moyenne.
- `annees` donne la valeur de chaque année de la période (clé = l'année en texte, valeur arrondie à 1 décimale). `moyenne` est calculée sur les valeurs non arrondies et ne change pas. Détail, source des valeurs et stockage : `docs/contrat-interface.md`, section 3.
- Si l'entrée est inutilisable, le module répond `{"statut": "erreur", "message": "..."}` et se termine avec le code 1.

**Règle à respecter : aucun `print()` dans `indicateurs.py`.** Tout ce qui est écrit sur la sortie standard part vers le PHP et casserait le JSON. Pour déboguer, écrire sur la sortie d'erreur : `print(..., file=sys.stderr)`. Le PHP enregistre ces messages dans `writable/logs`.

## Ajouter un indicateur

1. Écrire la fonction `calcul_xxx(jours, culture)` dans `indicateurs.py` et l'ajouter dans `INDICATEURS`.
2. L'indicateur apparaît automatiquement sur la page de diagnostic, dans sa propre carte, avec son libellé, son unité et ses moyennes par période.
3. Pour afficher les seuils de la culture, la règle du jour et une phrase d'évolution adaptée (« jours de … de plus par an »), le pôle DEV ajoute une entrée dans `app/Libraries/Indicateurs.php`.

## Déploiement (Alwaysdata)

Rien à installer : le module n'utilise que la bibliothèque standard. Dans le `.env` du serveur, `calcul.python` doit contenir le chemin absolu de Python, donné par `command -v python` en SSH. La procédure complète est dans `docs/deploiement.md`, et `php spark deploiement:verifier` vérifie que le module répond sur le serveur.
