<?php

namespace App\Service;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException;

class PlanningVueLockService
{
    private const KEY_PREFIX = 'edit_config_';
    private const DEFAULT_TTL = 120;

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly ClientContext $clientContext,
    ) {}

    private function getCacheKey(int|string $idPlanning, int $vueId): string
    {
        return sprintf('%s_%s%s_%d', $this->clientContext->getClient(), self::KEY_PREFIX, $idPlanning, $vueId);
    }

    /**
     * Tente de verrouiller une vue pour l'utilisateur courant.
     * Retourne true si le verrou est acquis (ou déjà détenu par l'utilisateur), false sinon.
     *
     * @throws InvalidArgumentException
     */
    public function acquireLock(int|string $idPlanning, int $vueId, int $userId, int $ttl = self::DEFAULT_TTL): bool
    {
        $cacheKey = $this->getCacheKey($idPlanning, $vueId);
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
     * Retourne true si la vue est actuellement verrouillée par un autre utilisateur.
     *
     * @throws InvalidArgumentException
     */
    public function isLockedByOther(int|string $idPlanning, int $vueId, int $userId): bool
    {
        $cacheItem = $this->cache->getItem($this->getCacheKey($idPlanning, $vueId));

        if (!$cacheItem->isHit()) {
            return false;
        }

        return (int) $cacheItem->get() !== $userId;
    }

    /**
     * Retourne un tableau associatif [vueId => ownerId] en une seule requête Redis (MGET).
     *
     * @param int[] $vueIds
     * @return array<int, int>
     * @throws InvalidArgumentException
     */
    public function getLockedVueIds(int|string $idPlanning, array $vueIds): array
    {
        if (empty($vueIds)) {
            return [];
        }

        $keysMap = [];
        foreach ($vueIds as $vueId) {
            $keysMap[$this->getCacheKey($idPlanning, (int) $vueId)] = (int) $vueId;
        }

        $items = $this->cache->getItems(array_keys($keysMap));
        $locks = [];

        foreach ($items as $key => $item) {
            if ($item->isHit()) {
                $locks[$keysMap[$key]] = (int) $item->get();
            }
        }

        return $locks;
    }

    /**
     * Libère le verrou (optionnellement à appeler après un PUT /vue/{id}).
     *
     * @throws InvalidArgumentException
     */
    public function releaseLock(int|string $idPlanning, int $vueId): bool
    {
        return $this->cache->deleteItem($this->getCacheKey($idPlanning, $vueId));
    }
}
