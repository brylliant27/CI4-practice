<?php

use App\Libraries\GraphiqueAnnuel;
use App\Libraries\Indicateurs;

/**
 * @var array<string, mixed>                $commune
 * @var array<string, mixed>                $culture
 * @var array<string, mixed>                $modele
 * @var array<string, array<string, mixed>> $indicateurs présentation (seuils, règle, note), par code
 * @var array<string, mixed>                $resultats   valeurs année par année (ServiceDiagnostic::executer())
 * @var string                              $code        indicateur choisi
 */
$ind       = $resultats['indicateurs'][$code]; // les valeurs
$affichage = $indicateurs[$code];              // la présentation
$corrige   = $ind['corrige'];

// Années couvertes par les périodes de référence et de projection de cet indicateur
$annees = static function (string $type) use ($ind): string {
    $periodes = array_filter($ind['periodes'], static fn (array $p) => $p['type'] === $type);

    return $periodes === [] ? '?' : min(array_column($periodes, 'annee_debut')) . '-' . max(array_column($periodes, 'annee_fin'));
};

// Onglets : les indicateurs calculés que le contrôleur accepte (ceux décrits dans Indicateurs.php)
$onglets = array_intersect(Indicateurs::ordre(array_keys($resultats['indicateurs'])), array_keys(Indicateurs::DEFINITIONS));

/** Source affichée telle qu'écrite par le pôle DATA ; « a_completer » devient « non sourcé ». */
$source = trim(str_replace('a_completer', 'non sourcé', (string) ($culture['source'] ?? '')));
$source = $source === '' ? 'non sourcé' : $source;
?>
<?= $this->extend('layout') ?>

<?= $this->section('titre') ?><?= esc($ind['libelle']) ?> · <?= esc($commune['nom']) ?> · <?= esc($culture['nom']) ?><?= $this->endSection() ?>

<?= $this->section('contenu') ?>

<p><a href="<?= site_url('/') ?>">← Nouveau diagnostic</a></p>

<section class="carte">
    <h1><?= esc($culture['nom']) ?> à <?= esc($commune['nom']) ?></h1>
    <p class="discret">
        <?php if ($corrige): ?>
            Passé observé <?= $annees('reference') ?> (réanalyse ERA5) et projections <?= $annees('projection') ?>
            du modèle <?= esc($modele['libelle']) ?>, corrigées par les observations.
        <?php else: ?>
            Passé <?= $annees('reference') ?> et projections <?= $annees('projection') ?> simulés par le modèle
            <?= esc($modele['libelle']) ?>.
        <?php endif ?>
    </p>
    <nav class="onglets" aria-label="Choisir un autre indicateur">
        <?php foreach ($onglets as $autre): ?>
            <a href="<?= site_url('diagnostic') . '?' . http_build_query(['commune' => $commune['id_commune'], 'culture' => $culture['id_culture'], 'indicateur' => $autre]) ?>"
               <?= $autre === $code ? 'aria-current="page"' : '' ?>><?= esc($resultats['indicateurs'][$autre]['libelle']) ?></a>
        <?php endforeach ?>
    </nav>
</section>

<section class="carte">
    <h2><?= esc($ind['libelle']) ?></h2>
    <?php if (! $ind['calculable'] || $ind['periodes'] === []): ?>
        <p class="message alerte">Une donnée nécessaire à cet indicateur n'est pas renseignée pour cette culture
            dans le référentiel : il ne peut pas être calculé.
            <?= $affichage['message'] !== null ? esc($affichage['message']) : '' ?></p>
    <?php else: ?>
        <?php
        $projections = array_values(array_filter($ind['periodes'], static fn (array $p) => $p['type'] === 'projection'));
        $horizon     = $projections === [] ? null : $projections[count($projections) - 1];
        ?>
        <p class="verdict"><?= esc(Indicateurs::evolution($code, Indicateurs::moyenneDesAnnees($ind['periodes'], 'reference'), $horizon['moyenne'] ?? null, $ind['unite'])) ?></p>

        <?php if ($affichage['seuils'] !== []): ?>
            <p>
                <?php foreach ($affichage['seuils'] as $libelle => $valeur): ?>
                    <span class="etiquette"><?= esc($libelle) ?> : <?= fr_nombre($valeur) ?> °C</span>
                <?php endforeach ?>
            </p>
        <?php endif ?>
        <?php if ($affichage['regle'] !== null): ?>
            <p class="discret">Pour chaque année, <?= esc($affichage['regle']) ?>. Le graphique montre la valeur
                de chaque année ; les pointillés épais, la moyenne de chaque décennie.</p>
        <?php endif ?>

        <?= GraphiqueAnnuel::dessiner(
            $ind['periodes'],
            $ind['unite'],
            $ind['libelle'] . ', année par année',
            'Valeur de l\'indicateur chaque année, en ' . $ind['unite'] . ' : en bleu le passé ' . $annees('reference')
                . ($corrige ? ' (observations ERA5)' : ' (modèle)') . ', en orange les projections ' . $annees('projection')
                . ($corrige ? ' (modèle corrigé), en gris pointillé le modèle avant correction.' : ' (modèle).')
        ) ?>
        <ul class="legende">
            <?php if ($corrige): ?>
                <li><span class="trait ref"></span>Observé (ERA5)</li>
                <li><span class="trait fut"></span>Projection <?= esc($modele['libelle']) ?> corrigée</li>
                <li><span class="trait brut"></span>Projection avant correction</li>
            <?php else: ?>
                <li><span class="trait ref"></span>Passé simulé par le modèle</li>
                <li><span class="trait fut"></span>Projection du modèle</li>
            <?php endif ?>
            <li><span class="trait moyenne"></span>Moyenne de la décennie</li>
        </ul>
        <?php if (! $corrige): ?>
            <p class="message alerte">La correction par les observations n'a pas pu être faite : ce sont les valeurs
                brutes du modèle. Fiez-vous à l'évolution plutôt qu'aux nombres.</p>
        <?php endif ?>

        <?php if ($affichage['note'] !== null): ?>
            <p class="discret"><?= esc($affichage['note']) ?></p>
        <?php endif ?>
    <?php endif ?>
</section>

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
