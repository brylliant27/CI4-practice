<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Fact_Indicateur_Annuel : la valeur d'un indicateur pour CHAQUE ANNÉE d'une période
 * (fact_indicateur ne garde que la moyenne de la période).
 *
 * Même structure que fact_indicateur, plus la colonne « annee ». Une ligne = un indicateur,
 * pour une session, une commune, une culture, un modèle (MRI ou ERA5) et une année.
 * id_temps n'est pas dans la clé : une année appartient à une seule période de dim_temps.
 *
 * Créée avec « IF NOT EXISTS » : sans effet sur une base où la table existe déjà
 * (créée à la main par le pôle DATA). Exécution :  php spark migrate
 */
class CreateFactIndicateurAnnuel extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id_session'      => ['type' => 'VARCHAR', 'constraint' => 32],
            'id_commune'      => ['type' => 'INT', 'unsigned' => true],
            'id_culture'      => ['type' => 'INT', 'unsigned' => true],
            'id_temps'        => ['type' => 'INT', 'unsigned' => true],
            'id_modele'       => ['type' => 'INT', 'unsigned' => true],
            'code_indicateur' => ['type' => 'VARCHAR', 'constraint' => 30],
            'annee'           => ['type' => 'SMALLINT', 'unsigned' => true],
            'valeur'          => ['type' => 'DOUBLE', 'null' => true],
            'date_calcul'     => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey(['id_session', 'id_commune', 'id_culture', 'id_modele', 'code_indicateur', 'annee']);
        $this->forge->addKey('date_calcul'); // purge RGPD des lignes de plus de 30 jours
        $this->forge->addForeignKey('id_commune', 'dim_commune', 'id_commune');
        $this->forge->addForeignKey('id_culture', 'dim_culture', 'id_culture');
        $this->forge->addForeignKey('id_temps', 'dim_temps', 'id_temps');
        $this->forge->addForeignKey('id_modele', 'dim_modele', 'id_modele');
        $this->forge->createTable('fact_indicateur_annuel', true);
    }

    public function down()
    {
        $this->forge->dropTable('fact_indicateur_annuel', true);
    }
}
