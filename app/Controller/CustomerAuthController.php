<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\AuditLogger;
use flight\Engine;
use flight\Session;
use flight\database\SimplePdo;

class CustomerAuthController
{
    private Engine $app;
    private SimplePdo $db;
    private Session $session;
    private ?AuditLogger $auditLogger;

    public function __construct(
        Engine $app,
        SimplePdo $db,
        Session $session,
        ?AuditLogger $auditLogger = null
    ) {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
        $this->auditLogger = $auditLogger;
    }

    /**
     * Inscrit une tentative de connexion client échouée au journal.
     *
     * Le mot de passe saisi n'est jamais transmis au journal.
     *
     * @param array<string,mixed> $details
     */
    private function auditFailedLogin(?int $customerId, string $telephone, string $reason, array $details = []): void
    {
        if ($this->auditLogger === null) {
            return;
        }

        $actor = $customerId === null
            ? ['type' => AuditLogger::ACTOR_ANONYMOUS, 'id' => null, 'label' => null]
            : ['type' => AuditLogger::ACTOR_CUSTOMER, 'id' => $customerId, 'label' => null];

        $ip = $this->app->request()->ip;

        $this->auditLogger->log(
            AuditLogger::ACTION_LOGIN_FAILED,
            $actor,
            'customers',
            $customerId,
            array_merge([
                'portail' => 'client',
                'telephone' => $telephone,
                'raison' => $reason,
            ], $details),
            $ip === '' ? null : $ip
        );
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

    /*
     * INSCRIPTION
     */

    public function registerForm(): void
    {
        $this->app->render('auth/register', [
            'csrf_token' => $this->csrfToken(),
            'error' => null,
            'message' => null,
            'verification_token' => null,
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
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $password = (string) ($data['password'] ?? '');

        $error = null;

        if ($username === '' || $telephone === '' || $email === '' || $password === '') {
            $error = 'Tous les champs sont obligatoires.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Adresse e-mail invalide.';
        } elseif (strlen($password) < 8) {
            $error = 'Le mot de passe doit contenir au moins 8 caractères.';
        } else {
            $existing = $this->db->fetchRow(
                'SELECT id FROM customers WHERE telephone = ? OR username = ? OR email = ?',
                [$telephone, $username, $email]
            );

            if ($existing !== null) {
                $error = 'Ce nom d’utilisateur, ce numéro de téléphone ou cette adresse e-mail existe déjà.';
            }
        }

        if ($error !== null) {
            $this->app->render('auth/register', [
                'csrf_token' => $this->csrfToken(),
                'error' => $error,
                'message' => null,
                'verification_token' => null,
            ]);
            return;
        }

        $this->db->runQuery(
            'INSERT INTO customers (username, telephone, email, password_hash) VALUES (?, ?, ?, ?)',
            [$username, $telephone, $email, password_hash($password, PASSWORD_DEFAULT)]
        );

        $customer = $this->db->fetchRow(
            'SELECT id FROM customers WHERE telephone = ?',
            [$telephone]
        );

        if ($customer === null) {
            $this->app->halt(500, 'Impossible de créer le compte.');
            return;
        }

        $customerData = $customer->getData();
        $customerId = $customerData['id'] ?? null;

        if (!is_int($customerId) && !is_string($customerId)) {
            $this->app->halt(500, 'Identifiant du compte invalide.');
            return;
        }

        $verificationToken = $this->issueVerificationToken((int) $customerId);

        // Le client doit vérifier son adresse avant de se connecter
        $this->app->render('auth/register', [
            'csrf_token' => $this->csrfToken(),
            'error' => null,
            'message' => 'Compte créé ! Vérifiez votre adresse e-mail avec le lien ci-dessous.',
            'verification_token' => $verificationToken,
        ]);

        return;
    }

    /**
     * Émet un jeton de vérification pour un client, en remplaçant celui qui
     * serait encore en attente.
     *
     * Les nouvelles tentatives ne créent donc jamais de second jeton valide :
     * une seule ligne non vérifiée par client, le lien précédent cesse de
     * fonctionner dès qu'un nouveau est envoyé.
     */
    private function issueVerificationToken(int $customerId): string
    {
        $this->db->runQuery(
            'DELETE FROM customer_email_verifications
             WHERE customer_id = ? AND verified_at IS NULL',
            [$customerId]
        );

        $token = bin2hex(random_bytes(32));

        $this->db->runQuery(
            'INSERT INTO customer_email_verifications (customer_id, token_hash, expires_at)
             VALUES (?, ?, ?)',
            [$customerId, hash('sha256', $token), date('Y-m-d H:i:s', time() + 86400)]
        );

        return $token;
    }

    /**
     * Renvoi du lien de vérification.
     *
     * Réponse volontairement identique que l'adresse existe ou non : le
     * formulaire ne doit pas dire qui est inscrit. Un compte déjà vérifié ne
     * reçoit pas de nouveau lien.
     */
    public function resendVerification(): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $email = strtolower(trim((string) ($data['email'] ?? '')));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->app->render('auth/login', [
                'csrf_token' => $this->csrfToken(),
                'error' => 'Veuillez saisir une adresse e-mail valide.',
                'message' => null,
                'verification_token' => null,
            ]);
            return;
        }

        $customer = $this->db->fetchRow(
            'SELECT c.id
             FROM customers c
             WHERE c.email = ?
               AND NOT EXISTS (
                   SELECT 1 FROM customer_email_verifications v
                   WHERE v.customer_id = c.id AND v.verified_at IS NOT NULL
               )',
            [$email]
        );

        $token = null;

        if ($customer !== null) {
            $customerData = $customer->getData();
            $customerId = $customerData['id'] ?? null;

            if (is_int($customerId) || (is_string($customerId) && ctype_digit($customerId))) {
                $token = $this->issueVerificationToken((int) $customerId);
            }
        }

        $this->app->render('auth/login', [
            'csrf_token' => $this->csrfToken(),
            'error' => null,
            'message' => 'Si cette adresse attend une vérification, un nouveau lien a été créé.',
            'verification_token' => $token,
        ]);
    }

    /*
     * VÉRIFICATION DE L'EMAIL
     */

    public function verifyEmail(string $token): void
    {
        $verification = $this->db->fetchRow(
            'SELECT id, customer_id FROM customer_email_verifications
             WHERE token_hash = ? AND verified_at IS NULL AND expires_at > ?',
            [hash('sha256', $token), date('Y-m-d H:i:s')]
        );

        if ($verification === null) {
            $this->app->render('auth/login', [
                'csrf_token' => $this->csrfToken(),
                'error' => 'Ce lien de vérification est invalide ou expiré.',
                'message' => null,
                'verification_token' => null,
            ]);
            return;
        }

        $verificationData = $verification->getData();

        $this->db->runQuery(
            'UPDATE customer_email_verifications SET verified_at = ? WHERE id = ?',
            [date('Y-m-d H:i:s'), $verificationData['id']]
        );

        $this->app->render('auth/login', [
            'csrf_token' => $this->csrfToken(),
            'error' => null,
            'message' => 'Votre adresse e-mail a été vérifiée. Vous pouvez maintenant vous connecter.',
            'verification_token' => null,
        ]);
    }

    /*
     * CONNEXION
     */

    public function loginForm(): void
    {
        $this->app->render('auth/login', [
            'csrf_token' => $this->csrfToken(),
            'error' => null,
            'message' => null,
            'verification_token' => null,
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
            'SELECT c.id, c.username, c.password_hash,
                CASE
                    WHEN NOT EXISTS (
                        SELECT 1 FROM customer_email_verifications v
                        WHERE v.customer_id = c.id
                    ) THEN 1
                    WHEN EXISTS (
                        SELECT 1 FROM customer_email_verifications v
                        WHERE v.customer_id = c.id AND v.verified_at IS NOT NULL
                    ) THEN 1
                    ELSE 0
                END AS email_verified
             FROM customers c
             WHERE c.telephone = ?',
            [$telephone]
        );

        $customerData = $customer !== null ? $customer->getData() : [];
        $hash = $customerData['password_hash'] ?? null;

        if (!is_string($hash) || !password_verify($password, $hash)) {
            $failedId = isset($customerData['id']) ? (int) $customerData['id'] : null;

            $this->auditFailedLogin(
                $failedId,
                $telephone,
                $customer === null ? 'téléphone inconnu' : 'mot de passe invalide'
            );

            $this->app->render('auth/login', [
                'csrf_token' => $this->csrfToken(),
                'error' => 'Numéro de téléphone ou mot de passe incorrect.',
                'message' => null,
                'verification_token' => null,
            ]);
            return;
        }

        if ((int) ($customerData['email_verified'] ?? 0) !== 1) {
            $this->auditFailedLogin(
                isset($customerData['id']) ? (int) $customerData['id'] : null,
                $telephone,
                'adresse e-mail non vérifiée'
            );

            $this->app->render('auth/login', [
                'csrf_token' => $this->csrfToken(),
                'error' => 'Veuillez vérifier votre adresse e-mail avant de vous connecter.',
                'message' => null,
                'verification_token' => null,
                'show_resend' => true,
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

        $this->app->redirect('/user/products');
    }

    /*
     * MOT DE PASSE OUBLIÉ
     */

    public function forgotPasswordForm(): void
    {
        $this->app->render('auth/forgot-password', [
            'csrf_token' => $this->csrfToken(),
            'message' => null,
            'reset_token' => null,
        ]);
    }

    public function requestPasswordReset(): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $email = strtolower(trim((string) ($data['email'] ?? '')));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->app->render('auth/forgot-password', [
                'csrf_token' => $this->csrfToken(),
                'message' => 'Veuillez saisir une adresse e-mail valide.',
                'reset_token' => null,
            ]);
            return;
        }

        $customer = $this->db->fetchRow(
            'SELECT id FROM customers WHERE email = ?',
            [$email]
        );

        $resetToken = null;

        if ($customer !== null) {
            $customerData = $customer->getData();
            $customerId = $customerData['id'] ?? null;

            if (!is_int($customerId) && !is_string($customerId)) {
                $this->app->halt(500, 'Identifiant du client invalide.');
                return;
            }

            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $expiresAt = date('Y-m-d H:i:s', time() + 3600);

            // Une seule demande active par client : une nouvelle tentative
            // remplace la précédente au lieu de s'ajouter à elle.
            $this->db->runQuery(
                'DELETE FROM customer_password_resets WHERE customer_id = ? AND used_at IS NULL',
                [$customerId]
            );

            $this->db->runQuery(
                'INSERT INTO customer_password_resets (customer_id, token_hash, expires_at) VALUES (?, ?, ?)',
                [$customerId, $tokenHash, $expiresAt]
            );

            $resetToken = $token;
        }

        $this->app->render('auth/forgot-password', [
            'csrf_token' => $this->csrfToken(),
            'message' => 'Si cette adresse correspond à un compte, une demande de réinitialisation a été créée.',
            'reset_token' => $resetToken,
        ]);
    }

    /*
     * FORMULAIRE DE RÉINITIALISATION
     */

    public function resetPasswordForm(string $token): void
    {
        $this->app->render('auth/reset-password', [
            'csrf_token' => $this->csrfToken(),
            'token' => $token,
            'error' => null,
        ]);
    }

    /*
     * RÉINITIALISATION DU MOT DE PASSE
     */

    public function resetPassword(): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $token = (string) ($data['token'] ?? '');
        $password = (string) ($data['password'] ?? '');
        $passwordConfirmation = (string) ($data['password_confirmation'] ?? '');

        if (strlen($password) < 8) {
            $error = 'Le mot de passe doit contenir au moins 8 caractères.';
        } elseif ($password !== $passwordConfirmation) {
            $error = 'Les mots de passe ne correspondent pas.';
        } else {
            $reset = $this->db->fetchRow(
                'SELECT id, customer_id FROM customer_password_resets
                 WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?',
                [hash('sha256', $token), date('Y-m-d H:i:s')]
            );

            if ($reset === null) {
                $error = 'Ce lien est invalide ou expiré.';
            } else {
                $resetData = $reset->getData();

                $this->db->runQuery(
                    'UPDATE customers SET password_hash = ? WHERE id = ?',
                    [password_hash($password, PASSWORD_DEFAULT), $resetData['customer_id']]
                );

                $this->db->runQuery(
                    'UPDATE customer_password_resets SET used_at = ? WHERE id = ?',
                    [date('Y-m-d H:i:s'), $resetData['id']]
                );

                $this->app->redirect('/user/connexion');
                return;
            }
        }

        $this->app->render('auth/reset-password', [
            'csrf_token' => $this->csrfToken(),
            'token' => $token,
            'error' => $error,
        ]);
    }

    /*
     * DÉCONNEXION
     */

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

        $this->app->redirect('/user/connexion');
    }
}