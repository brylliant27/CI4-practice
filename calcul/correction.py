"""
Correction des projections par la méthode des anomalies (pôle DATA), pour un ou plusieurs modèles.

Pourquoi : les valeurs d'un modèle climatique sur le passé viennent d'un modèle, pas de la météo
réelle. ERA5 (observations) donne la référence. L'écart entre les deux sur la période de référence
est appliqué aux projections du modèle. Chaque modèle est corrigé SÉPARÉMENT, avec la même méthode
et la même référence : la correction marche pour n'importe quel modèle.

Méthode (une fois par indicateur et par modèle) :
  - référence = TOUTES les années des périodes de type « reference », périodes confondues
    (par exemple 2000-2009 et 2010-2019 : 20 années). Aucune année n'est écrite ici : le PHP
    donne les périodes et leur type (colonne type_periode de dim_temps) ;
  - delta = moyenne ERA5 de la référence - moyenne du modèle sur la référence ;
  - pour chaque année d'une période « projection » :
        corrigée = max(0, année du modèle + delta)       (un nombre de jours ne peut pas être négatif)
  - moyenne corrigée d'une période = moyenne de ses années corrigées (arrondies à 1 décimale),
    donc les années affichées redonnent toujours la moyenne affichée ;
  - évolution = moyenne corrigée - moyenne ERA5 de la référence.

Ensemble des modèles (mode « modeles », voir combiner_modeles) : pour chaque période de projection,
  - années de l'ensemble = moyenne, année par année, des années corrigées des modèles ;
  - moyenne = moyenne des années de l'ensemble (même règle : les années redonnent la moyenne) ;
  - min / max = plus petite et plus grande moyenne corrigée de période parmi les modèles ;
  - évolution = moyenne de l'ensemble - moyenne ERA5 de la référence.
Seuls les modèles corrigés pour cet indicateur entrent dans l'ensemble (nb_modeles). L'ensemble
n'est pas enregistré en base : il se recalcule à partir des modèles corrigés, qui le sont.

Le delta est additif pour tous les indicateurs. Un indicateur non calculable (seuil absent,
ou absent d'une des deux sources) n'a pas de valeur corrigée.

Précision : les valeurs reçues sont celles de calculer.py, arrondies à 1 décimale. Le delta
et les moyennes sont donc calculés à partir de valeurs arrondies : écart d'au plus 0,1 avec
un calcul sur les valeurs exactes (nul pour des comptages en jours, qui sont des entiers).
Si une année manque dans la référence d'une des deux sources, la moyenne de cette source
porte sur les années présentes.

Contrat d'échange (comme calculer.py : JSON sur l'entrée standard, UNE ligne JSON en sortie).
Deux formes d'entrée, reconnues à leur clé :

  1. un seul modèle, MRI (forme historique, sortie inchangée) :
     entrée : {"mri":  {code: {"calculable", "message", "periodes": {id_temps: {"moyenne", "annees"}}}},
               "era5": {...même forme, périodes de référence seulement},
               "periodes": [{"id_temps": 1, "type_periode": "reference"}, {"id_temps": 3, "type_periode": "projection"}, ...]}
              "mri" et "era5" sont la clé "indicateurs" de la réponse de calculer.py pour chaque source.
     sortie : {"statut": "ok",
               "indicateurs": {code: {"calculable": true, "message": null,
                                      "delta": {"era5": 27.5, "mri": 20.8, "valeur": 6.7},
                                      "periodes": {"3": {"moyenne": 21.4, "annees": {"2030": 21.7, ...},
                                                         "brut": {"moyenne": 14.7, "annees": {"2030": 15, ...}},
                                                         "evolution": -6.1}}}}}
              uniquement pour les périodes de projection ; "calculable": false => "delta": null, "periodes": {}.

  2. plusieurs modèles :
     entrée : {"modeles": {"MRI_AGCM3_2_S": {...comme "mri"...}, "EC_Earth3P_HR": {...}},
               "era5": {...}, "periodes": [...]}
     sortie : {"statut": "ok",
               "indicateurs": {code: {
                  "calculable": true,             (au moins un modèle corrigé)
                  "message": null,                (sinon : pourquoi aucun modèle ne l'est)
                  "nb_modeles": 2,                (modèles corrigés pour cet indicateur)
                  "modeles_absents": [],          (modèles reçus mais non corrigés pour cet indicateur)
                  "modeles": {code_modele: {"calculable", "message",
                                            "delta": {"era5", "modele", "valeur"},
                                            "periodes": {...comme la forme 1...}}},
                  "ensemble": {"periodes": {"3": {"moyenne": 20.0, "min": 18.3, "max": 21.7, "evolution": -9.0,
                                                  "nb_modeles": 2, "annees": {"2030": 24.4, ...}}}}}}}
              "calculable": false => "ensemble": null.

  ou, si l'entrée est inutilisable : {"statut": "erreur", "message": "..."}

Le module ne touche ni à la base ni à l'API. Pas de print() ailleurs que dans repondre() :
tout ce qui sort sur stdout part vers le PHP. Pour déboguer : print(..., file=sys.stderr).
"""
import json
import sys

# Valeurs de dim_temps.type_periode (voir ReferentielSeeder.php)
TYPE_REFERENCE = "reference"
TYPE_PROJECTION = "projection"


def moyenne(valeurs):
    return sum(valeurs) / len(valeurs)


def valeurs_de_reference(indicateur, ids_reference):
    """Toutes les valeurs annuelles des périodes de référence d'un indicateur, périodes confondues.
    Renvoie None si une période de référence manque dans cet indicateur."""
    valeurs = []
    for id_temps in ids_reference:
        periode = (indicateur.get("periodes") or {}).get(str(id_temps))
        if periode is None:
            return None
        valeurs.extend(periode["annees"].values())
    return valeurs


def lire_periodes(periodes):
    """Identifiants des périodes de référence et de projection, lus d'après leur type :
    aucune année n'est écrite ici."""
    ids_reference = [p["id_temps"] for p in periodes if p.get("type_periode") == TYPE_REFERENCE]
    ids_projection = [p["id_temps"] for p in periodes if p.get("type_periode") == TYPE_PROJECTION]
    if not ids_reference:
        raise ValueError(f"aucune période de type « {TYPE_REFERENCE} »")
    if not ids_projection:
        raise ValueError(f"aucune période de type « {TYPE_PROJECTION} »")
    return ids_reference, ids_projection


def corriger_indicateur(modele, era5, ids_reference, ids_projection, nom="MRI"):
    """Corrige un indicateur pour UN modèle, quel qu'il soit. modele et era5 : la réponse de
    calculer.py pour cet indicateur (era5 vaut None si l'indicateur est absent de ERA5).
    nom : le nom du modèle, pour les messages."""
    def refus(message):
        return {"calculable": False, "message": message, "delta": None, "periodes": {}}

    if not modele.get("calculable"):
        return refus(f"non calculable avec {nom} : {modele.get('message')}")
    if era5 is None or not era5.get("calculable"):
        return refus(f"non calculable avec ERA5 : {None if era5 is None else era5.get('message')}")

    valeurs_modele = valeurs_de_reference(modele, ids_reference)
    valeurs_era5 = valeurs_de_reference(era5, ids_reference)
    if not valeurs_modele or not valeurs_era5:
        return refus(f"période de référence absente ou sans aucune année dans {nom} ou ERA5")

    moyenne_modele = moyenne(valeurs_modele)
    moyenne_era5 = moyenne(valeurs_era5)
    delta = moyenne_era5 - moyenne_modele

    periodes = {}
    for id_temps in ids_projection:
        brut = (modele.get("periodes") or {}).get(str(id_temps))
        if not brut or not brut["annees"]:
            continue  # cette projection n'a pas de valeur pour ce modèle : rien à corriger
        # max(0.0, ...) : jamais de valeur négative, année par année
        annees = {annee: round(max(0.0, valeur + delta), 1) for annee, valeur in brut["annees"].items()}
        moyenne_corrigee = round(moyenne(list(annees.values())), 1)
        periodes[str(id_temps)] = {
            "moyenne": moyenne_corrigee,
            "annees": annees,
            "brut": {"moyenne": brut["moyenne"], "annees": brut["annees"]},
            "evolution": round(moyenne_corrigee - moyenne_era5, 1),
        }

    return {"calculable": True, "message": None,
            "delta": {"era5": round(moyenne_era5, 1), "modele": round(moyenne_modele, 1), "valeur": round(delta, 1)},
            "periodes": periodes}


def corriger_projections(mri, era5, periodes):
    """Forme historique (un seul modèle, MRI) : tous les indicateurs de mri. Sortie inchangée :
    le delta garde sa clé « mri »."""
    ids_reference, ids_projection = lire_periodes(periodes)

    resultat = {}
    for code, indicateur in mri.items():
        r = corriger_indicateur(indicateur, era5.get(code), ids_reference, ids_projection, nom="MRI")
        if r["delta"] is not None:
            d = r["delta"]
            r["delta"] = {"era5": d["era5"], "mri": d["modele"], "valeur": d["valeur"]}
        resultat[code] = r
    return resultat


def combiner_modeles(corriges, moyenne_era5, ids_projection):
    """Ensemble des modèles corrigés d'UN indicateur. corriges : {code_modele: résultat calculable
    de corriger_indicateur}. moyenne_era5 : moyenne ERA5 de la référence (non arrondie).
    Renvoie {"periodes": {id_temps: {"moyenne", "min", "max", "evolution", "nb_modeles", "annees"}}}."""
    periodes = {}
    for id_temps in ids_projection:
        cle = str(id_temps)
        presents = [c["periodes"][cle] for c in corriges.values() if cle in c["periodes"]]
        if not presents:
            continue  # aucun modèle n'a cette projection

        # Année par année : moyenne des modèles qui ont cette année
        toutes_annees = sorted({annee for p in presents for annee in p["annees"]})
        annees = {annee: round(moyenne([p["annees"][annee] for p in presents if annee in p["annees"]]), 1)
                  for annee in toutes_annees}
        moyenne_ensemble = round(moyenne(list(annees.values())), 1)
        moyennes_modeles = [p["moyenne"] for p in presents]
        periodes[cle] = {
            "moyenne": moyenne_ensemble,
            "min": min(moyennes_modeles),
            "max": max(moyennes_modeles),
            "evolution": round(moyenne_ensemble - moyenne_era5, 1),
            "nb_modeles": len(presents),
            "annees": annees,
        }
    return {"periodes": periodes}


def corriger_indicateur_modeles(par_modele, era5, ids_reference, ids_projection):
    """Un indicateur, plusieurs modèles : chaque modèle est corrigé séparément, puis les modèles
    corrigés sont combinés. par_modele : {code_modele: réponse de calculer.py pour cet indicateur,
    ou None si ce modèle ne l'a pas}."""
    modeles = {}
    for code_modele, indicateur in par_modele.items():
        if indicateur is None:
            modeles[code_modele] = {"calculable": False, "message": f"indicateur absent de {code_modele}",
                                    "delta": None, "periodes": {}}
        else:
            modeles[code_modele] = corriger_indicateur(indicateur, era5, ids_reference, ids_projection, nom=code_modele)

    corriges = {code: r for code, r in modeles.items() if r["calculable"]}
    absents = [code for code, r in modeles.items() if not r["calculable"]]
    if not corriges:
        messages = "; ".join(dict.fromkeys(r["message"] for r in modeles.values()))  # sans doublon, dans l'ordre
        return {"calculable": False, "message": f"aucun modèle corrigé ({messages})", "nb_modeles": 0,
                "modeles_absents": absents, "modeles": modeles, "ensemble": None}

    # Au moins un modèle corrigé : ERA5 est donc calculable et a toute la référence
    moyenne_era5 = moyenne(valeurs_de_reference(era5, ids_reference))
    return {"calculable": True, "message": None, "nb_modeles": len(corriges),
            "modeles_absents": absents, "modeles": modeles,
            "ensemble": combiner_modeles(corriges, moyenne_era5, ids_projection)}


def corriger_modeles(modeles, era5, periodes):
    """Forme multi-modèle : tous les indicateurs de tous les modèles. modeles : {code_modele:
    indicateurs de calculer.py}. Un indicateur présent dans un seul modèle est quand même traité."""
    if not modeles:
        raise ValueError("aucun modèle dans « modeles »")
    ids_reference, ids_projection = lire_periodes(periodes)

    codes = []
    for indicateurs in modeles.values():
        codes.extend(code for code in indicateurs if code not in codes)

    return {code: corriger_indicateur_modeles({m: indicateurs.get(code) for m, indicateurs in modeles.items()},
                                              era5.get(code), ids_reference, ids_projection)
            for code in codes}


def repondre(donnees):
    # ensure_ascii (par défaut) : la sortie est en ASCII pur, quel que soit l'encodage de la console
    print(json.dumps(donnees))


def main():
    try:
        demande = json.loads(sys.stdin.buffer.read().decode("utf-8"))
        if isinstance(demande, dict) and "modeles" in demande:
            # forme multi-modèle
            if (not isinstance(demande["modeles"], dict) or not all(isinstance(m, dict) for m in demande["modeles"].values())
                    or not isinstance(demande.get("era5"), dict) or not isinstance(demande.get("periodes"), list)):
                raise ValueError("entrée attendue : {\"modeles\": {code_modele: {...}}, \"era5\": {...}, \"periodes\": [...]}")
            indicateurs = corriger_modeles(demande["modeles"], demande["era5"], demande["periodes"])
        else:
            # forme historique (MRI seul) : contrôle et message inchangés
            if (not isinstance(demande, dict) or not isinstance(demande.get("mri"), dict)
                    or not isinstance(demande.get("era5"), dict) or not isinstance(demande.get("periodes"), list)):
                raise ValueError("entrée attendue : {\"mri\": {...}, \"era5\": {...}, \"periodes\": [...]}")
            indicateurs = corriger_projections(demande["mri"], demande["era5"], demande["periodes"])
    except Exception as e:  # toute erreur devient un JSON lisible par le PHP
        repondre({"statut": "erreur", "message": f"{type(e).__name__} : {e}"})
        return 1
    repondre({"statut": "ok", "indicateurs": indicateurs})
    return 0


if __name__ == "__main__":
    sys.exit(main())
