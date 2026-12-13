<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\CurrentUser;
use flight\Engine;

/**
 * Réserve l'espace client (/user) aux clients connectés.
 *
 * Les deux espaces sont étanches : un membre du personnel n'entre pas dans
 * l'espace client avec sa session de personnel, il doit passer par la
 * connexion client. Un visiteur anonyme est renvoyé vers cette connexion.
 */
class CustomerMiddleware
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
        if ($this->currentUser->customerId() === null) {
            $this->app->redirect('/user/connexion');
        }
    }
}
