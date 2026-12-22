<?php

namespace App\Repository;

use App\Entity\Planningevenement;
use App\Entity\Session;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception;
use Doctrine\Persistence\ManagerRegistry;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * @extends ServiceEntityRepository<Planningevenement>
 */
class PlanningEvenementRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private CacheInterface $cache,
        private Security $security,
        private UrlGeneratorInterface $router,
        private readonly LoggerInterface $logger
    )
    {
        parent::__construct($registry, Planningevenement::class);
    }

    private $mappingTypes = [
        'Chantier' => 2,
        'Paie' => 238,
        'Rubrique Perso' => 237,
    ];


    private function structuredData(array $data, int $idPlanning): array
    {
        if (isset($data['IdPlanningEvenement'])) {
            $data = [$data];
        }

        $appointments = [];
        $ressources = [];

        $currentUser = $this->security->getUser();
        $currentUserId = (int)$currentUser?->getUserIdentifier();

        $this->logger->debug('Current user ID: ' . $currentUserId);

        $cacheKeys = [];
        foreach ($data as $row) {
            $cacheKeys[] = 'edit_rdv_' . $idPlanning . '_' . (int)$row['IdPlanningEvenement'];
        }

        $cacheItems = $this->cache->getItems($cacheKeys);

        $locks = [];
        foreach ($cacheItems as $cacheItem) {
            if ($cacheItem->isHit()) {
                $locks[$cacheItem->getKey()] = $cacheItem->get();
            }
        }

        $this->logger->debug('Locks retrieved from cache: ' . json_encode($locks));

        $baseImageUrl = $this->router->generate('api_serve_image_file', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
        //$baseImageUrl = 'http://localhost:8000' . $baseImageUrl;
        $baseImageUrl = str_replace('999999', '', $baseImageUrl);

        foreach ($data as $row) {
            $idRdv = (int)$row['IdPlanningEvenement'];
            $isLocked = false;
            $cacheKey = 'edit_rdv_' . $idPlanning . '_' . $idRdv;

            if (isset($locks[$cacheKey]) && $locks[$cacheKey] !== $currentUserId) {
                $isLocked = true;
            }

            $idRessource = (int)$row['IdPlanningRessource'];
            $typeEvenement = $row['Type'] ?? 'Inconnu';

            $image = null;
            if (!empty($row['IdImagePlanningEtat'])) {
                $image = [
                    'image' => $baseImageUrl . $row['IdImagePlanningEtat'],
                    'id'    => $row['IdImagePlanningEtat']
                ];
            }

            $estVerrouilleEtat = isset($row['EstVerrouillePlanningEtat']) && (int)$row['EstVerrouillePlanningEtat'] === 1;

            $appointments[] = [
                'IdPlanningEvenement'         => $idRdv,
                'isLocked'                    => $isLocked || $estVerrouilleEtat,
                'Type'                        => $typeEvenement,
                'DebutPlanningEvenement'      => (int)$row['DebutPlanningEvenement'],
                'FinPlanningEvenement'        => (int)$row['FinPlanningEvenement'],
                'AnnotationPlanningEvenement' => $row['AnnotationPlanningEvenement'],
                'Etiquette'                   => [
                    'IdPlanningEtiquette'            => $row['IdPlanningEtiquette'] ?? null,
                    'LibelleLongPlanningEtiquette'   => $row['LibelleLongPlanningEtiquette'] ?? null,
                    'LibelleCourtPlanningEtiquette'  => $row['LibelleCourtPlanningEtiquette'] ?? null
                ],
                'IdPlanningRessource'         => $idRessource,
                'IdEmploye'                   => (int)$row['IdEmployee'],
                'PlanningEvenementPriorite'   => (int)($row['PlanningEvenementPriorite'] ?? 0),

                // Nouvelles valeurs liées à PlanningEtat
                'IdPlanningEtat'              => isset($row['IdPlanningEtat']) ? (int)$row['IdPlanningEtat'] : null,
                'EstHachurePlanningEtat'      => isset($row['EstHachurePlanningEtat']) && (int)$row['EstHachurePlanningEtat'] === 1,
                'EstVerrouillePlanningEtat'   => $estVerrouilleEtat,
                'CouleurBordurePlanningEtat'  => $row['CouleurBordurePlanningEtat'] ?? null,
                'CouleurFondPlanningEtat'     => $row['CouleurFondPlanningEtat'] ?? null,
                'CouleurTextePlanningEtat'    => $row['CouleurTextePlanningEtat'] ?? null,


                'Etat'                        => [
                    'IdPlanningEtat'              => isset($row['IdPlanningEtat']) ? (int)$row['IdPlanningEtat'] : null,
                    'LibellePlanningEtat'         => $row['LibellePlanningEtat'] ?? null,
                    'EstHachurePlanningEtat'      => isset($row['EstHachurePlanningEtat']) && (int)$row['EstHachurePlanningEtat'] === 1,
                    'EstVerrouillePlanningEtat'   => $estVerrouilleEtat,
                    'CouleurBordurePlanningEtat'  => $row['CouleurBordurePlanningEtat'] ?? null,
                    'CouleurFondPlanningEtat'     => $row['CouleurFondPlanningEtat'] ?? null,
                    'CouleurTextePlanningEtat'    => $row['CouleurTextePlanningEtat'] ?? null,
                    'Image'                       => $image,
                ]
            ];


            $image = null;
            if (!empty($row['IdPlanningImage'])) {
                $image = [
                    'image' => $baseImageUrl . $row['IdPlanningImage'],
                    'id'    => $row['IdPlanningImage']
                ];
            }

            // Construction de la ressource (inclut la ressource virtuelle "0" pour les congés)
            if (!isset($ressources[$idRessource])) {
                $ressources[$idRessource] = [
                    'IdPlanningRessource'             => $idRessource,
                    'LibellePlanningRessource'        => $row['Libelle'] ?? 'Congés / Indisponibilité',
                    'CodePlanningRessource'           => $row['Code'] ?? null,
                    'ChargeAffaire'                   => $row['ChargeAffaire'] ?? null,
                    'NumeroChargeAffaire'             => $row['NumeroChargeAffaire'] ?? null,
                    'ChefChantier'                    => $row['ChefChantier'] ?? null,
                    'NumeroChefChantier'              => $row['NumeroChefChantier'] ?? null,
                    'Image'                           => $image,
                    'CouleurBordurePlanningRessource' => $row['CouleurBordurePlanningRessource'] ?? '#dc3545',
                    'CouleurFondPlanningRessource'    => $row['CouleurFondPlanningRessource'] ?? '#f8d7da',
                    'CouleurTextePlanningRessource'   => $row['CouleurTextePlanningRessource'] ?? '#721c24',
                    'Actif'                           => isset($row['Actif']) ? (int)$row['Actif'] === 1 : true,
                    'Type'                            => $typeEvenement,
                    'AdresseChantier'                 => $row['AdresseChantier'] ?? null,
                    'Identifiant'                     => $row['Identifiant'] ?? null,
                    'droits'                          => [
                        'canAdd'    => isset($row['canAdd']) ? (bool)$row['canAdd'] : false,
                        'canEdit'   => isset($row['canEdit']) ? (bool)$row['canEdit'] : false,
                        'canDelete' => isset($row['canDelete']) ? (bool)$row['canDelete'] : false,
                        'canView'   => isset($row['canView']) ? (bool)$row['canView'] : false,
                    ],
                ];
            }
        }

        return [
            'appointments' => $appointments,
            'ressources'   => array_values($ressources)
        ];
    }

    /**
     * @throws Exception
     */
    public function findEventsByDate(
        \DateTimeInterface $dateStart,
        \DateTimeInterface $dateEnd,
        int $idUser,
        int $idPlanning,
        ?int $idPlanningVue,
        int|array|null $idEmploye
    ): array {

        $startOfDay = (clone $dateStart)->setTime(0, 0, 0);
        $endOfDay = (clone $dateEnd)->setTime(23, 59, 59);

        if (is_array($idEmploye)) {
            $idEmployeParam = !empty($idEmploye)
                ? implode(',', $idEmploye)
                : null;
        }
        elseif ($idEmploye !== null) {
            $idEmployeParam = (string) $idEmploye;
        }
        else {
            $idEmployeParam = null;
        }

        $conn = $this->getEntityManager()->getConnection();

        $sql = '
            EXEC ps_PlanningEvenementSelect
                @StartDate = :StartDate,
                @EndDate = :EndDate,
                @IdPlanningVue = :IdPlanningVue,
                @IdEmploye = :IdEmploye,

                @IdUser = :IdUser
        ';

        $params = [
            'StartDate' => $startOfDay->format('Y-m-d\TH:i:s'),
            'EndDate' => $endOfDay->format('Y-m-d\TH:i:s'),
            'IdPlanningVue' => $idPlanningVue,
            'IdEmploye' => $idEmployeParam,
            'IdUser' => $idUser
        ];



        $result = $conn
            ->executeQuery($sql, $params)
            ->fetchAllAssociative();


        return $this->structuredData($result, $idPlanning);

    }


    /**
     * @throws Exception
     */
    public function findEventById(int $id, LoggerInterface $logger, int $idPlanning, int $idPlanningVue, int $idUser): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningEvenementSelect @Id = :Id, @IdPlanningVue = :IdPlanningVue, @IdUser = :IdUser';
        $params = [
            'Id' => $id,
            'IdPlanningVue' => $idPlanningVue,
            'IdUser' => $idUser
        ];
        $result = $conn->executeQuery($sql, $params)->fetchAssociative();

        if (!$result) {
            return [];
        }

        $logger->debug('Event found: ' . json_encode($result));

        return $this->structuredData($result, $idPlanning);


    }

    /**
     * @throws Exception
     */
    public function findEventsByEmployee(int $employeeId, int $idPlanning, int $idPlanningVue): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningEvenementSelect @IdEmploye = :IdEmployee, @IdPlanningVue = :IdPlanningVue';
        $params = [
            'IdEmployee' => $employeeId,
            'IdPlanningVue' => $idPlanningVue
        ];
        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        return $this->structuredData($result, $idPlanning);
    }

    /**
     * @throws Exception
     */
    public function createEvent(array $data, LoggerInterface $logger, int $idPlanning, int $idUser): array
    {
        $timezone = new \DateTimeZone('Europe/Paris');

        $debutObj = new \DateTime()->setTimestamp((int)($data['DebutPlanningEvenement'] / 1000))->setTimezone($timezone);
        $finObj   = new \DateTime()->setTimestamp((int)($data['FinPlanningEvenement'] / 1000))->setTimezone($timezone);

        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningEvenementInsert
                @IdEmploye = :IdEmploye,
                @DebutPlanningEvenement = :DebutPlanningEvenement,
                @FinPlanningEvenement = :FinPlanningEvenement,
                @AnnotationPlanningEvenement = :AnnotationPlanningEvenement,
                @IdPlanningRessource = :IdPlanningRessource,
                @IdPlanningEtiquette = :IdPlanningEtiquette,
                @PlanningEvenementPriorite = :PlanningEvenementPriorite,
                @IdUser = :IdUser
        ';
        $params = [
            'IdEmploye' => $data['IdEmploye'],
            'DebutPlanningEvenement' => $debutObj->format('Y-m-d\TH:i:s'),
            'FinPlanningEvenement' => $finObj->format('Y-m-d\TH:i:s'),
            'AnnotationPlanningEvenement' => $data['AnnotationPlanningEvenement'] ?? null,
            'IdPlanningRessource' => $data['IdPlanningRessource'],
            'IdPlanningEtiquette' => $data['IdPlanningEtiquette'] ?? null,
            'PlanningEvenementPriorite' => $data['PlanningEvenementPriorite'] ?? null,
            'IdUser' => $idUser
        ];

        $logger->debug('Executing SQL: ' . $sql . ' with params: ' . json_encode($params));
        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        if (!$result) {
            throw new \Exception("Erreur : l'événement n'a pas pu être créé.");
        }
        return $this->structuredData($result, $idPlanning);
    }

    /**
     * @throws Exception
     */
    public function updateEvent(int $id, array $data, int $idUser): array
    {

        $debutObj = new \DateTime()->setTimestamp((int)($data['DebutPlanningEvenement'] / 1000))->setTimezone(new \DateTimeZone('Europe/Paris'));
        $finObj   = new \DateTime()->setTimestamp((int)($data['FinPlanningEvenement'] / 1000))->setTimezone(new \DateTimeZone('Europe/Paris'));


        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningEvenementUpdate
                    @IdEvenement = :IdEvenement,
                    @IdEmploye = :IdEmploye,
                    @DebutPlanningEvenement = :DebutPlanningEvenement,
                    @FinPlanningEvenement = :FinPlanningEvenement,
                    @AnnotationPlanningEvenement = :AnnotationPlanningEvenement,
                    @IdPlanningRessource = :IdPlanningRessource,
                    @IdPlanningEtiquette = :IdPlanningEtiquette,
                    @IdPlanningEtat = :IdPlanningEtat,
                    @Priorite = :Priorite,
                    @IdUser = :IdUser';
        $params = [
            'IdEvenement' => $id,
            'IdEmploye' => $data['IdEmploye'] ?? null,
            'DebutPlanningEvenement' => $debutObj->format('Y-m-d\TH:i:s'),
            'FinPlanningEvenement' => $finObj->format('Y-m-d\TH:i:s'),
            'AnnotationPlanningEvenement' => $data['AnnotationPlanningEvenement'] ?? null,
            'IdPlanningRessource' => $data['IdPlanningRessource'] ?? ($data['Ressource']['IdPlanningRessource'] ?? null) ?? null,
            'IdPlanningEtiquette' => $data['IdPlanningEtiquette'] ?? null,
            'Priorite' => $data['PlanningEvenementPriorite'],
            'IdPlanningEtat' => $data['IdPlanningEtat'] ?? null,
            'IdUser' => $idUser
        ];
        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();


        if (empty($result)) {
            throw new \RuntimeException("La procédure stockée n'a retourné aucun résultat pour l'événement $id.");
        }

        $structuredData = [];
        foreach ($result as $row) {
            $structuredData[] = [
                'IdPlanningEvenement' => (int)$row['IdPlanningEvenement'],
                'DebutPlanningEvenement' => (int)$row['DebutPlanningEvenement'],
                'FinPlanningEvenement' => (int)$row['FinPlanningEvenement'],
                'AnnotationPlanningEvenement' => $row['AnnotationPlanningEvenement'],
                'Etiquette' => [
                    'IdPlanningEtiquette' => $row['IdPlanningEtiquette'] ?? null,
                    'LibelleLongPlanningEtiquette' => $row['LibelleLongPlanningEtiquette'],
                    'LibelleCourtPlanningEtiquette' => $row['LibelleCourtPlanningEtiquette']
                ],
                'IdPlanningRessource' => (int)$row['IdPlanningRessource'],
                'IdEmploye' => (int)$row['IdEmployee'],
                'PlanningEvenementPriorite' => (int)$row['PlanningEvenementPriorite']
            ];
        }


        return $structuredData;
    }

    /**
     * @throws Exception
     */
    public function deleteEvent(int $id, int $idUser) : bool
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningEvenementDelete @IdEvenement = :IdEvenement, @IdUser = :IdUser';
        $params = [
            'IdEvenement' => $id,
            'IdUser' => $idUser
        ];
        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        if ($result[0]['LignesSupprimees'] === 0) {
            return false;
        }

        return true;
    }

    /**
     * @throws Exception
     */
    public function divideEvent(int $id, array $data, LoggerInterface $logger, int $idUser): array
    {
        $timezone = new \DateTimeZone('Europe/Paris');

        $debutObj = new \DateTime()->setTimestamp((int)($data['DateCoupure'] / 1000))->setTimezone($timezone);

        $logger->debug('Dividing event with ID: ' . $id . ' at date: ' . $debutObj->format('Y-m-d\TH:i:s'));
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningEvenementDivide @IdEvenement = :IdEvenement, @DateCoupure = :DateCoupure, @IdUser = :IdUser';
        $params = [
            'IdEvenement' => $id,
            'DateCoupure' => $debutObj->format('Y-m-d\TH:i:s'),
            'IdUser' => $idUser
        ];
        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        if (empty($result)) {
            throw new \RuntimeException("La procédure stockée n'a retourné aucun résultat pour l'événement $id lors de la division.");
        }

        $structuredData = [
            'IdPlanningEvenement' => (int)$result[0]['IdPlanningEvenement'],
            'DebutPlanningEvenement' => (int)$result[0]['DebutPlanningEvenement'],
            'FinPlanningEvenement' => (int)$result[0]['FinPlanningEvenement'],
            'AnnotationPlanningEvenement' => $result[0]['AnnotationPlanningEvenement'],
            'Etiquette' => [
                'IdPlanningEtiquette' => $result[0]['IdPlanningEtiquette'] ?? null,
                'LibelleLongPlanningEtiquette' => $result[0]['LibelleLongPlanningEtiquette'],
                'LibelleCourtPlanningEtiquette' => $result[0]['LibelleCourtPlanningEtiquette']
            ],
            'IdPlanningRessource' => (int)$result[0]['IdPlanningRessource'],
            'IdEmploye' => (int)$result[0]['IdEmployee'],
            'PlanningEvenementPriorite' => (int)$result[0]['PlanningEvenementPriorite']
        ];

        return $structuredData;
    }

    /**
     * @throws Exception
     * @throws \Throwable
     */
    public function repeatEvent(array $data, int $idPlanning, int $idUser): array
    {
        $conn = $this->getEntityManager()->getConnection();

        $idEmploye = $data['IdEmploye'];
        $idRessource = $data['IdPlanningRessource'];
        $annotation = $data['AnnotationPlanningEvenement'] ?? null;

        return $conn->transactional(function ($conn) use ($idPlanning, $data, $idEmploye, $idRessource, $annotation, $idUser) {
            $results = [];

            $timezone = new \DateTimeZone('Europe/Paris');


            foreach ($data['Date'] as $periode) {

                $debut = new \DateTime()->setTimestamp((int)($periode['DebutPlanningEvenement'] / 1000))->setTimezone($timezone)->format('Y-m-d\TH:i:s');
                $fin = new \DateTime()->setTimestamp((int)($periode['FinPlanningEvenement'] / 1000))->setTimezone($timezone)->format('Y-m-d\TH:i:s');


                $sql = 'EXEC ps_PlanningEvenementInsert
                    @IdEmploye = :IdEmployee,
                    @DebutPlanningEvenement = :DebutPlanningEvenement,
                    @FinPlanningEvenement = :FinPlanningEvenement,
                    @AnnotationPlanningEvenement = :AnnotationPlanningEvenement,
                    @IdPlanningRessource = :IdPlanningRessource,
                    @IdUser = :IdUser,
                    @MessageLog = :MessageLog'
                ;
                $params = [
                    'IdEmployee' => $idEmploye,
                    'DebutPlanningEvenement' => $debut,
                    'FinPlanningEvenement' => $fin,
                    'AnnotationPlanningEvenement' => $annotation,
                    'IdPlanningRessource' => $idRessource,
                    'IdUser' => $idUser,
                    'MessageLog' => 'Répétition d\'un événement'
                ];
                $dbResult = $conn->executeQuery($sql, $params)->fetchAllAssociative();

                if (empty($dbResult)) {
                    throw new \RuntimeException("L'insertion de la répétition a échoué pour la période débutant le $debut (aucun résultat).");
                }

                $row = $dbResult[0];
                $results[] = $row;

            }
            return $this->structuredData($results, $idPlanning);
        });
    }

    /**
     * @throws \Throwable
     */
    public function deleteEvents(array $ids, int $idUser): bool
    {
        $conn = $this->getEntityManager()->getConnection();

        return $conn->transactional(function ($conn) use ($ids, $idUser) {

            foreach ($ids as $id) {
                $sql = 'EXEC ps_PlanningEvenementDelete @IdEvenement = :IdEvenement, @IdUser = :IdUser';
                $result = $conn->executeStatement($sql, ['IdEvenement' => $id, 'IdUser' => $idUser]);

                // Si la suppression échoue, on LÈVE UNE EXCEPTION pour annuler toute la transaction
                if ($result === 0) {
                    throw new NotFoundHttpException("L'événement avec l'ID $id est introuvable.");
                }
            }
            return true;
        });
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function transferEvent(mixed $sourceEmployeeId, mixed $targetEmployeeId, mixed $startDate, mixed $endDate, LoggerInterface $logger, int $idUser)
    {

        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningEvenementTransfer @SourceEmployeeId = :SourceEmployeeId, @TargetEmployeeId = :TargetEmployeeId, @StartDate = :StartDate, @EndDate = :EndDate, @IdUser = :IdUser';
        $params = [
            'SourceEmployeeId' => $sourceEmployeeId,
            'TargetEmployeeId' => $targetEmployeeId,
            'StartDate' => new \DateTime($startDate)->format('Y-m-d\TH:i:s'),
            'EndDate' => new \DateTime($endDate)->format('Y-m-d\TH:i:s'),
            'IdUser' => $idUser
        ];


        return $conn->executeQuery($sql, $params)->fetchAssociative();

    }

    public function getPlanningEtat(string $type)
    {

        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningEtatSelect @IdTypeDocument = :Type';
        $params = [
            'Type' => $this->mappingTypes[$type] ?? null
        ];


        $result = $conn->executeQuery($sql, $params)->fetchAllAssociative();


        $baseImageUrl = $this->router->generate('api_serve_image_file', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_PATH);
        //$baseImageUrl = 'http://localhost:8000' . $baseImageUrl;
        $baseImageUrl = str_replace('999999', '', $baseImageUrl);

        foreach ($result as &$row) {
            if (!empty($row['IdImagePlanningEtat'])) {
                $row['Image'] = [
                    'image' => $baseImageUrl . $row['IdImagePlanningEtat'],
                    'id'    => $row['IdImagePlanningEtat']
                ];
            } else {
                $row['Image'] = null;
            }

            $row['EstVerrouillePlanningEtat'] = isset($row['EstVerrouillePlanningEtat']) && (int)$row['EstVerrouillePlanningEtat'] === 1;
            $row['EstHachurePlanningEtat'] = isset($row['EstHachurePlanningEtat']) && (int)$row['EstHachurePlanningEtat'] === 1;
            $row['ActifPlanningEtat'] = isset($row['ActifPlanningEtat']) && (int)$row['ActifPlanningEtat'] === 1;
        }
        unset($row);

        return $result;
    }

    public function setPlanningEtat(string $id, array $data)
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningEtatInsertUpdateDelete
                    @IdPlanningEtat = :IdPlanningEtat,
                    @LibellePlanningEtat = :LibellePlanningEtat,
                    @CouleurFondPlanningEtat = :CouleurFondPlanningEtat,
                    @CouleurTextePlanningEtat = :CouleurTextePlanningEtat,
                    @CouleurBordurePlanningEtat = :CouleurBordurePlanningEtat,
                    @EstVerrouillePlanningEtat = :EstVerrouillePlanningEtat,
                    @EstHachurePlanningEtat = :EstHachurePlanningEtat,
                    @IdImagePlanningEtat = :IdImagePlanningEtat';
        $params = [
            'IdPlanningEtat' => $id,
            'LibellePlanningEtat' => $data['LibellePlanningEtat'] ?? null,
            'CouleurFondPlanningEtat' => $data['CouleurFondPlanningEtat'] ?? null,
            'CouleurTextePlanningEtat' => $data['CouleurTextePlanningEtat'] ?? null,
            'CouleurBordurePlanningEtat' => $data['CouleurBordurePlanningEtat'] ?? null,
            'EstVerrouillePlanningEtat' => $data['EstVerrouillePlanningEtat'] ?? null,
            'EstHachurePlanningEtat' => $data['EstHachurePlanningEtat'] ?? null,
            'IdImagePlanningEtat' => $data['IdImagePlanningEtat'] ?? null,
        ];

        return $conn->executeQuery($sql, $params)->fetchAssociative();
    }

    public function addPlanningEtat(array $data, string $type)
    {


        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningEtatInsertUpdateDelete
                    @LibellePlanningEtat = :LibellePlanningEtat,
                    @CouleurFondPlanningEtat = :CouleurFondPlanningEtat,
                    @CouleurTextePlanningEtat = :CouleurTextePlanningEtat,
                    @CouleurBordurePlanningEtat = :CouleurBordurePlanningEtat,
                    @EstVerrouillePlanningEtat = :EstVerrouillePlanningEtat,
                    @EstHachurePlanningEtat = :EstHachurePlanningEtat,
                    @IdImagePlanningEtat = :IdImagePlanningEtat,
                    @IdTypeDocument = :IdTypeDocument';
        $params = [
            'LibellePlanningEtat' => $data['LibellePlanningEtat'] ?? null,
            'CouleurFondPlanningEtat' => $data['CouleurFondPlanningEtat'] ?? null,
            'CouleurTextePlanningEtat' => $data['CouleurTextePlanningEtat'] ?? null,
            'CouleurBordurePlanningEtat' => $data['CouleurBordurePlanningEtat'] ?? null,
            'EstVerrouillePlanningEtat' => $data['EstVerrouillePlanningEtat'] ?? null,
            'EstHachurePlanningEtat' => $data['EstHachurePlanningEtat'] ?? null,
            'IdImagePlanningEtat' => $data['IdImagePlanningEtat'] ?? null,
            'IdTypeDocument' => $this->mappingTypes[$type] ?? null,
        ];

        return $conn->executeQuery($sql, $params)->fetchAssociative();
    }

    public function deletePlanningEtat(int $id)
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'EXEC ps_PlanningEtatInsertUpdateDelete @IdPlanningEtat = :IdPlanningEtat, @IsDelete = 1';
        $params = [
            'IdPlanningEtat' => $id,
        ];

        return $conn->executeQuery($sql, $params)->fetchAssociative();
    }

    public function checkPlanningEtat(int $id)
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = 'SELECT COUNT(IdPlanningEvenement) AS NombreEvenements
                FROM PlanningEvenement
                WHERE IdPlanningEtat = :IdPlanningEtat';
        $params = [
            'IdPlanningEtat' => $id,
        ];

        return $conn->executeQuery($sql, $params)->fetchAssociative()['NombreEvenements'] ?? 0;
    }
}
