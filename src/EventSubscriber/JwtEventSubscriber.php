<?php

namespace App\EventSubscriber;

use App\Entity\Session;
use App\Service\ClientContext;
use App\Service\UserAuthPayloadService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationSuccessEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTCreatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTDecodedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class JwtEventSubscriber implements EventSubscriberInterface
{

    public function __construct(
        private readonly ClientContext          $clientContext,
        private readonly UserAuthPayloadService $payloadService,
    )
    {
    }


    public static function getSubscribedEvents(): array
    {
        return [
            Events::JWT_CREATED            => 'onJwtCreated',
            Events::JWT_DECODED            => 'onJwtDecoded',
            Events::AUTHENTICATION_SUCCESS => 'onAuthenticationSuccess',
        ];
    }


    /**
     * 1. Grave le nom du client dans le payload signé du JWT à la connexion.
     */
    public function onJwtCreated(JWTCreatedEvent $event): void
    {
        $payload = $event->getData();
        $payload['client'] = $this->clientContext->getClient();
        $event->setData($payload);
    }

    /**
     * 2. Vérifie à chaque requête que le JWT appartient bien au client (domaine) courant.
     */
    public function onJwtDecoded(JWTDecodedEvent $event): void
    {
        $payload = $event->getPayload();
        $tokenClient = $payload['client'] ?? null;
        $currentClient = $this->clientContext->getClient();

        if (!$tokenClient || $tokenClient !== $currentClient) {
            $event->markAsInvalid();
        }
    }

    /**
     * @throws Exception
     */
    public function onAuthenticationSuccess(AuthenticationSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof Session) {
            return;
        }

        $data = array_merge($event->getData(), $this->payloadService->buildPayload($user));

        $event->getResponse()->headers->setCookie($this->payloadService->createMercureCookie($user));
        $event->setData($data);
    }
}
