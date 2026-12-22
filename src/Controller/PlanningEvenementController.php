<?php

namespace App\Controller;

use App\Entity\Planningevenement;
use App\Repository\PlanningEvenementRepository;
use App\Repository\PlanningRessourceRepository;
use App\Repository\SecurityRepository;
use App\Security\Voter\EmployeeVoter;
use App\Service\MercureNotificationService;
use App\Entity\Session;
use App\Service\PlanningPermissionHelper;
use Doctrine\DBAL\Exception;
use Psr\Cache\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Nelmio\ApiDocBundle\Annotation\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

#[Route('/api/event')]
#[OA\Tag(name: 'Planning Événements')]
class PlanningEvenementController extends AbstractController
{

    public function __construct(
        private readonly MercureNotificationService          $notifier,
        private readonly PlanningEvenementRepository         $planningEvenementRepository,
        private readonly PlanningRessourceRepository         $planningRessourceRepository,
        private readonly SecurityRepository                   $securityRepository,
        private readonly CacheInterface                      $cache,
        private readonly LoggerInterface                     $logger,
        private readonly PlanningPermissionHelper            $permissionHelper
    ){}

    /**
     * @throws Exception
     */
    #[Route('/etat/{type}', name: 'api_evenements_etat', methods: ['GET'])]
    #[OA\Parameter(name: 'type', in: 'path', description: 'Type de ressource', schema: new OA\Schema(type: 'string', enum: ['Chantier', 'Paie', 'Rubrique Perso']))]
    #[OA\Response(response: 200, description: 'Liste des états d\'un type de ressource')]
    public function getPlanningEtat(string $type, Request $request): JsonResponse
    {

        $result = $this->planningEvenementRepository->getPlanningEtat($type);
        return $this->json(['data' => $result]);

    }



    #[Route('/etat/{id}/delete-impact', name: 'api_evenements_etat_delete_impact', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Id de l\'état')]
    #[OA\Response(response: 200, description: 'Liste des états d\'un type de ressource')]
    public function getPlanningEtatDeleteImpact(int $id, Request $request): JsonResponse
    {

        $nombreEvenements = $this->planningEvenementRepository->checkPlanningEtat($id);

        if ($nombreEvenements > 0) {
            return $this->json(['message' => 'Impossible de supprimer cet état car il est utilisé par ' . $nombreEvenements . ' événement(s).'], 409);
        }

        return $this->json(['message' => 'Aucun événement n\'utilise cet état, suppression possible.'], 200);

    }


    /**
     * @throws Exception
     */
    #[Route('/{dateStart}/{dateEnd}', name: 'api_evenements_index', requirements: ['dateStart' => '\d{4}-\d{2}-\d{2}', 'dateEnd'   => '\d{4}-\d{2}-\d{2}'], methods: ['GET'])]
    #[OA\Parameter(name: 'dateStart', in: 'path', description: 'Date de début (ex: 2024-01-01)', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'dateEnd', in: 'path', description: 'Date de fin (ex: 2024-12-31)', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'idEmployee', in: 'query', description: 'Id de l\'employée', schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Liste des événements correspondants')]
    public function index(\DateTimeInterface $dateStart, \DateTimeInterface $dateEnd, Request $request, #[CurrentUser] Session $user): JsonResponse
    {
        $idPlanning = $request->headers->get('X-Planning-Id');

        if (!$idPlanning) {
            return $this->json(['message' => 'Id du planning manquant'], 400);
        }

        $idPlanningVue = $request->headers->get('X-PlanningVue-Id', null);

        $idEmployeeParam = $request->query->get('idEmployee');

        $idEmployee = null;

        if ($idEmployeeParam !== null && $idEmployeeParam !== '') {
            $idEmployee = array_values(
                array_filter(
                    array_map(
                        'intval',
                        explode(',', $idEmployeeParam)
                    ),
                    fn (int $id) => $id >= -1
                )
            );
        }

        $result = $this->planningEvenementRepository->findEventsByDate($dateStart, $dateEnd, $user->getIdpersonnel(), $idPlanning, $idPlanningVue, $idEmployee);


        return $this->json([ 'data' => $result]);
    }


    /**
     * @throws InvalidArgumentException
     * @throws Exception
     */
    #[Route('/{id}', name: 'api_evenements_show', methods: ['GET'])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Identifiant numérique de l\'événement', schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Détails de l\'événement')]
    #[OA\Response(response: 404, description: 'Événement non trouvé')]
    #[OA\Response(response: 409, description: 'Événement verrouillé par un autre utilisateur')]
    public function show(int $id, LoggerInterface $logger, #[CurrentUser] Session $user, Request $request): JsonResponse
    {

        $idPlanning = $request->headers->get('X-Planning-Id');

        if (!$idPlanning) {
            return $this->json(['error' => 1, 'message' => 'Id du planning manquant'], 400);
        }

        $idPlanningVue = $request->headers->get('X-PlanningVue-Id');

        if (!$idPlanningVue) {
            return $this->json(['error' => 1, 'message' => 'Id de la vue du planning manquante'], 400);
        }

        $cacheKey = 'edit_rdv_' . $idPlanning . '_' . $id;
        $idUser = $user->getIdpersonnel();


        $lockOwnerId = $this->cache->get($cacheKey, function (ItemInterface $item) use ($idUser) {
            // Si la clé n'existait pas (RDV libre), ce bloc s'exécute.
            // On fixe la durée de vie du verrou (ex: 2 minutes)
            $item->expiresAfter(120);

            // On retourne l'ID de l'utilisateur actuel.
            // C'est cette valeur qui sera sauvegardée dans Redis !
            return $idUser;
        });

        if ($lockOwnerId !== $idUser) {
            return $this->json([
                'isLocked' => true,
                'message' => 'Ce rendez-vous est actuellement en cours d\'édition.'
            ], 409);
        }

        $this->notifier->notifyPlanningChange(
            $idPlanning,
            'APPOINTMENT_LOCKED',
            $idUser,
            ['IdPlanningEvenement' => $id]
        );

        $result = $this->planningEvenementRepository->findEventById($id, $logger, $idPlanning, $idPlanningVue, $user->getIdpersonnel());

        if (!$result) {
            $this->notifier->notifyPlanningChange(
                $idPlanning,
                'APPOINTMENT_UNLOCKED',
                $idUser,
                ['IdPlanningEvenement' => $id]
            );
            return $this->json(['message' => 'Événement non trouvé'], 404);
        }

        return $this->json(['data' => $result]);
    }


    /**
     * @throws Exception
     */
    #[Route('/', name: 'api_evenements_by_employee', methods: ['GET'])]
    #[OA\Parameter(name: 'employee', in: 'query', description: 'ID de l\'employé (Salarié ou Intérimaire)', schema: new OA\Schema(type: 'integer'))]
    #[OA\Parameter(name: 'type', in: 'query', description: 'Salarie ou Interim', schema: new OA\Schema(type: 'string', enum: ['Salarie', 'Interim']))]
    #[OA\Response(response: 200, description: 'Liste des événements liés à cet employé')]
    public function getEventsByEmployee(Request $request): JsonResponse
    {
        $idPlanning = $request->headers->get('X-Planning-Id');

        if (!$idPlanning) {
            return $this->json(['message' => 'Id du planning manquant'], 400);
        }

        $idPlanningVue = $request->headers->get('X-PlanningVue-Id');

        if (!$idPlanningVue) {
            return $this->json(['message' => 'Id de la vue du planning manquante'], 400);
        }

        $employeeId =$request->query->get('employee');


        if (!$employeeId) {
            return $this->json(['message' => 'Le paramètre ?employee=:id est obligatoire'], 400);
        }

        $result = $this->planningEvenementRepository->findEventsByEmployee($employeeId, $idPlanning, $idPlanningVue);
        return $this->json(['data' => $result]);

    }


    /**
     * @throws Exception
     */
    #[Route('', name: 'api_evenements_create', methods: ['POST'])]
    #[OA\RequestBody(
        description: 'L\'objet événement JSON (avec timestamp long ms pour Debut/Fin)',
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'DebutPlanningEvenement', type: 'integer', description: 'Timestamp en millisecondes'),
                new OA\Property(property: 'FinPlanningEvenement', type: 'integer', description: 'Timestamp en millisecondes'),
                new OA\Property(property: 'IdPlanningRessource', type: 'integer')
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 201, description: 'L\'événement a été créé avec succès')]
    public function create(Request $request, LoggerInterface $logger, #[CurrentUser] ?Session $user): JsonResponse
    {
        $data = $request->toArray();

        $idRessource = $data['IdPlanningRessource'] ?? null;
        if (!$idRessource) {
            return $this->json(['message' => 'Le champ IdPlanningRessource est obligatoire.'], 400);
        }

        // 3. On passe la ressource au Voter !
        $this->denyAccessUnlessGranted('CREATE_EVENEMENT', $idRessource);

        $idPlanning = $request->headers->get('X-Planning-Id');

        if (!$idPlanning) {
            return $this->json(['message' => 'Id du planning manquant'], 400);
        }

        if (!$user) {
            return $this->json(['message' => 'Utilisateur non authentifié.'], 401);
        }

        // Validation des données d'entrée (simplifiée)
        if (
            empty($data['DebutPlanningEvenement'])
            || empty($data['FinPlanningEvenement'])
        ) {
            return $this->json(['message' => 'Les champs DebutPlanningEvenement, FinPlanningEvenement sont obligatoires.'], 400);
        }

        $result = $this->planningEvenementRepository->createEvent($data, $logger, $idPlanning, $user->getIdpersonnel());

        $this->notifier->notifyPlanningChange(
            $idPlanning,
            'APPOINTMENT_CREATED',
            $user->getIdPersonnel(),
            $result
        );

        return $this->json(['data' => $result], 201);

    }


    /**
     * @throws Exception
     * @throws InvalidArgumentException
     */
    #[Route('/{id}', name: 'api_evenements_update', methods: ['PUT'])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Identifiant de l\'événement à modifier', schema: new OA\Schema(type: 'integer'))]
    #[OA\RequestBody(
        description: 'Champs de l\'événement à modifier',
        required: true,
        content: new OA\JsonContent(type: 'object')
    )]
    #[OA\Response(response: 200, description: 'Événement mis à jour avec succès')]
    #[IsGranted('UPDATE_EVENEMENT',  subject: 'evenement', message: 'Vous n\'avez pas la permission de modifier cet événement.')]
    public function update(Planningevenement $evenement, Request $request, #[CurrentUser] Session $user, LoggerInterface $logger): JsonResponse
     {
         $id = $evenement->getIdplanningevenement();
         $idPlanning = $request->headers->get('X-Planning-Id');

         if (!$idPlanning) {
             return $this->json(['message' => 'Id du planning manquant'], 400);
         }
         $cacheKey = 'edit_rdv_' . $idPlanning . '_' . $id;

         $idUser = $user->getIdpersonnel();

         $cacheItem = $this->cache->getItem($cacheKey);

         if ($cacheItem->isHit()) {
             $ownerId = $cacheItem->get();

             if($ownerId !== $idUser) {
                 return $this->json([
                     'isLocked' => true,
                     'message' => 'Ce rendez-vous est actuellement en cours d\'édition.'
                 ], 409);
             }
         }


         $data = $request->toArray();
         if ($data === []) {
             return $this->json(['message' => 'Données JSON invalides.'], 400);
         }
         if($data['PlanningEvenementPriorite'] === null){
             $data['PlanningEvenementPriorite']= 0;
         }

         $logger->debug('Appel de la mise à jour de l\'événement', ['payload' => $data]);

         $result = $this->planningEvenementRepository->updateEvent($id, $data, $user->getIdpersonnel());

         $logger->debug('Résultat de la mise à jour de l\'événement', ['result' => $result]);

         $cacheKey = 'edit_rdv_' . $idPlanning . '_' . $id;

         // La fonction delete() supprime instantanément la clé de Redis
         $this->cache->delete($cacheKey);

         $result['data']['isLocked'] = false;

         $this->notifier->notifyPlanningChange(
             $idPlanning,
             'APPOINTMENT_UPDATED',
             $user->getIdPersonnel(),
             $result['data']
         );

         return $this->json(['message' => 'Événement mis à jour avec succès', 'data' => $result['data']], 200);
     }


    /**
     * @throws Exception
     */
    #[Route('/{id}', name: 'api_evenement_delete', methods: ['DELETE'])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'ID de l\'événement à supprimer', schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Événement supprimé')]
    #[IsGranted('DELETE_EVENEMENT', subject: 'evenement',  message: 'Vous n\'avez pas la permission de supprimer cet événement.')]
    public function delete(Planningevenement $evenement, Request $request, LoggerInterface $logger, #[CurrentUser] ?Session $user): JsonResponse
    {
        $id = $evenement->getIdplanningevenement();
        $idPlanning = $request->headers->get('X-Planning-Id');

        if (!$idPlanning) {
            return $this->json(['message' => 'Id du planning manquant'], 400);
        }

        $lignesSupprimees = $this->planningEvenementRepository->deleteEvent($id, $user->getIdpersonnel());

        if (!$lignesSupprimees) {
            return $this->json(['message' => 'Événement introuvable.'], 404);
        }

        $this->notifier->notifyPlanningChange(
            $idPlanning,
            'APPOINTMENT_DELETED',
            $user->getIdPersonnel(),
            ['IdPlanningEvenement' => $id]
        );

        return $this->json(['message' => 'Événement supprimé avec succès']);
    }


    /**
     * @throws \Throwable
     */
    #[Route('', name: 'api_evenements_delete', methods: ['DELETE'])]
    #[OA\Response(response: 200, description: 'Événement supprimé')]
    public function deletes(Request $request, LoggerInterface $logger, #[CurrentUser] ?Session $user): JsonResponse
    {

        $data = $request->toArray();
        if (!isset($data['ids']) || !is_array($data['ids']) || empty($data['ids'])) {
            return $this->json(['message' => 'Le champ "ids" doit être un tableau d\'identifiants non vide.'], 400);
        }
        $this->denyAccessUnlessGranted('MASS_DELETE_EVENEMENT', $data['ids']);

        $idPlanning = $request->headers->get('X-Planning-Id');

        if (!$idPlanning) {
            return $this->json(['message' => 'Id du planning manquant'], 400);
        }

        $lignesSupprimees = $this->planningEvenementRepository->deleteEvents($data['ids'], $user->getIdpersonnel());

        $this->notifier->notifyPlanningChange(
            $idPlanning,
            'APPOINTMENTS_DELETED',
            $user->getIdPersonnel(),
            ['deletedIds' => $data['ids']]
        );

        return $this->json(['message' => 'Événement supprimé avec succès']);

    }


    #[Route('/etat/{id}', name: 'api_evenements_etat_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Id de l\'état')]
    #[OA\Response(response: 200, description: 'État supprimé avec succès')]
    public function deletePlanningEtat(int $id, Request $request): JsonResponse
    {
        $result = $this->planningEvenementRepository->deletePlanningEtat($id);
        return $this->json(['data' => $result]);

    }


    /**
     * @throws Exception
     * @throws InvalidArgumentException
     */
    #[Route('/updateRessourceAndEvent/{id}', name: 'api_evenement_et_ressource_update', methods: ['PUT'])]
    #[OA\Tag(name: 'Opérations complexes événement')]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Identifiant de l\'événement ciblé', schema: new OA\Schema(type: 'integer'))]
    #[OA\RequestBody(
        description: 'Données combinées de l\'événement et de la ressource liée',
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'DebutPlanningEvenement', type: 'integer'),
                new OA\Property(property: 'Ressource', type: 'object')
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 200, description: 'Événement et ressource mis à jour')]
    #[IsGranted('UPDATE_EVENEMENT', subject: 'evenement', message: 'Vous n\'avez pas la permission de modifier cet événement.')]
    public function updateWithProcedure(Planningevenement $evenement, Request $request, LoggerInterface $logger, #[CurrentUser] ?Session $user): JsonResponse
    {

        $this->denyAccessUnlessGranted('UPDATE_EVENEMENT', $evenement, 'Vous n\'avez pas la permission de modifier cet événement.');

        $ressource = $evenement->getIdplanningressource();
        $data = json_decode($request->getContent(), true);

        $IdImage = $ressource->getIdplanningimage();

        $typeRessource = $this->permissionHelper->getResourceType($ressource->getIdplanningressource());


        if (isset($data['Ressource']['IdPlanningImage']) && intval($data['Ressource']['IdPlanningImage']) !== $IdImage) {
            $this->denyAccessUnlessGranted(
                $typeRessource === 'Projet' ? 'RESOURCE_EDIT_IMAGE_CHANTIER' : 'RESOURCE_EDIT_IMAGE_RUBRIQUE',
                $ressource,
                'Vous n\'avez pas les droits pour modifier l\'image de cette ressource.'
            );
        }


        $id = $evenement->getIdplanningevenement();
        $idPlanning = $request->headers->get('X-Planning-Id');

        if (!$idPlanning) {
            return $this->json(['message' => 'Id du planning manquant'], 400);
        }

        $data = $request->toArray();

        if ($data === []) {
            return $this->json(['message' => 'Données JSON invalides.'], 400);
        }

        // Normalisation des timestamps envoyés en millisecondes -> int
        if (isset($data['DebutPlanningEvenement']) && is_numeric($data['DebutPlanningEvenement'])) {
            $data['DebutPlanningEvenement'] = (int)$data['DebutPlanningEvenement'];
        }
        if (isset($data['FinPlanningEvenement']) && is_numeric($data['FinPlanningEvenement'])) {
            $data['FinPlanningEvenement'] = (int)$data['FinPlanningEvenement'];
        }

        if ($data['PlanningEvenementPriorite'] === null) {
            $data['PlanningEvenementPriorite'] = 0;
        }


        $logger->info('Appel PS update pour événement ' . $id, ['payload' => $data]);

        $returnData = [];

        $eventResult = $this->planningEvenementRepository->updateEvent($id, $data, $user->getIdpersonnel());

        $logger->debug('Résultat de la mise à jour de l\'événement via PS', ['result' => $eventResult]);

        $returnData['appointment'] = $eventResult;

        // Si le payload contient des données de ressource, tenter de mettre à jour la ressource associée
        $ressourceId = $data['IdPlanningRessource'] ?? ($data['Ressource']['IdPlanningRessource'] ?? null);
        if ($ressourceId !== null && isset($data['Ressource']) && is_array($data['Ressource'])) {
            $ressourceResult = $this->planningRessourceRepository->updateRessource((int)$ressourceId, $data['Ressource'], $logger, $user->getIdpersonnel());
        }
        $logger->debug('Résultat de la mise à jour de la ressource via PS', ['result' => $ressourceResult]);
        $returnData['ressources'] = $ressourceResult;

        $cacheKey = 'edit_rdv_' . $idPlanning . '_' . $id;
        // La fonction delete() supprime instantanément la clé de Redis
        $this->cache->delete($cacheKey);

        $this->notifier->notifyPlanningChange(
            $idPlanning,
            'APPOINTMENT_AND_RESSOURCE_UPDATED',
            $user->getIdPersonnel(),
            $returnData
        );

        return $this->json([
            'message' => 'Événement mis à jour avec succès',
        ]);
    }

    /**
     * @throws InvalidArgumentException
     * @throws Exception
     */
    #[Route('/divide/{id}', name: 'api_evenement_diviser', methods: ['PUT'])]
    #[OA\Tag(name: 'Opérations complexes événement')]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Identifiant de l\'événement à diviser', schema: new OA\Schema(type: 'integer'))]
    #[OA\RequestBody(
        description: 'Timestamp de la coupure de l\'évènement',
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'DateCoupure', type: 'integer', description: 'Timestamp précis de séparation')
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 200, description: 'L\'événement a été divisé, retour des nouvelles données')]
    #[IsGranted('UPDATE_EVENEMENT',  subject: 'evenement', message: 'Vous n\'avez pas la permission de modifier cet événement.')]
    public function divideEvent(Planningevenement $evenement, Request $request, LoggerInterface $logger, #[CurrentUser] ?Session $user): JsonResponse
    {
        $id = $evenement->getIdplanningevenement();
        $idPlanning = $request->headers->get('X-Planning-Id');

        if (!$idPlanning) {
            return $this->json([ 'message' => 'Id du planning manquant'], 400);
        }

        $data = $request->toArray();

        if ($data === []) {
            return $this->json(['message' => 'Données JSON invalides.'], 400);
        }

        // Normalisation des timestamps envoyés en millisecondes -> int
        if (isset($data['DateCoupure']) && is_numeric($data['DateCoupure'])) {
            $data['DateCoupure'] = (int) $data['DateCoupure'];
        }

        $result = $this->planningEvenementRepository->divideEvent($id, $data, $logger, $user->getIdpersonnel());

        $cacheKey = 'edit_rdv_' . $idPlanning . '_' . $id;
        $this->cache->delete($cacheKey);

        $this->notifier->notifyPlanningChange(
            $idPlanning,
            'APPOINTMENT_DIVISION_UPDATED',
            $user->getIdPersonnel(),
            [
                'originalEventId' => $id,
                'newEvent' => $result,
                'divisionDate' => $data['DateCoupure']
            ]
        );

        return $this->json(['data' => ['NouvelIdEvenement' => $result['IdPlanningEvenement']]], 200);
    }


    /**
     * @throws Exception
     */
    #[Route('/etat/{id}', name: 'api_evenements_etat_set', methods: ['PUT'], requirements: ['id' => '\d+'])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Id de l\'état')]
    #[OA\Response(response: 200, description: 'État mis à jour avec succès')]
    public function setPlanningEtat(string $id, Request $request): JsonResponse
    {
        $data = $request->toArray();

        $this->logger->debug('Appel de la mise à jour de l\'état du planning', ['payload' => $data]);

        if ($data === []) {
            return $this->json(['message' => 'Données JSON invalides.'], 400);
        }

        $result = $this->planningEvenementRepository->setPlanningEtat($id, $data);
        return $this->json(['data' => $result]);

    }

    /**
     * @throws Exception
     */
    #[Route('/etat/{type}', name: 'api_evenements_etat_add', methods: ['POST'])]
    #[OA\Parameter(name: 'type', in: 'path', description: 'Type de ressource', schema: new OA\Schema(type: 'string', enum: ['Chantier', 'Paie', 'Rubrique Perso']))]
    #[OA\Response(response: 200, description: 'État ajouté avec succès')]
    public function addPlanningEtat(Request $request, string $type): JsonResponse
    {
        $data = $request->toArray();

        $this->logger->debug('Appel de la mise à jour de l\'état du planning', ['payload' => $data]);

        if (!in_array($type, ['Chantier', 'Paie', 'Rubrique Perso'])) {
            return $this->json(['message' => 'Type de ressource invalide.'], 400);
        }

        if ($data === []) {
            return $this->json(['message' => 'Données JSON invalides.'], 400);
        }

        $result = $this->planningEvenementRepository->addPlanningEtat($data, $type);
        return $this->json(['data' => $result]);

    }



    /**
     * @throws \Throwable
     * @throws Exception
     * @throws InvalidArgumentException
     */
    #[Route('/repeat/{id}', name: 'api_evenement_repeat', methods: ['POST'])]
    #[OA\Tag(name: 'Opérations complexes événement')]
    #[OA\RequestBody(
        description: 'Paramètres logiques pour la répétition de l\'événement',
        required: true,
        content: new OA\JsonContent(type: 'object')
    )]
    #[OA\Response(response: 201, description: 'Répétition effectuée avec succès')]
    #[IsGranted('UPDATE_EVENEMENT',  subject: 'evenement', message: 'Vous n\'avez pas la permission de modifier cet événement.')]
    public function repeatEvent(Planningevenement $evenement, Request $request, LoggerInterface $logger, #[CurrentUser] ?Session $user): JsonResponse
    {
        $id = $evenement->getIdplanningevenement();
        $data = $request->toArray();
        $idRessource = (int)$data['IdPlanningRessource'] ?? null;
        if (!$idRessource) {
            return $this->json(['message' => 'Le champ IdPlanningRessource est obligatoire.'], 400);
        }

        // 3. On passe la ressource au Voter !
        $this->denyAccessUnlessGranted('REPEAT_EVENEMENT', $idRessource);


        $idPlanning = $request->headers->get('X-Planning-Id');

        if (!$idPlanning) {
            return $this->json(['message' => 'Id du planning manquant'], 400);
        }

        $data = $request->toArray();

        if (!isset($data['Date']) || !is_array($data['Date'])) {
            return $this->json(['message' => 'Tableau de dates manquant'], 400);
        }


        $result = $this->planningEvenementRepository->repeatEvent($data, $idPlanning, $user->getIdpersonnel());

        $cacheKey = 'edit_rdv_' . $idPlanning . '_' . $id;
        $this->cache->delete($cacheKey);

        $this->notifier->notifyPlanningChange(
            $idPlanning,
            'APPOINTMENT_REPEATED',
            $user->getIdPersonnel(),
            [
                'data' => $result,
                'originalEventId' => $id
            ]

        );

        return $this->json(['data' => $result], 201);

    }


    /**
     * @throws \DateMalformedStringException
     */
    #[Route('/transfer', name: 'api_evenement_transfer', methods: ['POST'])]
    #[OA\Tag(name: 'Opérations complexes événement')]
    #[OA\RequestBody(
        description: 'Paramètres logiques pour le transfert de l\'événement',
        required: true,
        content: new OA\JsonContent(type: 'object')
    )]
    #[OA\Response(response: 201, description: 'Transfert effectué avec succès')]
    #[IsGranted(EmployeeVoter::TRANSFER_PLANNING, message: 'Vous n\'avez pas la permission de récupérer les employées.')]
    public function transferEvent(Request $request, LoggerInterface $logger, #[CurrentUser] Session $user): JsonResponse
    {
        $data = $request->toArray();
        $sourceEmployeeId = $data['sourceEmployeeId'] ?? null;
        $targetEmployeeId = $data['targetEmployeeId'] ?? null;
        $startDate = $data['startDate'] ?? null;
        $endDate = $data['endDate'] ?? null;

        if (!$sourceEmployeeId || !$targetEmployeeId || !$startDate || !$endDate) {
            throw new BadRequestHttpException('Tous les paramètres sourceEmployeeId, targetEmployeeId, startDate et endDate sont obligatoires.');
        }

        $logger->debug('Appel de la procédure de transfert d\'événements', ['sourceEmployeeId' => $sourceEmployeeId, 'targetEmployeeId' => $targetEmployeeId, 'startDate' => $startDate, 'endDate' => $endDate]);

        $result = $this->planningEvenementRepository->transferEvent($sourceEmployeeId, $targetEmployeeId, $startDate, $endDate, $logger, $user->getIdpersonnel());

        return $this->json(['message' => 'Transfert effectué avec succès', 'data' => $result], 201);

    }

    /**
     * @throws InvalidArgumentException
     */
    #[Route('/{id}/unlock', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'Rendez-vous déverrouillé avec succès')]
    #[OA\Response(response: 500, description: 'Erreur lors du déverrouillage du rendez-vous')]
    public function unlockRdv(int $id, #[CurrentUser] Session $user, Request $request): JsonResponse
    {
        $idPlanning = $request->headers->get('X-Planning-Id');

        if (!$idPlanning) {
            return $this->json(['message' => 'Id du planning manquant'], 400);
        }

        $cacheKey = 'edit_rdv_' . $idPlanning . '_' . $id;

        $cacheItem = $this->cache->getItem($cacheKey);

        if ($cacheItem->isHit()) {
            // Le RDV est dans le cache Redis !
            $ownerId = $cacheItem->get();

            // (Si ownerId === currentUserId, c'est mon verrou, donc ce n'est pas locked pour moi)
            if ($ownerId !== $user->getIdPersonnel()) {
                return $this->json([
                    'isLocked' => true,
                    'message' => 'Ce rendez-vous est actuellement en cours d\'édition par un autre utilisateur.'
                ], 409);
            }
        }


        // La fonction delete() supprime instantanément la clé de Redis
        $this->cache->delete($cacheKey);

        $this->notifier->notifyPlanningChange(
            $idPlanning,
            'APPOINTMENT_UNLOCKED',
            $user->getIdPersonnel(),
            ['IdPlanningEvenement' => $id]
        );


        return $this->json([
            'isLocked' => false,
            'message' => 'Le rendez-vous a été déverrouillé avec succès.'
        ], 200);
    }


    /**
     * @throws InvalidArgumentException
     */
    #[Route('/{id}/lock-quick', methods: ['POST'])]
    #[IsGranted('EVENEMENT_LOCK', subject: 'evenement', message: 'Vous n\'avez pas la permission de lock cet événement.')]
    public function quickLock(Planningevenement $evenement, #[CurrentUser] Session $user, LoggerInterface $logger, Request $request): JsonResponse
    {
        $idPlanning = $request->headers->get('X-Planning-Id');

        if (!$idPlanning) {
            return $this->json(['message' => 'Id du planning manquant'], 400);
        }

        $id = $evenement->getIdplanningevenement();

        $cacheKey = 'edit_rdv_' . $idPlanning . '_' . $id;
        $currentUserId = $user->getIdPersonnel();


        $ownerId = $this->cache->get($cacheKey, function (ItemInterface $item) use ($currentUserId) {
            // Largement suffisant pour un Drag & Drop. S'il abandonne, ça se libère très vite.
            $item->expiresAfter(20);
            return $currentUserId;
        });


        if ($ownerId !== $currentUserId) {
            return $this->json(['message' => 'Ce rendez-vous est actuellement en cours d\'édition.'], 409);
        }

        $this->notifier->notifyPlanningChange(
            $idPlanning,
            'APPOINTMENT_LOCKED',
            $currentUserId,
            ['IdPlanningEvenement' => $id]
        );

        return $this->json([
            'isLocked' => true,
            'message' => 'Le rendez-vous a été verrouillé avec succès.'
        ], 200);
    }

}
