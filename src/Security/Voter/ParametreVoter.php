<?php

namespace App\Security\Voter;

use App\Entity\Session;
use App\Service\PlanningPermissionHelper;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

class ParametreVoter extends Voter
{
    public const EDIT = 'EDIT_PARAMETRE';

    /**
     * Correspondance entre l'identifiant du paramètre ($subject),
     * l'identifiant du droit SQL et le niveau requis.
     */
    private const DROITS_PAR_PARAMETRE = [
        'Planning.HeuresJournee' => [
            'idDroit' => 235,
            'niveau'  => 3,
        ],
        'Planning.AffichageWeekEnd' => null,
        'Planning.AffichageDemiJournée' => null,
        'Planning.PositionEtiquette' => null,
        'Planning.AffichageMultiEvenement' => null,

    ];

    public function __construct(
        private readonly PlanningPermissionHelper $permissionHelper,
        private readonly LoggerInterface $logger
    ) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::EDIT && is_string($subject) && $subject !== '';
    }

    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null
    ): bool {
        $user = $token->getUser();
        if (!$user instanceof Session) {
            return false;
        }

        if (!isset(self::DROITS_PAR_PARAMETRE[$subject])) {
            $this->logger->warning('ParametreVoter - Paramètre non configuré dans le Voter', [
                'idParametre' => $subject,
                'idPersonnel' => $user->getIdpersonnel(),
            ]);

            return false;
        }

        $configDroit = self::DROITS_PAR_PARAMETRE[$subject];
        $permissionDetails = $this->permissionHelper->getPermissionDetails(
            $user,
            $configDroit['idDroit'],
            $configDroit['niveau']
        );

        $this->logger->debug('ParametreVoter - Vérification du droit', [
            'attribute'    => $attribute,
            'idParametre'  => $subject,
            'idPersonnel'  => $user->getIdpersonnel(),
            'idDroit'      => $configDroit['idDroit'],
            'niveau'       => $permissionDetails['level'],
            'niveauRequis' => $configDroit['niveau'],
            'hasRight'     => $permissionDetails['hasRight'],
        ]);

        return $permissionDetails['hasRight'];
    }
}
