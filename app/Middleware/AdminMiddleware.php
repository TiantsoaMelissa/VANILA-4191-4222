<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\CurrentUser;
use flight\Engine;

/**
 * Réserve un groupe de routes aux administrateurs connectés.
 *
 * Aucun repli permissif : sans session de personnel, l'accès est refusé.
 *   - visiteur non connecté  → redirection vers /admin/login
 *   - connecté non admin     → 403
 */
class AdminMiddleware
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
        if (!$this->currentUser->isAuthenticated()) {
            $this->app->redirect('/admin/login');
            return;
        }

        if (!$this->currentUser->isAdmin()) {
            $this->app->halt(403, 'Cette page est réservée aux administrateurs.');
        }
    }
}
