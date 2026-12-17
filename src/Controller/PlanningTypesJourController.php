<?php

namespace App\Controller;
use App\Entity\Session;
use App\Repository\EmployeeRepository;
use App\Repository\PlanningTypesJourRepository;
use App\Repository\SecurityRepository;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;


#[Route('/demo/planning/day-type')]
#[OA\Tag(name: 'Types de jour')]
class PlanningTypesJourController extends AbstractController
{

    public function __construct(
        private readonly PlanningTypesJourRepository $typesJourRepository,
        private readonly SecurityRepository $securityRepository,
        private readonly LoggerInterface $logger
    ){}


    #[Route('', name: 'api_types_day_list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'Liste des types de jour')]
    #[IsGranted('TYPES_JOUR_VIEW', message: 'Vous n\'avez pas la permission de récupérer les types de jour.')]
    public function list(Request $request, LoggerInterface $logger, #[CurrentUser] Session $user): JsonResponse
    {
        $logger->debug("Récupération de TOUS les types de jour (sans filtres/pagination)");

        $idPlanningVue = $request->query->get('idPlanningVue');

        $result = $this->typesJourRepository->getTypesJour($idPlanningVue);

        return $this->json(['data' => $result]);

    }


    #[Route('/{code}/delete-impact', name: 'api_types_day_delete_impact', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'Liste des types de jour')]
    #[IsGranted('TYPES_JOUR_DELETE', message: 'Vous n\'avez pas la permission de supprimer un type de jour.')]
    public function getDeleteImpact(string $code, Request $request, LoggerInterface $logger, #[CurrentUser] Session $user): JsonResponse
    {
        $logger->debug("Récupération du nombre de jour affecté d'un type de jour (Code: $code)");
        $result = $this->typesJourRepository->getDeleteImpact($code);

        if ($result === null){
            return $this->json([
                'checkRequired' => false
            ]);
        }

        return $this->json(['checkRequired' => true, 'message' => $result]);

    }

    #[IsGranted('TYPES_JOUR_CREATE', message: 'Vous n\'avez pas la permission d\'ajouter un type de jour.')]
    #[Route('', name: 'api_types_day_add', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'Ajout d\'un type de jour')]
    public function add(Request $request, LoggerInterface $logger, #[CurrentUser] Session $user): JsonResponse
    {

        $data = $request->toArray();


        if (!isset($data['Libelle']) ) {
            return $this->json([
                'message' => 'Les champs "libelle" requis pour ajouter un type de jour.'
            ], 400);
        }

        $logger->debug("Ajout d'un type de jour: {$data['Libelle']}");
        $result = $this->typesJourRepository->addTypeJour($data);

        return $this->json(['data' => $result]);

    }

    #[IsGranted('TYPES_JOUR_EDIT', message: 'Vous n\'avez pas la permission de réorganiser les types de jour.')]
    #[Route('/reorder', name: 'api_types_day_reorder', methods: ['PUT'])]
    #[OA\Response(response: 200, description: 'Réorganisation des types de jour')]
    public function reorder(Request $request, LoggerInterface $logger, #[CurrentUser] Session $user): JsonResponse
    {
        $orderedDayTypes = $request->toArray()['orderedDayTypes'] ?? [];

        $idPlanningVue = $request->query->get('idPlanningVue');

        if (empty($orderedDayTypes)) {
            throw new BadRequestHttpException('Le tableau "orderedDayTypes" est requis pour réorganiser les types de jour.');
        }

        if ($idPlanningVue === null) {
            throw new BadRequestHttpException('Le paramètre "idPlanningVue" est requis pour réorganiser les types de jour.');
        }

        if (!is_numeric($idPlanningVue)) {
            throw new BadRequestHttpException('Le paramètre "idPlanningVue" doit être un entier.');
        }

        if ($idPlanningVue < 1) {
            throw new BadRequestHttpException('Le paramètre "idPlanningVue" doit être un entier positif.');
        }


        $result = $this->typesJourRepository->reorderTypesJour($orderedDayTypes,$idPlanningVue);

        return $this->json(['data' => $result]);

    }



    #[IsGranted('TYPES_JOUR_EDIT', message: 'Vous n\'avez pas la permission de mettre à jour un type de jour.')]
    #[Route('/{code}', name: 'api_types_day_update', methods: ['PUT'])]
    #[OA\Response(response: 200, description: 'Mise à jour d\'un type de jour')]
    public function update(string $code, Request $request, LoggerInterface $logger, #[CurrentUser] Session $user): JsonResponse
    {
        $data = $request->toArray();



        if (!isset($data['Libelle']) || !isset($data['Code'])) {
            return $this->json([
                'message' => 'Les champs "libelle" et "code" sont requis pour mettre à jour un type de jour.'
            ], 400);
        }

        $result = $this->typesJourRepository->updateTypeJour($data);

        return $this->json(['data' => $result]);

    }



    #[IsGranted('TYPES_JOUR_DELETE', message: 'Vous n\'avez pas la permission de supprimer un type de jour.')]
    #[Route('/{code}', name: 'api_types_day_remove', methods: ['DELETE'])]
    #[OA\Response(response: 200, description: 'Suppression d\'un type de jour')]
    public function remove(string $code, LoggerInterface $logger, #[CurrentUser] Session $user, Request $request): JsonResponse
    {

        $data = $request->toArray();

        $logger->debug("Suppression d'un type de jour (Code: $code)");
        $result = $this->typesJourRepository->removeTypeJour($code, $data['numberDayCheck']);

        return $this->json(['data' => $result]);

    }




}
