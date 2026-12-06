# 🔁 Revue de sprint — Équipe 4 —
 Sprint n° 1

> **SAÉ 3.01 « Climat & Cultures »** — une fiche par revue (J3 et J4). À conserver dans le dépôt Git.

- **Période :** semaines 46 à 48, du 09/11 au 29/11/2026.
- **Présents :** GROSJEAN Louka -Pôle Dev
TCHOKOUADI CHAH Bryan - pôle Dev
Diabate Assane - Pôle Data
MONAR Nathan - Pôle Data 
Carpentiro Valentin- Pôle DATA

## 1. Objectifs prévus pour ce sprint
- Pôle DEV :
  - une application MVP qui communique avec le reste ;
  - le client de l'API Open-Meteo opérationnel côté serveur ;
  - une navigation de base ;
  - le MVP déployé sur Alwaysdata.
-  Pôle DATA :
  - les dimensions peuplées ;
  - une première requête qui joint les dimensions et les séries de l'API ;
  - au moins un indicateur calculé ;
  - une restitution simple ;
  - un jeu d'essais.
- Commun :
l'intégration DEV/DATA, c'est-à-dire que l'application affiche réellement les indicateurs calculés, puis la revue de sprint.
## 2. Réalisé

**💻 Pôle DEV**
- Fait :
  - Application en ligne sur Alwaysdata : https://dripreaper.alwaysdata.net :
    - accueil, page « Données personnelles » et page « À propos » ;
    - un diagnostic réel, avec les 7 indicateurs ;
    - l'effacement des données ;
  - Application CodeIgniter 4 de bout en bout :accueil (choix d'une commune et d'une culture) → diagnostic → page de résultat. On y trouve l'évolution entre la période de référence et l'horizon 2050, un tableau des indicateurs et un encadré « D'où viennent ces données ? ».
  - Client API Open-Meteo côté serveur (`ClimateApi`) : cache de 30 jours, nouvelles tentatives sur l'erreur 429, clé API facultative lue dans `.env`, délais d'attente, validation des entrées.
  - Contrat d'interface v1.0 (`docs/contrat-interface.md`), avec un échantillon réel : Toulouse, 2015.
  - RGPD :
    - chaque visiteur a un identifiant de session, et chacun ne voit que ses propres résultats ;
    - page « Données personnelles » ;
    - export de ses données en CSV et bouton « Effacer mes données » ;
    - purge automatique des résultats de plus de 30 jours.
  - Intégration du module de calcul Python du pôle DATA(`ModuleCalcul.php`, PR #2) : le PHP envoie les séries, le Python renvoie les indicateurs, et le PHP les enregistre par session.
  - Préparation du déploiement :
    - procédure écrite (`docs/deploiement.md`) ;
    - commande `php spark deploiement:verifier`, qui contrôle PHP, Python, la base et l'API ;
    - 32 tests PHPUnit, retirés depuis par la PR #4 (voir § 4).
- En cours / non fait :
  - Pas de test pour le moment

**📊 Pôle DATA**
Fait :
- Schéma en étoile peuplé (migration CreateSchemaEtoile + ReferentielSeeder) : dim_commune (118 communes avec code INSEE et coordonnées), dim_culture (10 cultures), dim_temps (référence 2011-2020, projection 2041-2050), dim_modele (MRI_AGCM3_2_S), et la table de faits fact_indicateur (commune × culture × période × modèle × indicateur).
- Module de calcul Python (calcul/indicateurs.py + calcul/calculer.py) : il reçoit les séries du contrat v1.0 et renvoie la moyenne par période de chaque indicateur. Il n'utilise que la bibliothèque standard, donc rien à installer sur AlwaysData.
- 7 indicateurs codés (au lieu d'un seul prévu) : jours de gel, jours de stress thermique, jours à température optimale (ajouté le 30/11), GDD sur la saison 1er avril → 31 octobre, jours de pluie (≥ 1 mm), échaudage (avril-juin) et avortement floral (1er juillet → 15 août).
- Valeurs manquantes : un jour sans donnée est ignoré, jamais compté comme 0 (décision D3). Un indicateur dont la culture n'a pas le seuil nécessaire est renvoyé « non calculable », avec un message.
- Version autonome (indicateurs/) : calculer.py lit les dimensions dans la base MySQL AlwaysData (db.py) et appelle l'API Open-Meteo avec un cache (openmeteo_client.py). L'appli intégrée a repris sa fonction calculer_indicateur sans la modifier.
- Vérification à la main : sur l'échantillon réel du contrat (Toulouse 2015, maïs grain, seuil de gel 0 °C), le module donne 8 jours de gel, et un comptage direct des jours où t_min ≤ 0 dans le CSV donne aussi 8. Pour la même série, le module donne aussi 137 jours de pluie et un GDD de 2 635 °C·j.

En cours / non fait :

- Référentiel des cultures pas encore sourcé : on utilise toujours celui du kit, où seules 3 cultures ont une valeur vérifiée (blé : t_base ; maïs : t_base et GDD ; vigne : seuil de gel). Les autres valeurs sont marquées a_completer, et l'appli les affiche comme « non sourcé » (D7).
- Jeu d'essais : les tests automatiques (PHPUnit et test_module_calcul.py) ont été retirés le 30/11. Il ne reste aucun jeu de séries avec résultats attendus dans le dépôt.
- Règle du stress thermique à trancher : > dans le SQL de J2, ≥ dans le Python (D2).
- Périodes à harmoniser : le travail DATA utilise 4 décennies (2000-2009 … 2040-2049), alors que la base partagée en a 2 (2011-2020 / 2041-2050) (D4).
- Année entièrement vide : elle compte pour 0 et fait baisser la moyenne. L'ancien module l'excluait (D3).
    ET0 : livrée mais pas encore contrôlée par rapport à un calcul de Hargreaves, donc pas affichée (D6).

**👥 Intégration commune**
Le module DATA est intégré dans l'appli (PR #2 du 27/11, puis PR #4 du 30/11) : ModuleCalcul.php lui transmet les séries de ClimateApi en JSON, et les résultats sont enregistrés dans fact_indicateur (une ligne par session). La page de diagnostic commune × culture affiche automatiquement une carte par indicateur, avec la moyenne de référence et la moyenne de projection.

## 3. Démonstration
- Ce qui a été montré : Lien pour acceder au site :
 https://dripreaper.alwaysdata.net

 1. choisir une commune et une culture ;
  2. lire le diagnostic : évolution d'ici 2050 des 7 indicateurs et provenance des données ;
  3. télécharger ses données en CSV ;
  4. cliquer sur « Effacer mes données » et vérifier que le CSV est vide.
- Retour / remarques : 
- Les barres des graphiques n'ont ni axe ni unité. On compare des longueurs sans savoir à quoi elles correspondent : le graphique perd son sens, et seule la valeur écrite à droite reste lisible.
    - Les 7 indicateurs sont tous sur la même page. Ça montre que tout fonctionne de bout en bout, mais la page est trop chargée pour un utilisateur. Il faudrait séparer les indicateurs, par exemple par onglets, par pages ou par thème (froid, chaleur, eau).

## 4. Obstacles & décisions
- Obstacles rencontrés : Le MVP calculait tout en PHP, alors que le pôle DATA travaillait en Python. Ce désaccord d'architecture a été résolu en milieu de sprint
Le travail DATA est resté longtemps hors du dépôt, ce qui a retardé l'intégration jusqu'en fin de sprint.
- Décisions prises : 
  - D1 : application PHP (CodeIgniter 4) ; le calcul est un module Python dont le pôle DATA est propriétaire.
  - D2 :les règles de seuil sont celles du pôle DATA (gel `≤`, stress thermique `≥`, échaudage et avortement floral `>`).
  - D3 :une valeur manquante n'est jamais remplacée par 0. Point ouvert : une année entièrement vide compte aujourd'hui pour 0.
  - D4 : 4 périodes de 10 ans, de 2000 à 2049.
  - D5 : un seul modèle climatique, donc aucun indice de confiance affiché.
  - D6 :ET0 fournie dans les séries mais pas affichée.

## 5. Indicateurs
- Avancement vs prévu : 100% tout les objectifs du j3 ont été atteints
- 🌱 Usage IA sur le sprint : `[≈ tokens consommés / budget restant]`

## 6. Plan du prochain sprint
- Priorités : 
 (objectifs du J4 dans l'énoncé) :
  1. Visualiser l'incertitude : ajouter un 2ᵉ modèle climatique et afficher une fourchette plutôt qu'un chiffre unique. 
  2. Décalage des zones de culture d'ici 2050
  3. Restitution plus lisible : axes et unités sur les graphiques, indicateurs séparés, choix de la période de référence.
  4. Comptes utilisateurs et sécurité applicative: authentification, validation des entrées, HTTPS avec cookie `Secure`.
- Répartition DEV / DATA : 
- DEV :
    - redéploiement à chaque étape stable, procédure à jour ;
    - 2ᵉ modèle climatique, avec une fourchette affichée plutôt qu'un chiffre unique ;
    - comptes utilisateurs (`id_utilisateur`) ;
    - sécurité : validation des entrées, HTTPS ;
    - restitution plus lisible : un axe gradué et une unité sur les graphiques, les indicateurs séparés au lieu d'être tous sur une seule page ;
    - ergonomie et accessibilité ;
    - tests applicatifs.
  - DATA :
    - référentiel des cultures sourcé (D7) ;
    - jeu d'essais des indicateurs ;
    - comparaison de 2 modèles et calcul de la fourchette ;
    - décalage des zones de culture d'ici 2050 ;
    - point D3 (années sans données) ;
    - ET0 comparée à Hargreaves ;
    - mesures RGPD côté données.

## 7. Point d'équipe
- Ce qui a bien marché :
  - Le contrat d'interface et le module de calcul séparé : le pôle DATA est passé de 1 à 7 indicateurs en quelques jours, et la chaîne complète a continué de fonctionner.
  - Les décisions écrites et datées dans `docs/decisions.md`.
  - Le passage par des PR sur GitHub.
- À améliorer (collaboration, méthode) :
  - Des PR plus petites, un sujet par PR, relues par l'autre pôle avant la fusion.
  - Ne pas supprimer le travail de l'autre pôle (tests, documentation) sans en discuter d'abord.
  - Pousser son travail dans ledepot plus souvent plutôt qu'en fin de sprint.



