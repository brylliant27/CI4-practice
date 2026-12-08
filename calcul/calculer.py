"""
Module de calcul du pôle DATA, appelé par l'application PHP (pôle DEV) à chaque diagnostic.

Échange avec le PHP (détail : calcul/README.md) :
  - le PHP écrit sur l'entrée standard un JSON :
      {"culture": {ligne de dim_culture},
       "periodes": [{"id_temps": 1, "libelle": "Référence récente", "annee_debut": 2011, "annee_fin": 2020,
                     "series": [{"id_commune": 13, "date": "2011-01-01", "t_min": -1.2,
                                 "t_max": 8.4, "t_moy": 3.5, "precip": 0.0, "et0": 0.6}, ...]}]}
    Les séries suivent le contrat d'interface v1.0 (colonnes t_min, t_max, t_moy, precip, et0).
  - le module répond sur la sortie standard par UNE ligne JSON :
      {"statut": "ok", "indicateurs": {code: {"libelle", "unite", "calculable", "message",
                                              "periodes": {id_temps: {"moyenne": x,
                                                                      "annees": {"2010": v, "2011": v, ...}}}}}}
    "moyenne" est la moyenne de la période ; "annees" donne la valeur de chaque année de la période
    (arrondie à 1 décimale, comme la moyenne). La moyenne est calculée sur les valeurs annuelles
    NON arrondies, exactement comme avant l'ajout de "annees".
    ou, si l'entrée est inutilisable : {"statut": "erreur", "message": "..."}

Le module ne touche ni à la base ni à l'API : il reçoit des séries, renvoie des nombres.
C'est le PHP qui enregistre les faits dans fact_indicateur, rattachés à la session du visiteur.

Pas de print() ailleurs que dans repondre() : tout ce qui sort sur stdout part vers le PHP.
Pour déboguer : print(..., file=sys.stderr).
"""
import json
import sys

from indicateurs import INDICATEURS

# Colonne du contrat d'interface -> nom de la variable Open-Meteo lu par indicateurs.py
# (même correspondance que SeriesClimat::COLONNES côté PHP)
CONTRAT_VERS_OPENMETEO = {
    "t_min": "temperature_2m_min",
    "t_max": "temperature_2m_max",
    "t_moy": "temperature_2m_mean",
    "precip": "precipitation_sum",
    "et0": "et0_fao_evapotranspiration_sum",
}


def jour_depuis_contrat(ligne):
    """Une ligne du contrat -> le dictionnaire que reçoivent les fonctions de indicateurs.py."""
    jour = {"date": ligne["date"]}
    for colonne, variable in CONTRAT_VERS_OPENMETEO.items():
        jour[variable] = ligne.get(colonne)  # colonne absente = donnée manquante (None)
    return jour



# fonction_annee est une fonction passée en argument (celle de l'indicateur, dans indicateurs.py)
def calculer_indicateur(series, periodes, culture, fonction_annee):
    """Range les jours par année, applique la fonction de l'indicateur à chaque année,
    puis fait la moyenne par période. Marche pour N'IMPORTE QUEL indicateur de indicateurs.py."""
    resultats = {} # dictionnaire qui recevra le resultat de chaque periode
    for p in periodes: # parcours les periodes une par une p est considéré comme une ligne de la table dim_temps
        # 1. ranger les jours par année : {2030: [jours de 2030], 2031: [jours de 2031], ...}
        jours_par_annee = {}
        for jour in series[p["id_temps"]]:
            annee = int(jour["date"][:4]) # garde les quatre premiers caractères "2023-01-01" devient "2023", puis 2023
            if annee not in jours_par_annee:
                jours_par_annee[annee] = [] # première fois qu'on voit cette année : liste vide
            jours_par_annee[annee].append(jour)

        # aucun jour pour cette période (ex : variable absente de la réponse API) :
        # on arrête plutôt que diviser par zéro, et RIEN n'est enregistré dans fact_indicateur
        if not jours_par_annee:
            raise ValueError(f"Aucune donnée climatique pour la période « {p['libelle']} »")

        # 2. une valeur par année, calculée par la fonction de l'indicateur
        par_annee = {}
        for annee, jours in jours_par_annee.items():
            par_annee[annee] = fonction_annee(jours, culture)

        moyenne = round(sum(par_annee.values()) / len(par_annee), 1) # moyenne des valeurs annuelles sur la période
        resultats[p["id_temps"]] = {"par_annee": par_annee, "moyenne": moyenne} # range pour la période le détail par année et la moyenne
    return resultats #renvoie le dictionnaire complet



def calculer(demande):
    """Tous les indicateurs de INDICATEURS, pour toutes les périodes de la demande."""
    culture = demande["culture"]
    periodes = demande["periodes"]
    # {id_temps: [jours]} : la forme attendue par calculer_indicateur
    series = {p["id_temps"]: [jour_depuis_contrat(ligne) for ligne in p["series"]] for p in periodes}

    resultat = {}
    for code, indicateur in INDICATEURS.items():
        sortie = {"libelle": indicateur["libelle"], "unite": indicateur["unite"],
                  "calculable": True, "message": None, "periodes": {}}
        try:
            resultats = calculer_indicateur(series, periodes, culture, indicateur["fonction"])
        except ValueError as e:
            # seuil absent dans dim_culture (ou période vide) : on n'invente pas de valeur,
            # les autres indicateurs continuent
            sortie["calculable"] = False
            sortie["message"] = str(e)
        else:
            for id_temps, r in resultats.items():
                # "moyenne" ne change pas ; "annees" = la valeur de chaque année (clé JSON = texte, donc "2010")
                annees = {str(annee): round(valeur, 1) for annee, valeur in sorted(r["par_annee"].items())}
                sortie["periodes"][str(id_temps)] = {"moyenne": r["moyenne"], "annees": annees}
        resultat[code] = sortie
    return resultat


def repondre(donnees):
    # ensure_ascii (par défaut) : la sortie est en ASCII pur, quel que soit l'encodage de la console
    print(json.dumps(donnees))


def main():
    try:
        demande = json.loads(sys.stdin.buffer.read().decode("utf-8"))
        if not isinstance(demande, dict) or "culture" not in demande or "periodes" not in demande:
            raise ValueError("entrée attendue : {\"culture\": ..., \"periodes\": [...]}")
        indicateurs = calculer(demande)
    except Exception as e:  # toute erreur devient un JSON lisible par le PHP
        repondre({"statut": "erreur", "message": f"{type(e).__name__} : {e}"})
        return 1
    repondre({"statut": "ok", "indicateurs": indicateurs})
    return 0


if __name__ == "__main__":
    sys.exit(main())
