<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\CurrentUser;
use flight\Engine;

/**
 * Réserve le catalogue aux personnes connectées, personnel ou client.
 *
 * Un visiteur anonyme est renvoyé vers la connexion client : c'est la porte
 * d'entrée attendue pour quelqu'un qui veut voir les produits.
 */
class CatalogMiddleware
{
    /** @var Engine */
    private $app;

    /** @var CurrentUser */
    private $currentUser;

    public function __construct(Engine $app, CurrentUser $currentUser)
    {
        $this->app = $app;
        $this->currentUser = $currentUser;
    }

    /**
     * @param array<string,mixed> $params
     */
    public function before(array $params): void
    {
        if ($this->currentUser->isAuthenticated()) {
            return;
        }

        if ($this->currentUser->customerId() !== null) {
            return;
        }

        $this->app->redirect('/connexion');
    }
}
