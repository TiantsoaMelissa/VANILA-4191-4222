<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\CurrentUser;
use flight\Engine;
use flight\database\SimplePdo;
use flight\Session;

/**
 * Réserve l'espace du personnel (/admin) au personnel connecté.
 *
 * Aucun repli permissif : sans session de personnel la page n'existe pas.
 *   - visiteur non connecté  → redirection vers /admin/login
 *   - client connecté        → redirection vers /admin/login (espace différent)
 *   - compte désactivé       → session fermée puis redirection vers /admin/login
 *
 * Le contrôle d'accès plus fin (rôle) reste dans Permissions et AdminMiddleware.
 */
class AuthMiddleware
{
    /** @var Engine */
    private $app;

    /** @var CurrentUser */
    private $currentUser;

    /** @var SimplePdo|null */
    private $db;

    /** @var Session|null */
    private $session;

    public function __construct(
        Engine $app,
        CurrentUser $currentUser,
        ?SimplePdo $db = null,
        ?Session $session = null
    ) {
        $this->app = $app;
        $this->currentUser = $currentUser;
        $this->db = $db;
        $this->session = $session;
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

        // La désactivation prend effet tout de suite, même sur une session ouverte.
        if ($this->isDeactivated()) {
            $this->closeSession();
            $this->app->redirect('/admin/login');
        }
    }

    private function isDeactivated(): bool
    {
        if ($this->db === null) {
            return false;
        }

        $id = $this->currentUser->id();

        if ($id === null) {
            return false;
        }

        $row = $this->db->fetchRow(
            'SELECT is_active FROM users WHERE id = ?',
            [$id]
        );

        if ($row === null) {
            return false;
        }

        $data = $row->getData();

        if (!array_key_exists('is_active', $data)) {
            return false;
        }

        return (int) $data['is_active'] === 0;
    }

    private function closeSession(): void
    {
        if ($this->session === null) {
            return;
        }

        $this->session->delete('user_id');
        $this->session->delete('user_username');
        $this->session->delete('user_role');
        $this->session->regenerate(true);
    }
}
