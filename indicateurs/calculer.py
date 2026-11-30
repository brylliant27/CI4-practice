import sys
import json
from db import get_connection
from openmeteo_client import recuperer_variables, ANNEE_MIN, ANNEE_MAX
from indicateurs import INDICATEURS

def lire_dimensions(conn, id_commune, id_culture, id_modele=None):
    """Récupère dans les tables de DIMENSION tout ce dont le calcul a besoin."""
    #   crée unn curseur a partir de la connexion conn et la range dans la variable cur (envoie les requetes et recupere les resultats)
    with conn.cursor() as cur:
        # %s est un emplacement de paramètre, le driver remplace le %s par la valeur, protège des injections SQL
        # envoie à la base la requête SQL passée entre parenthèses et l’exécute
        cur.execute("SELECT * FROM dim_commune WHERE id_commune = %s", (id_commune,))
        # fetchone() récupère une seule ligne du résultat de la dernière requête exécutée, si inexistant renvoie None
        # avec DictCursor (réglé dans db.py), renvoie un dictionnaire {nom_colonne: valeur}
        commune = cur.fetchone()

        cur.execute("SELECT * FROM dim_culture WHERE id_culture = %s", (id_culture,))
        culture = cur.fetchone()

        cur.execute("SELECT * FROM dim_temps ORDER BY id_temps")
        periodes = cur.fetchall()

        # si un modèle est demandé, on prend celui-là, sinon le premier de la table (comportement par défaut)
        if id_modele is not None:
            cur.execute("SELECT * FROM dim_modele WHERE id_modele = %s", (id_modele,))
        else:
            cur.execute("SELECT * FROM dim_modele ORDER BY id_modele LIMIT 1")
        modele = cur.fetchone()

    # test si fetchone n'a rien trouvé
    if commune is None:
        # si la condition est vrai la fonction est arrété et signale l’erreur
        raise ValueError(f"Aucune commune avec id_commune = {id_commune}")
    # idem
    if culture is None:
        # idem 
        raise ValueError(f"Aucune culture avec id_culture = {id_culture}")
    # si dim_modele est vide, fetchone renvoie None 
    if modele is None:
        # message différent selon qu'on a demandé un modèle précis ou non
        if id_modele is not None:
            raise ValueError(f"Aucun modèle avec id_modele = {id_modele}")
        raise ValueError("Aucun modèle dans dim_modele")
    # si dim_temps est vide, fetchall renvoie une liste vide : rien à calculer
    if not periodes:
        raise ValueError("Aucune période dans dim_temps")
    # une commune sans coordonnées ne peut pas être envoyée à l'API
    if commune["latitude"] is None or commune["longitude"] is None:
        raise ValueError(f"La commune {commune['nom']} n'a pas de latitude/longitude en base")
    #renvoie les quatres résultats en un seul tuple
    return (commune, culture, periodes, modele)

def recuperer_series(commune, periodes, modele):
    """Serie_Climat : un appel API par période, résultat gardé EN MÉMOIRE (jamais en base)."""
    lat = float(commune["latitude"]) # lit la latitude de la commune
    lon = float(commune["longitude"]) # lit la longitude de la commune

    # on vérifie TOUTES les périodes AVANT le premier appel API :
    # inutile de consommer du quota si une des périodes est de toute façon impossible
    for p in periodes:
        if int(p["annee_debut"]) < ANNEE_MIN or int(p["annee_fin"]) > ANNEE_MAX:
            raise ValueError(
                f"Période « {p['libelle']} » ({p['annee_debut']}-{p['annee_fin']}) "
                f"hors des données de l'API ({ANNEE_MIN}-{ANNEE_MAX})")

    # liste des variables de TOUS les indicateurs (sans doublon) :
    # une seule réponse API par période, réutilisée (cache disque) quel que soit l'indicateur demandé
    variables = []
    for ind in INDICATEURS.values():
        for v in ind["variables"]:
            if v not in variables:
                variables.append(v)

    series = {} # crée un dictionnaire vide
    # pour chaque période de la liste (liste de dictionnaire)
    for p in periodes:
        climat = recuperer_variables(lat, lon,
                                     f"{p['annee_debut']}-01-01", f"{p['annee_fin']}-12-31",
                                     modele["code"], variables)
        # construit une liste de dictionnaires, un par jour : {"date": ..., "temperature_2m_max": ..., ...}
        jours = []
        for i in range(len(climat["date"])):
            jour = {"date": climat["date"][i]}
            for v in variables:
                jour[v] = climat[v][i]
            jours.append(jour)
        series[p["id_temps"]] = jours

        # compte les jours où au moins une valeur manque (None)
        manquants = 0
        for jour in jours:
            for v in variables:
                if jour[v] is None:
                    manquants += 1
                    break  # un jour incomplet ne compte qu'une fois
        if manquants > 0:
            # stderr : message pour toi, il ne se mélange pas au JSON lu par le PHP
            print(f"[ATTENTION] {p['libelle']} : {manquants} jour(s) avec une donnée manquante", file=sys.stderr)
    return series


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


def enregistrer_indicateur(conn, id_session, commune, culture, modele, code_indicateur, resultats):
    """Écrit une ligne par période dans fact_indicateur (efface d'abord l'ancien calcul)."""
    # ouvre un curseur cur sur la connexion conn
    with conn.cursor() as cur:
        # envoie une requête SQL à la base via le curseur et l’exécute
        cur.execute(
            "DELETE FROM fact_indicateur "
            "WHERE id_commune = %s AND id_culture = %s "
            "AND id_modele = %s AND code_indicateur = %s",
            (commune["id_commune"], culture["id_culture"],
             modele["id_modele"], code_indicateur))

        # liste qui va recupérer toutes les lignes du dictionnaire resultats(mis en parametre de la fonction)
        lignes = [] 
        for id_temps, r in resultats.items():
            # chaque ajout est un tuple de 7 élément
            lignes.append((id_session, commune["id_commune"], culture["id_culture"],
                           id_temps, modele["id_modele"], code_indicateur, r["moyenne"]))
        # exécute la même requête plusieurs fois
        cur.executemany(
            # insere les valeurs de la liste dans la table fact_indicateur
            "INSERT INTO fact_indicateur "
            "(id_session, id_commune, id_culture, id_temps, id_modele, code_indicateur, valeur, date_calcul) "
            "VALUES (%s, %s, %s, %s, %s, %s, %s, CURDATE())",
            lignes)
    conn.commit()

def lire_indicateur(conn, id_commune, id_culture, id_modele, code_indicateur):
    """Relit fact_indicateur jointe aux dimensions (requête en étoile)."""
    with conn.cursor() as cur:
        cur.execute(
            "SELECT t.libelle, c.nom AS commune, cu.nom AS culture, fi.valeur, fi.date_calcul "
            "FROM fact_indicateur fi "
            "JOIN dim_temps   t  ON t.id_temps    = fi.id_temps "
            "JOIN dim_commune c  ON c.id_commune  = fi.id_commune "
            "JOIN dim_culture cu ON cu.id_culture = fi.id_culture "
            "WHERE fi.id_commune = %s AND fi.id_culture = %s "
            "AND fi.id_modele = %s AND fi.code_indicateur = %s "
            "ORDER BY t.id_temps",
            (id_commune, id_culture, id_modele, code_indicateur))
        # récupère toutes les lignes trouvées sous forme de liste et renvoie cette liste.
        return cur.fetchall()

def obtenir_indicateur(id_commune, id_culture, id_modele, code_indicateur, id_session):
    """Renvoie le résultat d'un indicateur pour une demande (commune + culture + modèle + indicateur).
    Si le résultat est déjà dans fact_indicateur, on le relit (aucun appel API).
    Sinon : appel API, calcul, enregistrement, puis relecture.
    C'est CETTE fonction que l'application utilisera. Elle n'affiche rien (pas de print) :
    avec l'option B, tout ce qui est affiché part vers le PHP."""
    # 0. l'indicateur doit exister dans indicateurs.py (vérifié avant tout accès à la base ou à l'API)
    if code_indicateur not in INDICATEURS:
        raise ValueError(f"Indicateur inconnu : {code_indicateur} (disponibles : {', '.join(INDICATEURS)})")
    indicateur = INDICATEURS[code_indicateur]

    # 1. lire les dimensions et chercher si la demande a déjà été calculée (une seule connexion)
    conn = get_connection()
    try:
        # range les valeurs directement dans les quatre variables dans l'ordre
        commune, culture, periodes, modele = lire_dimensions(conn, id_commune, id_culture, id_modele)
        lignes = lire_indicateur(conn, commune["id_commune"], culture["id_culture"],
                                 modele["id_modele"], code_indicateur)
    finally:
        conn.close()

    # 2. une ligne par période déjà en base : le résultat est complet, on le renvoie tel quel
    #    (si une période a été ajoutée dans dim_temps depuis, il manque une ligne : on recalcule)
    if len(lignes) == len(periodes):
        return {"source": "cache", "commune": commune, "culture": culture, "modele": modele,
                "periodes": periodes, "lignes": lignes, "detail": None}

    # 3. sinon : appels API puis calcul (connexion fermée pendant ce temps : les appels peuvent être longs)
    series = recuperer_series(commune, periodes, modele)
    resultats = calculer_indicateur(series, periodes, culture, indicateur["fonction"])

    # 4. enregistrer, puis relire pour renvoyer exactement ce qui est en base
    conn = get_connection()
    try:
        enregistrer_indicateur(conn, id_session, commune, culture, modele, code_indicateur, resultats)
        lignes = lire_indicateur(conn, commune["id_commune"], culture["id_culture"],
                                 modele["id_modele"], code_indicateur)
    finally:
        conn.close()

    # "detail" contient le nombre de jours année par année : disponible seulement quand on vient de calculer
    return {"source": "calcul", "commune": commune, "culture": culture, "modele": modele,
            "periodes": periodes, "lignes": lignes, "detail": resultats}





################################################################################
# ce bloc s’exécute que si on lance le fichier comme ceci : python calculer.py #
################################################################################

if __name__ == "__main__":
    # sys.argv est la liste des mots tapés dans la commande
    # sys.argv[0] est le nom du script
    # sys.argv[1] est le premier argument après

    # --json : c'est le PHP qui appelle, il veut une réponse en JSON au lieu du texte
    # on retire "--json" de sys.argv pour que la lecture des numéros ci-dessous ne change pas
    mode_json = "--json" in sys.argv
    if mode_json:
        sys.argv.remove("--json")

    # int() plante (ValueError) si l'argument n'est pas un nombre, ex : "abc"
    # try/except : si ça plante dans le bloc try, on passe dans except au lieu d'afficher l'erreur brute
    try:
        # --indicateur code : choisit l'indicateur (par défaut : jours_stress)
        # on le retire aussi de sys.argv, pour la même raison que --json
        if "--indicateur" in sys.argv:
            i = sys.argv.index("--indicateur")   # position du mot "--indicateur" dans la liste
            if i + 1 >= len(sys.argv):           # rien après "--indicateur"
                raise ValueError("code d'indicateur manquant")
            code_indicateur = sys.argv[i + 1]    # le mot juste après = le code
            del sys.argv[i:i + 2]                # retire "--indicateur" et le code de la liste
        else:
            code_indicateur = "jours_stress"

        if len(sys.argv) > 1: # si la liste sys.argv est de taille > 1
            id_commune = int(sys.argv[1]) # on lit le premier argument 
        else:
            id_commune = 1 # sinon on prend la valeur 1 par defaut 

        if len(sys.argv) > 2:  # si la liste sys.argv est de taille > 2
            id_culture = int(sys.argv[2]) # on lit le deuxieme argument 
        else:
            id_culture = 4 # sinon on prend la valeur 4 par defaut 

        if len(sys.argv) > 3:  # si la liste sys.argv est de taille > 3
            id_modele = int(sys.argv[3]) # on lit le troisième argument
        else:
            id_modele = None # sinon None : lire_dimensions prendra le premier modèle de la table
    # bloc qui s'exécute seulement si int() a planté (ou si le code d'indicateur manque)
    except ValueError:
        print("Utilisation : python calculer.py [id_commune] [id_culture] [id_modele] [--indicateur code] [--json]")
        sys.exit(1) # arrête le script ; 1 signale qu'il y a eu une erreur

    ID_SESSION = "console"
    CODE = code_indicateur

    if not mode_json: # en JSON, rien d'autre que le JSON ne doit être affiché
        print("Recherche du résultat (si un calcul est nécessaire, le 1er lancement peut prendre un moment)…\n")

    # toute la logique (dimensions, cache, API, calcul, enregistrement) est dans obtenir_indicateur
    # si quelque chose plante (id inexistant, API indisponible, base injoignable...), on renvoie un message propre
    try:
        reponse = obtenir_indicateur(id_commune, id_culture, id_modele, CODE, ID_SESSION)
    except Exception as e:
        if mode_json:
            print(json.dumps({"statut": "erreur", "message": str(e)}))
        else:
            print("Erreur :", e)
        sys.exit(1)

    # infos de l'indicateur (nom lisible, unité) lues dans indicateurs.py
    indicateur = INDICATEURS[CODE]

    # =========== Réponse JSON pour le PHP
    if mode_json:
        sortie = {
            "statut": "ok",
            "source": reponse["source"],              # "cache" ou "calcul"
            "commune": reponse["commune"]["nom"],
            "culture": reponse["culture"]["nom"],
            "modele": reponse["modele"]["code"],
            "indicateur": CODE,
            "libelle": indicateur["libelle"],
            "unite": indicateur["unite"],
            # une entrée par période ; float() car la valeur arrive de MySQL en DECIMAL, que json ne sait pas écrire
            "resultats": [{"periode": l["libelle"], "valeur": float(l["valeur"])} for l in reponse["lignes"]],
        }
        print(json.dumps(sortie)) # transforme le dictionnaire en texte JSON
        sys.exit(0)

    # =========== Partie affichage du main

    # on récupère dans la réponse ce qu'on veut afficher (des dictionnaires, et periodes une liste de dictionnaire)
    commune = reponse["commune"]
    culture = reponse["culture"]
    modele = reponse["modele"]
    periodes = reponse["periodes"]

    print("Commune    :", commune["nom"], f"({commune['latitude']}, {commune['longitude']})")
    print("Culture    :", culture["nom"])
    print("Modèle     :", modele["code"])
    print("Indicateur :", indicateur["libelle"], f"({CODE})")
    print("Périodes :")
    for p in periodes:
        print(f"  {p['id_temps']}. {p['libelle']} ({p['annee_debut']}–{p['annee_fin']}, {p['type_periode']})")

    if reponse["source"] == "cache":
        print("\nRésultat déjà calculé, relu depuis fact_indicateur (aucun appel API) :")
    else:
        # on vient de calculer : le détail année par année est disponible
        print(f"\n{indicateur['libelle']} :")
        for p in periodes:
            r = reponse["detail"][p["id_temps"]]
            print(f"  {p['libelle']} : {r['moyenne']} {indicateur['unite']} en moyenne")
            print("     année par année :", r["par_annee"])
        print(f"\nCalculé puis enregistré, relu depuis fact_indicateur ({len(reponse['lignes'])} lignes) :")

    for l in reponse["lignes"]:
        print(f"  {l['libelle']} | {l['commune']} | {l['culture']} | {l['valeur']} {indicateur['unite']} | calculé le {l['date_calcul']}")