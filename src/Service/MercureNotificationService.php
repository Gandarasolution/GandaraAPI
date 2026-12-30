<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

class MercureNotificationService
{
    public function __construct(
        private readonly HubInterface $hub,
        private readonly LoggerInterface $logger,
        private readonly ClientContext $clientContext,
    ) {}

    /**
     * Retourne le topic spécifique au client courant.
     */
    private function getTopic(): string
    {
        return $this->clientContext->getClient();
    }

    public function notifyPlanningChange(int $idPlanning, string $action, int $updatedBy, array $data = []): void
    {
        $this->publish($this->getTopic(), [
            'action'    => $action,
            'updatedBy' => $updatedBy,
            'data'      => $data,
        ]);
    }

    public function notifyEmployeeLockStatus(
        int $employeeId,
        bool $isLocked,
        int $userId,
        ?string $userNom = null,
        ?int $timestamp = null
    ): void {
        $resolvedTimestamp = $timestamp ?? (int) round(microtime(true) * 1000);

        $this->publish($this->getTopic(), [
            'action'    => $isLocked ? 'EMPLOYEE_LOCKED' : 'EMPLOYEE_UNLOCKED',
            'updatedBy' => $userId,
            'data'      => [
                'employeeId' => $employeeId,
                'isLocked'   => [
                    'status'       => $isLocked,
                    'timestamp'    => $resolvedTimestamp,
                    'updatedById'  => $isLocked ? $userId : null,
                    'updatedByNom' => $isLocked ? $userNom : null,
                ],
            ],
        ]);
    }

    public function notifyEquipePersonnelUpdated(int $teamId, array $personnel, int $updatedBy): void
    {
        $this->publish($this->getTopic(), [
            'action'    => 'TEAM_PERSONNEL_UPDATED',
            'updatedBy' => $updatedBy,
            'data'      => [
                'teamId'    => $teamId,
                'personnel' => $personnel,
            ],
        ]);
    }

    public function notifyEmployeeTeamUpdated(int $employeeId, ?int $teamId, int $updatedBy): void
    {
        $this->publish($this->getTopic(), [
            'action'    => 'EMPLOYEE_TEAM_UPDATED',
            'updatedBy' => $updatedBy,
            'data'      => [
                'employeeId' => $employeeId,
                'idEquipe'   => $teamId,
            ],
        ]);
    }

    public function notifyTeamLockStatus(int $teamId, bool $isLocked, int $userId, ?string $userNom = null, ?int $timestamp = null): void
    {
        $resolvedTimestamp = $timestamp ?? (int) round(microtime(true) * 1000);

        $this->publish($this->getTopic(), [
            'action'    => $isLocked ? 'TEAM_LOCKED' : 'TEAM_UNLOCKED',
            'updatedBy' => $userId,
            'data'      => [
                'teamId'   => $teamId,
                'isLocked' => [
                    'status'       => $isLocked,
                    'timestamp'    => $resolvedTimestamp,
                    'updatedById'  => $isLocked ? $userId : null,
                    'updatedByNom' => $isLocked ? $userNom : null,
                ],
            ],
        ]);
    }

    public function notifyEmployeeDroitsUpdated(int $employeeId, array $droits, int $updatedBy): void
    {
        $this->publish($this->getTopic(), [
            'action'    => 'EMPLOYEE_DROITS_UPDATED',
            'updatedBy' => $updatedBy,
            'data'      => [
                'employeeId' => $employeeId,
                'droits'     => $droits,
            ],
        ]);
    }

    public function notifyTeamChange(string $action, int $updatedBy, array $data = []): void
    {
        $this->publish($this->getTopic(), [
            'action'    => $action,
            'updatedBy' => $updatedBy,
            'data'      => $data,
        ]);
    }

    private function publish(string $topic, array $payloadData): void
    {
        $payload = json_encode($payloadData);
        $update = new Update(
            $topic,
            $payload,
            true
        );

        try {
            $this->hub->publish($update);
        } catch (\Throwable $e) {
            $previous = $e->getPrevious();
            $responseBody = null;
            $statusCode = null;

            if ($previous instanceof HttpExceptionInterface) {
                $response = $previous->getResponse();
                $statusCode = $response->getStatusCode();
                $responseBody = $response->getContent(false);
            }

            $this->logger->error("Impossible d'envoyer la notif Mercure : " . $e->getMessage(), [
                'topic'         => $topic,
                'payload'       => $payload,
                'previous_msg'  => $previous?->getMessage(),
                'previous_type' => $previous ? get_class($previous) : null,
                'http_status'   => $statusCode,
                'response_body' => $responseBody,
                'trace'         => $e->getTraceAsString(),
            ]);
        }
    }
}
