<?php

namespace App\Security;

use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Psr\Cache\CacheItemPoolInterface;

class RedisRefreshTokenManager implements RefreshTokenManagerInterface
{
    public function __construct(
        private CacheItemPoolInterface $redisRefreshTokenPool
    ) {
    }

    public function create(): RefreshTokenInterface
    {
        return new RedisRefreshToken();
    }

    public function get(string $refreshToken): ?RefreshTokenInterface
    {
        $item = $this->redisRefreshTokenPool->getItem('rt_' . $refreshToken);
        if (!$item->isHit()) {
            return null;
        }

        /** @var RefreshTokenInterface $token */
        $token = $item->get();
        if (!$token->isValid()) {
            $this->delete($token);
            return null;
        }

        return $token;
    }

    public function getLastFromUsername(string $username): ?RefreshTokenInterface
    {
        $userItem = $this->redisRefreshTokenPool->getItem('rt_user_' . md5($username));
        return $userItem->isHit() ? $this->get((string) $userItem->get()) : null;
    }

    public function save(RefreshTokenInterface $refreshToken, bool $andFlush = true): void
    {
        $item = $this->redisRefreshTokenPool->getItem('rt_' . $refreshToken->getRefreshToken());
        $item->set($refreshToken);
        $item->expiresAt($refreshToken->getValid());
        $this->redisRefreshTokenPool->save($item);

        if ($refreshToken->getUsername()) {
            $userItem = $this->redisRefreshTokenPool->getItem('rt_user_' . md5($refreshToken->getUsername()));
            $userItem->set($refreshToken->getRefreshToken());
            $userItem->expiresAt($refreshToken->getValid());
            $this->redisRefreshTokenPool->save($userItem);
        }
    }

    public function delete(RefreshTokenInterface $refreshToken, bool $andFlush = true): int
    {
        $deleted = $this->redisRefreshTokenPool->deleteItem('rt_' . $refreshToken->getRefreshToken());

        if ($refreshToken->getUsername()) {
            $userKey = 'rt_user_' . md5($refreshToken->getUsername());
            $userItem = $this->redisRefreshTokenPool->getItem($userKey);

            if ($userItem->isHit() && $userItem->get() === $refreshToken->getRefreshToken()) {
                $this->redisRefreshTokenPool->deleteItem($userKey);
            }
        }

        return $deleted ? 1 : 0;
    }

    public function revokeAllInvalid(?\DateTimeInterface $datetime = null, bool $andFlush = true): array
    {
        return [];
    }

    public function revokeAllInvalidBatch(?\DateTimeInterface $datetime = null, ?int $batchSize = null, int $offset = 0, bool $andFlush = true): array
    {
        return [];
    }

    public function getClass(): string
    {
        return RedisRefreshToken::class;
    }
}
