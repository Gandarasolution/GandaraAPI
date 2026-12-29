<?php

namespace App\Service;

use App\Entity\Session;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class UserAuthPayloadService
{
    public function __construct(
        private readonly Connection            $connection,
        private readonly UrlGeneratorInterface $router,
        private readonly ClientContext         $clientContext,
        #[Autowire(service: 'mercure.hub.default.jwt.factory')]
        private readonly TokenFactoryInterface $mercureTokenFactory,
    ) {}

    /**
     * Construit le payload commun à la connexion et à /me.
     *
     * @throws Exception
     */
    public function buildPayload(Session $user): array
    {
        $userId = $user->getIdpersonnel();

        $employeInfos = $this->connection->fetchAssociative(
            'EXEC ps_PlanningSessionInfoSelect @Id = :id',
            ['id' => $userId]
        );

        $baseUserImageUrl = $this->router->generate('api_serve_image_file_user', ['id' => 999999], UrlGeneratorInterface::ABSOLUTE_URL);
        $baseUserImageUrl = str_replace('999999', '', $baseUserImageUrl);

        $userData = [
            'IdPersonnel' => $userId,
            'Nom'         => $employeInfos ? $employeInfos['NomEmploye'] : null,
            'Prenom'      => $employeInfos ? $employeInfos['PrenomEmployee'] : null,
            'Image'       => ($employeInfos && (int) ($employeInfos['Trombinoscope'] ?? 0) === 1)
                ? $baseUserImageUrl . $userId
                : null,
        ];

        // 2. Droits
        $planningDroit = $this->connection->fetchAllAssociative(
            'EXEC ps_PlanningDroitSelect @IdPersonnel = :id',
            ['id' => $userId]
        );

        $droits = array_map(fn($droit) => [
            'idDroit'       => (int) $droit['IdDroit'],
            'idDroitNiveau' => (int) $droit['IdDroitNiveau'],
        ], $planningDroit);

        // 3. Plannings affectés + Image
        if ($userId === -1) {
            $planningAffectation = $this->connection->fetchAllAssociative(
                'SELECT IdPlanning, NomPlanning, IdPlanningImage FROM Planning'
            );
        } else {
            $planningAffectation = $this->connection->fetchAllAssociative('
                SELECT P.IdPlanning, P.NomPlanning, P.IdPlanningImage
                FROM Planning P
                INNER JOIN PlanningAffectation PA ON P.IdPlanning = PA.IdPlanning
                WHERE PA.IdPersonnel = :id
            ', ['id' => $userId]);
        }

        $planning = array_map(function ($row) {
            $imageUrl = null;
            if (!empty($row['IdPlanningImage'])) {
                $imageUrl = $this->router->generate('api_serve_image_file', [
                    'id' => $row['IdPlanningImage'],
                ], UrlGeneratorInterface::ABSOLUTE_URL);
            }

            return [
                'IdPlanning'    => $row['IdPlanning'],
                'NomPlanning'   => $row['NomPlanning'],
                'PlanningImage' => [
                    'id'    => $row['IdPlanningImage'],
                    'image' => $imageUrl,
                ],
            ];
        }, $planningAffectation);

        return [
            'user'     => $userData,
            'droits'   => $droits,
            'planning' => $planning,
        ];
    }

    /**
     * Crée le cookie Mercure limité au client courant.
     */
    public function createMercureCookie(Session $user): Cookie
    {
        $client = $this->clientContext->getClient();
        $mercureToken = $this->mercureTokenFactory->create([
            $client,
            sprintf('https://gandara.com/%s/user/%s', $client, $user->getUserIdentifier()),
        ]);

        return Cookie::create('mercureAuthorization')
            ->withValue($mercureToken)
            ->withHttpOnly(true)
            ->withSecure(true)
            ->withSameSite(Cookie::SAMESITE_NONE)
            ->withPath('/');
    }
}
