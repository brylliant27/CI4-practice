"""
Connexion à la base MySQL hébergée chez alwaysdata.

Les identifiants ne sont JAMAIS écrits dans le code : ils sont lus dans le
fichier .env (exclu de Git par le .gitignore), à côté de ce script :

    DB_HOST=mysql-<compte>.alwaysdata.net
    DB_PORT=3306
    DB_USER=<utilisateur>
    DB_PASSWORD=<mot_de_passe>
    DB_NAME=<compte>_<nom_de_la_base>
"""
import os
import pymysql
import pymysql.cursors

DOSSIER = os.path.dirname(os.path.abspath(__file__))


def lire_env(nom, defaut=None):
    """Lit une variable d'environnement, sinon la cherche dans le fichier .env."""
    valeur = os.environ.get(nom)
    if valeur:
        return valeur.strip()
    chemin = os.path.join(DOSSIER, ".env")
    if os.path.exists(chemin):
        with open(chemin, encoding="utf-8-sig") as f:
            for ligne in f:
                cle, _, val = ligne.partition("=")
                if cle.strip() == nom:
                    return val.strip().strip("\"'")
    return defaut


def get_connection():
    """Ouvre une connexion MySQL """
    return pymysql.connect(
        host=lire_env("DB_HOST"),
        port=int(lire_env("DB_PORT", "3306")),
        user=lire_env("DB_USER"),
        password=lire_env("DB_PASSWORD"),
        database=lire_env("DB_NAME"),
        charset="utf8mb4",                     
        cursorclass=pymysql.cursors.DictCursor,
    )
