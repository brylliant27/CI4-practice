<?php

use App\Libraries\ClimateApi;
use App\Libraries\EchelleFourchette;
use App\Libraries\GraphiqueAnnuel;
use App\Libraries\Indicateurs;
use App\Libraries\ServiceDiagnostic;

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
// Deux modèles corrigés utilisés pour cet indicateur (D12) ; sinon les textes parlent d'un seul modèle
$deuxModeles = ($ind['nb_modeles'] ?? 1) >= 2;

// Années couvertes par les périodes de référence et de projection de cet indicateur
$annees = static function (string $type) use ($ind): string {
    $periodes = array_filter($ind['periodes'], static fn (array $p) => $p['type'] === $type);

    return $periodes === [] ? '?' : min(array_column($periodes, 'annee_debut')) . '-' . max(array_column($periodes, 'annee_fin'));
};

// Nom lisible de la source d'une période (champ « source » de resultats : un code de dim_modele)
$nomsSources = [
    ClimateApi::MODELE_OBSERVATIONS          => 'Observations (ERA5)',
    ServiceDiagnostic::MODELE_CORRIGE        => $modele['libelle'] . ' corrigé',
    ClimateApi::MODELE_DEFAUT                => $modele['libelle'] . ' (brut)',
    ServiceDiagnostic::MODELE_SECOND_CORRIGE => 'EC-Earth3P-HR corrigé',
    ClimateApi::MODELE_SECOND                => 'EC-Earth3P-HR (brut)',
];

// Écart signé : « +1,3 », « -0,5 », ou « — » s'il n'y en a pas
$signe = static fn ($valeur): string => $valeur === null ? '—' : ($valeur > 0 ? '+' : '') . fr_nombre($valeur);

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
        $projections   = array_values(array_filter($ind['periodes'], static fn (array $p) => $p['type'] === 'projection'));
        $horizon       = $projections === [] ? null : $projections[count($projections) - 1];
        $passe         = Indicateurs::moyenneDesAnnees($ind['periodes'], 'reference');
        $anneesHorizon = $horizon === null ? '' : $horizon['annee_debut'] . '-' . $horizon['annee_fin'];
        ?>
        <p class="verdict"><?= esc(Indicateurs::evolution($code, $passe, $horizon['moyenne'] ?? null, $ind['unite'])) ?></p>

        <?php // Chiffres clés : les nombres du verdict, en grand (aucun nouveau calcul) ?>
        <?php if ($horizon !== null): ?>
            <dl class="chiffres">
                <div class="chiffre ref">
                    <dt><?= $corrige ? 'Passé observé' : 'Passé simulé' ?> · <?= $annees('reference') ?></dt>
                    <dd><?= fr_nombre($passe) ?> <span class="unite"><?= esc($ind['unite']) ?></span></dd>
                </div>
                <div class="chiffre fut">
                    <dt>Projection · <?= $anneesHorizon ?></dt>
                    <dd><?= fr_nombre($horizon['moyenne']) ?> <span class="unite"><?= esc($ind['unite']) ?></span></dd>
                </div>
                <div class="chiffre">
                    <dt>Évolution</dt>
                    <dd><?= $signe($horizon['evolution'] ?? null) ?> <span class="unite"><?= esc($ind['unite']) ?></span></dd>
                </div>
            </dl>
        <?php endif ?>

        <?php
        // Incertitude (D12) : le verdict reste celui de MRI corrigé ; on montre à côté l'écart entre les deux
        // modèles corrigés pour la dernière projection. Ce n'est pas un intervalle de confiance.
        $fourchette    = Indicateurs::fourchette($horizon['ensemble'] ?? null, $ind['unite']);
        $pointsModeles = [
            ['libelle' => $modele['libelle'] . ' corrigé', 'valeur' => $horizon['modeles'][ClimateApi::MODELE_DEFAUT]['moyenne'] ?? null, 'classe' => 'fut'],
            ['libelle' => 'EC-Earth3P-HR corrigé', 'valeur' => $horizon['modeles'][ClimateApi::MODELE_SECOND]['moyenne'] ?? null, 'classe' => 'autre'],
        ];
        ?>
        <?php if ($fourchette !== null): ?>
            <section class="incertitude" aria-labelledby="titre-incertitude">
                <h3 id="titre-incertitude">Incertitude : deux modèles, deux résultats</h3>
                <p class="incertitude-resume">En <?= $anneesHorizon ?>, selon les deux modèles corrigés :
                    <strong><?= esc($fourchette) ?></strong>.</p>
                <?= EchelleFourchette::dessiner($passe, $annees('reference'), $anneesHorizon, $pointsModeles, $ind['unite']) ?>
                <ul class="legende">
                    <li><span class="pastille ronde ref"></span><?= $corrige ? 'Passé observé (ERA5)' : 'Passé simulé' ?></li>
                    <li><span class="pastille ronde fut"></span><?= esc($modele['libelle']) ?> corrigé (valeurs de la page)</li>
                    <li><span class="pastille ronde autre"></span>EC-Earth3P-HR corrigé</li>
                    <li><span class="pastille plage"></span>Fourchette : l'écart entre les modèles</li>
                </ul>
                <p class="discret">Les deux modèles suivent le même scénario d'émissions, mais ne simulent pas exactement
                    le même climat. Plus la bande est large, moins ils sont d'accord. Ce n'est pas un intervalle de
                    probabilité : la valeur réelle peut en sortir.</p>
            </section>
        <?php elseif ($corrige && in_array(ClimateApi::MODELE_SECOND, $ind['modeles_absents'] ?? [], true)): ?>
            <p class="discret">Second modèle indisponible pour ce diagnostic : une seule projection est affichée.</p>
        <?php endif ?>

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

        <?php // Filtres de courbes (D12) : les cases à cocher cachent ou affichent les séries en CSS (:has), sans JavaScript ?>
        <div class="graphique-filtrable">
        <?= GraphiqueAnnuel::dessiner(
            $ind['periodes'],
            $ind['unite'],
            $ind['libelle'] . ', année par année',
            'Valeur de l\'indicateur chaque année, en ' . $ind['unite'] . ' : en bleu le passé ' . $annees('reference')
                . ($corrige ? ' (observations ERA5)' : ' (modèle)') . ', en orange les projections ' . $annees('projection')
                . ($corrige ? ' (modèle corrigé), en gris pointillé le modèle avant correction.' : ' (modèle).')
                . ($deuxModeles ? ' Une case à cocher sous le graphique affiche aussi le second modèle corrigé (EC-Earth3P-HR), en tirets violets.' : '')
                . ' Les valeurs sont détaillées dans les tableaux sous le graphique.'
        ) ?>
        <?php if ($deuxModeles): ?>
            <fieldset class="filtres">
                <legend>Courbes affichées</legend>
                <ul class="legende">
                    <li><span class="trait ref"></span>Observé (ERA5)</li>
                    <li><label><input type="checkbox" class="filtre-fut" checked><span class="trait fut"></span>Projection <?= esc($modele['libelle']) ?> corrigée</label></li>
                    <li><label><input type="checkbox" class="filtre-brut" checked><span class="trait brut"></span>Projection avant correction</label></li>
                    <li><label><input type="checkbox" class="filtre-autre"><span class="trait autre-modele"></span>Projection EC-Earth3P-HR corrigée</label></li>
                    <li><span class="trait moyenne"></span>Moyenne de la décennie</li>
                </ul>
            </fieldset>
        <?php else: ?>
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
        <?php endif ?>
        </div>
        <?php if (! $corrige): ?>
            <p class="message alerte">La correction par les observations n'a pas pu être faite : ce sont les valeurs
                brutes du modèle. Fiez-vous à l'évolution plutôt qu'aux nombres.</p>
        <?php endif ?>

        <?php if ($affichage['note'] !== null): ?>
            <p class="discret"><?= esc($affichage['note']) ?></p>
        <?php endif ?>

        <h3>Moyenne par décennie</h3>
        <?php
        // Colonne « fourchette » seulement si au moins une projection a ses deux modèles (D12)
        $avecFourchette = array_filter($projections, static fn (array $p) => Indicateurs::fourchette($p['ensemble'] ?? null, $ind['unite']) !== null) !== [];
        ?>
        <?php // tabindex="0" : sur petit écran, le tableau défile aussi au clavier (flèches gauche et droite) ?>
        <div class="tableau-defilant" tabindex="0" role="region" aria-label="Moyenne par décennie">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Décennie</th>
                        <th scope="col">Source des valeurs</th>
                        <th scope="col">Moyenne</th>
                        <th scope="col">Écart à <?= $annees('reference') ?></th>
                        <?php if ($corrige): ?><th scope="col">Avant correction</th><?php endif ?>
                        <?php if ($avecFourchette): ?><th scope="col">Fourchette des 2 modèles</th><?php endif ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($ind['periodes'] as $p): ?>
                        <tr>
                            <th scope="row"><?= $p['annee_debut'] ?>-<?= $p['annee_fin'] ?></th>
                            <td><?= esc($nomsSources[$p['source']] ?? $p['source']) ?></td>
                            <td class="nombre"><?= fr_nombre($p['moyenne']) ?> <?= esc($ind['unite']) ?></td>
                            <td class="nombre"><?= $p['type'] === 'reference' ? 'référence' : $signe($p['evolution'] ?? null) ?></td>
                            <?php if ($corrige): ?>
                                <td class="nombre"><?= isset($p['brut']) ? fr_nombre($p['brut']['moyenne']) . ' ' . esc($ind['unite']) : '—' ?></td>
                            <?php endif ?>
                            <?php if ($avecFourchette): ?>
                                <td class="nombre"><?= esc(Indicateurs::fourchette($p['ensemble'] ?? null, $ind['unite']) ?? '—') ?></td>
                            <?php endif ?>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>

        <details>
            <summary>Valeurs année par année</summary>
            <div class="tableau-defilant" tabindex="0" role="region" aria-label="Valeurs année par année">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Année</th>
                            <th scope="col">Valeur (<?= esc($ind['unite']) ?>)</th>
                            <th scope="col">Source</th>
                            <?php if ($corrige): ?><th scope="col">Avant correction</th><?php endif ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ind['periodes'] as $p): ?>
                            <?php foreach ($p['annees'] as $annee => $valeur): ?>
                                <tr>
                                    <th scope="row"><?= $annee ?></th>
                                    <td class="nombre"><?= fr_nombre($valeur) ?></td>
                                    <td><?= esc($nomsSources[$p['source']] ?? $p['source']) ?></td>
                                    <?php if ($corrige): ?>
                                        <td class="nombre"><?= fr_nombre($p['brut']['annees'][$annee] ?? null) ?></td>
                                    <?php endif ?>
                                </tr>
                            <?php endforeach ?>
                        <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        </details>
    <?php endif ?>
</section>

<section class="carte avertissement">
    <h2>Comment lire ces valeurs ?</h2>
    <?php if ($corrige): ?>
        <p>Un modèle climatique ne reproduit pas exactement le climat passé. Sur <?= $annees('reference') ?>, pour cet
           indicateur, le modèle <?= esc($modele['libelle']) ?> donne en moyenne <?= fr_nombre($ind['delta']['mri']) ?>
           <?= esc($ind['unite']) ?>, alors que les observations (ERA5) donnent <?= fr_nombre($ind['delta']['era5']) ?>
           <?= esc($ind['unite']) ?>.</p>
        <p>Chaque année projetée par le modèle est donc décalée de cet écart (<strong><?= $signe($ind['delta']['valeur']) ?>
           <?= esc($ind['unite']) ?></strong>), sans descendre sous 0. On garde l'évolution prévue par le modèle, mais
           on la fait partir du niveau réellement observé : c'est la « méthode des anomalies ».</p>
    <?php else: ?>
        <p>Ce sont les valeurs brutes du modèle <?= esc($modele['libelle']) ?>. Un modèle ne reproduit pas exactement
           le climat passé : il peut, par exemple, annoncer moins de jours de gel qu'il n'y en a eu. Les nombres
           peuvent donc être décalés ; l'<strong>évolution</strong> entre les périodes est plus fiable.</p>
    <?php endif ?>
    <?php if ($deuxModeles): ?>
        <p>La <strong>fourchette</strong> donne l'écart entre les deux modèles corrigés, <?= esc($modele['libelle']) ?>
           et EC-Earth3P-HR. Ils suivent le même scénario d'émissions : ce n'est pas un intervalle de probabilité, et la
           valeur réelle peut en sortir. Une fourchette large veut dire que les modèles ne sont pas d'accord.</p>
    <?php endif ?>
    <p>Une projection n'est pas une prévision : la valeur d'une année précise ne se réalisera pas telle quelle.
       Regardez la tendance d'une décennie à l'autre plutôt que les pics d'une année.</p>
</section>

<section class="carte">
    <h2>D'où viennent ces données ?</h2>
    <dl class="sources">
        <dt>Projections climatiques</dt>
        <?php if ($deuxModeles): ?>
            <dd>Open-Meteo Climate API, deux modèles : <?= esc($modele['libelle']) ?>
                (<?= esc($modele['institut']) ?>, maille d'environ <?= esc((string) $modele['resolution_km']) ?> km)
                et EC-Earth3P-HR (consortium EC-Earth, Europe, maille d'environ 29 km). Chacun est corrigé
                séparément par les observations ; les valeurs affichées sont celles de <?= esc($modele['libelle']) ?>,
                la fourchette donne l'écart entre les deux.</dd>
        <?php else: ?>
            <dd>Open-Meteo Climate API, modèle <?= esc($modele['libelle']) ?>
                (<?= esc($modele['institut']) ?>, maille d'environ <?= esc((string) $modele['resolution_km']) ?> km).
                <strong>Un seul modèle</strong> est utilisé pour ce résultat : l'incertitude entre modèles n'est pas mesurée ici.</dd>
        <?php endif ?>
        <dt>Observations du passé</dt>
        <dd>Open-Meteo Historical Weather API, réanalyse ERA5-Seamless (Copernicus / ECMWF) : elle reconstitue
            le temps qu'il a fait à partir des mesures. Elle sert de référence et de base à la correction des projections.</dd>
        <dt>Scénario d'émissions</dt>
        <dd>Open-Meteo ne propose qu'un seul scénario, proche du plus pessimiste.</dd>
        <dt>Point de calcul</dt>
        <dd>Centre de la commune : <?= fr_nombre($commune['latitude'], 2) ?>° N, <?= fr_nombre($commune['longitude'], 2) ?>° E.</dd>
        <dt>Calcul des indicateurs</dt>
        <dd>Module Python du pôle DATA (<code>calcul/indicateurs.py</code>), appliqué aux séries Open-Meteo, puis
            correction des projections (<code>calcul/correction.py</code>). Les séries météo ne sont pas conservées :
            seuls les résultats (valeur de chaque année, moyenne de chaque décennie) sont enregistrés, pour votre
            session uniquement.</dd>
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
