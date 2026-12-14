<?php

namespace App\Controller;

use App\Repository\EmployeeRepository;
use App\Repository\PlanningRessourceRepository;
use App\Repository\SecurityRepository;
use App\Security\Voter\RessourceVoter;
use App\Service\MercureNotificationService;
use Doctrine\DBAL\Exception;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/demo/permissions')]
#[OA\Tag(name: 'Permissions')]
class PermissionController extends AbstractController
{

    public function __construct(
        private readonly SecurityRepository $securityRepository,
        private readonly LoggerInterface $logger
    )
    {
    }

    /**
     * @throws Exception
     */
    #[Route('/rubrique/{id}', name: 'app_permissions', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'Liste des permissions pour utilisateur')]
    public function getPermissionsRubrique(int $id): JsonResponse
    {
        $result = $this->securityRepository->getPermissionsRubrique($id);

        return $this->json(['data' => $result]);
    }

    /**
     * @throws \Throwable
     */
    #[Route('/rubrique-social/{id}', name: 'app_permissions_set_rubrique_social', methods: ['PUT'])]
    #[IsGranted(RessourceVoter::MANAGE_PERMISSIONS_RUBRIQUE_SOCIAL,  message: 'Vous n\'avez pas la permission de modifier les droits de la rubrique sociale.')]
    public function updatePermissionsRubriqueSociale(int $id, Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);

        $this->logger->debug('Payload reçue pour updatePermissions : ' . json_encode($data));
        // 1. Vérification que la payload est valide
        if (!isset($data) || !is_array($data) || empty($data)) {
            return $this->json([
                'message' => 'Aucune donnée de permission fournie.'
            ], 400);
        }

        $this->securityRepository->bulkUpdatePermissionsRubrique($data, $id);

        return $this->json([
            'message' => 'Permissions mises à jour avec succès.'
        ]);
    }


    /**
     * @throws \Throwable
     */
    #[Route('/rubrique-personnalisee/{id}', name: 'app_permissions_set_rubrique_personnalisee', methods: ['PUT'])]
    #[IsGranted(RessourceVoter::MANAGE_PERMISSIONS_RUBRIQUE_PERSONNALISEE,  message: 'Vous n\'avez pas la permission de modifier les droits de la rubrique personnalisée.')]
    public function updatePermissionsRubriquePersonnalisee(int $id, Request $request): JsonResponse
    {
        // On décode le JSON reçu depuis React
        $data = json_decode($request->getContent(), true);

        $this->logger->debug('Payload reçue pour updatePermissions : ' . json_encode($data));
        // 1. Vérification que la payload est valide
        if (!isset($data) || !is_array($data) || empty($data)) {
            return $this->json([
                'message' => 'Aucune donnée de permission fournie.'
            ], 400);
        }

        $this->securityRepository->bulkUpdatePermissionsRubrique($data, $id);

        return $this->json([
            'message' => 'Permissions mises à jour avec succès.'
        ]);
    }
}
