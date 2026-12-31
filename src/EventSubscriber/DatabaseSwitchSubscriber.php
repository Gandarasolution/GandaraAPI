<?php

namespace App\EventSubscriber;

use App\Service\ClientContext;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

class DatabaseSwitchSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Connection $connection,
        private ClientContext $clientContext,
        private array $clientsConfig,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 100],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        // Ne pas bloquer les requêtes preflight CORS (OPTIONS)
        if ($request->isMethod('OPTIONS')) {
            return;
        }

        $origin = $request->headers->get('Origin') ?? $request->headers->get('Referer');

        if (!$origin) {
            return;
        }

        $host = parse_url($origin, PHP_URL_HOST);

        $config = $host ? ($this->clientsConfig[$host] ?? null) : null;

        if (!$config || !$config['url']) {
            throw new AccessDeniedHttpException(sprintf('Domaine "%s" non autorisé ou base de données introuvable.', $host ?? 'inconnu'));
        }

        $this->clientContext->setClient($config['client']);

        if ($this->connection->isConnected()) {
            $this->connection->close();
        }

        $dsnParser = new DsnParser([
            'sqlsrv' => 'pdo_sqlsrv',
            'mssql'  => 'pdo_sqlsrv',
        ]);
        $params = $dsnParser->parse($config['url']);

        // Cible explicitement Connection::class pour éviter les erreurs de Proxy
        $reflection = new \ReflectionProperty(Connection::class, 'params');
        $reflection->setAccessible(true);
        $reflection->setValue($this->connection, array_merge($this->connection->getParams(), $params));
    }
}
