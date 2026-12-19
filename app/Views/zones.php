<?php
/**
 * Décalage des zones de culture : deux cartes de France, avant et après.
 *
 * @var array<string, mixed>             $donnees  contenu de calcul/zones/resultats.json
 * @var array<int, array<string, mixed>> $cultures les cultures disponibles, par identifiant
 * @var array<string, mixed>             $culture  la culture affichée
 */
use App\Libraries\CarteZones;

$etats    = CarteZones::ETATS;
$periodes = ['avant' => $donnees['avant'], 'apres' => $donnees['apres']];

// Villes qui changent d'état, rangées par nouvel état
$changements = [];
$nbFavorables = ['avant' => 0, 'apres' => 0];
foreach ($culture['villes'] as $nom => $v) {
    foreach ($nbFavorables as $moment => $nb) {
        $nbFavorables[$moment] += $v[$moment]['etat'] === 'favorable' ? 1 : 0;
    }
    if ($v['avant']['etat'] !== $v['apres']['etat']) {
        $changements[$v['apres']['etat']][] = $nom;
    }
}
?>
<?= $this->extend('layout') ?>

<?= $this->section('titre') ?>Zones de culture<?= $this->endSection() ?>

<?= $this->section('contenu') ?>

<section class="carte">
    <h1>Où pourra-t-on cultiver en 2050 ?</h1>
    <p class="intro">Choisissez une culture pour voir comment sa zone favorable se déplace en France.</p>
    <form class="formulaire" method="get" action="<?= site_url('zones') ?>">
        <label>
            Culture
            <select name="culture">
                <?php foreach ($cultures as $id => $c): ?>
                    <option value="<?= $id ?>"<?= $id === $culture['id'] ? ' selected' : '' ?>><?= esc($c['nom']) ?></option>
                <?php endforeach ?>
            </select>
        </label>
        <button type="submit" class="bouton">Afficher</button>
    </form>
</section>

<section class="carte">
    <h2><?= esc($culture['nom']) ?></h2>
    <div class="verdict">
        Villes favorables : <?= $nbFavorables['avant'] ?> sur <?= count($culture['villes']) ?> en <?= esc($periodes['avant']) ?>,
        <?= $nbFavorables['apres'] ?> en <?= esc($periodes['apres']) ?>.
    </div>
    <ul>
        <?php foreach ($changements as $etat => $noms): ?>
            <li><?= $etat === 'favorable' ? 'Deviennent favorables' : 'Deviennent trop chaudes' ?> :
                <strong><?= esc(implode(', ', $noms)) ?></strong></li>
        <?php endforeach ?>
        <?php if ($changements === []): ?><li>Aucune ville ne change de catégorie.</li><?php endif ?>
    </ul>

    <div class="cartes-zones">
        <?php foreach ($periodes as $moment => $annees): ?>
            <div>
                <h3><?= esc($annees) ?></h3>
                <?= CarteZones::svg($donnees['villes'], $culture['villes'], $moment, $culture['nom'] . ' en ' . $annees . ', détail dans le tableau') ?>
            </div>
        <?php endforeach ?>
    </div>
    <ul class="legende">
        <?php foreach ($etats as $code => $e): ?>
            <li><span class="etat <?= $code ?>" aria-hidden="true"><?= $e['symbole'] ?></span> <?= $e['libelle'] ?></li>
        <?php endforeach ?>
        <li><span class="etat change" aria-hidden="true"></span> La ville a changé</li>
    </ul>

    <details>
        <summary>Voir le détail par ville</summary>
        <div class="tableau-defilant" tabindex="0" role="region" aria-label="Détail par ville">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Ville (du nord au sud)</th>
                        <?php foreach ($periodes as $annees): ?>
                            <th scope="col"><?= esc($annees) ?></th>
                            <th scope="col">Chaleur</th>
                            <th scope="col">Jours trop chauds</th>
                        <?php endforeach ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($culture['villes'] as $nom => $v): ?>
                        <tr>
                            <th scope="row"><?= esc($nom) ?></th>
                            <?php foreach ($periodes as $moment => $annees): ?>
                                <td><?= $etats[$v[$moment]['etat']]['symbole'] ?> <?= $etats[$v[$moment]['etat']]['libelle'] ?></td>
                                <td class="nombre"><?= number_format($v[$moment]['chaleur'], 0, ',', ' ') ?> °C·j</td>
                                <td class="nombre"><?= number_format($v[$moment]['jours_chauds'], 1, ',', ' ') ?></td>
                            <?php endforeach ?>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    </details>
</section>

<section class="carte">
    <h2>Comment lire la carte ?</h2>
    <ul>
        <li><strong>Trop froid</strong> : la chaleur reçue du 1er avril au 31 octobre n'atteint pas les
            <?= number_format($culture['chaleur_necessaire'], 0, ',', ' ') ?> °C·j nécessaires pour arriver à maturité.</li>
        <li><strong>Trop chaud</strong> : il y a assez de chaleur, mais plus de <?= (int) $donnees['limite_jours_chauds'] ?> jours par an
            <?= $culture['hiver'] ? 'd\'avril à juin dépassent' : 'atteignent ou dépassent' ?>
            <?= number_format($culture['seuil_chaud'], 0, ',', ' ') ?> °C.</li>
        <li><strong>Favorable</strong> : assez de chaleur, et peu de jours trop chauds.</li>
    </ul>
    <p class="discret"><?= esc($periodes['avant']) ?> : températures observées (ERA5). <?= esc($periodes['apres']) ?> : projection du modèle
        MRI-AGCM3-2-S, corrigée de son écart avec les observations. Données Open-Meteo.</p>
    <p class="discret">La carte montre une tendance : elle ne tient compte ni de la pluie, ni du gel, ni du sol. Certains seuils
        des cultures restent à confirmer, et la limite de <?= (int) $donnees['limite_jours_chauds'] ?> jours est un choix de l'équipe.</p>
    <p class="discret">Le calcul utilise une seule valeur par culture, alors que certaines variétés demandent moins de chaleur.
        <?php if ($culture['nom'] === 'Vigne (raisin de cuve)'): ?>
        C'est pourquoi Reims et Strasbourg apparaissent trop froides pour la vigne en 2000-2009, alors qu'on en cultive
        déjà en Champagne et en Alsace.
        <?php endif ?>
        L'olivier n'est pas proposé : la chaleur dont il a besoin n'est pas encore renseignée.</p>
</section>

<?= $this->endSection() ?>
