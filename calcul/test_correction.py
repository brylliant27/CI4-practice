"""Tests de calcul/correction.py (exemples chiffrés vérifiables à la main). Lancer : python calcul/test_correction.py"""
import json
import os
import subprocess
import sys
import unittest

# Dossier du module : celui de ce fichier (calcul/)
DOSSIER = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, DOSSIER)

from correction import corriger_projections  # noqa: E402


def annees(debut, valeurs):
    return {str(debut + i): v for i, v in enumerate(valeurs)}


def indicateur(par_periode, calculable=True, message=None):
    """Une réponse de calculer.py pour un indicateur : par_periode = {id_temps: {année: valeur}}."""
    periodes = {str(i): {"moyenne": round(sum(a.values()) / len(a), 1), "annees": a} for i, a in par_periode.items()}
    return {"libelle": "x", "unite": "x", "calculable": calculable, "message": message,
            "periodes": periodes if calculable else {}}


PERIODES = [{"id_temps": 1, "type_periode": "reference"}, {"id_temps": 2, "type_periode": "reference"},
            {"id_temps": 3, "type_periode": "projection"}]


class TestCorrection(unittest.TestCase):

    def test_A_additif(self):
        """Réf. MRI 21 (20,22,18,24), réf. ERA5 29 (30,26,28,32) : delta +8. Projection [10,14] -> [18,22]."""
        mri = {"jours_gel": indicateur({1: annees(2000, [20, 22]), 2: annees(2002, [18, 24]), 3: annees(2030, [10, 14])})}
        era5 = {"jours_gel": indicateur({1: annees(2000, [30, 26]), 2: annees(2002, [28, 32])})}
        r = corriger_projections(mri, era5, PERIODES)["jours_gel"]
        self.assertTrue(r["calculable"])
        self.assertEqual(r["delta"], {"era5": 29.0, "mri": 21.0, "valeur": 8.0})
        p = r["periodes"]["3"]
        self.assertEqual(p["annees"], {"2030": 18.0, "2031": 22.0})
        self.assertEqual(p["moyenne"], 20.0)                      # = moyenne brute 12 + delta 8
        self.assertEqual(p["evolution"], -9.0)                    # 20 - 29
        self.assertEqual(p["brut"], {"moyenne": 12.0, "annees": {"2030": 10, "2031": 14}})
        self.assertEqual(list(r["periodes"]), ["3"])              # seulement les projections

    def test_B_borne_annee_par_annee(self):
        """Delta -4 : 2 - 4 = -2 devient 0, 8 - 4 = 4. Moyenne de période = moyenne des années corrigées = 2."""
        mri = {"jours_stress": indicateur({1: annees(2000, [5, 7]), 2: annees(2002, [3, 5]), 3: annees(2030, [2, 8])})}
        era5 = {"jours_stress": indicateur({1: annees(2000, [1, 2]), 2: annees(2002, [0, 1])})}
        r = corriger_projections(mri, era5, PERIODES)["jours_stress"]
        self.assertEqual(r["delta"]["valeur"], -4.0)
        p = r["periodes"]["3"]
        self.assertEqual(p["annees"], {"2030": 0.0, "2031": 4.0})
        self.assertEqual(p["moyenne"], 2.0)                       # PAS 1.0 (= 5 - 4) : la borne a joué
        self.assertEqual(p["evolution"], 1.0)                     # 2 - moyenne ERA5 (1)
        self.assertTrue(all(v >= 0 for v in p["annees"].values()))

    def test_C_non_calculable(self):
        ok = indicateur({1: annees(2000, [1, 2]), 2: annees(2002, [1, 2]), 3: annees(2030, [3, 4])})
        mri = {"sans_seuil_mri": indicateur({}, calculable=False, message="seuil absent"),
               "sans_seuil_era5": ok, "absent_era5": ok, "bon": ok}
        era5 = {"sans_seuil_mri": ok, "sans_seuil_era5": indicateur({}, calculable=False, message="seuil absent"), "bon": ok}
        r = corriger_projections(mri, era5, PERIODES)
        for code in ("sans_seuil_mri", "sans_seuil_era5", "absent_era5"):
            self.assertFalse(r[code]["calculable"], code)
            self.assertIsNone(r[code]["delta"])
            self.assertEqual(r[code]["periodes"], {})
            self.assertTrue(r[code]["message"])
        self.assertTrue(r["bon"]["calculable"])                   # les autres indicateurs continuent

    def test_D_periodes_lues_par_type_pas_en_dur(self):
        periodes = [{"id_temps": 7, "type_periode": "reference"}, {"id_temps": 8, "type_periode": "reference"},
                    {"id_temps": 9, "type_periode": "projection"}, {"id_temps": 10, "type_periode": "autre"}]
        mri = {"x": indicateur({7: annees(1990, [10, 10]), 8: annees(1992, [10, 10]), 9: annees(2050, [5, 6]), 10: annees(2060, [1, 1])})}
        era5 = {"x": indicateur({7: annees(1990, [12, 12]), 8: annees(1992, [12, 12])})}
        r = corriger_projections(mri, era5, periodes)["x"]
        self.assertEqual(r["delta"]["valeur"], 2.0)
        self.assertEqual(list(r["periodes"]), ["9"])              # la période « autre » est ignorée
        self.assertEqual(r["periodes"]["9"]["annees"], {"2050": 7.0, "2051": 8.0})

    def test_E_periode_absente(self):
        mri = {"x": indicateur({1: annees(2000, [1, 2]), 2: annees(2002, [1, 2]), 3: annees(2030, [4, 5])})}
        era5_sans_ref2 = {"x": indicateur({1: annees(2000, [3, 4])})}   # la référence 2 manque dans ERA5
        self.assertFalse(corriger_projections(mri, era5_sans_ref2, PERIODES)["x"]["calculable"])
        # une projection absente de MRI est simplement ignorée
        era5 = {"x": indicateur({1: annees(2000, [3, 4]), 2: annees(2002, [3, 4])})}
        periodes = PERIODES + [{"id_temps": 4, "type_periode": "projection"}]
        self.assertEqual(list(corriger_projections(mri, era5, periodes)["x"]["periodes"]), ["3"])

    def test_F_moyenne_des_annees_redonne_la_periode(self):
        """Sans borne, moyenne des années corrigées = moyenne brute + delta (à l'arrondi près)."""
        mri = {"gdd": indicateur({1: annees(2000, [2400.3, 2450.7]), 2: annees(2002, [2380.1, 2420.9]), 3: annees(2030, [2500.4, 2520.2, 2490.6])})}
        era5 = {"gdd": indicateur({1: annees(2000, [2300.0, 2350.5]), 2: annees(2002, [2310.2, 2290.8])})}
        r = corriger_projections(mri, era5, PERIODES)["gdd"]
        p = r["periodes"]["3"]
        self.assertAlmostEqual(p["moyenne"], sum(p["annees"].values()) / 3, delta=0.05)
        self.assertAlmostEqual(p["moyenne"], p["brut"]["moyenne"] + r["delta"]["valeur"], delta=0.1)

    def test_G_exemple_du_plan(self):
        """L'exemple de JSON montré à l'équipe : delta 27,5 - 20,8 = +6,7."""
        mri = {"jours_gel": indicateur({
            1: annees(2000, [22, 18, 25, 21, 27, 19, 17, 23, 20, 24]), 2: annees(2010, [20, 22, 18, 23, 21, 19, 24, 17, 20, 16]),
            3: annees(2030, [15, 17, 14, 16, 13, 18, 12, 15, 14, 13]), 4: annees(2040, [12, 10, 14, 11, 9, 13, 10, 12, 8, 11])})}
        era5 = {"jours_gel": indicateur({
            1: annees(2000, [31, 26, 35, 28, 33, 24, 22, 30, 25, 29]), 2: annees(2010, [38, 30, 27, 22, 25, 23, 21, 29, 24, 28])})}
        periodes = [{"id_temps": 1, "type_periode": "reference"}, {"id_temps": 2, "type_periode": "reference"},
                    {"id_temps": 3, "type_periode": "projection"}, {"id_temps": 4, "type_periode": "projection"}]
        r = corriger_projections(mri, era5, periodes)["jours_gel"]
        self.assertEqual(r["delta"], {"era5": 27.5, "mri": 20.8, "valeur": 6.7})
        p3, p4 = r["periodes"]["3"], r["periodes"]["4"]
        self.assertEqual(list(p3["annees"].values()), [21.7, 23.7, 20.7, 22.7, 19.7, 24.7, 18.7, 21.7, 20.7, 19.7])
        self.assertEqual((p3["moyenne"], p3["evolution"], p3["brut"]["moyenne"]), (21.4, -6.1, 14.7))
        self.assertEqual(list(p4["annees"].values()), [18.7, 16.7, 20.7, 17.7, 15.7, 19.7, 16.7, 18.7, 14.7, 17.7])
        self.assertEqual((p4["moyenne"], p4["evolution"], p4["brut"]["moyenne"]), (17.7, -9.8, 11.0))

    def test_H_programme_complet(self):
        """Le script lancé comme par le PHP : JSON sur stdin, UNE ligne JSON sur stdout."""
        script = os.path.join(DOSSIER, "correction.py")
        mri = {"x": indicateur({1: annees(2000, [20, 22]), 2: annees(2002, [18, 24]), 3: annees(2030, [10, 14])})}
        era5 = {"x": indicateur({1: annees(2000, [30, 26]), 2: annees(2002, [28, 32])})}

        def lancer(entree):
            return subprocess.run([sys.executable, script], input=json.dumps(entree).encode("utf-8"), capture_output=True)

        ok = lancer({"mri": mri, "era5": era5, "periodes": PERIODES})
        self.assertEqual(ok.returncode, 0)
        self.assertEqual(len(ok.stdout.decode("ascii").strip().splitlines()), 1)      # une seule ligne, ASCII pur
        sortie = json.loads(ok.stdout)
        self.assertEqual(sortie["statut"], "ok")
        self.assertEqual(sortie["indicateurs"]["x"]["periodes"]["3"]["moyenne"], 20.0)

        for mauvais in ({"mri": mri}, {"mri": mri, "era5": era5, "periodes": [{"id_temps": 1, "type_periode": "reference"}]},
                        {"mri": mri, "era5": era5, "periodes": [{"id_temps": 3, "type_periode": "projection"}]}):
            ko = lancer(mauvais)
            self.assertEqual(ko.returncode, 1)
            self.assertEqual(json.loads(ko.stdout)["statut"], "erreur")
        illisible = subprocess.run([sys.executable, script], input=b"pas du json", capture_output=True)
        self.assertEqual((illisible.returncode, json.loads(illisible.stdout)["statut"]), (1, "erreur"))


if __name__ == "__main__":
    unittest.main(verbosity=2)
