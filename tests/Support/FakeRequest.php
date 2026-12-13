<?php

declare(strict_types=1);

namespace Tests\Support;

use flight\net\Request;
use flight\util\Collection;

/**
 * Construit une requête Flight minimale pour les tests unitaires,
 * sans passer par les superglobales ni par un serveur HTTP.
 */
final class FakeRequest
{
    /**
     * @param array<string,mixed> $data POST
     * @param array<string,mixed> $query GET
     *
     * L'URL reste vide : Request::init() réécrit sinon la collection `query`
     * à partir de $_GET, ce qui effacerait les paramètres fournis ici.
     */
    public static function make(
        string $method = 'GET',
        array $data = [],
        array $query = [],
        string $ip = '203.0.113.5',
        string $url = ''
    ): Request {
        return new Request([
            'url' => $url,
            'base' => '/',
            'method' => $method,
            'type' => '',
            'ip' => $ip,
            'data' => new Collection($data),
            'query' => new Collection($query),
        ]);
    }
}
