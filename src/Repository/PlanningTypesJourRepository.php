<?php

namespace App\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;

class PlanningTypesJourRepository
{

    public function __construct(private readonly Connection $connection)
    { }

    public function getTypesJour(?int $idPlanningVue = null): array
    {
        $sql = 'EXEC ps_PlanningTypeJourSelect @IdPlanningVue = ?';
        $params = [$idPlanningVue];
        $result = $this->connection->fetchAllAssociative($sql, $params);

        foreach ($result as &$row) {
            $row['isItalic'] = (bool) $row['isItalic'];
            $row['isBold']   = (bool) $row['isBold'];
            $row['isLocked'] = (bool) $row['isLocked'];
            $row['viewDay']   = (bool) $row['viewDay'];
        }
        unset($row);

        return $result;
    }

    public function addTypeJour(array $data): array
    {
        $sql = 'EXEC ps_PlanningTypeJourInsert @Libelle = ?, @Code = ?, @CouleurFond = ?, @CouleurText = ?, @IsItalic = ?, @IsBold = ?, @IdPlanningVue = ?';
        $code =$this->toCamelCase($data['Libelle']);
        $this->connection->executeQuery($sql,
            [$data['Libelle'], $code, $data['CouleurFond'], $data['CouleurTexte'], $data['isItalic'], $data['isBold'], $data['IdPlanningVue']]
        );
        return $this->getTypesJour();
    }

    public function updateTypeJour(array $data): array
    {
        $sql = 'EXEC ps_PlanningTypeJourUpdate @Libelle = ?, @Code = ?, @CouleurFond = ?, @CouleurText = ?, @IsItalic = ?, @IsBold = ?, @IdPlanningVue = ?';
        $this->connection->executeQuery($sql,
            [$data['Libelle'], $data['Code'], $data['CouleurFond'], $data['CouleurTexte'], $data['isItalic'], $data['isBold'], $data['IdPlanningVue'] ?? null]
        );
        return $this->getTypesJour($data['IdPlanningVue'] ?? null);
    }

    public function removeTypeJour(string $id, int $numberDayCheck): array
    {
        $sql = 'EXEC ps_PlanningTypeJourDelete @Code = ?, @NombreJour = ?';
        $this->connection->executeQuery($sql, [$id, $numberDayCheck]);
        return $this->getTypesJour();

    }


    private function toCamelCase(string $text): string
    {
        // Enlève les accents
        $text = transliterator_transliterate('Any-Latin; Latin-ASCII', $text) ?: $text;

        // Supprime les caractères spéciaux sauf espaces
        $text = preg_replace('/[^a-zA-Z0-9\s]/', '', $text);
        // Découpe les mots
        $words = explode(' ', strtolower(trim($text)));

        if (empty($words)) {
            return 'dayType_' . time();
        }

        $camel = array_shift($words);
        foreach ($words as $word) {
            $camel .= ucfirst($word);
        }

        return $camel;
    }

    public function getDeleteImpact(string $id): ?string
    {
        $sql = '
            SELECT COUNT(IdPlanningJourNontravaille) AS nombreJours FROM PlanningJourNontravaille
            WHERE TypeJourCode = ?
        ';
        $result = $this->connection->fetchAssociative($sql, [$id]);

        $nombreJours = $result['nombreJours'] ?? 0;
        if ($nombreJours > 0) {
            return 'Ce type contient ' . $nombreJours . ' jours. Pour confirmer la suppression de ce type merci de ressaisir le nombre de jours si dessous.';
        }
        return null;
    }

    /**
     * @param mixed $orderedDayTypes
     * @return array
     */
    public function reorderTypesJour(mixed $orderedDayTypes, int $idPlanningVue): array
    {
        $sql = 'EXEC ps_PlanningTypeJourReorder @OrderedDayTypes = ?, @IdPlanningVue = ?';
        $this->connection->executeQuery($sql, [json_encode($orderedDayTypes), $idPlanningVue]);
        return $this->getTypesJour($idPlanningVue);
    }

}
