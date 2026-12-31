<?php

namespace App\Repository;

use App\Entity\Equipe;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class EquipeRepository extends ServiceEntityRepository
{
    public function __construct(
                         ManagerRegistry $registry,
        private          UrlGeneratorInterface $router,
        private readonly Connection $conn,
        private readonly LoggerInterface $logger)
    {
        parent::__construct($registry, Equipe::class);
    }


    /**
     * @throws Exception
     */
    public function getAllEquipes(int $idPlanningVue, int $getIdpersonnel): array
    {
        $sql = 'EXEC ps_PlanningEquipeSelect @IdPlanningVue = :idPlanningVue, @IdUser = :idUser';

        $rows = $this->conn->fetchAllAssociative($sql, ['idPlanningVue' => $idPlanningVue, 'idUser' => $getIdpersonnel]);
        $rows[] = [
            'Id' => null,
            'Nom' => 'Sans équipe',
        ];

        return $rows;
    }

    /**
     * @throws \RuntimeException
     */
    public function createEquipe(mixed $designationEquipe, int $getIdpersonnel, LoggerInterface $logger)
    {
        $sql = 'EXEC ps_EquipeInsertUpdateDelete
            @IdEquipe = :idEquipe,
            @DesignationEquipe = :nom,
            @IdSalarie = :idSalarie,
            @TagDelete = :tagDelete';

        $this->conn->executeStatement($sql, [
            'idEquipe'  => null,
            'nom'       => $designationEquipe,
            'idSalarie' => null,
            'tagDelete' => 0,
        ]);

        return true;

    }

    public function updateEquipe(int $id, mixed $newName, int $getIdpersonnel, LoggerInterface $logger)
    {
        $sql = 'EXEC ps_EquipeInsertUpdateDelete
            @IdEquipe = :idEquipe,
            @DesignationEquipe = :nom,
            @IdSalarie = :idSalarie,
            @TagDelete = :tagDelete';

        $result = $this->conn->executeQuery($sql, [
            'idEquipe'  => $id,
            'nom'       => $newName,
            'idSalarie' => null,
            'tagDelete' => 0,
        ]);

        if ($result->rowCount() === 0) {
            throw new NotFoundHttpException('Aucune équipe trouvée avec l\'ID spécifié.');
        }

        return true;
    }

    public function deleteEquipe(int $id, int $numberEmployeeCheck, int $idpersonnel, LoggerInterface $logger)
    {
        $sql = '
           SELECT COUNT(Id) AS nombrePersonnel
            FROM v_Personnel
            WHERE IdEquipe = ?
        ';
        $result = $this->conn->fetchAssociative($sql, [$id]);

        $nombrePersonnel = $result['nombrePersonnel'] ?? 0;
        if ($nombrePersonnel > 0 && $nombrePersonnel !== $numberEmployeeCheck) {
            throw new \RuntimeException('Cette équipe contient ' . $nombrePersonnel . ' membres. Pour confirmer la suppression de cette équipe merci de ressaisir le nombre de membres si dessous.');
        }

        $sql = 'EXEC ps_EquipeInsertUpdateDelete
            @IdEquipe = :idEquipe,
            @DesignationEquipe = :nom,
            @IdSalarie = :idSalarie,
            @TagDelete = :tagDelete';

        $result = $this->conn->executeQuery($sql, [
            'idEquipe'  => $id,
            'nom'       => null,
            'idSalarie' => null,
            'tagDelete' => 1,
        ]);

        return true;
    }

    public function getPersonnelEquipe(int $id, int $getIdpersonnel, LoggerInterface $logger)
    {
        $sql = 'EXEC ps_PlanningEquipePersonnelSelect @IdEquipe = :idEquipe';

        $resultSet = $this->conn->fetchAllAssociative($sql, [
            'idEquipe'  => $id,
        ]);

        $baseImageUrl = $this->router->generate('api_serve_image_file_user', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
        $baseImageUrl = str_replace('999999', '', $baseImageUrl);

        $structuredData = [];
        foreach ($resultSet as $row) {
            $structuredData[] = [
                'IdPersonnel' => $row['Id'],
                'Nom' => $row['Nom'],
                'Prenom' => $row['Prenom'],
                'Actif' => (int)$row['Actif'] === 1,
                'Type' => $row['Type'],
                'PoleActivite' => $row['IdPoleActivite'],
                'Equipe' => $row['IdEquipe'],
                'Image' => $row['Trombinoscope'] === 1 ? $baseImageUrl . $row['Id'] : null,
                'isResponsable' => (bool)$row['IsResponsable'],
            ];
        }

        return $structuredData;
    }

    public function getDeleteImpact(int $id)
    {
        $sql = '
           SELECT COUNT(Id) AS nombrePersonnel
            FROM v_Personnel
            WHERE IdEquipe = ?
        ';
        $result = $this->conn->fetchAssociative($sql, [$id]);

        $nombrePersonnel = $result['nombrePersonnel'] ?? 0;
        if ($nombrePersonnel > 0) {
            return 'Cette équipe contient ' . $nombrePersonnel . ' membres. Pour confirmer la suppression de cette équipe merci de ressaisir le nombre de membres si dessous.';
        }
        return null;
    }

    /**
     * @throws \JsonException
     */
    public function deleteDroitsResponsableEquipe(int $id, mixed $idEmployees, int $getIdpersonnel)
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningDroitEquipeUtilisateurInsertDelete
                @IdsPersonnelJson = :IdsPersonnelJson,
                @IdEquipe = :IdEquipe,
                @Action = :Action';

        $params = [
            'IdsPersonnelJson' => json_encode(array_values($idEmployees), JSON_THROW_ON_ERROR),
            'IdEquipe'         => $id,
            'Action'           => 'SUPPRESSION',
        ];

        $conn->executeQuery($sql, $params);

        return $this->getPersonnelEquipe($id, $getIdpersonnel, $this->logger);

    }

    /**
     * @throws \JsonException
     */
    public function setDroitsResponsableEquipe(int $id, array $idEmployees, int $getIdpersonnel )
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningDroitEquipeUtilisateurInsertDelete
                @IdsPersonnelJson = :IdsPersonnelJson,
                @IdEquipe = :IdEquipe,
                @Action = :Action';

        $params = [
            'IdsPersonnelJson' => json_encode(array_values($idEmployees), JSON_THROW_ON_ERROR),
            'IdEquipe'         => $id,
            'Action'           => 'AJOUT',
        ];

        $conn->executeQuery($sql, $params);

        return $this->getPersonnelEquipe($id, $getIdpersonnel, $this->logger);
    }


}
