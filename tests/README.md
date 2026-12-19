# Tests PHPUnit (pôle DEV)

Lancer tous les tests, depuis la racine du projet :

```bash
php vendor/bin/phpunit --testdox
```

Les tests n'utilisent ni la base de données ni l'API Open-Meteo : ils tournent sans `.env` rempli et sans connexion.

| Fichier | Ce qui est vérifié |
|---|---|
| `unit/IndicateursTest.php` | Phrase d'évolution (hausse ou baisse, stable, données manquantes), moyenne de référence (années manquantes ignorées) et fourchette des deux modèles (absente avec un seul modèle, D12) |
| `unit/GraphiqueAnnuelTest.php` | Graduations de l'axe, graphique vide sans période, SVG avec `role="img"` et titre échappé, courbe du second modèle (présente seulement avec deux modèles, prise en compte par l'axe) |
| `unit/EchelleFourchetteTest.php` | Schéma de la fourchette : rien sans second modèle ou sans valeur du passé, SVG avec `role="img"` et écart entre les modèles dans la description, bande visible quand les deux modèles donnent la même valeur (D12) |
| `feature/DiagnosticValidationTest.php` | Une commune qui n'est pas un nombre ou un indicateur inconnu donne une erreur 400 (D10) |

Le calcul des indicateurs est testé côté Python par le pôle DATA : `python calcul/test_correction.py`.

PHPUnit n'est plus déclaré dans `composer.json` depuis la PR #4. Pour le réinstaller sur un autre poste : `composer require --dev phpunit/phpunit:^10.5`.
