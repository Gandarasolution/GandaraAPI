<?php

namespace App\Service;

class ClientContext
{
    private string $client = 'default';

    public function setClient(string $client): void
    {
        $this->client = $client;
    }

    public function getClient(): string
    {
        return $this->client;
    }
}
