<?php
/**
 * @var array<string, mixed> $commune
 * @var array<string, mixed> $culture
 * @var array<string, mixed> $modele
 * @var list<array<string, mixed>> $horizons
 * @var array<string, array<string, mixed>> $indicateurs
 */
$reference = $horizons[0];
$futur     = $horizons[count($horizons) - 1];

/** Source affichée telle qu'écrite par le pôle DATA ; « a_completer » devient « non sourcé ». */
$source = trim(str_replace('a_completer', 'non sourcé', (string) ($culture['source'] ?? '')));
$source = $source === '' ? 'non sourcé' : $source;
?>
<?= $this->extend('layout') ?>

<?= $this->section('titre') ?><?= esc($commune['nom']) ?> · <?= esc($culture['nom']) ?><?= $this->endSection() ?>

<?= $this->section('contenu') ?>

<p><a href="<?= site_url('/') ?>">← Nouveau diagnostic</a></p>

<section class="carte">
    <h1><?= esc($culture['nom']) ?> à <?= esc($commune['nom']) ?></h1>
    <p class="discret">
        Comparaison <span class="pastille ref"></span><?= esc($reference['libelle']) ?> (<?= $reference['annee_debut'] ?>–<?= $reference['annee_fin'] ?>)
        et <span class="pastille fut"></span><?= esc($futur['libelle']) ?> (<?= $futur['annee_debut'] ?>–<?= $futur['annee_fin'] ?>),
        modèle climatique <?= esc($modele['libelle']) ?>.
    </p>
</section>

<?php foreach ($indicateurs as $ind): ?>
<section class="carte">
    <h2><?= esc($ind['libelle']) ?></h2>
    <?php if (! $ind['calculable']): ?>
        <p class="message alerte">Une donnée nécessaire à cet indicateur n'est pas renseignée pour cette culture
            dans le référentiel : il ne peut pas être calculé.</p>
    <?php else: ?>
        <?php if ($ind['seuils'] !== []): ?>
            <p>
                <?php foreach ($ind['seuils'] as $libelle => $valeur): ?>
                    <span class="etiquette"><?= esc($libelle) ?> : <?= fr_nombre($valeur) ?> °C</span>
                <?php endforeach ?>
            </p>
        <?php endif ?>
        <?php if ($ind['regle'] !== null): ?>
            <p class="discret">Pour chaque année, <?= esc($ind['regle']) ?>. On obtient un nombre par année,
                dont on fait la moyenne sur chaque période : c'est la valeur « par an » ci-dessous.</p>
        <?php endif ?>

        <?php $maxi = max(1, ...array_map(static fn ($p) => (float) $p['valeur'], $ind['periodes'])); ?>
        <div class="barres">
            <?php foreach ($ind['periodes'] as $p): ?>
                <?php $classe = $p['type_periode'] === 'reference' ? 'ref' : 'fut'; ?>
                <div class="barre-ligne">
                    <span class="barre-libelle"><?= esc($p['libelle']) ?> (<?= $p['annee_debut'] ?>–<?= $p['annee_fin'] ?>)</span>
                    <div class="barre-fond">
                        <div class="barre <?= $classe ?>" style="width: <?= round((float) $p['valeur'] / $maxi * 100, 1) ?>%"></div>
                    </div>
                    <strong class="barre-valeur"><?= fr_nombre($p['valeur']) ?> <?= esc($ind['unite']) ?></strong>
                </div>
            <?php endforeach ?>
        </div>

        <p class="verdict"><?= esc($ind['evolution']) ?></p>
        <?php if ($ind['note'] !== null): ?>
            <p class="discret"><?= esc($ind['note']) ?></p>
        <?php endif ?>
    <?php endif ?>
</section>
<?php endforeach ?>

<section class="carte avertissement">
    <h2>⚠️ Fiez-vous à l'évolution, pas aux nombres</h2>
    <p>On peut vérifier les modèles sur le passé, car on y connaît les températures réellement mesurées.
       Sur ces années-là, ils annoncent <strong>moins de jours de gel qu'il n'y en a eu en réalité</strong>.
       Les données sont réglées pour que les températures moyennes soient justes, mais ce réglage adoucit
       les nuits les plus froides.</p>
    <p>Le nombre de la période de référence est donc trop bas, et celui de l'horizon 2050 l'est très probablement
       aussi. En revanche, l'<strong>évolution</strong> entre les deux périodes reste la donnée la plus fiable.</p>
</section>

<section class="carte">
    <h2>D'où viennent ces données ?</h2>
    <dl class="sources">
        <dt>Projections climatiques</dt>
        <dd>Open-Meteo Climate API, modèle <?= esc($modele['libelle']) ?>
            (<?= esc($modele['institut']) ?>, maille d'environ <?= esc((string) $modele['resolution_km']) ?> km).
            <strong>Un seul modèle</strong> est interrogé : l'incertitude entre modèles n'est pas encore mesurée.</dd>
        <dt>Scénario d'émissions</dt>
        <dd>Open-Meteo ne propose qu'un seul scénario, proche du plus pessimiste.</dd>
        <dt>Point de calcul</dt>
        <dd>Centre de la commune : <?= fr_nombre($commune['latitude'], 2) ?>° N, <?= fr_nombre($commune['longitude'], 2) ?>° E.</dd>
        <dt>Calcul des indicateurs</dt>
        <dd>Module Python du pôle DATA (<code>calcul/indicateurs.py</code>), appliqué aux séries Open-Meteo.
            Seule la moyenne par période est conservée.</dd>
        <dt>Seuils de « <?= esc($culture['nom']) ?> »</dt>
        <dd>Référentiel des cultures de l'équipe (pôle DATA). Source indiquée : <?= esc($source) ?>.</dd>
    </dl>
</section>

<section class="carte discret">
    <div class="actions">
        <a class="bouton secondaire" href="<?= site_url('mes-donnees/telecharger') ?>">Télécharger mes données (CSV)</a>
        <form method="post" action="<?= site_url('mes-donnees/effacer') ?>">
            <?= csrf_field() ?>
            <button type="submit" class="bouton secondaire">Effacer mes données</button>
        </form>
    </div>
</section>

<?= $this->endSection() ?>
