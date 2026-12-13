<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\CurrentUser;
use flight\Engine;

/**
 * Réserve l'espace du personnel (/admin) au personnel connecté.
 *
 * Aucun repli permissif : sans session de personnel la page n'existe pas.
 *   - visiteur non connecté → redirection vers /admin/login
 *   - client connecté       → redirection vers /admin/login (espace différent)
 *
 * Le contrôle d'accès plus fin (rôle) reste dans Permissions et AdminMiddleware.
 */
class AuthMiddleware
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
        }
    }
}
