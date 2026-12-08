"""
Correction des projections par la méthode des anomalies (pôle DATA).

Pourquoi : les valeurs de MRI sur le passé viennent d'un modèle, pas de la météo réelle.
ERA5 (observations) donne la référence. L'écart entre les deux sur la période de référence
est appliqué aux projections de MRI.

Méthode (une fois par indicateur) :
  - référence = TOUTES les années des périodes de type « reference », périodes confondues
    (par exemple 2000-2009 et 2010-2019 : 20 années). Aucune année n'est écrite ici : le PHP
    donne les périodes et leur type (colonne type_periode de dim_temps) ;
  - delta = moyenne ERA5 de la référence - moyenne MRI de la référence ;
  - pour chaque année d'une période « projection » :
        corrigée = max(0, année MRI + delta)       (un nombre de jours ne peut pas être négatif)
  - moyenne corrigée d'une période = moyenne de ses années corrigées (arrondies à 1 décimale),
    donc les années affichées redonnent toujours la moyenne affichée ;
  - évolution = moyenne corrigée - moyenne ERA5 de la référence.

Le delta est additif pour tous les indicateurs. Un indicateur non calculable (seuil absent,
ou absent d'une des deux sources) n'a pas de valeur corrigée.

Précision : les valeurs reçues sont celles de calculer.py, arrondies à 1 décimale. Le delta
et les moyennes sont donc calculés à partir de valeurs arrondies : écart d'au plus 0,1 avec
un calcul sur les valeurs exactes (nul pour des comptages en jours, qui sont des entiers).
Si une année manque dans la référence d'une des deux sources, la moyenne de cette source
porte sur les années présentes.

Contrat d'échange (comme calculer.py : JSON sur l'entrée standard, UNE ligne JSON en sortie) :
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


def corriger_indicateur(mri, era5, ids_reference, ids_projection):
    """Corrige un indicateur. mri et era5 : la réponse de calculer.py pour cet indicateur
    (era5 vaut None si l'indicateur est absent de ERA5)."""
    def refus(message):
        return {"calculable": False, "message": message, "delta": None, "periodes": {}}

    if not mri.get("calculable"):
        return refus(f"non calculable avec MRI : {mri.get('message')}")
    if era5 is None or not era5.get("calculable"):
        return refus(f"non calculable avec ERA5 : {None if era5 is None else era5.get('message')}")

    valeurs_mri = valeurs_de_reference(mri, ids_reference)
    valeurs_era5 = valeurs_de_reference(era5, ids_reference)
    if not valeurs_mri or not valeurs_era5:
        return refus("période de référence absente ou sans aucune année dans MRI ou ERA5")

    moyenne_mri = moyenne(valeurs_mri)
    moyenne_era5 = moyenne(valeurs_era5)
    delta = moyenne_era5 - moyenne_mri

    periodes = {}
    for id_temps in ids_projection:
        brut = (mri.get("periodes") or {}).get(str(id_temps))
        if not brut or not brut["annees"]:
            continue  # cette projection n'a pas de valeur MRI : rien à corriger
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
            "delta": {"era5": round(moyenne_era5, 1), "mri": round(moyenne_mri, 1), "valeur": round(delta, 1)},
            "periodes": periodes}


def corriger_projections(mri, era5, periodes):
    """Tous les indicateurs de mri. Les périodes de référence et de projection sont lues dans
    `periodes` d'après leur type : aucune année n'est écrite ici."""
    ids_reference = [p["id_temps"] for p in periodes if p.get("type_periode") == TYPE_REFERENCE]
    ids_projection = [p["id_temps"] for p in periodes if p.get("type_periode") == TYPE_PROJECTION]
    if not ids_reference:
        raise ValueError(f"aucune période de type « {TYPE_REFERENCE} »")
    if not ids_projection:
        raise ValueError(f"aucune période de type « {TYPE_PROJECTION} »")

    return {code: corriger_indicateur(indicateur, era5.get(code), ids_reference, ids_projection)
            for code, indicateur in mri.items()}


def repondre(donnees):
    # ensure_ascii (par défaut) : la sortie est en ASCII pur, quel que soit l'encodage de la console
    print(json.dumps(donnees))


def main():
    try:
        demande = json.loads(sys.stdin.buffer.read().decode("utf-8"))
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
