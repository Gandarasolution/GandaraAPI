<?php

namespace App\Service;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException;

class EvenementLockService
{
    private const KEY_PREFIX = 'edit_rdv_';
    private const DEFAULT_TTL = 120; // 2 minutes par défaut (show)

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly ClientContext $clientContext,
    ) {}

    private function getCacheKey(int|string $idPlanning, int $eventId): string
    {
        return sprintf('%s_%s%s_%d', $this->clientContext->getClient(), self::KEY_PREFIX, $idPlanning, $eventId);
    }

    /**
     * Tente de verrouiller un événement pour l'utilisateur courant.
     * Retourne true si le verrou est acquis (ou déjà détenu par l'utilisateur), false s'il est pris par quelqu'un d'autre.
     *
     * @throws InvalidArgumentException
     */
    public function acquireLock(int|string $idPlanning, int $eventId, int $userId, int $ttl = self::DEFAULT_TTL): bool
    {
        $cacheKey = $this->getCacheKey($idPlanning, $eventId);
        $cacheItem = $this->cache->getItem($cacheKey);

        if ($cacheItem->isHit()) {
            $ownerId = (int) $cacheItem->get();
            if ($ownerId !== $userId) {
                return false;
            }
        }

        $cacheItem->set($userId);
        $cacheItem->expiresAfter($ttl);
        $this->cache->save($cacheItem);

        return true;
    }

    /**
     * Vérifie si l'utilisateur courant a le droit de modifier l'événement.
     * Retourne false uniquement si quelqu'un d'autre détient actuellement le verrou.
     *
     * @throws InvalidArgumentException
     */
    public function isLockedByOther(int|string $idPlanning, int $eventId, int $userId): bool
    {
        $cacheItem = $this->cache->getItem($this->getCacheKey($idPlanning, $eventId));

        if (!$cacheItem->isHit()) {
            return false;
        }

        return (int) $cacheItem->get() !== $userId;
    }

    /**
     * Libère le verrou s'il appartient à l'utilisateur (ou de force si $force = true).
     * Retourne false si quelqu'un d'autre détient le verrou et $force = false.
     *
     * @throws InvalidArgumentException
     */
    public function releaseLock(int|string $idPlanning, int $eventId, int $userId, bool $force = false): bool
    {
        $cacheKey = $this->getCacheKey($idPlanning, $eventId);
        $cacheItem = $this->cache->getItem($cacheKey);

        if (!$cacheItem->isHit()) {
            return true;
        }

        if (!$force && (int) $cacheItem->get() !== $userId) {
            return false;
        }

        return $this->cache->deleteItem($cacheKey);
    }

    /**
     * Supprime le verrou sans vérification (après une mise à jour, division ou répétition validée).
     *
     * @throws InvalidArgumentException
     */
    public function forceRelease(int|string $idPlanning, int $eventId): bool
    {
        return $this->cache->deleteItem($this->getCacheKey($idPlanning, $eventId));
    }


    /**
     * Retourne un tableau associatif [eventId => ownerId] pour les événements actuellement verrouillés (1 seule requête Redis MGET).
     *
     * @param int[] $eventIds
     * @return array<int, int>
     * @throws InvalidArgumentException
     */
    public function getLockedEventIds(int|string $idPlanning, array $eventIds): array
    {
        if (empty($eventIds)) {
            return [];
        }

        $keysMap = [];
        foreach ($eventIds as $eventId) {
            $keysMap[$this->getCacheKey($idPlanning, (int) $eventId)] = (int) $eventId;
        }

        $items = $this->cache->getItems(array_keys($keysMap));
        $locks = [];

        foreach ($items as $key => $item) {
            if ($item->isHit()) {
                $eventId = $keysMap[$key];
                $locks[$eventId] = (int) $item->get();
            }
        }

        return $locks;
    }
}
