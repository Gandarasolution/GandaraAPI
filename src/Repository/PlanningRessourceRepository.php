<?php

namespace App\Repository;

use App\Entity\Planningevenement;
use App\Entity\Planningressource;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\DBAL\Exception;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;


class PlanningRessourceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, private UrlGeneratorInterface $router)
    {
        parent::__construct($registry, Planningressource::class);
    }


    /**
     * @throws Exception
     */
    public function getRessource($id): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningRessourceSelect @ID = :id';
        $params = ['id' => $id];
        $data = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        $structuredData = [];

        $baseImageUrl = $this->router->generate('api_serve_image_file', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
        //$baseImageUrl = 'http://localhost:8000' . $baseImageUrl;
        $baseImageUrl = str_replace('999999', '', $baseImageUrl);

        foreach($data as $row) {
            $image = null;
            if (!empty($row['IdPlanningImage'])) {
                $image = [
                    'image' => $baseImageUrl . $row['IdPlanningImage'],
                    'id' => $row['IdPlanningImage']
                ];
            }

            $structuredData[] = [
                'IdPlanningRessource'             => $row['IdPlanningRessource'],
                'LibellePlanningRessource'        => $row['LibellePlanningRessource'],
                'Type'                            => $row['Type'],
                'Image'                           => $image,
                'Actif'                           => (int)$row['Actif'] === 1,
                'CouleurFondPlanningRessource'    => $row['CouleurFondPlanningRessource'],
                'CouleurBordurePlanningRessource' => $row['CouleurBordurePlanningRessource'],
                'CouleurTextePlanningRessource'   => $row['CouleurTextePlanningRessource'],
                'CodePlanningRessource'           => $row['CodePlanningRessource'],
                'EstPlanifiablePlanningRessource' => (int)$row['EstPlanifiablePlanningRessource'] === 1
            ];
        }

        return $structuredData;
    }

    /**
     * @throws Exception
     */
    public function getRessources(mixed $query, mixed $limit, mixed $types, int $idUser): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningRessourceSearchSelect @Query = :query, @Limit = :limit, @Types = :types, @IdUser = :idUser';
        $params = [
            'query' => $query,
            'limit' => $limit,
            'types' => $types,
            'idUser' => $idUser
        ];

        $data = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        $baseImageUrl = $this->router->generate('api_serve_image_file', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
        $baseImageUrl = str_replace('999999', '', $baseImageUrl);

        $structuredData = [];
        foreach($data as $row) {
            $image = null;

            if (!empty($row['IdPlanningImage'])) {
                $image = $baseImageUrl . $row['IdPlanningImage'];
            }
            $structuredData[] = [
                'IdPlanningRessource' => $row['IdPlanningRessource'],
                'LibellePlanningRessource' => $row['LibellePlanningRessource'],
                'Type' => $row['Type'],
                'Image' => $image,
                'Actif' => (int)$row['Actif'] === 1,
                'CodePlanningRessource' => $row['CodePlanningRessource'],
                'Identifiant' => $row['Identifiant'],
            ];
        }

        return $structuredData;
    }


    /**
     * @throws Exception
     */
    public function updateRessource(int $id, mixed $data, LoggerInterface $logger, int $idUser): array
    {
        $logger->debug('Données reçues pour la mise à jour de la ressource', ['id' => $id, 'data' => $data]);
        $conn = $this->getEntityManager()->getConnection();
        $sql = '
            EXEC ps_PlanningRessourceUpdate
                @IdRessource = :Id,
                @CouleurFondPlanningRessource = :CouleurFondPlanningRessource,
                @CouleurBordurePlanningRessource = :CouleurBordurePlanningRessource,
                @CouleurTextePlanningRessource = :CouleurTextePlanningRessource,
                @IdImage = :IdImage,
                @CodePlanningRessource = :CodePlanningRessource,
                @Actif = :Actif,
                @LibellePlanningRessource = :LibellePlanningRessource,
                @IdUser = :IdUser,
                @EstPlanifiablePlanningRessource = :EstPlanifiablePlanningRessource
        ';
        $params = [
            'Id' => $id,
            'CouleurFondPlanningRessource' => $data['CouleurFondPlanningRessource'] ?? null,
            'CouleurBordurePlanningRessource' => $data['CouleurBordurePlanningRessource'] ?? null,
            'CouleurTextePlanningRessource' => $data['CouleurTextePlanningRessource'] ?? null,
            'IdImage' => $data['IdPlanningImage'] ?? null,
            'CodePlanningRessource' => $data['CodePlanningRessource'] ?? null,
            'Actif' => (int)($data['Actif'] ?? 1),
            'LibellePlanningRessource' => $data['LibellePlanningRessource'] ?? null,
            'IdUser' => $idUser,
            'EstPlanifiablePlanningRessource' => (int)($data['EstPlanifiablePlanningRessource'] ?? 1)
        ];

        $row = $conn->executeQuery($sql, $params)->fetchAssociative();

        $logger->debug('Résultat de la mise à jour de la ressource', ['result' => $row]);


        $baseImageUrl = $this->router->generate('api_serve_image_file', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
        $baseImageUrl = str_replace('999999', '', $baseImageUrl);

        $image = null;
        if (!empty($row['IdPlanningImage'])) {
            $image = [
                'image' => $baseImageUrl . $row['IdPlanningImage'],
                'id' => $row['IdPlanningImage']
            ];
        }

        $row['Image'] = $image;


        return $row;

    }


    /**
     * @throws \DateMalformedStringException
     * @throws Exception
     */
    public function getProjet(
        mixed $limit,
        mixed $pageNumber,
        mixed $query,
        int $idPersonnel,
        string $viewType,
        int $idPlanningChantierVue,
        LoggerInterface $logger
    ): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningRessourceProjetSelect
            @Limit= :Limit,
            @PageNumber= :PageNumber,
            @Query= :Query,
            @IdPersonnel= :IdPersonnel,
            @ViewType= :ViewType,
            @IdPlanningVue= :IdPlanningChantierVue';
        $params = [
            'Limit' => $limit ?? 20,
            'PageNumber' => $pageNumber ?? 1,
            'Query' => $query,
            'IdPersonnel' => $idPersonnel,
            'ViewType' => $viewType,
            'IdPlanningChantierVue' => $idPlanningChantierVue
        ];
        $result = $conn->executeQuery($sql,$params)->fetchAllAssociative();


        $baseImageUrl = $this->router->generate('api_serve_image_file', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
        $baseImageUrl = str_replace('999999', '', $baseImageUrl);


        $structuredData = [];
        foreach($result as $row) {

            $image = null;
            if (!empty($row['IdPlanningImage'])) {
                $image = [
                    'image' => $baseImageUrl . $row['IdPlanningImage'],
                    'id' => $row['IdPlanningImage']
                ];
            }

            $structuredData[] = [
                'IdPlanningRessource' => $row['IdPlanningRessource'],
                'LibellePlanningRessource' => $row['LibellePlanningRessource'] ?? null,
                'Image' => $image ?? null,
                'Actif' => isset($row['Actif']) && (int)$row['Actif'] === 1,
                'CouleurFondPlanningRessource' => $row['CouleurFondPlanningRessource'] ?? null,
                'CouleurBordurePlanningRessource' => $row['CouleurBordurePlanningRessource'] ?? null,
                'CouleurTextePlanningRessource' => $row['CouleurTextePlanningRessource'] ?? null,
                'Type' => 'Chantier',
                'CodePlanningRessource' => $row['Code'] ?? null,
                'Pole' => $row['DesignationPoleActivite'] ?? null,
                'ChargeAffaire' => $row['ChargeAffaire'] ?? null,
                'ChefChantier' => $row['ChefChantier'] ?? null,
                'Etat' => $row['Etat'] ?? null,
                'Identifiant' => $row['Identifiant'] ?? null,
                'DateOS' => !empty($row['DateOS'])
                    ? new \DateTime($row['DateOS'])->format('d/m/Y')
                    : null,
                'DateFin' => !empty($row['DateFin'])
                    ? new \DateTime($row['DateFin'])->format('d/m/Y')
                    : null,
                'TM' => $row['TM'] ?? null,
                'HR' => $row['HR'] ?? null,
                'SH' => $row['SH'] ?? null,
                'DPF' => $row['DPF'] ?? null,
                'RPF' => $row['RPF'] ?? null,
                'AP' => $row['AP'] ?? null,
                'SP' => $row['SP'] ?? null,
                'droits' => [
                    'canView' => true
                ]
            ];
        }

        $ligneTotal = !empty($result) ? (int)$result[0]['TotalLignes'] : 0;

        return
            [
                'data' => $structuredData,
                'TotalLignes' => $ligneTotal
            ];
    }

    /**
     * @throws Exception
     */
    public function getRubriquePaie(int $limit, int $pageNumber, string $query, string $codes, LoggerInterface $logger): array
    {

        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningRessourceRubriquePaieSelect @Limit= :Limit, @PageNumber= :PageNumber, @Query= :Query, @Codes= :Codes';
        $params = [
            'Limit' => $limit ?? 20,
            'PageNumber' => $pageNumber ?? 1,
            'Query' => $query,
            'Codes' => $codes,
        ];
        $result = $conn->executeQuery($sql,$params)->fetchAllAssociative();

        $structuredData = [];

        $baseImageUrl = $this->router->generate('api_serve_image_file', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
        $baseImageUrl = str_replace('999999', '', $baseImageUrl);

        foreach($result as $row) {
            $image = null;
            if (!empty($row['IdPlanningImage'])) {
                $image = [
                    'image' => $baseImageUrl . $row['IdPlanningImage'],
                    'id' => $row['IdPlanningImage']
                ];
            }

            $structuredData[] = [

                'IdPlanningRessource' => $row['IdPlanningRessource'],
                'LibellePlanningRessource' => $row['LibellePlanningRessource'],
                'CouleurFondPlanningRessource' => $row['CouleurFondPlanningRessource'],
                'CouleurBordurePlanningRessource' => $row['CouleurBordurePlanningRessource'],
                'CouleurTextePlanningRessource' => $row['CouleurTextePlanningRessource'],
                'Image' => $image,
                'Type' => 'Paie',
                'Actif' => (int)$row['Actif'] === 1,
                'CodePlanningRessource' => $row['CodePlanningRessource'],
                'Category' => $row['Category'],
                'Verrou' => (int)$row['Verrou'] === 1,
                'droits' => [
                    'canView' => true
                ]
            ];
        }

        $ligneTotal = !empty($result) ? (int)$result[0]['TotalLignes'] : 0;

        return
            [
                'data' => $structuredData,
                'TotalLignes' => $ligneTotal
            ];
    }

    /**
     * @throws Exception
     */
    public function getRubriqueManuel(int $limit, int $pageNumber, string $query, string $codes, LoggerInterface $logger): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningRessourceRubriqueManuelSelect @Limit= :Limit, @PageNumber= :PageNumber, @Query= :Query, @Codes= :Codes';
        $params = [
            'Limit' => $limit ?? 20,
            'PageNumber' => $pageNumber ?? 1,
            'Query' => $query,
            'Codes' => $codes,
        ];
        $result = $conn->executeQuery($sql,$params)->fetchAllAssociative();

        $structuredData = [];


        $baseImageUrl = $this->router->generate('api_serve_image_file', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
        $baseImageUrl = str_replace('999999', '', $baseImageUrl);

        foreach($result as $row) {
            $image = null;
            if (!empty($row['IdPlanningImage'])) {
                $image = [
                    'image' => $baseImageUrl . $row['IdPlanningImage'],
                    'id' => $row['IdPlanningImage']
                ];
            }


            $structuredData[] = [
                'IdPlanningRessource' => $row['IdPlanningRessource'],
                'LibellePlanningRessource' => $row['LibellePlanningRessource'],
                'CouleurFondPlanningRessource' => $row['CouleurFondPlanningRessource'],
                'CouleurBordurePlanningRessource' => $row['CouleurBordurePlanningRessource'],
                'CouleurTextePlanningRessource' => $row['CouleurTextePlanningRessource'],
                'Image' => $image,
                'Actif' => (int)$row['Actif'] === 1,
                'CodePlanningRessource' => $row['CodePlanningRessource'],
                'Verrou' => (int)$row['Verrou'] === 1,
                'Type' => 'Rubrique Perso',
                'droits' => [
                    'canView' => true
                ]
            ];
        }

        $ligneTotal = !empty($result) ? (int)$result[0]['TotalLignes'] : 0;

        return
            [
                'data' => $structuredData,
                'TotalLignes' => $ligneTotal
            ];
    }

    /**
     * @throws Exception
     */
    public function createRessource(mixed $data, int $idUser)
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningRessourceManuelInsert
                @LibellePlanningRessource = :LibellePlanningRessource,
                @Actif = :Actif,
                @Code = :Code,
                @IdImage = :IdImage,
                @CouleurFondPlanningRessource = :CouleurFondPlanningRessource,
                @CouleurBordurePlanningRessource = :CouleurBordurePlanningRessource,
                @CouleurTextePlanningRessource = :CouleurTextePlanningRessource,
                @IdUser = :IdUser';
        $params = [
            'LibellePlanningRessource' => $data['LibellePlanningRessource'],
            'Actif' => $data['Actif'],
            'Code' => $data['CodePlanningRessource'],
            'IdImage' => $data['IdPlanningImage'] ?? null,
            'CouleurFondPlanningRessource' => $data['CouleurFondPlanningRessource'],
            'CouleurBordurePlanningRessource' => $data['CouleurBordurePlanningRessource'],
            'CouleurTextePlanningRessource' => $data['CouleurTextePlanningRessource'],
            'IdUser' => $idUser
        ];

        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        if (empty($result)) {
            throw new \RuntimeException("La procédure stockée n'a retourné aucun résultat lors de la création de la ressource.");
        }

        return $result[0]['IdPlanningRessource'];
    }

    /**
     * @throws Exception
     */
    public function verifyCode(string $code): bool
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = '
            SELECT COUNT(Code) AS Count
            FROM (
                SELECT CAST(IdProjet AS VARCHAR(20)) as Code
                FROM Projet

                UNION ALL

                SELECT CodePlanningRubriquePersonalise as Code
                FROM PlanningRubriquePersonnalise

                UNION ALL

                SELECT CodeSocialRubriquePaie as Code
                FROM SocialRubriquePaie
            ) AS TableGlobale
            WHERE Code = :Code';
        $params = [
            'Code' => $code
        ];

        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        if (empty($result)) {
            return false;
        }

        return (int)$result[0]['Count'] > 0;
    }

    public function applicationDisplaySettings(int $idUser, string $visible, LoggerInterface $logger)
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningRessourceDisplaySettingsUpdate @IdUser = :IdUser, @Visible = :Visible';
        $params = [
            'IdUser' => $idUser,
            'Visible' => $visible
        ];
        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        $structuredData = [];
        $baseImageUrl = $this->router->generate('api_serve_image_file', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
        $baseImageUrl = str_replace('999999', '', $baseImageUrl);



        foreach($result as &$row) {
            $image = null;
            if (!empty($row['IdPlanningImage'])) {
                $image = [
                    'image' => $baseImageUrl . $row['IdPlanningImage'],
                    'id' => $row['IdPlanningImage']
                ];
            }

             $structuredData[] = [
                'IdPlanningRessource'             => $row['IdPlanningRessource'],
                'CouleurFondPlanningRessource'    => $row['CouleurFondPlanningRessource'],
                'CouleurBordurePlanningRessource' => $row['CouleurBordurePlanningRessource'],
                'CouleurTextePlanningRessource'   => $row['CouleurTextePlanningRessource'],
                'Image'                           => $image,
            ];
        }
        unset($row);

        $logger->debug('Résultat de la requête applicationDisplaySettings', ['result' => $structuredData]);
        return $structuredData;
    }


}
