<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Fact_Indicateur_Annuel : la valeur de chaque indicateur pour chaque année d'une période.
 *
 * Même règle que FactIndicateurModel : toute écriture et toute suppression sont FILTRÉES
 * sur id_session (un visiteur n'efface que ses propres lignes). La clé primaire est composée
 * de 6 colonnes : on passe donc par le Query Builder.
 */
class FactIndicateurAnnuelModel extends Model
{
    protected $table         = 'fact_indicateur_annuel';
    protected $primaryKey    = 'id_session';
    protected $returnType    = 'array';
    protected $allowedFields = ['id_session', 'id_commune', 'id_culture', 'id_temps', 'id_modele', 'code_indicateur', 'annee', 'valeur', 'date_calcul'];

    /**
     * Remplace les valeurs annuelles de CETTE session pour CETTE sélection (commune × culture × modèle).
     *
     * @param list<array{id_temps: int, code_indicateur: string, annee: int, valeur: float|int|null}> $valeurs
     */
    public function remplacer(string $idSession, int $idCommune, int $idCulture, int $idModele, array $valeurs): void
    {
        $maintenant = date('Y-m-d H:i:s');
        $lignes     = array_map(static fn (array $v) => [
            'id_session'      => $idSession,
            'id_commune'      => $idCommune,
            'id_culture'      => $idCulture,
            'id_temps'        => $v['id_temps'],
            'id_modele'       => $idModele,
            'code_indicateur' => $v['code_indicateur'],
            'annee'           => $v['annee'],
            'valeur'          => $v['valeur'],
            'date_calcul'     => $maintenant,
        ], $valeurs);

        // Suppression + réinsertion dans une transaction : jamais d'état à moitié écrit.
        $this->db->transException(true)->transStart();
        $this->builder()
            ->where('id_session', $idSession)
            ->where('id_commune', $idCommune)
            ->where('id_culture', $idCulture)
            ->where('id_modele', $idModele)
            ->delete();
        if ($lignes !== []) {
            $this->builder()->insertBatch($lignes);
        }
        $this->db->transComplete();
    }

    /** Droit à l'effacement : supprime UNIQUEMENT les lignes de cette session. */
    public function effacerSession(string $idSession): int
    {
        $this->builder()->where('id_session', $idSession)->delete();

        return $this->db->affectedRows();
    }

    /** Purge RGPD : supprime les valeurs calculées avant la date donnée. */
    public function purgerAvant(string $dateLimite): int
    {
        $this->builder()->where('date_calcul <', $dateLimite)->delete();

        return $this->db->affectedRows();
    }
}
