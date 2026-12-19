"""
Décalage des zones de culture : où chaque culture est-elle adaptée, avant et après ?

À lancer à la main, depuis la racine du projet :
    python calcul/zones/calculer_zones.py                  (toutes les villes)
    python calcul/zones/calculer_zones.py Lille Lyon       (seulement ces villes, sans enregistrer)

Le script lit villes.csv (les 16 villes du kit) et le référentiel des cultures, récupère les
températures sur Open-Meteo, puis écrit resultats.json. La page « Zones de culture » ne lit
que ce fichier : elle n'a besoin ni de l'API ni de la base de données.
"""
import csv
import json
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

DOSSIER = Path(__file__).resolve().parent
RACINE = DOSSIER.parent.parent
sys.path.insert(0, str(DOSSIER.parent))  # pour réutiliser les indicateurs du projet

from indicateurs import calcul_echaudage, calcul_gdd, calcul_jours_stress

VILLES = DOSSIER / "villes.csv"
RESULTATS = DOSSIER / "resultats.json"
CULTURES = RACINE / "app/Database/Seeds/data/referentiel-cultures.csv"
CACHE = RACINE / "writable/cache/zones"  # températures déjà récupérées : jamais redemandées

URL_PROJECTION = "https://climate-api.open-meteo.com/v1/climate"
URL_OBSERVATION = "https://archive-api.open-meteo.com/v1/archive"
MODELE = "MRI_AGCM3_2_S"
OBSERVATIONS = "era5_seamless"
AVANT = (2000, 2009)
APRES = (2040, 2049)

# Au-delà de ce nombre de jours trop chauds par an, la culture est en difficulté
LIMITE_JOURS_CHAUDS = 10

# Semées en automne et récoltées au début de l'été : on compte leurs jours trop chauds
# d'avril à juin seulement, car la chaleur d'août ne les touche plus
CULTURES_HIVER = ["Blé tendre hiver", "Orge hiver", "Colza hiver"]


def lire_csv(chemin):
    with open(chemin, encoding="utf-8-sig", newline="") as fichier:
        return list(csv.DictReader(fichier))


def telecharger(url):
    """Interroge Open-Meteo. Si la limite de demandes est atteinte, attend puis réessaie."""
    for essai in range(5):
        try:
            with urllib.request.urlopen(url, timeout=90) as reponse:
                return json.load(reponse)
        except urllib.error.HTTPError as e:
            raison = e.read().decode("utf-8", "replace")
            if e.code != 429 or "inute" not in raison:
                raise RuntimeError(f"Open-Meteo a répondu {e.code} : {raison}")
            print("  limite par minute atteinte, nouvel essai dans 60 s", flush=True)
            time.sleep(60)
    raise RuntimeError("Open-Meteo refuse toujours les demandes, relancez le script plus tard")


def temperatures(ville, modele, periode):
    """Les jours d'une période pour une ville, sous la forme attendue par indicateurs.py."""
    debut, fin = periode
    fichier = CACHE / f"{ville['code_insee']}_{modele}_{debut}_{fin}.json"
    if fichier.exists():
        jours = json.loads(fichier.read_text(encoding="utf-8"))
    else:
        url = URL_OBSERVATION if modele == OBSERVATIONS else URL_PROJECTION
        jours = telecharger(url + "?" + urllib.parse.urlencode({
            "latitude": ville["latitude"], "longitude": ville["longitude"],
            "start_date": f"{debut}-01-01", "end_date": f"{fin}-12-31",
            "models": modele, "daily": "temperature_2m_max,temperature_2m_min",
            "timezone": "Europe/Paris"}))["daily"]
        CACHE.mkdir(parents=True, exist_ok=True)
        fichier.write_text(json.dumps(jours), encoding="utf-8")
    return [{"date": d, "temperature_2m_max": t_max, "temperature_2m_min": t_min}
            for d, t_max, t_min in zip(jours["time"], jours["temperature_2m_max"],
                                       jours["temperature_2m_min"])]


def moyenne_par_an(jours, culture, calcul):
    """Moyenne des valeurs annuelles d'un indicateur sur la période."""
    annees = {}
    for jour in jours:
        annees.setdefault(jour["date"][:4], []).append(jour)
    valeurs = [calcul(jours_annee, culture) for jours_annee in annees.values()]
    return sum(valeurs) / len(valeurs)


def choisir_etat(chaleur, jours_chauds, chaleur_necessaire):
    """La règle qui donne la couleur d'une ville."""
    if chaleur < chaleur_necessaire:
        return "froid"      # pas assez de chaleur pour arriver à maturité
    if jours_chauds > LIMITE_JOURS_CHAUDS:
        return "chaud"      # elle mûrit, mais souffre de la chaleur
    return "favorable"


def analyser(series, culture):
    """Compare avant et après pour une ville et une culture."""
    jours_chauds = calcul_echaudage if culture["nom"] in CULTURES_HIVER else calcul_jours_stress
    valeurs = {"avant": {}, "apres": {}}
    for nom, calcul in (("chaleur", calcul_gdd), ("jours_chauds", jours_chauds)):
        observe, modele_avant, modele_apres = (moyenne_par_an(s, culture, calcul) for s in series)
        # Avant : les observations. Après : le modèle, corrigé de son écart avec les
        # observations (la méthode des anomalies, comme dans correction.py)
        valeurs["avant"][nom] = round(observe, 1)
        valeurs["apres"][nom] = round(max(0, modele_apres + observe - modele_avant), 1)
    for v in valeurs.values():
        v["etat"] = choisir_etat(v["chaleur"], v["jours_chauds"], float(culture["gdd_maturite_cj"]))
    return valeurs


def main():
    choix = sys.argv[1:]
    villes = [v for v in lire_csv(VILLES) if not choix or v["nom"] in choix]
    villes.sort(key=lambda v: -float(v["latitude"]))  # du nord au sud
    # Sans chaleur nécessaire dans le référentiel (olivier), la règle ne peut pas s'appliquer
    cultures = [{cle: valeur or None for cle, valeur in c.items()} for c in lire_csv(CULTURES)]
    cultures = [c for c in cultures if c["gdd_maturite_cj"]]

    resultat = {"avant": "2000-2009", "apres": "2040-2049", "limite_jours_chauds": LIMITE_JOURS_CHAUDS,
                "villes": [{"nom": v["nom"], "latitude": float(v["latitude"]),
                            "longitude": float(v["longitude"])} for v in villes],
                "cultures": [{"id": int(c["id_culture"]), "nom": c["nom"],
                              "chaleur_necessaire": float(c["gdd_maturite_cj"]),
                              "seuil_chaud": float(c["seuil_stress_thermique_c"]),
                              "hiver": c["nom"] in CULTURES_HIVER, "villes": {}} for c in cultures]}
    for ville in villes:
        print(ville["nom"], flush=True)
        series = [temperatures(ville, OBSERVATIONS, AVANT), temperatures(ville, MODELE, AVANT),
                  temperatures(ville, MODELE, APRES)]
        for culture, sortie in zip(cultures, resultat["cultures"]):
            sortie["villes"][ville["nom"]] = analyser(series, culture)

    for culture in resultat["cultures"]:
        print(f"\n{culture['nom']} (chaleur nécessaire : {culture['chaleur_necessaire']:.0f})")
        for nom, v in culture["villes"].items():
            a, b = v["avant"], v["apres"]
            print(f"  {nom:18}{a['etat']:10}{a['chaleur']:6.0f}{a['jours_chauds']:6.1f} j"
                  f"   ->  {b['etat']:10}{b['chaleur']:6.0f}{b['jours_chauds']:6.1f} j")
    if not choix:
        RESULTATS.write_text(json.dumps(resultat, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
        print(f"\nÉcrit : {RESULTATS}")


if __name__ == "__main__":
    main()
