# Décisions techniques — équipe 04

*Mise à jour : 19 décembre 2026. Chaque décision est proposée par un pôle et **doit être validée par l'équipe** (cocher la case une fois validée). Une décision remplacée reste dans le fichier, barrée dans son titre, avec la raison du changement.*

## D1 — Pile technique : application PHP, module de calcul Python du pôle DATA

- [ ] validée par l'équipe

**Décision** : l'application est en PHP 8.2+ avec **CodeIgniter 4**, base **MariaDB/MySQL**, hébergée sur **Alwaysdata**. Le **calcul des indicateurs** est un module **Python** du pôle DATA (`calcul/`), appelé par l'application à chaque diagnostic.

```
ClimateApi (DEV) ─► séries du contrat v1.0 ─► calcul/calculer.py (DATA) ─► moyennes par période ─► fact_indicateur (par session)
```

**Pourquoi** : l'énoncé fait du pôle DATA le propriétaire de la logique de calcul (« DEV produit les séries, DATA produit les faits »). Le pôle DATA ajoute un indicateur dans un seul fichier, `calcul/indicateurs.py`, sans toucher au PHP. Le module ne se connecte ni à la base ni à l'API, et n'utilise que la bibliothèque standard de Python : rien à installer sur Alwaysdata. L'application garde ce qui relève du pôle DEV : client API (cache, erreurs, quota), écriture des faits par session, affichage, RGPD.

**Contrat PHP ↔ Python** : `calcul/README.md`. Les codes d'indicateurs sont ceux du pôle DATA (`jours_stress`, `jours_gel`, `jours_temp_opti`, `gdd`, `jours_pluie`, `echaudage`, `avortement_floral`).

**Ce qui est abandonné** :
- le prototype Flask du dépôt `SA-3.01-Climat-Cultures` et SQLite ;
- le calcul en PHP de la première version du MVP (`Indicateurs.php` ne sert plus qu'à l'affichage) ;
- la connexion directe du script `calculer.py` du pôle DATA à la base et à l'API (`db.py`, `openmeteo_client.py`) : le 30/11, `indicateurs.py` et `calculer.py` ont remplacé l'ancien module dans `calcul/`. La fonction de calcul `calculer_indicateur` est reprise sans changement, mais elle reçoit les séries du PHP au lieu de les chercher elle-même ;
- les tests automatiques (PHPUnit et jeu d'essais Python), retirés le 30/11. La seule vérification restante est `php spark deploiement:verifier`.

*Version précédente (24/11)* : « une seule pile, tout en PHP ». Remplacée le 27/11, quand l'équipe a confié le calcul au pôle DATA (PR #2).

## D2 — Journée exactement au seuil : règles du pôle DATA

- [ ] validée par l'équipe (pôle DATA)

**Décision** : un jour est gelé si `t_min ≤ seuil_gel_c` (**au seuil ou en dessous**). Un jour est en stress thermique si `t_max ≥ seuil_stress_thermique_c`. L'échaudage et l'avortement floral comptent les jours où `t_max > seuil_stress_thermique_c` (strictement), sur leur période de l'année. Le GDD prend la moyenne `(t_max + t_min) / 2`.

**Pourquoi** : ce sont les règles écrites par le pôle DATA, propriétaire du calcul, dans `calcul/indicateurs.py`.

**Point ouvert pour le pôle DATA** : la règle de stress thermique est `>` dans le SQL du J2 mais `≥` dans le Python. C'est le Python qui s'applique, à confirmer.

**Où** : `calcul/indicateurs.py`. Le texte affiché à l'utilisateur (`app/Libraries/Indicateurs.php`, champ `regle`) doit décrire la même règle.

*Version du 27/11* : `<` (strictement sous le seuil) pour le gel, d'après le SQL du J2. Remplacée le 30/11 par la règle du `indicateurs.py` du pôle DATA.

*Version précédente (24/11)* : `≤` pour le gel et `≥` pour la chaleur, par prudence (signaler un risque de trop plutôt qu'en manquer un). Remplacée le 27/11 : le calcul appartient au pôle DATA, et ce sont ses règles qui s'appliquent. L'écart reste faible : sur Toulouse 2015, aucun jour n'est exactement à 0 °C.

## D3 — Valeur manquante : ignorée et signalée, jamais remplacée par 0

- [ ] validée par l'équipe

**Décision** : une journée sans donnée pour une variable de l'indicateur est **ignorée** (jamais comptée comme gel, pluie…). Une année absente de la série n'entre pas dans la moyenne de l'horizon. Une année **sans gel** vaut 0 et compte dans la moyenne.

**Pourquoi** : remplacer un manque par 0 fausserait les moyennes. Une année entière sans donnée (panne de l'API, modèle incomplet) ferait baisser la moyenne comme si elle n'avait eu aucun jour de gel.

**Où** : les fonctions de `calcul/indicateurs.py` ignorent les `None` ; `calculer_indicateur` (`calcul/calculer.py`) fait la moyenne des années présentes dans la série.

**Point ouvert pour le pôle DATA** : une année présente dans la série mais dont **toutes** les valeurs manquent (panne de l'API) compte pour 0 et fait baisser la moyenne. L'ancien module l'excluait. La page de résultat n'indique plus le nombre de journées manquantes (l'analyse année par année a été retirée le 30/11).

## D4 — Quatre périodes de 10 ans : deux de référence, deux de projection

- [ ] validée par l'équipe

**Décision** : les périodes du pôle DATA, dans la table `dim_temps` (`ReferentielSeeder`) :

| `id_temps` | Période | `type_periode` |
|---|---|---|
| 1 | 2000-2009 | `reference` |
| 2 | 2010-2019 | `reference` |
| 3 | 2030-2039 | `projection` |
| 4 | 2040-2049 | `projection` |

La **référence** est l'ensemble des deux premières périodes (2000-2019, 20 années) : c'est sur elle que se calcule la correction ERA5 (D8), et l'évolution d'une projection est comparée à sa moyenne. Le code ne contient aucune année : il lit les périodes et leur type dans `dim_temps`, et accepte n'importe quel nombre de périodes (au moins deux).

**Pourquoi** : c'est le découpage du travail du pôle DATA. Dix ans sont le minimum pour qu'une moyenne climatique ait un sens, et vingt ans de référence rendent la correction moins sensible à une année exceptionnelle.

**Coût** : une requête par période et par modèle (environ 261 appels pondérés chacune), plus une requête ERA5 pour toute la référence (environ 522). Avec MRI et EC-Earth (D12), cela fait environ 2 610 appels pondérés pour un diagnostic non encore en cache. Les réponses de l'API sont gardées en cache 30 jours (365 jours pour ERA5).

*Version précédente (24/11)* : deux horizons, référence **2011-2020** et projection **2041-2050**, choix du kit. Le point ouvert du 27/11 (la base partagée ne peut contenir qu'une seule version de `dim_temps`) a été tranché en faveur des quatre périodes du pôle DATA, celles que contient aujourd'hui `ReferentielSeeder`.

## ~~D5 — Un seul modèle : aucun indice de confiance affiché~~

*Remplacée le 18/12 par **D12** : un second modèle, `EC_Earth3P_HR`, est interrogé, et l'application calcule une fourchette entre les deux modèles corrigés. Ce qui reste valable : aucun « indice de confiance » en pourcentage, aucun « scénario médian », aucune source non interrogée, et la règle « d'où vient cette donnée ? » pour tout écran.*

- [ ] validée par l'équipe

**Décision** : le sprint 1 n'interroge que `MRI_AGCM3_2_S`. Les écrans **n'affichent aucun indice de confiance**. L'« indice de confiance du modèle : 85 % » des maquettes est retiré, car rien ne le calcule. Ils n'affichent pas non plus de « scénario médian » (Open-Meteo ne propose qu'un scénario, proche du plus pessimiste), ni de source que nous n'interrogeons pas (DRIAS, Météo-France, Copernicus).

**Règle pour tout écran** : *cette donnée, d'où vient-elle ?* Si on ne peut pas répondre, elle ne s'affiche pas. La page de résultat comporte un encadré « D'où viennent ces données ? ». Un seuil sans source y est marqué « non sourcé ».

**Suite (sprint 2)** : ajouter un second modèle, puis afficher une fourchette entre les deux.

## D6 — ET0 livrée mais pas affichée

- [ ] validée par l'équipe

**Décision** : la colonne `et0` est fournie dans les séries (contrat v1.0), mais aucun écran ne l'affiche tant que le pôle DATA ne l'a pas comparée à un calcul de Hargreaves.

**Pourquoi** : le retour du prof signale que ces valeurs paraissent nettement trop hautes. L'échantillon donne 2,01 mm le 1er janvier 2015 à Toulouse, ce qui semble élevé pour un jour d'hiver.

## D7 — Seuils des cultures : référentiel du kit en attendant celui du pôle DATA

- [ ] remplacé par le référentiel de l'équipe

**État actuel** : `app/Database/Seeds/data/referentiel-cultures.csv` est le référentiel du kit du prof, dont beaucoup de valeurs sont marquées `a_completer`. L'application affiche alors « non sourcé ».

**À faire (pôle DATA)** : remplacer ce fichier par le référentiel sourcé de l'équipe, en gardant les mêmes colonnes, puis lancer `php spark db:seed ReferentielSeeder`. Aucun code à modifier. La règle de l'amorçage s'applique : en cas d'écart faible entre sources, retenir la valeur la plus prudente et noter la fourchette ; sans aucune source, garder la valeur et écrire « non sourcé ».

## D8 — Projections corrigées par la méthode des anomalies (ERA5)

- [ ] validée par l'équipe

**Décision** : les projections de MRI sont corrigées avec les observations ERA5 des périodes de référence (2000-2019, lues dans `dim_temps` par `type_periode`). `delta = moyenne ERA5 − moyenne MRI` sur la référence ; chaque année de projection devient `max(0, valeur MRI + delta)` ; la valeur d'une période est la moyenne de ses années corrigées. L'écart est additif pour les 7 indicateurs. Le calcul est fait par `calcul/correction.py`, testé par `calcul/test_correction.py`.

**Pourquoi** : MRI et ERA5 ne donnent pas les mêmes niveaux sur le passé (par exemple plus de jours de gel dans ERA5). Comparer une projection MRI à une référence ERA5 mélangerait un écart de modèle et un vrai changement climatique. On garde donc le signal d'évolution de MRI et on le pose sur le niveau observé.

**Bornage** : une valeur annuelle ne peut pas être négative (jours de gel, mm…), donc chaque année est bornée à 0 avant la moyenne. Conséquence : la moyenne d'une période peut différer de « moyenne MRI + delta » quand des années sont bornées. Nous avons choisi la cohérence « moyenne de la période = moyenne de ses années ».

**Limites** : les entrées du calcul sont déjà arrondies à 1 décimale (erreur d'au plus 0,1 par valeur). Un delta additif est discutable pour des indicateurs très asymétriques (jours de gel proches de 0) : le bornage en limite les effets. Les valeurs sont enregistrées sous un modèle distinct, `MRI_anomalie_corrige` (« MRI corrigé »), à côté de MRI brut et d'ERA5, qui restent stockés. Un indicateur non calculable n'a pas de valeur corrigée.

**Repli** : si ERA5 ou la correction échoue, le diagnostic continue avec MRI brut (`corrige: false`), l'erreur est écrite dans les logs et les anciennes valeurs corrigées de la sélection sont effacées. Format du résultat : voir [`contrat-interface.md`](contrat-interface.md), section 3.

**Depuis le 18/12 (D12)** : la même correction, avec la même référence ERA5, s'applique séparément à chaque modèle (MRI et EC-Earth). Rien ne change pour MRI : ses valeurs corrigées sont identiques à celles d'avant.

## D9 — Graphique année par année : SVG dessiné en PHP plutôt que Chart.js

- [ ] validée par l'équipe

**Contexte** : deux versions du graphique ont été faites en parallèle. La branche `dataviz` (Valentin) dessine une courbe Chart.js par indicateur sur l'ancienne page, qui affichait tous les indicateurs. La branche `J4_visualisations` (pôle DEV) dessine un graphique SVG en PHP sur la nouvelle page, qui n'affiche qu'un indicateur à la fois avec des onglets. Les deux modifient `app/Views/diagnostic.php` et entrent en conflit.

**Décision** : on garde le **SVG dessiné en PHP** (`app/Libraries/GraphiqueAnnuel.php`). La branche `dataviz` n'est pas fusionnée.

**Pourquoi** :
- le graphique s'affiche sans JavaScript et sans bibliothèque à embarquer (pas de `chart.umd.min.js` à tenir à jour) ;
- il est fait pour la page actuelle, qui n'affiche qu'un indicateur à la fois ; la version Chart.js a été écrite pour l'ancienne page et serait à adapter ;
- accessibilité : le SVG porte `role="img"`, un titre et une description lus par les lecteurs d'écran, et les mêmes valeurs restent lisibles dans les tableaux de la page ;
- la bulle de valeur au survol d'un point est faite en CSS, sans délai et sans script.

**Ce que l'on reprend de `dataviz`** : les mêmes données (`periodes[].annees` et `brut.annees` de la clé « resultats », voir [`contrat-interface.md`](contrat-interface.md)) et la même lecture : passé, projection corrigée et projection brute en pointillés.

**Limite** : le graphique est moins interactif que Chart.js (pas de zoom).

*Ajout du 18/12 (D12)* : la légende permet maintenant de masquer ou d'afficher les courbes de projection (cases à cocher). Ce filtre est fait en CSS (`:has()`), toujours sans JavaScript. Un navigateur qui ne connaît pas `:has()` affiche le graphique par défaut, et ses cases sont sans effet.

## D10 — Sécurité et robustesse : pas de comptes, des entrées contrôlées, des pannes prévues

- [ ] validée par l'équipe

**Décision : pas d'authentification.** L'application n'a ni comptes ni mots de passe. Chaque visiteur reçoit un identifiant anonyme, tiré au hasard (128 bits) et gardé dans sa session côté serveur. Il n'est pas égal à l'identifiant du cookie. La session expire à la fermeture du navigateur. Le visiteur peut télécharger ses données ou les effacer (« Mes données »).

**Pourquoi** : l'application ne garde que les diagnostics de la session en cours et aucune donnée personnelle. Des comptes obligeraient à stocker des adresses et des mots de passe, donc à les protéger, pour un service qui n'en a pas besoin. Un seul formulaire modifie des données (« Effacer mes données ») : il est protégé par un jeton CSRF.

**Sécurité, ce qui est en place** :
- **Entrées** : tout ce qui vient de l'URL est validé. La commune et la culture doivent être des entiers positifs, et l'indicateur doit figurer dans la liste de `Indicateurs.php` (sinon erreur 400). Sur `/series`, les dates doivent être valides, comprises entre 1950 et 2050, et couvrir 10 ans au plus. Le Query Builder échappe les requêtes SQL, et les vues passent les valeurs affichées par `esc()`.
- **Formulaires** : le filtre CSRF s'applique à toute requête POST (`app/Config/Filters.php`, `$methods`).
- **Secrets** : `.env` n'est pas dans Git, il est en `chmod 600` sur le serveur et la clé Open-Meteo n'est jamais dans le code. La racine du site est `public/`, donc `.env` et le code ne sont pas téléchargeables.
- **Production** : `CI_ENVIRONMENT = production` (pas de page d'erreur détaillée), HTTPS forcé, cookie de session `secure` et `httponly`, en-têtes de sécurité (filtre `secureheaders`). Voir [`deploiement.md`](deploiement.md), étape 4.
- **Messages d'erreur** : quand le diagnostic échoue, le visiteur voit un message général. Le détail (chemins du serveur, sortie de Python, réponse de l'API) ne va que dans `writable/logs/`.

**Robustesse, ce qui est en place** :
- **Cache** : chaque réponse d'Open-Meteo est gardée 30 jours, et 365 jours pour les observations ERA5. Le quota gratuit est partagé par toute l'IUT, et un diagnostic déjà fait ne coûte plus d'appel.
- **Quota dépassé (429)** : deux nouveaux essais, après 2 s puis 5 s. Si la clé de la promo est refusée, l'application repasse à l'API gratuite.
- **API injoignable** : au plus 10 s pour se connecter et 30 s pour la réponse, puis un message clair, sans nouvel essai.
- **Réponse incomplète** : une réponse de l'API sans l'une des 5 variables du contrat est refusée, et n'est pas mise en cache (modèles comme ERA5).
- **Module de calcul** : arrêté au bout de 30 s, avec un message dans les logs. Les réponses de Python passent par des fichiers temporaires, et non par des tubes : sous Windows, un tube ne rendait que les 8 192 premiers octets, et une réponse plus longue (celle de la correction à deux modèles) bloquait PHP et Python sans que le délai joue (corrigé le 18/12).
- **Second modèle (EC-Earth) en échec** : le diagnostic continue avec MRI seul (`nb_modeles` = 1), l'erreur va dans les logs (D12).
- **Correction ERA5 impossible** : le diagnostic continue avec MRI brut (D8) et la page le signale.

**Limites** : il n'y a pas de limite au nombre de diagnostics par visiteur. Un visiteur qui demanderait beaucoup de communes différentes pourrait épuiser le quota partagé. La politique de sécurité du contenu (CSP) de CodeIgniter n'est pas activée.

## D11 — Accessibilité : vérification du sprint 2 et limites du graphique

- [ ] validée par l'équipe

**Vérification (17/12)** : relecture des vues et de `public/css/style.css`, et calcul des contrastes avec la formule WCAG 2.1. Les 15 paires de couleurs de texte dépassent le minimum de 4,5:1 (le texte gris le plus pâle est à 5,2:1).

**Déjà en place** : `lang="fr"`, titre de page qui nomme l'indicateur, la commune et la culture, titres h1-h2-h3 sans saut. Menus avec `aria-label` et onglet actif marqué `aria-current="page"`. Chaque liste du formulaire a son libellé. Le graphique SVG porte `role="img"` avec un titre et une description. Les couleurs ne portent pas seules l'information : la projection brute est en pointillés, et le bleu et l'orange restent distinguables pour les daltonismes courants. Les tableaux utilisent `scope`.

**Corrigé** :
- lien « Aller au contenu », visible au focus, pour sauter l'en-tête au clavier (RGAA 12.7) ;
- contour de focus blanc dans l'en-tête : l'orange n'y donnait que 2,1:1 (minimum 3:1) ;
- bord des listes déroulantes à 3,1:1 au lieu de 1,8:1 ;
- tableaux à défilement horizontal utilisables au clavier (`tabindex="0"`, `role="region"`, `aria-label`) ;
- emoji du logo masqué aux lecteurs d'écran (`aria-hidden`).

**Limites acceptées** :
- **Bulle de valeur** : elle ne s'ouvre qu'au survol de la souris. Rendre chaque point accessible au clavier ajouterait une quarantaine d'arrêts de tabulation. Les mêmes valeurs sont dans le tableau « Valeurs année par année », et la description du graphique y renvoie.
- **Texte du graphique sur mobile** : le SVG est réduit à la largeur de l'écran, donc ses graduations deviennent très petites sur un téléphone (environ 6 px sur 360 px de large). Les agrandir les ferait se chevaucher. Les tableaux restent lisibles à toutes les tailles.

**Pas encore fait** : un test avec un vrai lecteur d'écran (NVDA) et un audit RGAA complet.

## D12 — Deux modèles corrigés : une fourchette d'incertitude

- [ ] validée par l'équipe

**Décision** : en plus de `MRI_AGCM3_2_S` (≈ 20 km), l'application interroge `EC_Earth3P_HR` (consortium EC-Earth, Europe, ≈ 29 km), sur les mêmes périodes et avec les mêmes 5 variables. Chaque modèle est corrigé **séparément** avec ERA5, par la méthode de D8 : `corrigé = max(0, valeur du modèle + (moyenne ERA5 − moyenne du modèle))` sur la même référence (2000-2019), année par année. Pour chaque période de projection, l'**ensemble** des modèles corrigés donne :
- `moyenne` : moyenne de ses années, chaque année étant la moyenne des modèles corrigés pour cette année ;
- `min` et `max` : la plus petite et la plus grande moyenne de période parmi les modèles corrigés ;
- `evolution` : moyenne de l'ensemble − moyenne ERA5 de la référence ;
- `nb_modeles` : le nombre de modèles corrigés utilisés, et la valeur de chaque modèle.

Le calcul est fait en Python (`calcul/correction.py`, fonction `corriger_modeles`), qui accepte n'importe quel modèle ; il est testé par `calcul/test_correction.py`.

**Pourquoi** : un seul modèle donne un chiffre sans aucune idée de sa fiabilité. Deux modèles d'origines différentes (Japon, Europe) montrent l'écart entre deux projections plausibles. C'est ce que demandait la « suite » de D5.

**Ce n'est pas un indice de confiance** : `min`–`max` est l'écart entre **deux** modèles, pas un intervalle de probabilité. Les deux modèles suivent le même scénario d'émissions (le seul d'Open-Meteo). La page ne doit donc pas le présenter comme « la vraie valeur est entre … et … ».

**Stockage** : deux lignes dans `dim_modele`, sans nouvelle table : `EC_Earth3P_HR` (EC-Earth brut, id 4) et `EC_Earth_anomalie_corrige` (« EC-Earth corrigé », id 5), enregistrés dans `fact_indicateur` et `fact_indicateur_annuel` comme MRI. L'**ensemble n'est pas stocké** : il se recalcule à chaque diagnostic à partir des modèles corrigés, qui sont en base. C'est la seule exception à la règle « le JSON ne contient jamais une valeur absente de la base » ([`contrat-interface.md`](contrat-interface.md), section 3).

**Repli** :
- MRI reste **obligatoire** : s'il échoue, le diagnostic échoue, comme avant ;
- si EC-Earth échoue (API, quota, modèle absent de `dim_modele`, module), l'erreur va dans les logs et le diagnostic continue avec MRI seul : `nb_modeles` = 1, `modeles_absents` = `["EC_Earth3P_HR"]`, et les anciennes valeurs d'EC-Earth de la sélection sont effacées ;
- si ERA5 ou la correction échoue : MRI brut seul (D8), `nb_modeles` = 1, pas d'ensemble.

**Compatibilité** : les champs déjà lus par la page (`source`, `moyenne`, `annees`, `brut`, `evolution`, `delta`) gardent les valeurs de **MRI corrigé** : la page actuelle s'affiche exactement comme avant. L'ensemble et le détail par modèle sont dans des clés nouvelles (`ensemble`, `modeles`, `nb_modeles`, `modeles_absents`).

**Coût** : un diagnostic non encore en cache passe de 5 à 9 requêtes à l'API (4 pour MRI, 4 pour EC-Earth, 1 pour ERA5), soit environ 2 610 appels pondérés au lieu de 1 566. Le cache (30 jours pour les modèles, 365 jours pour ERA5) évite de les refaire.

**Suite (pôle DEV)** : afficher la fourchette sur la page et le graphique, puis remonter l'ensemble dans les champs principaux et retirer les anciennes clés une fois la page adaptée.

**Fait côté DEV le 18/12** (version minimale) :
- sous la phrase d'évolution : « Avec un second modèle (EC-Earth3P-HR), 2040-2049 : entre X et Y », suivi de « C'est l'écart entre deux modèles, pas une certitude » ; si EC-Earth a échoué, une mention discrète « second modèle indisponible » ;
- dans le tableau par décennie : une colonne « Fourchette des 2 modèles » pour les projections, absente s'il n'y a qu'un modèle ;
- encadrés « Comment lire ces valeurs ? » et « D'où viennent ces données ? » : les deux modèles nommés, et la fourchette présentée comme un écart entre modèles, pas un intervalle de probabilité ;
- la phrase « entre X et Y » vient de `Indicateurs::fourchette()`, testée par PHPUnit (`tests/unit/IndicateursTest.php`).

**Choix** : la phrase d'évolution et le **graphique restent sur MRI corrigé**, pour que la phrase, le graphique et le tableau montrent les mêmes nombres ; la fourchette s'ajoute à côté.

**Ajouté ensuite le 18/12, sur une idée d'un membre de l'équipe : filtres de courbes sur le graphique.** Avec deux modèles, la légende devient « Courbes affichées » :
- MRI corrigé (courbe, points, bulles et moyennes des projections) et MRI avant correction sont cochés ;
- EC-Earth corrigé est **décoché** : sa courbe (tirets violets, sans points) n'apparaît que si on coche sa case ;
- le passé observé (ERA5) et les bandes de fond restent toujours affichés ;
- l'axe des valeurs tient compte d'EC-Earth même caché, pour que l'échelle ne change pas quand on coche une case.

La page par défaut reste donc celle de MRI corrigé, comme le verdict et le tableau. Le filtre est fait en CSS, sans JavaScript (voir D9).

**Remplacé le 19/12 : un encadré « Incertitude » à la place de la phrase sous le verdict.** La phrase « Avec un second modèle… » passait inaperçue. Sous le verdict, la page montre maintenant :
- trois **chiffres clés** : passé, projection de MRI corrigé, évolution (les nombres du verdict et du tableau, sans nouveau calcul) ;
- un encadré **« Incertitude : deux modèles, deux résultats »** : la fourchette en une phrase (`Indicateurs::fourchette()`), puis un **schéma** sur deux lignes à la même échelle : en haut la moyenne du passé, en bas la moyenne de chaque modèle corrigé (`modeles[].moyenne` de la dernière projection), reliées par une bande, la fourchette. Un pointillé descend du passé : on voit si l'évolution annoncée est plus grande que l'écart entre les modèles ;
- une légende et la phrase « plus la bande est large, moins les modèles sont d'accord ; ce n'est pas un intervalle de probabilité ».

Le schéma est un SVG écrit en PHP (`App\Libraries\EchelleFourchette`, comme le graphique, D9), testé par `tests/unit/EchelleFourchetteTest.php`. Il n'apparaît qu'avec deux modèles ; avec un seul, la mention « second modèle indisponible » reste.

**Pas fait** (pas de sprint 3) : l'ensemble (moyenne des deux modèles) à la place de MRI corrigé dans les champs principaux, et une bande min-max sur le graphique année par année.

## D13 — Design de l'application : sobre, sans dépendance

- [ ] validée par l'équipe

**Décision** : une seule feuille de style écrite à la main (`public/css/style.css`), sans framework CSS ni police téléchargée. Le 19/12, le design du 18/12 (ombres douces, onglets en pilules, encadrés à barre colorée, émoji dans le logo) a été remplacé par un design plus sobre :
- fond gris-vert très clair, cartes blanches à bord fin, sans ombre ;
- grand titre, nom du site et verdict en **serif**, avec les polices déjà installées sur l'ordinateur (Charter, Sitka, Cambria, Georgia : variable `--police-titres`) ; texte et sous-titres en sans serif système ;
- logo : une feuille jaune sur fond vert (`public/img/logo.png`), aussi utilisée comme icône d'onglet (`public/favicon.ico`) ;
- onglets soulignés, chiffres clés en grand, encadré d'incertitude orange clair (voir D12), tableaux à filets fins ;
- lignes de texte limitées à 68 caractères.

**Pourquoi** :
- **aucune police externe** (Google Fonts, par exemple) : pas de dépendance, et aucune adresse IP de visiteur envoyée à un tiers, donc rien à ajouter à la page « Données personnelles » (RGPD) ;
- les couleurs des données (bleu pour le passé, orange pour 2050, violet pour EC-Earth) sont les mêmes partout : graphique, chiffres clés, schéma de la fourchette, logo ;
- l'accessibilité de D11 est conservée : contrastes vérifiés, contour de focus orange visible partout, bords visibles en mode « contraste élevé » de Windows, animations coupées si le système le demande.
