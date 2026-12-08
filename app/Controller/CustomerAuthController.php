<?php

declare(strict_types=1);

namespace App\Controller;

use flight\Engine;
use flight\Session;
use flight\database\SimplePdo;

class CustomerAuthController
{
    private Engine $app;
    private SimplePdo $db;
    private Session $session;

    public function __construct(Engine $app, SimplePdo $db, Session $session)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
    }

    private function csrfToken(): string
    {
        $token = $this->session->get('csrf_token');

        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $this->session->set('csrf_token', $token);
        }

        return $token;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function checkCsrf(array $data): bool
    {
        $token = $this->session->get('csrf_token');

        return isset($data['csrf_token'])
            && is_string($token)
            && is_string($data['csrf_token'])
            && hash_equals($token, $data['csrf_token']);
    }

    public function registerForm(): void
    {
        $this->app->render('auth/register', [
            'csrf_token' => $this->csrfToken(),
            'error' => null,
        ]);
    }

    public function register(): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $username = trim((string) ($data['username'] ?? ''));
        $telephone = trim((string) ($data['telephone'] ?? ''));
        $password = (string) ($data['password'] ?? '');

        $error = null;

        if ($username === '' || $telephone === '' || $password === '') {
            $error = 'Tous les champs sont obligatoires.';
        } elseif (strlen($password) < 8) {
            $error = 'Le mot de passe doit contenir au moins 8 caractères.';
        } else {
            $existing = $this->db->fetchRow(
                'SELECT id FROM customers WHERE telephone = ? OR username = ?',
                [$telephone, $username]
            );

            if ($existing !== null) {
                $error = 'Ce nom d’utilisateur ou ce numéro de téléphone existe déjà.';
            }
        }

        if ($error !== null) {
            $this->app->render('auth/register', [
                'csrf_token' => $this->csrfToken(),
                'error' => $error,
            ]);
            return;
        }

        $this->db->runQuery(
            'INSERT INTO customers (username, telephone, password_hash) VALUES (?, ?, ?)',
            [$username, $telephone, password_hash($password, PASSWORD_DEFAULT)]
        );

        $customer = $this->db->fetchRow(
            'SELECT id, username FROM customers WHERE telephone = ?',
            [$telephone]
        );

        if ($customer === null) {
            $this->app->halt(500, 'Impossible de créer le compte.');
            return;
        }

        $customerData = $customer->getData();

        $customerId = $customerData['id'] ?? null;
        $customerUsername = $customerData['username'] ?? null;

        if ((!is_int($customerId) && !is_string($customerId)) || !is_string($customerUsername)) {
            $this->app->halt(500, 'Données du compte invalides.');
            return;
        }

        $this->session->regenerate(true);
        $this->session->set('customer_id', $customerId);
        $this->session->set('customer_username', $customerUsername);

        $this->app->redirect('/catalogue');
    }

    public function loginForm(): void
    {
        $this->app->render('auth/login', [
            'csrf_token' => $this->csrfToken(),
            'error' => null,
        ]);
    }

    public function login(): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $telephone = trim((string) ($data['telephone'] ?? ''));
        $password = (string) ($data['password'] ?? '');

        $customer = $this->db->fetchRow(
            'SELECT id, username, password_hash FROM customers WHERE telephone = ?',
            [$telephone]
        );

        $customerData = $customer !== null ? $customer->getData() : [];
        $hash = $customerData['password_hash'] ?? null;

        if (!is_string($hash) || !password_verify($password, $hash)) {
            $this->app->render('auth/login', [
                'csrf_token' => $this->csrfToken(),
                'error' => 'Numéro de téléphone ou mot de passe incorrect.',
            ]);
            return;
        }

        $customerId = $customerData['id'] ?? null;
        $customerUsername = $customerData['username'] ?? null;

        if ((!is_int($customerId) && !is_string($customerId)) || !is_string($customerUsername)) {
            $this->app->halt(500, 'Données du compte invalides.');
            return;
        }

        $this->session->regenerate(true);
        $this->session->set('customer_id', $customerId);
        $this->session->set('customer_username', $customerUsername);

        $this->app->redirect('/catalogue');
    }

    public function logout(): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $this->session->delete('customer_id');
        $this->session->delete('customer_username');
        $this->session->regenerate(true);

        $this->app->redirect('/connexion');
    }
}