"""
INDICATEURS : le SEUL fichier à modifier pour ajouter un indicateur.

Pour ajouter un indicateur :
  1. écrire une fonction  calcul_xxx(jours, culture)  qui renvoie UN nombre pour UNE année
       - jours   : liste des jours de l'année, chaque jour est un dictionnaire
                   {"date": "2030-07-14", "temperature_2m_max": 31.2, ...}
                   (il contient les variables déclarées dans INDICATEURS)
       - culture : la ligne de dim_culture (dictionnaire {nom_colonne: valeur})
  2. l'ajouter dans le dictionnaire INDICATEURS, en bas du fichier
Le script fait ensuite la moyenne des années sur chaque période et enregistre le résultat.

Noms des variables : ceux de l'API Open-Meteo Climate (rubrique "Daily Weather Variables"),
ex. temperature_2m_max, temperature_2m_min, precipitation_sum...
"""

def seuil_culture(culture, colonne):
    """Lit un seuil dans dim_culture. Arrête avec un message clair s'il est NULL ou si la colonne n'existe pas."""
    valeur = culture.get(colonne)  # get() renvoie None si la colonne n'existe pas (au lieu de planter)
    if valeur is None:
        raise ValueError(f"La culture {culture['nom']} n'a pas de valeur pour « {colonne} » (NULL ou colonne absente)")
    return float(valeur)  # DECIMAL MySQL -> nombre à virgule Python


# Jours de stress thermique
def calcul_jours_stress(jours, culture):
    """Nombre de jours de l'année où la température max atteint ou dépasse le seuil de la culture."""
    seuil = seuil_culture(culture, "seuil_stress_thermique_c")
    nb = 0
    for jour in jours:
        t_max = jour["temperature_2m_max"]
        if t_max is not None and t_max >= seuil:  # None = donnée manquante, on ne la compte pas
            nb += 1
    return nb

# Jour de gel
def calcul_jours_gel(jours, culture):
    """Nombre de jours de l'année où la température min descend au seuil de gel de la culture ou en dessous."""
    seuil = seuil_culture(culture, "seuil_gel_c")
    nb = 0
    for jour in jours:
        t_min = jour["temperature_2m_min"]
        if t_min is not None and t_min <= seuil:  # None = donnée manquante, on ne la compte pas
            nb += 1
    return nb

# Jours à température optimale
def calcul_jours_temp_opti(jours, culture):
    """Nombre de jours de l'année où la température moyenne est dans la plage optimale de la culture."""
    tmin = seuil_culture(culture, "t_opt_min_c")
    tmax = seuil_culture(culture, "t_opt_max_c")
    nb = 0
    for jour in jours:
        t_moy = jour["temperature_2m_mean"]
        if t_moy is not None and tmin <= t_moy <= tmax:  # bornes incluses, None = donnée manquante
            nb += 1
    return nb

# Cumul de chaleur GDD, sur la saison de culture
# Saison : 1er avril -> 31 octobre (fenêtre standard des cumuls de degrés-jours : indice de
# Winkler pour la vigne, atlas agroclimatiques d'Agriculture Canada et du CRAAQ).
# Sur l'année entière, on comptait aussi la chaleur de l'hiver, quand la plante n'est pas
# en culture : ≈ 3 200 °C·j/an pour le maïs à Aix, alors que sa maturité demande 1 790 °C·j.
DEBUT_SAISON = "04-01"  # 1er avril
FIN_SAISON = "10-31"    # 31 octobre

def calcul_gdd(jours, culture):
    """Somme, du 1er avril au 31 octobre, de max(0, (t_max + t_min) / 2 - t_base_c)
    (méthode DRIAS / ORACLE). Un jour où t_max ou t_min manque n'apporte rien.
    Limite : pour les cultures d'hiver (blé, orge, colza), semées en octobre,
    la fenêtre ne couvre qu'une partie du cycle."""
    t_base = seuil_culture(culture, "t_base_c")
    total = 0
    for jour in jours:
        mois_jour = jour["date"][5:]            # "2030-07-14" -> "07-14"
        if mois_jour < DEBUT_SAISON or mois_jour > FIN_SAISON:
            continue                             # hors saison de culture
        t_max = jour["temperature_2m_max"]
        t_min = jour["temperature_2m_min"]
        if t_max is not None and t_min is not None:
            t_moy = (t_max + t_min) / 2
            if t_moy > t_base:
                total += t_moy - t_base
    return total


# Jours de pluie
def calcul_jours_pluie(jours, culture):
    """Nombre de jours de l'année avec au moins 1 mm de pluie (seuil Météo-France)."""
    nb = 0
    for jour in jours:
        pluie = jour["precipitation_sum"]
        if pluie is not None and pluie >= 1:  # None = donnée manquante, on ne la compte pas
            nb += 1
    return nb


# Échaudage du grain (blé, orge)
MOIS_ECHAUDAGE = [4, 5, 6]  # 1er avril -> 30 juin : remplissage du grain (fenêtre DRIAS / ORACLE)

def calcul_echaudage(jours, culture):
    """Nombre de jours d'avril à juin où la température max dépasse le seuil de stress thermique
    de la culture : chaleur pendant le remplissage du grain -> perte de rendement.
    Pertinent pour les céréales (blé, orge)."""
    seuil = seuil_culture(culture, "seuil_stress_thermique_c")
    nb = 0
    for jour in jours:
        mois = int(jour["date"][5:7])          # "2030-05-20" -> 5
        if mois not in MOIS_ECHAUDAGE:
            continue
        t_max = jour["temperature_2m_max"]
        if t_max is not None and t_max > seuil:
            nb += 1
    return nb


# Avortement floral (maïs, tournesol)
DEBUT_FLORAISON = "07-01"  # 1er juillet
FIN_FLORAISON = "08-15"    # 15 août : période de floraison du maïs et du tournesol

def calcul_avortement_floral(jours, culture):
    """Nombre de jours de floraison (1er juillet -> 15 août) où la température max dépasse
    le seuil de stress thermique de la culture : chaleur à la floraison -> fleurs avortées.
    Pertinent pour le maïs et le tournesol."""
    seuil = seuil_culture(culture, "seuil_stress_thermique_c")
    nb = 0
    for jour in jours:
        mois_jour = jour["date"][5:]           # "2030-07-14" -> "07-14"
        if mois_jour < DEBUT_FLORAISON or mois_jour > FIN_FLORAISON:
            continue
        t_max = jour["temperature_2m_max"]
        if t_max is not None and t_max > seuil:
            nb += 1
    return nb


# LISTE DES INDICATEURS DISPONIBLES
# clé = code de l'indicateur (celui stocké dans fact_indicateur.code_indicateur)
INDICATEURS = {
    "jours_stress": {
        "libelle": "Jours de stress thermique",   # nom lisible, pour l'affichage
        "fonction": calcul_jours_stress,           # la fonction ci-dessus (sans parenthèses)
        "variables": ["temperature_2m_max"],       # variables de l'API dont la fonction a besoin
        "unite": "jours/an",                       # unité de la valeur moyenne
    },
    "jours_gel": {
        "libelle": "Jours de gel",
        "fonction": calcul_jours_gel,
        "variables": ["temperature_2m_min"],
        "unite": "jours/an",
    },
    "jours_temp_opti": {
        "libelle": "Jours à température optimale",
        "fonction": calcul_jours_temp_opti,
        "variables": ["temperature_2m_mean"],
        "unite": "jours/an",
    },
    "gdd": {
        "libelle": "Cumul de chaleur (GDD, 1er avril-31 oct.)",
        "fonction": calcul_gdd,
        "variables": ["temperature_2m_max", "temperature_2m_min"],
        "unite": "°C·j/an",
    },
    "jours_pluie": {
        "libelle": "Jours de pluie (≥ 1 mm)",
        "fonction": calcul_jours_pluie,
        "variables": ["precipitation_sum"],
        "unite": "jours/an",
    },
    "echaudage": {
        "libelle": "Jours d'échaudage (avril-juin)",
        "fonction": calcul_echaudage,
        "variables": ["temperature_2m_max"],
        "unite": "jours/an",
    },
    "avortement_floral": {
        "libelle": "Jours à risque d'avortement floral (1er juil.-15 août)",
        "fonction": calcul_avortement_floral,
        "variables": ["temperature_2m_max"],
        "unite": "jours/an",
    },
}