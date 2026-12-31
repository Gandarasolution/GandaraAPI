<?php

namespace App\Repository;

use App\Entity\Session;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class SecurityRepository extends ServiceEntityRepository
{

    public function __construct(ManagerRegistry $registry,private LoggerInterface $logger)
    {
        parent::__construct($registry, Session::class);
    }


    /**
     * @throws Exception
     */
    public function getPermissionsRubrique(int $id): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $sqlEmployeeDroit = '
           SELECT
                P.Id,
                P.NomPersonnel,
                P.PrenomPersonnel,

                CAST(
                    MAX(CASE
                        WHEN DRU.IdDroitNiveau IN (2, 3, 24, 25) THEN 1
                        ELSE 0
                    END) AS BIT
                ) AS canView,

                CAST(
                    MAX(CASE
                        WHEN DRU.IdDroitNiveau = 24 THEN 1
                        ELSE 0
                    END) AS BIT
                ) AS canAdd,

                CAST(
                    MAX(CASE
                        WHEN DRU.IdDroitNiveau = 3 THEN 1
                        ELSE 0
                    END) AS BIT
                ) AS canEdit,

                CAST(
                    MAX(CASE
                        WHEN DRU.IdDroitNiveau = 25 THEN 1
                        ELSE 0
                    END) AS BIT
                ) AS canDelete

            FROM v_Personnel P
            INNER JOIN PlanningRessourceListeDroitNiveauUtilisateur DRU
                ON DRU.IdPersonnel = P.Id
               AND DRU.IdPlanningRessource = :idPlanningRessource
               AND DRU.IdDroitNiveau IN (2, 3, 24, 25)
            WHERE (P.Actif = 1 OR P.Id BETWEEN 9000 AND 15000)
              AND P.Id <> -1
            GROUP BY
                P.Id,
                P.NomPersonnel,
                P.PrenomPersonnel;
        ';

        $employeeData = $conn->fetchAllAssociative($sqlEmployeeDroit, ['idPlanningRessource' => $id]);


        $employeesPermission= [];

        foreach ($employeeData as $row) {
            if (!isset($employeesPermission[$row['Id']])) {
                $employeesPermission[$row['Id']] = [
                    'IdPersonnel' => (int)$row['Id'],
                    'NomPersonnel' => $row['NomPersonnel'],
                    'PrenomPersonnel' => $row['PrenomPersonnel'],
                    'droits' => [
                        'canView' => (bool)($row['canView'] ?? false),
                        'canAdd' => (bool)($row['canAdd'] ?? false),
                        'canEdit' => (bool)($row['canEdit'] ?? false),
                        'canDelete' => (bool)($row['canDelete'] ?? false),
                    ],
                ];
            }
        }


        return array_values($employeesPermission);

    }

    /**
     * @throws \Throwable
     */
    public function bulkUpdatePermissionsRubrique(array $data, int $idPlanningRessource): void
    {

        $conn = $this->getEntityManager()->getConnection();

        $conn->transactional(function ($conn) use ($data, $idPlanningRessource) {
            $mappingNiveaux = [
                'canView' => 2,
                'canEdit' => 3,
                'canAdd' => 24,
                'canDelete' => 25,
            ];
            $sql = 'EXEC dbo.ps_PlanningRessourceDroitUpdate @IdPersonnel = ?, @ListeIdDroitNiveau = ?, @IdPlanningRessource = ?';
            $stmt = $conn->prepare($sql);

            foreach ($data as $update) {
                if (!isset($update['IdPersonnel']) || !isset($update['droits']) || !is_array($update['droits'])) {
                    throw new BadRequestHttpException("Structure des données invalide.");
                }

                $niveauxActifs = [];

                foreach ($mappingNiveaux as $cleDroit => $idNiveau) {
                    if (!empty($update['droits'][$cleDroit])) {
                        $niveauxActifs[] = $idNiveau;
                    }
                }

                // Si aucun droit n'est actif (tous à false), on force le niveau 1 ("Aucun droit")
                $listeIdDroitNiveau = !empty($niveauxActifs) ? implode(',', $niveauxActifs) : '1';

                $stmt->bindValue(1, (int) $update['IdPersonnel'], ParameterType::INTEGER);
                $stmt->bindValue(2, $listeIdDroitNiveau, ParameterType::STRING);
                $stmt->bindValue(3, $idPlanningRessource, ParameterType::INTEGER);
                $stmt->executeStatement();
            }
        });
    }



}

