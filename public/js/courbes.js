/*
 * Courbes d'évolution des indicateurs (pôle DATA, sprint 2).
 *
 * La vue diagnostic.php écrit les données dans <script id="donnees-courbes"> :
 *   { code_indicateur: { corrige, unite, passe: {annee: valeur}, futur: {...}, brut: {...} } }
 * Ce script dessine une courbe par indicateur, dans le <canvas id="courbe-CODE">.
 * Bibliothèque : Chart.js (public/js/chart.umd.min.js, hébergée chez nous, pas de CDN).
 */
(function () {
    const balise = document.getElementById('donnees-courbes');
    if (!balise || typeof Chart === 'undefined') {
        return; // pas de données ou Chart.js absent : la page reste lisible avec les barres
    }
    const courbes = JSON.parse(balise.textContent);

    // Mêmes couleurs que les barres (variables --ref et --fut de style.css)
    const style = getComputedStyle(document.documentElement);
    const BLEU = style.getPropertyValue('--ref').trim() || '#1f5fa8';
    const ORANGE = style.getPropertyValue('--fut').trim() || '#c2571a';
    const GRIS = '#9aa59e';

    // Transforme {annee: valeur} en tableau aligné sur la liste des années.
    // Une année absente vaut null : Chart.js laisse un trou au lieu d'inventer une valeur.
    function aligner(serie, annees) {
        return annees.map(function (a) {
            return serie[a] === undefined ? null : serie[a];
        });
    }

    Object.keys(courbes).forEach(function (code) {
        const canvas = document.getElementById('courbe-' + code);
        if (!canvas) {
            return;
        }
        const c = courbes[code];

        // Axe des abscisses : toutes les années de la première à la dernière,
        // y compris celles sans donnée (2020-2029), pour que l'écart de temps soit visible.
        const toutes = Object.keys(c.passe).concat(Object.keys(c.futur)).map(Number);
        const premiere = Math.min.apply(null, toutes);
        const derniere = Math.max.apply(null, toutes);
        const annees = [];
        for (let a = premiere; a <= derniere; a++) {
            annees.push(a);
        }

        const series = [
            {
                label: c.corrige ? 'Passé observé (ERA5)' : 'Passé simulé (MRI brut)',
                data: aligner(c.passe, annees),
                borderColor: BLEU,
                backgroundColor: BLEU,
            },
            {
                label: c.corrige ? 'Projection corrigée (MRI + correction ERA5)' : 'Projection (MRI brut)',
                data: aligner(c.futur, annees),
                borderColor: ORANGE,
                backgroundColor: ORANGE,
            },
        ];
        // La projection brute n'existe que si la correction a été appliquée
        if (c.corrige && Object.keys(c.brut).length > 0) {
            series.push({
                label: 'Projection avant correction (MRI brut)',
                data: aligner(c.brut, annees),
                borderColor: GRIS,
                backgroundColor: GRIS,
                borderDash: [6, 4], // pointillés : valeur à ne pas lire comme un résultat
            });
        }

        new Chart(canvas, {
            type: 'line',
            data: { labels: annees, datasets: series },
            options: {
                maintainAspectRatio: false, // la hauteur vient du CSS (.courbe)
                spanGaps: false, // ne relie pas 2019 à 2030 : aucune donnée entre les deux
                elements: { point: { radius: 2 }, line: { borderWidth: 2 } },
                interaction: { mode: 'index', intersect: false },
                scales: {
                    y: { beginAtZero: true, title: { display: true, text: c.unite } },
                    x: { ticks: { maxTicksLimit: 12 } },
                },
                plugins: {
                    legend: { position: 'bottom' },
                    tooltip: {
                        callbacks: {
                            label: function (ctx) {
                                return ctx.dataset.label + ' : ' + ctx.parsed.y.toLocaleString('fr-FR') + ' ' + c.unite;
                            },
                        },
                    },
                },
            },
        });
    });
})();
