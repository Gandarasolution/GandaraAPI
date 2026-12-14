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

    public function __construct(ManagerRegistry $registry, private UrlGeneratorInterface $router, private LoggerInterface $logger)
    {
        parent::__construct($registry, Session::class);
    }

    /**
     * @throws Exception
     */
    public function me(Session $user): array
    {
        $conn = $this->getEntityManager()->getConnection();

        $sqlEmploye = 'EXEC ps_PlanningSessionInfoSelect @Id = :id';
        $employeInfos = $conn->fetchAssociative($sqlEmploye, ['id' => $user->getIdpersonnel()]);

        $sqlDroit = 'EXEC ps_PlanningDroitSelect @IdPersonnel = :id';
        $planningDroit = $conn->fetchAllAssociative($sqlDroit, ['id' => $user->getIdpersonnel()]);

        $droits = [];
        foreach ($planningDroit as $droit) {
            $droits[] = [
                'idDroit' => $droit['IdDroit'],
                'idDroitNiveau' => $droit['IdDroitNiveau'],
            ];
        }

        $userId = $user->getIdpersonnel();

        if ($userId === -1) {
            $sql = 'SELECT IdPlanning, NomPlanning, IdPlanningImage FROM Planning';
            $planningAffectation = $conn->fetchAllAssociative($sql);
        } else {
            $sql = 'SELECT P.IdPlanning, P.NomPlanning, P.IdPlanningImage
            FROM Planning P
            INNER JOIN PlanningAffectation PA ON P.IdPlanning = PA.IdPlanning
            WHERE PA.IdPersonnel = :id';
            $planningAffectation = $conn->fetchAllAssociative($sql, [
                'id' => $userId,
            ]);
        }

        $baseImageUrl = $this->router->generate('api_serve_image_file_user', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_URL);
        $baseImageUrl = str_replace('999999', '', $baseImageUrl);

        return [
            'user' => [
                'IdPersonnel' => $user->getIdpersonnel(),
                'Nom'         => $employeInfos ? $employeInfos['NomEmploye'] : null,
                'Prenom'      => $employeInfos ? $employeInfos['PrenomEmployee'] : null,
                'Image'       => $employeInfos['Trombinoscope'] === 1 ? $baseImageUrl . $user->getIdpersonnel() : null,
            ],
            'droits' => $droits,
            'planning'    => array_map(function($row) {
                return [
                    'IdPlanning'  => $row['IdPlanning'],
                    'NomPlanning' => $row['NomPlanning'],
                    'IdPlanningImage' => $row['IdPlanningImage']
                ];
            }, $planningAffectation),
        ];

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
                        WHEN DroitCalc.NiveauEffectif IN (2, 3, 24, 25) THEN 1
                        ELSE 0
                    END) AS BIT
                ) AS canView,

                CAST(
                    MAX(CASE
                        WHEN DroitCalc.NiveauEffectif = 24 THEN 1
                        ELSE 0
                    END) AS BIT
                ) AS canAdd,

                CAST(
                    MAX(CASE
                        WHEN DroitCalc.NiveauEffectif = 3 THEN 1
                        ELSE 0
                    END) AS BIT
                ) AS canEdit,

                CAST(
                    MAX(CASE
                        WHEN DroitCalc.NiveauEffectif = 25 THEN 1
                        ELSE 0
                    END) AS BIT
                ) AS canDelete

            FROM v_Personnel P
            LEFT JOIN PlanningRessourceListeDroitNiveauUtilisateur DRU
                ON DRU.IdPersonnel = P.Id
               AND DRU.IdPlanningRessource = 19526
            CROSS APPLY (
                -- Si aucune ligne explicite pour cet employé sur cette ressource : niveau 2 (canView) par défaut
                SELECT ISNULL(DRU.IdDroitNiveau, 2) AS NiveauEffectif
            ) DroitCalc
            WHERE P.Actif = 1
              AND P.Id <> -1
            GROUP BY
                P.Id,
                P.NomPersonnel,
                P.PrenomPersonnel;
        ';

        $employeeData = $conn->fetchAllAssociative($sqlEmployeeDroit);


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

