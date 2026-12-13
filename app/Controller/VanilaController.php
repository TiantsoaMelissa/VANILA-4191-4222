<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Category;
use App\Utils\AuditLogger;
use App\Utils\Config;
use App\Utils\CurrentUser;
use App\Utils\DashboardAlerts;
use App\Utils\OrderStatus;
use App\Utils\Permissions;
use App\Utils\ProductPhoto;
use App\Utils\SmoothChart;
use App\Utils\UserPreferences;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\UploadedFile;
use flight\Session;
use flight\util\Collection;
use PDOException;
use RuntimeException;

class VanilaController
{
    /** @var Engine */
    private $app;

    /** @var SimplePdo|null */
    private $db;

    /** @var Session|null */
    private $session;

    /** @var CurrentUser */
    private $currentUser;

    /** @var AuditLogger|null */
    private $auditLogger;

    /** @var Config|null */
    private $config;

    /** @var DashboardAlerts|null */
    private $alerts;

    /** @var UserPreferences|null */
    private $preferences;

    public function __construct(
        Engine $app,
        ?SimplePdo $db = null,
        ?Session $session = null,
        ?CurrentUser $currentUser = null,
        ?AuditLogger $auditLogger = null,
        ?Config $config = null,
        ?DashboardAlerts $alerts = null,
        ?UserPreferences $preferences = null
    ) {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
        $this->currentUser = $currentUser ?? new CurrentUser($session);
        $this->auditLogger = $auditLogger;
        $this->config = $config;
        $this->alerts = $alerts;
        $this->preferences = $preferences ?? new UserPreferences($db);
    }

    /** Préférences d'affichage du personnel connecté, défauts compris. */
    private function preferences(): UserPreferences
    {
        return $this->preferences ?? new UserPreferences($this->db);
    }

    /*
     * JOURNAL DES ACTIONS SENSIBLES
     */

    /**
     * Enregistre une action sensible si le journal est disponible.
     *
     * @param array<string,mixed> $details Contexte non sensible
     * @param array{type:string,id:int|null,label:string|null}|null $actor
     */
    private function audit(
        string $action,
        ?string $targetType = null,
        ?int $targetId = null,
        array $details = [],
        ?array $actor = null
    ): void {
        if ($this->auditLogger === null) {
            return;
        }

        $this->auditLogger->log(
            $action,
            $actor ?? $this->currentUser->actor(),
            $targetType,
            $targetId,
            $details,
            $this->clientIp()
        );
    }

    /** Adresse IP de l'appelant, ou null hors contexte HTTP (tests, CLI). */
    private function clientIp(): ?string
    {
        try {
            $ip = $this->app->request()->ip;
        } catch (\Throwable $e) {
            return null;
        }

        return $ip === '' ? null : $ip;
    }

    /*
     * OUTILS
     */

    private function database(): SimplePdo
    {
        if ($this->db === null) {
            $this->app->halt(500, 'Connexion à la base de données indisponible.');
            throw new RuntimeException('Connexion à la base de données indisponible.');
        }

        return $this->db;
    }

    private function csrfToken(): string
    {
        if ($this->session === null) {
            return '';
        }

        $token = $this->session->get('csrf_token');

        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $this->session->set('csrf_token', $token);
        }

        return $token;
    }

    /**
     * @param array<string,mixed> $data
     */
    private function checkCsrf(array $data): bool
    {
        if ($this->session === null) {
            return false;
        }

        $token = $this->session->get('csrf_token');

        return isset($data['csrf_token'])
            && is_string($token)
            && is_string($data['csrf_token'])
            && hash_equals($token, $data['csrf_token']);
    }

    private function saveProductPhoto(?UploadedFile $file): ?string
    {
        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Erreur lors de l’envoi de la photo.');
        }

        if ($file->getSize() > 2 * 1024 * 1024) {
            throw new RuntimeException('La photo ne doit pas dépasser 2 Mo.');
        }

        $tempPath = $file->getTempName();

        if (!is_uploaded_file($tempPath)) {
            throw new RuntimeException('Fichier envoyé invalide.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($tempPath);
        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];

        if (!is_string($mimeType) || !isset($extensions[$mimeType])) {
            throw new RuntimeException('Format accepté : JPG, PNG ou WebP.');
        }

        if (@getimagesize($tempPath) === false) {
            throw new RuntimeException('Le fichier envoyé n’est pas une image valide.');
        }

        $directory = ProductPhoto::directory();

        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Impossible de créer le dossier des photos.');
        }

        $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];

        if (!move_uploaded_file($tempPath, $directory . '/' . $filename)) {
            throw new RuntimeException('Impossible d’enregistrer la photo.');
        }

        return $filename;
    }

    private function deleteProductPhoto(?string $filename): void
    {
        if (!ProductPhoto::isValidFilename($filename)) {
            return;
        }

        $path = ProductPhoto::directory() . '/' . $filename;

        if (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * @param array<string,mixed>|Collection $row
     * @return array<string,mixed>
     */
    private function getRowData($row): array
    {
        return is_array($row) ? $row : $row->getData();
    }

    /**
     * Historique des changements de statut d'une commande, du plus récent au
     * plus ancien.
     *
     * @return array<int,array<string,string>>
     */
    private function orderStatusHistory(int $orderId): array
    {
        $rows = $this->database()->fetchAll(
            'SELECT old_status, new_status, changed_by_type, changed_by_id,
                    changed_by_label, comment, created_at
             FROM order_status_history
             WHERE order_id = ?
             ORDER BY created_at DESC, id DESC',
            [$orderId]
        );

        $actorNames = [
            AuditLogger::ACTOR_USER => 'Personnel',
            AuditLogger::ACTOR_CUSTOMER => 'Client',
            AuditLogger::ACTOR_ANONYMOUS => 'Visiteur anonyme',
            AuditLogger::ACTOR_SYSTEM => 'Système',
        ];

        $history = [];

        foreach ($rows as $row) {
            $data = $this->getRowData($row);

            $actorType = (string) ($data['changed_by_type'] ?? AuditLogger::ACTOR_SYSTEM);
            $actorLabel = (string) ($data['changed_by_label'] ?? '');
            $actor = $actorNames[$actorType] ?? $actorType;

            if ($actorLabel !== '') {
                $actor .= ' · ' . $actorLabel;
            } elseif (isset($data['changed_by_id']) && $data['changed_by_id'] !== null) {
                $actor .= ' #' . (int) $data['changed_by_id'];
            }

            $oldStatus = (string) ($data['old_status'] ?? '');

            $history[] = [
                'old_status' => $oldStatus === '' ? '—' : OrderStatus::label($oldStatus),
                'new_status' => OrderStatus::label((string) ($data['new_status'] ?? '')),
                'actor' => $actor,
                'comment' => (string) ($data['comment'] ?? ''),
                'created_at' => $this->formatDateTime($data['created_at'] ?? null),
            ];
        }

        return $history;
    }

    /**
     * @param mixed $value
     */
    private function formatDateTime($value): string
    {
        if (!is_string($value) || $value === '') {
            return '';
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? '' : date('d/m/Y H:i', $timestamp);
    }

    /**
     * @param mixed $value
     */
    private function formatDate($value): string
    {
        if (!is_string($value) || $value === '') {
            return '';
        }

        $timestamp = strtotime($value);

        if ($timestamp === false) {
            return '';
        }

        return date('d/m/Y', $timestamp);
    }

    /*
     * AUTHENTIFICATION
     */

    /**
     * Connexion du personnel (GET affiche le formulaire, POST l'authentifie).
     *
     * Chaque échec est inscrit au journal des actions sensibles, sans jamais
     * enregistrer le mot de passe saisi.
     */
    public function login(): void
    {
        $request = $this->app->request();

        if (strtoupper((string) $request->method) !== 'POST') {
            $this->renderStaffLogin(null);
            return;
        }

        $data = $request->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $username = trim((string) ($data['username'] ?? ''));
        $password = (string) ($data['password'] ?? '');

        $user = null;

        if ($username !== '' && $password !== '' && $this->db !== null) {
            $user = $this->database()->fetchRow(
                'SELECT id, username, password_hash, role, is_active
                 FROM users
                 WHERE username = ? OR telephone = ?',
                [$username, $username]
            );
        }

        $userData = $user !== null ? $this->getRowData($user) : [];
        $hash = $userData['password_hash'] ?? null;

        if (!is_string($hash) || !password_verify($password, $hash)) {
            $userId = isset($userData['id']) ? (int) $userData['id'] : null;

            $this->audit(
                AuditLogger::ACTION_LOGIN_FAILED,
                'users',
                $userId,
                [
                    'portail' => 'personnel',
                    'identifiant' => $username,
                    'raison' => $user === null
                        ? 'identifiant inconnu'
                        : 'mot de passe invalide',
                ],
                $user === null
                    ? [
                        'type' => AuditLogger::ACTOR_ANONYMOUS,
                        'id' => null,
                        'label' => null,
                    ]
                    : [
                        'type' => AuditLogger::ACTOR_USER,
                        'id' => $userId,
                        'label' => isset($userData['username'])
                            ? (string) $userData['username']
                            : null,
                    ]
            );

            $this->renderStaffLogin('Identifiant ou mot de passe incorrect.');
            return;
        }

        // Un compte désactivé garde son mot de passe valide mais n'ouvre plus de session.
        if (array_key_exists('is_active', $userData) && (int) $userData['is_active'] === 0) {
            $this->audit(
                AuditLogger::ACTION_LOGIN_FAILED,
                'users',
                isset($userData['id']) ? (int) $userData['id'] : null,
                [
                    'portail' => 'personnel',
                    'identifiant' => $username,
                    'raison' => 'compte désactivé',
                ],
                [
                    'type' => AuditLogger::ACTOR_USER,
                    'id' => isset($userData['id']) ? (int) $userData['id'] : null,
                    'label' => isset($userData['username'])
                        ? (string) $userData['username']
                        : null,
                ]
            );

            $this->renderStaffLogin(
                'Ce compte est désactivé. Contactez un administrateur.'
            );
            return;
        }

        if ($this->session === null) {
            $this->app->halt(500, 'Session indisponible.');
            return;
        }

        $role = isset($userData['role']) ? strtoupper((string) $userData['role']) : '';

        if (!CurrentUser::isKnownRole($role)) {
            $role = CurrentUser::ROLE_UTILISATEUR;
        }

        $this->session->regenerate(true);
        $this->session->set('user_id', (int) ($userData['id'] ?? 0));
        $this->session->set('user_username', (string) ($userData['username'] ?? ''));
        $this->session->set('user_role', $role);

        $this->app->redirect('/admin/dashboard');
    }

    private function renderStaffLogin(?string $error): void
    {
        $this->app->render('auth/staff-login', [
            'title' => 'Connexion',
            'csrf_token' => $this->csrfToken(),
            'error' => $error,
        ]);
    }

    /**
     * Le personnel n'ouvre pas son compte lui-même : un administrateur le crée
     * (php runway user:create). La création de compte, c'est le portail client.
     */
    public function register(): void
    {
        $this->app->redirect('/user/inscription');
    }

    /** Le mot de passe oublié est géré par le portail client. */
    public function forgotPassword(): void
    {
        $this->app->redirect('/user/mot-de-passe-oublie');
    }

    public function logout(): void
    {
        if ($this->session !== null) {
            $this->session->delete('user_id');
            $this->session->delete('user_username');
            $this->session->delete('user_role');
            $this->session->regenerate(true);
        }

        $this->app->redirect('/admin/login');
    }

    /*
     * TABLEAU DE BORD
     */

    public function dashboard(): void
    {
        // Sans base de données, le tableau de bord garde sa démonstration.
        if ($this->db === null) {
            $chart = SmoothChart::build([4, 6, 5, 8, 7, 10, 9]);
            $chart['labels'] = ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'];

            $this->render('dashboard', 'Tableau de bord', [
                'stats' => [
                    ['label' => 'Clients', 'value' => '128', 'icon' => 'users'],
                    ['label' => 'Commandes', 'value' => '46', 'icon' => 'bag'],
                    ['label' => 'En attente', 'value' => '8', 'icon' => 'clock'],
                    ['label' => 'Chiffre d\'affaires', 'value' => '3 840 000 Ar', 'icon' => 'money'],
                ],
                'chart' => $chart,
                'alerts' => null,
                'recentOrders' => [],
                'demoData' => true,
            ]);
            return;
        }

        $alerts = $this->alerts ?? new DashboardAlerts($this->database(), $this->config);
        $showAlerts = $this->preferences()->showDashboardAlerts($this->currentUser->id());

        $totals = $alerts->totals();
        $weekly = $alerts->weeklyOrders();

        $chart = SmoothChart::build($weekly['values']);
        $chart['labels'] = $weekly['labels'];

        $this->render('dashboard', 'Tableau de bord', [
            'stats' => [
                [
                    'label' => 'Clients',
                    'value' => number_format((float) $totals['clients'], 0, ',', ' '),
                    'icon' => 'users',
                ],
                [
                    'label' => 'Commandes',
                    'value' => number_format((float) $totals['orders'], 0, ',', ' '),
                    'icon' => 'bag',
                ],
                [
                    'label' => 'En attente',
                    'value' => number_format((float) $totals['pending'], 0, ',', ' '),
                    'icon' => 'clock',
                ],
                [
                    'label' => 'Chiffre d\'affaires',
                    'value' => number_format((float) $totals['revenue'], 0, ',', ' ') . ' Ar',
                    'icon' => 'money',
                ],
            ],
            'chart' => $chart,
            'alerts' => $showAlerts ? [
                'low_stock' => $alerts->lowStockProducts(),
                'low_stock_count' => $alerts->lowStockCount(),
                'low_stock_threshold' => $alerts->lowStockThreshold(),
                'late_orders' => $alerts->lateOrders(),
                'late_order_count' => $alerts->lateOrderCount(),
                'late_order_grace_hours' => $alerts->lateOrderGraceHours(),
            ] : null,
            'recentOrders' => $alerts->recentOrders(),
            'demoData' => false,
        ]);
    }

    /*
     * CLIENTS : AFFICHAGE
     */

    public function clients(): void
    {
        $rows = $this->database()->fetchAll(
            'SELECT id, username, email, telephone, address, created_at
             FROM customers
             WHERE deleted_at IS NULL
             ORDER BY created_at DESC'
        );

        $clients = [];

        foreach ($rows as $row) {
            $data = $this->getRowData($row);

            $clients[] = [
                'id' => $data['id'] ?? 0,
                'name' => $data['username'] ?? '',
                'email' => $data['email'] ?? '',
                'phone' => $data['telephone'] ?? '',
                'address' => $data['address'] ?? '',
                'created' => $this->formatDate($data['created_at'] ?? null),
            ];
        }

        $this->render('clients/index', 'Clients', [
            'clients' => $clients,
            'demoData' => false,
            'csrf_token' => $this->csrfToken(),
        ]);
    }

    /*
     * CLIENTS : FORMULAIRE D'AJOUT
     */

    public function clientForm(): void
    {
        $this->render('clients/form', 'Ajouter un client', [
            'client' => null,
            'formAction' => '/admin/clients',
            'csrf_token' => $this->csrfToken(),
            'error' => null,
            'old' => [
                'name' => '',
                'phone' => '',
                'email' => '',
                'address' => '',
            ],
        ]);
    }

    /*
     * CLIENTS : AJOUT
     */

    public function createClient(): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $name = trim((string) ($data['name'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        $address = trim((string) ($data['address'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $passwordConfirm = (string) ($data['password_confirm'] ?? '');

        $error = null;

        if ($name === '' || $phone === '' || $password === '') {
            $error = 'Le nom, le téléphone et le mot de passe sont obligatoires.';
        } elseif (strlen($name) > 100) {
            $error = 'Le nom ne doit pas dépasser 100 caractères.';
        } elseif (strlen($password) < 8) {
            $error = 'Le mot de passe doit contenir au moins 8 caractères.';
        } elseif ($password !== $passwordConfirm) {
            $error = 'Les mots de passe ne correspondent pas.';
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Adresse e-mail invalide.';
        }

        if ($error === null) {
            $existing = $this->database()->fetchRow(
                'SELECT id, deleted_at FROM customers
                 WHERE telephone = ? OR username = ? OR (? <> \'\' AND email = ?)',
                [$phone, $name, $email, $email]
            );

            if ($existing !== null) {
                $existingData = $this->getRowData($existing);

                $error = ($existingData['deleted_at'] ?? null) !== null
                    ? 'Un client supprimé utilise déjà ce nom, ce téléphone ou cet e-mail. Restaurez-le depuis la corbeille.'
                    : 'Ce nom, ce téléphone ou cette adresse e-mail existe déjà.';
            }
        }

        if ($error !== null) {
            $this->render('clients/form', 'Ajouter un client', [
                'client' => null,
                'formAction' => '/admin/clients',
                'csrf_token' => $this->csrfToken(),
                'error' => $error,
                'old' => [
                    'name' => $name,
                    'phone' => $phone,
                    'email' => $email,
                    'address' => $address,
                ],
            ]);
            return;
        }

        try {
            $this->database()->runQuery(
                'INSERT INTO customers
                 (username, telephone, email, address, password_hash)
                 VALUES (?, ?, ?, ?, ?)',
                [
                    $name,
                    $phone,
                    $email !== '' ? $email : null,
                    $address !== '' ? $address : null,
                    password_hash($password, PASSWORD_DEFAULT),
                ]
            );

            $this->app->redirect('/admin/clients');
        } catch (PDOException $e) {
            $this->render('clients/form', 'Ajouter un client', [
                'client' => null,
                'formAction' => '/admin/clients',
                'csrf_token' => $this->csrfToken(),
                'error' => 'Une erreur est survenue lors de la création du client.',
                'old' => [
                    'name' => $name,
                    'phone' => $phone,
                    'email' => $email,
                    'address' => $address,
                ],
            ]);
        }
    }

    /*
     * CLIENTS : FORMULAIRE DE MODIFICATION
     */

    public function editClient(string $id): void
    {
        $id = (int) $id;

        $row = $this->database()->fetchRow(
            'SELECT id, username, telephone, email, address
             FROM customers
             WHERE id = ? AND deleted_at IS NULL',
            [$id]
        );

        if ($row === null) {
            $this->app->halt(404, 'Client introuvable.');
            return;
        }

        $data = $this->getRowData($row);

        $client = [
            'id' => $data['id'] ?? $id,
            'name' => $data['username'] ?? '',
            'phone' => $data['telephone'] ?? '',
            'email' => $data['email'] ?? '',
            'address' => $data['address'] ?? '',
        ];

        $this->render('clients/form', 'Modifier un client', [
            'client' => $client,
            'formAction' => '/admin/clients/' . $id,
            'csrf_token' => $this->csrfToken(),
            'error' => null,
            'old' => [],
        ]);
    }

    /*
     * CLIENTS : MODIFICATION
     */

    public function updateClient(string $id): void
    {
        $id = (int) $id;

        $row = $this->database()->fetchRow(
            'SELECT id, username, telephone, email, address
             FROM customers
             WHERE id = ?',
            [$id]
        );

        if ($row === null) {
            $this->app->halt(404, 'Client introuvable.');
            return;
        }

        $client = $this->getRowData($row);

        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $name = trim((string) ($data['name'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        $address = trim((string) ($data['address'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $passwordConfirm = (string) ($data['password_confirm'] ?? '');

        $error = null;

        if ($name === '' || $phone === '') {
            $error = 'Le nom et le téléphone sont obligatoires.';
        } elseif (strlen($name) > 100) {
            $error = 'Le nom ne doit pas dépasser 100 caractères.';
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Adresse e-mail invalide.';
        } elseif ($password !== '' && strlen($password) < 8) {
            $error = 'Le mot de passe doit contenir au moins 8 caractères.';
        } elseif ($password !== '' && $password !== $passwordConfirm) {
            $error = 'Les mots de passe ne correspondent pas.';
        }

        if ($error === null) {
            $existing = $this->database()->fetchRow(
                'SELECT id FROM customers
                 WHERE id <> ?
                 AND (telephone = ? OR username = ? OR (? <> \'\' AND email = ?))',
                [$id, $phone, $name, $email, $email]
            );

            if ($existing !== null) {
                $error = 'Ce nom, ce téléphone ou cette adresse e-mail est déjà utilisé.';
            }
        }

        if ($error !== null) {
            $this->render('clients/form', 'Modifier un client', [
                'client' => $client,
                'formAction' => '/admin/clients/' . $id,
                'csrf_token' => $this->csrfToken(),
                'error' => $error,
                'old' => [
                    'name' => $name,
                    'phone' => $phone,
                    'email' => $email,
                    'address' => $address,
                ],
            ]);
            return;
        }

        try {
            if ($password !== '') {
                $this->database()->runQuery(
                    'UPDATE customers
                     SET username = ?, telephone = ?, email = ?, address = ?, password_hash = ?
                     WHERE id = ?',
                    [
                        $name,
                        $phone,
                        $email !== '' ? $email : null,
                        $address !== '' ? $address : null,
                        password_hash($password, PASSWORD_DEFAULT),
                        $id,
                    ]
                );
            } else {
                $this->database()->runQuery(
                    'UPDATE customers
                     SET username = ?, telephone = ?, email = ?, address = ?
                     WHERE id = ?',
                    [
                        $name,
                        $phone,
                        $email !== '' ? $email : null,
                        $address !== '' ? $address : null,
                        $id,
                    ]
                );
            }

            $this->app->redirect('/admin/clients/' . $id);
        } catch (PDOException $e) {
            $this->render('clients/form', 'Modifier un client', [
                'client' => $client,
                'formAction' => '/admin/clients/' . $id,
                'csrf_token' => $this->csrfToken(),
                'error' => 'Une erreur est survenue lors de la modification.',
                'old' => [
                    'name' => $name,
                    'phone' => $phone,
                    'email' => $email,
                    'address' => $address,
                ],
            ]);
        }
    }

    /*
     * CLIENTS : DÉTAIL
     */

    public function clientDetail(string $id): void
    {
        $id = (int) $id;

        $row = $this->database()->fetchRow(
            'SELECT id, username, telephone, email, address, created_at
             FROM customers
             WHERE id = ? AND deleted_at IS NULL',
            [$id]
        );

        if ($row === null) {
            $this->app->halt(404, 'Client introuvable.');
            return;
        }

        $data = $this->getRowData($row);

        $client = [
            'id' => $data['id'] ?? $id,
            'name' => $data['username'] ?? '',
            'email' => $data['email'] ?? '',
            'phone' => $data['telephone'] ?? '',
            'address' => $data['address'] ?? '',
            'created' => $this->formatDate($data['created_at'] ?? null),
        ];

        $orderRows = $this->database()->fetchAll(
            'SELECT id, order_date, total_price, status
             FROM orders
             WHERE customer_id = ?
             ORDER BY order_date DESC',
            [$id]
        );

        $orders = [];

        foreach ($orderRows as $orderRow) {
            $order = $this->getRowData($orderRow);

            $orders[] = [
                'id' => $order['id'] ?? 0,
                'number' => 'VNL-' . str_pad(
                    (string) ($order['id'] ?? 0),
                    4,
                    '0',
                    STR_PAD_LEFT
                ),
                'date' => $this->formatDate($order['order_date'] ?? null),
                'total' => number_format(
                    (float) ($order['total_price'] ?? 0),
                    0,
                    ',',
                    ' '
                ) . ' Ar',
                'status' => $order['status'] ?? '',
            ];
        }

        $this->render('clients/show', 'Fiche client', [
            'client' => $client,
            'orders' => $orders,
            'csrf_token' => $this->csrfToken(),
            'demoData' => false,
        ]);
    }

    /*
     * CLIENTS : SUPPRESSION
     */

    public function deleteClient(string $id): void
    {
        $id = (int) $id;

        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $client = $this->database()->fetchRow(
            'SELECT id, username, telephone FROM customers WHERE id = ? AND deleted_at IS NULL',
            [$id]
        );

        if ($client === null) {
            $this->app->halt(404, 'Client introuvable.');
            return;
        }

        $clientData = $this->getRowData($client);

        // Suppression logique : les commandes du client restent en base et la
        // fiche peut être restaurée depuis la corbeille.
        $this->database()->runQuery(
            'UPDATE customers SET deleted_at = CURRENT_TIMESTAMP WHERE id = ?',
            [$id]
        );

        $this->audit(
            AuditLogger::ACTION_SOFT_DELETE,
            'customers',
            $id,
            [
                'entite' => 'client',
                'nom_utilisateur' => (string) ($clientData['username'] ?? ''),
                'telephone' => (string) ($clientData['telephone'] ?? ''),
            ]
        );

        $this->app->redirect('/admin/clients');
    }

    /*
     * PRODUITS
     */

    /**
     * @param array<string,mixed>|null $product
     * @param array<string,mixed> $old
     * @return array<string,mixed>
     */
    private function productFormData(
        ?array $product,
        string $formAction,
        ?string $error,
        array $old = []
    ): array {
        $rows = $this->database()->fetchAll(
            'SELECT id, name FROM categories WHERE deleted_at IS NULL ORDER BY name ASC'
        );

        $categories = [];

        foreach ($rows as $row) {
            $categories[] = $this->getRowData($row);
        }

        return [
            'product' => $product,
            'categories' => $categories,
            'formAction' => $formAction,
            'csrf_token' => $this->csrfToken(),
            'error' => $error,
            'old' => $old,
        ];
    }

    public function products(): void
{
    $query = $this->app->request()->query;

    $userId = $this->currentUser->id();
    $preferences = $this->preferences();

    $search = trim((string) ($query['search'] ?? ''));
    $categoryId = (int) ($query['category'] ?? 0);
    $availability = (string) ($query['availability'] ?? '');
    // Sans tri demandé, on applique celui choisi dans le profil.
    $sort = (string) ($query['sort'] ?? $preferences->productsSort($userId));

    $sql = 'FROM products p
            INNER JOIN categories c ON c.id = p.category_id
            WHERE p.deleted_at IS NULL';

    $params = [];

    if ($search !== '') {
        $sql .= ' AND (p.name LIKE ? OR c.name LIKE ?)';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }

    if ($categoryId > 0) {
        $sql .= ' AND p.category_id = ?';
        $params[] = $categoryId;
    }

    if ($availability === 'available') {
        $sql .= ' AND p.available = 1';
    } elseif ($availability === 'unavailable') {
        $sql .= ' AND p.available = 0';
    }

    $sortOptions = [
        'newest' => 'p.created_at DESC',
        'oldest' => 'p.created_at ASC',
        'name_asc' => 'p.name ASC',
        'name_desc' => 'p.name DESC',
        'price_asc' => 'p.price ASC',
        'price_desc' => 'p.price DESC',
    ];

    $orderBy = $sortOptions[$sort] ?? $sortOptions['newest'];

    // Compter le nombre total de produits correspondant aux filtres
$countRow = $this->database()->fetchRow(
    'SELECT COUNT(*) AS total ' . $sql,
    $params
);

$totalProducts = 0;

if ($countRow !== null) {
    $countData = $this->getRowData($countRow);
    $totalProducts = (int) ($countData['total'] ?? 0);
}

    // Calculer la pagination
    $productsPerPage = $preferences->productsPerPage($userId);
    $totalPages = max(1, (int) ceil($totalProducts / $productsPerPage));

    $currentPage = max(1, (int) ($query['page'] ?? 1));
    $currentPage = min($currentPage, $totalPages);

    $offset = ($currentPage - 1) * $productsPerPage;

    // Récupérer uniquement les produits de la page actuelle
    $rows = $this->database()->fetchAll(
        'SELECT p.id, p.name, p.price, p.available, p.photo, c.name AS category '
        . $sql
        . ' ORDER BY ' . $orderBy . ' LIMIT ' . $productsPerPage . ' OFFSET ' . $offset,
        $params
    );

    $products = [];

    foreach ($rows as $row) {
        $data = $this->getRowData($row);

        $products[] = [
            'id' => $data['id'] ?? 0,
            'name' => $data['name'] ?? '',
            'category' => $data['category'] ?? '',
            'price' => number_format((float) ($data['price'] ?? 0), 0, ',', ' ') . ' Ar',
            'available' => (bool) ($data['available'] ?? false),
            'photo' => !empty($data['photo']),
        ];
    }

    $categoryRows = $this->database()->fetchAll(
        'SELECT id, name FROM categories WHERE deleted_at IS NULL ORDER BY name ASC'
    );

    $categories = [];

    foreach ($categoryRows as $row) {
        $categories[] = $this->getRowData($row);
    }

    $this->render('products/index', 'Produits', [
        'products' => $products,
        'categories' => $categories,
        'filters' => [
            'search' => $search,
            'category' => $categoryId,
            'availability' => $availability,
            'sort' => $sort,
        ],
        'pagination' => [
            'currentPage' => $currentPage,
            'totalPages' => $totalPages,
            'totalProducts' => $totalProducts,
        ],
        'demoData' => false,
        'csrf_token' => $this->csrfToken(),
    ]);
}
    public function productPhoto(string $id): void
    {
        $photo = (new ProductPhoto($this->database()))->read((int) $id);

        if ($photo === null) {
            $this->app->halt(404, 'Photo introuvable.');
            return;
        }

        $response = $this->app->response();
        $response->header('Content-Type', $photo['mime']);
        $response->header('X-Content-Type-Options', 'nosniff');
        $response->header('Cache-Control', 'private, max-age=3600');
        $response->write($photo['content']);
    }

    public function productDetail(string $id): void
    {
        $id = (int) $id;

        $row = $this->database()->fetchRow(
            'SELECT p.id, p.name, p.description, p.price, p.quantity,
                    p.available, p.photo, p.created_at, c.name AS category
             FROM products p
             INNER JOIN categories c ON c.id = p.category_id
             WHERE p.id = ? AND p.deleted_at IS NULL',
            [$id]
        );

        if ($row === null) {
            $this->app->halt(404, 'Produit introuvable.');
            return;
        }

        $data = $this->getRowData($row);

        $product = [
            'id' => $data['id'] ?? $id,
            'name' => $data['name'] ?? '',
            'category' => $data['category'] ?? '',
            'description' => $data['description'] ?? '',
            'price' => number_format((float) ($data['price'] ?? 0), 0, ',', ' ') . ' Ar',
            'quantity' => $data['quantity'] ?? 0,
            'available' => (bool) ($data['available'] ?? false),
            'photo' => !empty($data['photo']),
        ];

        $this->render('products/show', 'Détail du produit', [
            'product' => $product,
            'csrf_token' => $this->csrfToken(),
            'demoData' => false,
        ]);
    }

    public function productForm(): void
    {
        $this->render(
            'products/form',
            'Ajouter un produit',
            $this->productFormData(
                null,
                '/admin/products',
                null,
                [
                    'name' => '',
                    'category_id' => '',
                    'description' => '',
                    'price' => '',
                    'quantity' => '0',
                    'available' => '1',
                ]
            )
        );
    }

    public function createProduct(): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $name = trim((string) ($data['name'] ?? ''));
        $categoryId = filter_var($data['category_id'] ?? null, FILTER_VALIDATE_INT);
        $description = trim((string) ($data['description'] ?? ''));
        $price = filter_var($data['price'] ?? null, FILTER_VALIDATE_INT);
        $quantity = filter_var($data['quantity'] ?? '0', FILTER_VALIDATE_INT);
        $available = filter_var($data['available'] ?? null, FILTER_VALIDATE_INT);

        $old = [
            'name' => $name,
            'category_id' => $data['category_id'] ?? '',
            'description' => $description,
            'price' => $data['price'] ?? '',
            'quantity' => $data['quantity'] ?? '0',
            'available' => $data['available'] ?? '1',
        ];

        $error = null;

        if ($name === '' || strlen($name) > 150) {
            $error = 'Le nom est obligatoire et ne doit pas dépasser 150 caractères.';
        } elseif ($categoryId === false || $categoryId <= 0) {
            $error = 'Veuillez sélectionner une catégorie valide.';
        } elseif ($price === false || $price < 0) {
            $error = 'Le prix doit être un nombre entier positif ou nul.';
        } elseif ($quantity === false || $quantity < 0) {
            $error = 'La quantité doit être un nombre entier positif ou nul.';
        } elseif (!in_array($available, [0, 1], true)) {
            $error = 'Disponibilité invalide.';
        } else {
            $category = $this->database()->fetchRow(
                'SELECT id FROM categories WHERE id = ? AND deleted_at IS NULL',
                [$categoryId]
            );

            if ($category === null) {
                $error = 'La catégorie sélectionnée n’existe pas.';
            }
        }

        if ($error !== null) {
            $this->render(
                'products/form',
                'Ajouter un produit',
                $this->productFormData(null, '/admin/products', $error, $old)
            );
            return;
        }

        try {
            $files = $this->app->request()->getUploadedFiles();
            $uploadedFile = $files['photo'] ?? null;

            if ($uploadedFile !== null && !$uploadedFile instanceof UploadedFile) {
                throw new RuntimeException('Fichier envoyé invalide.');
            }

            $photo = $this->saveProductPhoto($uploadedFile);

            $this->database()->runQuery(
                'INSERT INTO products
                 (category_id, name, description, price, quantity, available, photo)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    $categoryId,
                    $name,
                    $description !== '' ? $description : null,
                    $price,
                    $quantity,
                    $available,
                    $photo,
                ]
            );

            $this->app->redirect('/admin/products');
        } catch (RuntimeException $e) {
            $this->render(
                'products/form',
                'Ajouter un produit',
                $this->productFormData(null, '/admin/products', $e->getMessage(), $old)
            );
        }
    }

    public function editProduct(string $id): void
    {
        $id = (int) $id;

        $row = $this->database()->fetchRow(
            'SELECT id, category_id, name, description, price, quantity, available, photo
             FROM products
             WHERE id = ? AND deleted_at IS NULL',
            [$id]
        );

        if ($row === null) {
            $this->app->halt(404, 'Produit introuvable.');
            return;
        }

        $product = $this->getRowData($row);

        $this->render(
            'products/form',
            'Modifier un produit',
            $this->productFormData($product, '/admin/products/' . $id, null)
        );
    }

    public function updateProduct(string $id): void
    {
        $id = (int) $id;

        $row = $this->database()->fetchRow(
            'SELECT id, category_id, name, description, price, quantity, available, photo
             FROM products
             WHERE id = ? AND deleted_at IS NULL',
            [$id]
        );

        if ($row === null) {
            $this->app->halt(404, 'Produit introuvable.');
            return;
        }

        $product = $this->getRowData($row);
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $name = trim((string) ($data['name'] ?? ''));
        $categoryId = filter_var($data['category_id'] ?? null, FILTER_VALIDATE_INT);
        $description = trim((string) ($data['description'] ?? ''));
        $price = filter_var($data['price'] ?? null, FILTER_VALIDATE_INT);
        $quantity = filter_var($data['quantity'] ?? '0', FILTER_VALIDATE_INT);
        $available = filter_var($data['available'] ?? null, FILTER_VALIDATE_INT);

        $old = [
            'name' => $name,
            'category_id' => $data['category_id'] ?? '',
            'description' => $description,
            'price' => $data['price'] ?? '',
            'quantity' => $data['quantity'] ?? '0',
            'available' => $data['available'] ?? '1',
        ];

        $error = null;

        if ($name === '' || strlen($name) > 150) {
            $error = 'Le nom est obligatoire et ne doit pas dépasser 150 caractères.';
        } elseif ($categoryId === false || $categoryId <= 0) {
            $error = 'Veuillez sélectionner une catégorie valide.';
        } elseif ($price === false || $price < 0) {
            $error = 'Le prix doit être un nombre entier positif ou nul.';
        } elseif ($quantity === false || $quantity < 0) {
            $error = 'La quantité doit être un nombre entier positif ou nul.';
        } elseif (!in_array($available, [0, 1], true)) {
            $error = 'Disponibilité invalide.';
        } else {
            $category = $this->database()->fetchRow(
                'SELECT id FROM categories WHERE id = ? AND deleted_at IS NULL',
                [$categoryId]
            );

            if ($category === null) {
                $error = 'La catégorie sélectionnée n’existe pas.';
            }
        }

        if ($error !== null) {
            $this->render(
                'products/form',
                'Modifier un produit',
                $this->productFormData($product, '/admin/products/' . $id, $error, $old)
            );
            return;
        }

        $newPhoto = null;

        try {
            $files = $this->app->request()->getUploadedFiles();
            $uploadedFile = $files['photo'] ?? null;

            if ($uploadedFile !== null && !$uploadedFile instanceof UploadedFile) {
                throw new RuntimeException('Fichier envoyé invalide.');
            }

            $newPhoto = $this->saveProductPhoto($uploadedFile);
            $photo = $newPhoto ?? (is_string($product['photo'] ?? null) ? $product['photo'] : null);

            $this->database()->runQuery(
                'UPDATE products
                 SET category_id = ?, name = ?, description = ?, price = ?,
                     quantity = ?, available = ?, photo = ?
                 WHERE id = ? AND deleted_at IS NULL',
                [
                    $categoryId,
                    $name,
                    $description !== '' ? $description : null,
                    $price,
                    $quantity,
                    $available,
                    $photo,
                    $id,
                ]
            );

            if ($newPhoto !== null) {
                $oldPhoto = $product['photo'] ?? null;
                if (is_string($oldPhoto) && $oldPhoto !== $newPhoto) {
                    $this->deleteProductPhoto($oldPhoto);
                }
            }

            $this->app->redirect('/admin/products/' . $id);
        } catch (RuntimeException $e) {
            if ($newPhoto !== null) {
                $this->deleteProductPhoto($newPhoto);
            }

            $this->render(
                'products/form',
                'Modifier un produit',
                $this->productFormData($product, '/admin/products/' . $id, $e->getMessage(), $old)
            );
        }
    }

    public function deleteProduct(string $id): void
    {
        $id = (int) $id;
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $product = $this->database()->fetchRow(
            'SELECT id, name FROM products WHERE id = ? AND deleted_at IS NULL',
            [$id]
        );

        if ($product === null) {
            $this->app->halt(404, 'Produit introuvable.');
            return;
        }

        $productData = $this->getRowData($product);

        $this->database()->runQuery(
            'UPDATE products SET deleted_at = CURRENT_TIMESTAMP WHERE id = ?',
            [$id]
        );

        $this->audit(
            AuditLogger::ACTION_SOFT_DELETE,
            'products',
            $id,
            [
                'entite' => 'produit',
                'nom' => (string) ($productData['name'] ?? ''),
            ]
        );

        $this->app->redirect('/admin/products');
    }

    /*
     * CATÉGORIES
     */

    public function categories(): void
    {
        $categories = [];

        if ($this->db !== null) {
            $category = new Category($this->database());
            $categories = $category->orderByColumn('name', 'ASC')->findAll();
        }

        $this->render('categories/index', 'Catégories', [
            'categories' => $categories,
            'csrf_token' => $this->csrfToken(),
            'demoData' => false,
        ]);
    }

    public function categoryForm(): void
    {
        $this->render('categories/form', 'Ajouter une catégorie', [
            'category' => null,
            'formAction' => '/admin/categories',
            'error' => null,
            'old' => [
                'name' => '',
                'description' => '',
            ],
        ]);
    }

    public function createCategory(): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $name = trim((string) ($data['name'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));

        if ($name === '' || strlen($name) > 100) {
            $this->render('categories/form', 'Ajouter une catégorie', [
                'category' => null,
                'formAction' => '/admin/categories',
                'error' => 'Le nom est obligatoire et ne doit pas dépasser 100 caractères.',
                'old' => [
                    'name' => $name,
                    'description' => $description,
                ],
            ]);
            return;
        }

        $existing = $this->database()->fetchRow(
            'SELECT id, deleted_at FROM categories WHERE name = ?',
            [$name]
        );

        if ($existing !== null) {
            $existingData = $this->getRowData($existing);

            $this->render('categories/form', 'Ajouter une catégorie', [
                'category' => null,
                'formAction' => '/admin/categories',
                'error' => ($existingData['deleted_at'] ?? null) !== null
                    ? 'Une catégorie supprimée porte déjà ce nom. Restaurez-la depuis la corbeille.'
                    : 'Cette catégorie existe déjà.',
                'old' => [
                    'name' => $name,
                    'description' => $description,
                ],
            ]);
            return;
        }

        try {
            $this->database()->runQuery(
                'INSERT INTO categories (name, description) VALUES (?, ?)',
                [$name, $description]
            );

            $this->app->redirect('/admin/categories');
        } catch (PDOException $e) {
            $this->render('categories/form', 'Ajouter une catégorie', [
                'category' => null,
                'formAction' => '/admin/categories',
                'error' => 'Cette catégorie existe déjà ou une erreur est survenue.',
                'old' => [
                    'name' => $name,
                    'description' => $description,
                ],
            ]);
        }
    }

    public function editCategory(string $id): void
    {
        $id = (int) $id;

        $category = $this->database()->fetchRow(
            'SELECT id, name, description FROM categories WHERE id = ? AND deleted_at IS NULL',
            [$id]
        );

        if ($category === null) {
            $this->app->halt(404, 'Catégorie introuvable.');
            return;
        }

        $this->render('categories/form', 'Modifier une catégorie', [
            'category' => $category,
            'formAction' => '/admin/categories/' . $id,
            'error' => null,
            'old' => [],
        ]);
    }

    public function updateCategory(string $id): void
    {
        $id = (int) $id;

        $category = $this->database()->fetchRow(
            'SELECT id, name, description FROM categories WHERE id = ? AND deleted_at IS NULL',
            [$id]
        );

        if ($category === null) {
            $this->app->halt(404, 'Catégorie introuvable.');
            return;
        }

        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $name = trim((string) ($data['name'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));

        if ($name === '' || strlen($name) > 100) {
            $this->render('categories/form', 'Modifier une catégorie', [
                'category' => $category,
                'formAction' => '/admin/categories/' . $id,
                'error' => 'Le nom est obligatoire et ne doit pas dépasser 100 caractères.',
                'old' => [
                    'name' => $name,
                    'description' => $description,
                ],
            ]);
            return;
        }

        try {
            $this->database()->runQuery(
                'UPDATE categories SET name = ?, description = ? WHERE id = ?',
                [$name, $description, $id]
            );

            $this->app->redirect('/admin/categories');
        } catch (PDOException $e) {
            $this->render('categories/form', 'Modifier une catégorie', [
                'category' => $category,
                'formAction' => '/admin/categories/' . $id,
                'error' => 'Ce nom existe déjà ou une erreur est survenue.',
                'old' => [
                    'name' => $name,
                    'description' => $description,
                ],
            ]);
        }
    }

    public function deleteCategory(string $id): void
    {
        $id = (int) $id;

        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $category = $this->database()->fetchRow(
            'SELECT id, name FROM categories WHERE id = ? AND deleted_at IS NULL',
            [$id]
        );

        if ($category === null) {
            $this->app->halt(404, 'Catégorie introuvable.');
            return;
        }

        $categoryData = $this->getRowData($category);

        // Suppression logique en cascade : les produits de la catégorie partent
        // à la corbeille avec le même horodatage, ce qui permet de savoir
        // lesquels restaurer avec elle (voir TrashController::restoreCategory).
        $deletedAt = date('Y-m-d H:i:s');

        $this->database()->runQuery(
            'UPDATE products SET deleted_at = ? WHERE category_id = ? AND deleted_at IS NULL',
            [$deletedAt, $id]
        );

        $this->database()->runQuery(
            'UPDATE categories SET deleted_at = ? WHERE id = ?',
            [$deletedAt, $id]
        );

        $this->audit(
            AuditLogger::ACTION_SOFT_DELETE,
            'categories',
            $id,
            [
                'entite' => 'categorie',
                'nom' => (string) ($categoryData['name'] ?? ''),
                'produits_lies' => 'envoyés à la corbeille avec la catégorie',
            ]
        );

        $this->app->redirect('/admin/categories');
    }

    /*
     * COMMANDES
     */
/*
 * COMMANDES
 */

public function orders(): void
{
    $rows = $this->database()->fetchAll(
        "SELECT
            o.id,
            o.order_date,
            o.reception_date,
            o.total_price,
            o.status,
            c.username AS client
        FROM orders o
        INNER JOIN customers c ON c.id = o.customer_id
        WHERE o.status != 'ANNULEE'
        ORDER BY o.id DESC"
    );

    $orders = [];

    foreach ($rows as $row) {
        $data = $this->getRowData($row);

        $orders[] = [
            'id' => $data['id'],
            'number' => 'VNL-' . str_pad((string) $data['id'], 4, '0', STR_PAD_LEFT),
            'client' => $data['client'] ?? '',
            'order_date' => $this->formatDate($data['order_date'] ?? null),
            'pickup' => $this->formatDate($data['reception_date'] ?? null),
            'total' => number_format((int) $data['total_price'], 0, ',', ' ') . ' Ar',
            'status' => OrderStatus::label((string) ($data['status'] ?? '')),
        ];
    }

    $this->render('orders/index', 'Commandes', [
        'orders' => $orders,
        'demoData' => false,
        'csrf_token' => $this->csrfToken(),
    ]);
}


public function cancelOrder(): void
{
    $data = $this->app->request()->data->getData();

    if (!$this->checkCsrf($data)) {
        $this->app->halt(403, 'Jeton de sécurité invalide.');
        return;
    }

    $orderId = (int) ($data['order_id'] ?? 0);

    if ($orderId <= 0) {
        $this->app->halt(400, 'Commande invalide.');
        return;
    }

    $comment = trim((string) ($data['comment'] ?? ''));

    $this->applyOrderStatusChange(
        $orderId,
        OrderStatus::ANNULEE,
        $comment === '' ? null : $comment,
        '/admin/orders'
    );
}

/**
 * Change le statut d'une commande depuis son détail.
 *
 * La transition demandée est validée côté serveur contre OrderStatus.
 */
public function updateOrderStatus(string $id): void
{
    $orderId = (int) $id;

    $data = $this->app->request()->data->getData();

    if (!$this->checkCsrf($data)) {
        $this->app->halt(403, 'Jeton de sécurité invalide.');
        return;
    }

    $newStatus = strtoupper(trim((string) ($data['status'] ?? '')));

    if (!OrderStatus::exists($newStatus)) {
        $this->app->halt(400, 'Statut inconnu.');
        return;
    }

    $comment = trim((string) ($data['comment'] ?? ''));

    $this->applyOrderStatusChange(
        $orderId,
        $newStatus,
        $comment === '' ? null : $comment,
        '/admin/orders/' . $orderId
    );
}

/**
 * Applique un changement de statut : contrôle de la transition, remise en
 * stock à l'annulation, écriture de l'historique et du journal d'audit.
 *
 * Tout se joue dans une seule transition SQL : si l'historique ne peut pas
 * être écrit, le statut n'est pas modifié non plus.
 */
private function applyOrderStatusChange(
    int $orderId,
    string $newStatus,
    ?string $comment,
    string $redirectTo
): void {
    $db = $this->database();
    $oldStatus = '';

    try {
        $db->beginTransaction();

        $order = $db->fetchRow(
            'SELECT id, status FROM orders WHERE id = ?',
            [$orderId]
        );

        if ($order === null) {
            throw new \InvalidArgumentException('Commande introuvable.');
        }

        $orderData = $this->getRowData($order);
        $oldStatus = strtoupper((string) ($orderData['status'] ?? ''));

        if ($oldStatus === $newStatus) {
            throw new \InvalidArgumentException(
                'Cette commande est déjà « ' . OrderStatus::label($newStatus) . ' ».'
            );
        }

        if (!OrderStatus::canTransition($oldStatus, $newStatus)) {
            throw new \InvalidArgumentException(
                'Transition refusée : « ' . OrderStatus::label($oldStatus)
                . ' » ne peut pas devenir « ' . OrderStatus::label($newStatus) . ' ».'
            );
        }

        // L'annulation remet les quantités réservées en stock.
        if ($newStatus === OrderStatus::ANNULEE) {
            $lines = $db->fetchAll(
                'SELECT product_id, quantity
                 FROM order_lines
                 WHERE order_id = ?',
                [$orderId]
            );

            foreach ($lines as $line) {
                $lineData = $this->getRowData($line);

                $db->runQuery(
                    'UPDATE products
                     SET quantity = quantity + ?
                     WHERE id = ?',
                    [
                        (int) $lineData['quantity'],
                        (int) $lineData['product_id'],
                    ]
                );
            }
        }

        $db->runQuery(
            'UPDATE orders SET status = ? WHERE id = ?',
            [$newStatus, $orderId]
        );

        $actor = $this->currentUser->actor();

        $db->runQuery(
            'INSERT INTO order_status_history
                (order_id, old_status, new_status, changed_by_type, changed_by_id, changed_by_label, comment, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $orderId,
                $oldStatus,
                $newStatus,
                $actor['type'],
                $actor['id'],
                $actor['label'],
                $comment,
                date('Y-m-d H:i:s'),
            ]
        );

        $db->commit();
    } catch (\InvalidArgumentException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        $this->app->halt(400, $e->getMessage());
        return;
    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        error_log('Erreur changement de statut de commande : ' . $e->getMessage());

        $this->app->halt(500, 'Une erreur est survenue lors du changement de statut.');
        return;
    }

    $this->audit(
        AuditLogger::ACTION_ORDER_STATUS_CHANGED,
        'orders',
        $orderId,
        [
            'ancien_statut' => $oldStatus,
            'nouveau_statut' => $newStatus,
            'commentaire' => $comment,
        ]
    );

    $this->app->redirect($redirectTo);
}


public function orderForm(): void
{
    $clientRows = $this->database()->fetchAll(
        'SELECT id, username, telephone
         FROM customers
         WHERE deleted_at IS NULL
         ORDER BY username ASC'
    );

    $clients = [];

    foreach ($clientRows as $row) {
        $data = $this->getRowData($row);

        $clients[] = [
            'id' => $data['id'] ?? 0,
            'name' => $data['username'] ?? '',
            'phone' => $data['telephone'] ?? '',
        ];
    }

    $productRows = $this->database()->fetchAll(
        'SELECT id, name, price, quantity
         FROM products
         WHERE deleted_at IS NULL AND available = 1
         ORDER BY name ASC'
    );

    $products = [];

    foreach ($productRows as $row) {
        $data = $this->getRowData($row);

        $products[] = [
            'id' => $data['id'] ?? 0,
            'name' => $data['name'] ?? '',
            'price' => $data['price'] ?? 0,
            'quantity' => $data['quantity'] ?? 0,
        ];
    }

    $this->render('orders/form', 'Créer une commande', [
        'clients' => $clients,
        'products' => $products,
        'csrf_token' => $this->csrfToken(),
        'demoData' => false,
    ]);
}


public function createOrder(): void
{
    $data = $this->app->request()->data->getData();

    if (!$this->checkCsrf($data)) {
        $this->app->halt(403, 'Jeton de sécurité invalide.');
        return;
    }

    $clientId = (int) ($data['client_id'] ?? 0);
    $receptionType = (string) ($data['reception_type'] ?? '');
    $receptionDate = trim((string) ($data['reception_date'] ?? ''));
    $deliveryAddress = trim((string) ($data['delivery_address'] ?? ''));
    $deliveryPhone = trim((string) ($data['delivery_phone'] ?? ''));
    $deliveryInstructions = trim((string) ($data['delivery_instructions'] ?? ''));
    $quantities = $data['quantities'] ?? [];

    if ($clientId <= 0) {
        $this->app->halt(400, 'Veuillez sélectionner un client.');
        return;
    }

    if (!in_array($receptionType, ['LIVRAISON', 'RETRAIT'], true)) {
        $this->app->halt(400, 'Mode de réception invalide.');
        return;
    }

    if ($receptionDate === '' || strtotime($receptionDate) === false) {
        $this->app->halt(400, 'Veuillez choisir une date de réception valide.');
        return;
    }

    if (
        $receptionType === 'LIVRAISON'
        && ($deliveryAddress === '' || $deliveryPhone === '')
    ) {
        $this->app->halt(400, 'L’adresse et le téléphone de livraison sont obligatoires.');
        return;
    }

    if (!is_array($quantities)) {
        $this->app->halt(400, 'Quantités invalides.');
        return;
    }

    $db = $this->database();

    try {
        $db->beginTransaction();

        $client = $db->fetchRow(
            'SELECT id FROM customers WHERE id = ? AND deleted_at IS NULL',
            [$clientId]
        );

        if ($client === null) {
            throw new \InvalidArgumentException('Client introuvable.');
        }

        $selectedProducts = [];
        $total = 0;

        foreach ($quantities as $productId => $quantity) {
            $productId = (int) $productId;

            if ($productId <= 0 || !is_numeric($quantity)) {
                throw new \InvalidArgumentException('Produit ou quantité invalide.');
            }

            $quantity = (int) $quantity;

            if ($quantity < 0) {
                throw new \InvalidArgumentException('Une quantité ne peut pas être négative.');
            }

            if ($quantity === 0) {
                continue;
            }

            $row = $db->fetchRow(
                'SELECT id, name, price, quantity
                 FROM products
                 WHERE id = ? AND deleted_at IS NULL AND available = 1',
                [$productId]
            );

            if ($row === null) {
                throw new \InvalidArgumentException('Un produit sélectionné est indisponible.');
            }

            $product = $this->getRowData($row);
            $stock = (int) ($product['quantity'] ?? 0);
            $price = (int) ($product['price'] ?? 0);

            if ($quantity > $stock) {
                throw new \InvalidArgumentException(
                    'Stock insuffisant pour le produit : ' . ($product['name'] ?? '')
                );
            }

            $selectedProducts[] = [
                'id' => $productId,
                'quantity' => $quantity,
                'price' => $price,
            ];

            $total += $price * $quantity;
        }

        if (empty($selectedProducts)) {
            throw new \InvalidArgumentException('Veuillez sélectionner au moins un produit.');
        }

        $db->runQuery(
            'INSERT INTO orders
             (customer_id, total_price, reception_type, reception_date,
              delivery_address, delivery_phone, delivery_instructions)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $clientId,
                $total,
                $receptionType,
                date('Y-m-d H:i:s', strtotime($receptionDate)),
                $receptionType === 'LIVRAISON' ? $deliveryAddress : null,
                $receptionType === 'LIVRAISON' ? $deliveryPhone : null,
                $receptionType === 'LIVRAISON' ? $deliveryInstructions : null,
            ]
        );

        $orderId = (int) $db->lastInsertId();

        // Première ligne d'historique : la commande naît sans statut précédent.
        $creator = $this->currentUser->actor();

        $db->runQuery(
            'INSERT INTO order_status_history
                (order_id, old_status, new_status, changed_by_type, changed_by_id, changed_by_label, comment, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $orderId,
                null,
                OrderStatus::EN_ATTENTE_PAIEMENT,
                $creator['type'],
                $creator['id'],
                $creator['label'],
                'Création de la commande',
                date('Y-m-d H:i:s'),
            ]
        );

        foreach ($selectedProducts as $product) {
            $db->runQuery(
                'INSERT INTO order_lines
                 (order_id, product_id, quantity, unit_price)
                 VALUES (?, ?, ?, ?)',
                [
                    $orderId,
                    $product['id'],
                    $product['quantity'],
                    $product['price'],
                ]
            );

            $db->runQuery(
                'UPDATE products
                 SET quantity = quantity - ?
                 WHERE id = ? AND quantity >= ?',
                [
                    $product['quantity'],
                    $product['id'],
                    $product['quantity'],
                ]
            );

            $stockUpdate = $db->query('SELECT changes()');

            if ($stockUpdate === false || (int) $stockUpdate->fetchColumn() !== 1) {
                throw new \RuntimeException('Impossible de réserver le stock.');
            }
        }

        $db->commit();

        $this->app->redirect('/admin/orders/' . $orderId);

    } catch (\InvalidArgumentException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        $this->app->halt(400, $e->getMessage());

    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        error_log('Erreur création commande : ' . $e->getMessage());

        $this->app->halt(500, 'Une erreur est survenue lors de la création de la commande.');
    }
}


public function orderDetail(string $id): void
{
    $id = (int) $id;

    $db = $this->database();

    $orderRow = $db->fetchRow(
        'SELECT o.*, c.username, c.telephone
         FROM orders o
         INNER JOIN customers c ON c.id = o.customer_id
         WHERE o.id = ?',
        [$id]
    );

    if ($orderRow === null) {
        $this->app->halt(404, 'Commande introuvable.');
        return;
    }

    $data = $this->getRowData($orderRow);

    $lineRows = $db->fetchAll(
        'SELECT ol.quantity, ol.unit_price, p.name
         FROM order_lines ol
         INNER JOIN products p ON p.id = ol.product_id
         WHERE ol.order_id = ?',
        [$id]
    );

    $lines = [];

    foreach ($lineRows as $row) {
        $line = $this->getRowData($row);

        $lines[] = [
            'name' => $line['name'] ?? '',
            'quantity' => (int) ($line['quantity'] ?? 0),
            'unit' => (int) ($line['unit_price'] ?? 0),
        ];
    }

    $status = strtoupper((string) ($data['status'] ?? ''));
    $receptionType = $data['reception_type'] ?? '';

    $this->render('orders/show', 'Détail de la commande', [
        'order' => [
            'id' => $id,
            'number' => 'VNL-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT),
            'client' => $data['username'] ?? '',
            'phone' => $data['telephone'] ?? '',
            'order_date' => $this->formatDateTime($data['order_date'] ?? null),
            'pickup' => $this->formatDateTime($data['reception_date'] ?? null),
            'reception_type' => $receptionType,
            'delivery_address' => $data['delivery_address'] ?? '',
            'delivery_phone' => $data['delivery_phone'] ?? '',
            'delivery_instructions' => $data['delivery_instructions'] ?? '',
            'status_key' => $status,
            'status' => OrderStatus::label($status),
            'is_final' => OrderStatus::isFinal($status),
        ],
        'lines' => $lines,
        'transitions' => OrderStatus::allowedTransitionsWithLabels($status),
        'history' => $this->orderStatusHistory($id),
        'csrf_token' => $this->csrfToken(),
        'demoData' => false,
    ]);
}
    /*
     * PROFIL ET UTILISATEURS
     */

    public function profile(): void
    {
        $this->renderProfile(null);
    }

    /**
     * Enregistre les préférences d'affichage du personnel connecté.
     *
     * Elles vivent en base, pas dans la session : elles survivent à la
     * déconnexion et suivent l'utilisateur d'un poste à l'autre.
     */
    public function updatePreferences(): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $userId = $this->currentUser->id();

        if ($userId === null) {
            $this->app->redirect('/admin/login');
            return;
        }

        $this->preferences()->save($userId, $data);

        $this->renderProfile('Vos préférences ont été enregistrées.');
    }

    private function renderProfile(?string $message): void
    {
        $userId = $this->currentUser->id();

        $this->render('profile', 'Mon profil', [
            'profile' => [
                'name' => $this->currentUser->username() ?? '',
                'role' => $this->currentUser->roleLabel() ?? '',
            ],
            'preferences' => $this->preferences()->all($userId),
            'preferenceChoices' => UserPreferences::choices(),
            'preferenceLabels' => [
                UserPreferences::PRODUCTS_PER_PAGE => UserPreferences::label(UserPreferences::PRODUCTS_PER_PAGE),
                UserPreferences::PRODUCTS_SORT => UserPreferences::label(UserPreferences::PRODUCTS_SORT),
                UserPreferences::SHOW_DASHBOARD_ALERTS => UserPreferences::label(UserPreferences::SHOW_DASHBOARD_ALERTS),
            ],
            'message' => $message,
            'demoData' => false,
        ]);
    }

    public function users(): void
    {
        $users = [];

        if ($this->db !== null) {
            $rows = $this->database()->fetchAll(
                'SELECT id, username, telephone, role, is_active
                 FROM users
                 ORDER BY username ASC'
            );

            $roleLabels = CurrentUser::roleLabels();

            foreach ($rows as $row) {
                $data = $this->getRowData($row);
                $role = strtoupper((string) ($data['role'] ?? ''));
                $active = !array_key_exists('is_active', $data)
                    || (int) $data['is_active'] === 1;

                $users[] = [
                    'id' => (int) ($data['id'] ?? 0),
                    'name' => (string) ($data['username'] ?? ''),
                    'telephone' => (string) ($data['telephone'] ?? ''),
                    'role' => $role,
                    'role_label' => $roleLabels[$role] ?? $role,
                    'is_active' => $active,
                    'state_label' => $active ? 'Actif' : 'Désactivé',
                ];
            }
        }

        $message = null;
        $created = trim((string) ($this->app->request()->query['cree'] ?? ''));

        if ($created !== '') {
            $message = 'Compte « ' . $created . ' » créé.';
        }

        $this->render('users/index', 'Utilisateurs', [
            'users' => $users,
            'roles' => CurrentUser::roleLabels(),
            'currentUserId' => $this->currentUser->id(),
            'csrf_token' => $this->csrfToken(),
            'message' => $message,
            'demoData' => false,
        ]);
    }

    /**
     * Change le rôle d'un membre du personnel.
     *
     * Réservé aux administrateurs ; chaque changement est inscrit au journal.
     */
    public function updateUserRole(string $id): void
    {
        $id = (int) $id;

        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        if (!$this->currentUser->isAdmin()) {
            $this->app->halt(403, 'Seul un administrateur peut changer un rôle.');
            return;
        }

        $newRole = strtoupper(trim((string) ($data['role'] ?? '')));

        if (!CurrentUser::isKnownRole($newRole)) {
            $this->app->halt(400, 'Rôle inconnu.');
            return;
        }

        if ($this->currentUser->id() === $id) {
            $this->app->halt(
                409,
                'Vous ne pouvez pas modifier votre propre rôle.'
            );
            return;
        }

        $user = $this->database()->fetchRow(
            'SELECT id, username, role FROM users WHERE id = ?',
            [$id]
        );

        if ($user === null) {
            $this->app->halt(404, 'Utilisateur introuvable.');
            return;
        }

        $userData = $this->getRowData($user);
        $oldRole = strtoupper((string) ($userData['role'] ?? ''));

        if ($oldRole === $newRole) {
            $this->app->redirect('/admin/users');
            return;
        }

        $this->database()->runQuery(
            'UPDATE users SET role = ? WHERE id = ?',
            [$newRole, $id]
        );

        $this->audit(
            AuditLogger::ACTION_ROLE_CHANGED,
            'users',
            $id,
            [
                'nom_utilisateur' => (string) ($userData['username'] ?? ''),
                'ancien_role' => $oldRole,
                'nouveau_role' => $newRole,
            ]
        );

        $this->app->redirect('/admin/users');
    }

    public function userForm(): void
    {
        $this->renderUserForm([], null);
    }

    /**
     * Crée un compte du personnel.
     *
     * Réservé aux administrateurs ; l'identifiant et le téléphone sont uniques,
     * le mot de passe n'est jamais stocké en clair ni inscrit au journal.
     */
    public function createUser(): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        if (!$this->currentUser->isAdmin()) {
            $this->app->halt(403, 'Seul un administrateur peut créer un compte.');
            return;
        }

        if ($this->db === null) {
            $this->app->halt(500, 'Base de données indisponible.');
            return;
        }

        $username = trim((string) ($data['username'] ?? ''));
        $telephone = trim((string) ($data['telephone'] ?? ''));
        $role = strtoupper(trim((string) ($data['role'] ?? '')));
        $password = (string) ($data['password'] ?? '');
        $confirmation = (string) ($data['password_confirmation'] ?? '');

        $input = [
            'username' => $username,
            'telephone' => $telephone,
            'role' => $role,
        ];

        if ($username === '' || $telephone === '') {
            $this->renderUserForm($input, 'L\'identifiant et le téléphone sont obligatoires.');
            return;
        }

        if (!CurrentUser::isKnownRole($role)) {
            $this->renderUserForm($input, 'Choisissez un rôle dans la liste.');
            return;
        }

        if (strlen($password) < 8) {
            $this->renderUserForm($input, 'Le mot de passe doit faire au moins 8 caractères.');
            return;
        }

        if ($password !== $confirmation) {
            $this->renderUserForm($input, 'Les deux mots de passe ne correspondent pas.');
            return;
        }

        $existing = $this->database()->fetchRow(
            'SELECT id FROM users WHERE username = ? OR telephone = ?',
            [$username, $telephone]
        );

        if ($existing !== null) {
            $this->renderUserForm(
                $input,
                'Cet identifiant ou ce téléphone est déjà utilisé.'
            );
            return;
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);

        $this->database()->runQuery(
            'INSERT INTO users (username, telephone, role, password_hash, is_active)
             VALUES (?, ?, ?, ?, 1)',
            [$username, $telephone, $role, $hash]
        );

        $newId = (int) $this->database()->lastInsertId();

        $this->audit(
            AuditLogger::ACTION_USER_CREATED,
            'users',
            $newId,
            [
                'nom_utilisateur' => $username,
                'telephone' => $telephone,
                'role' => $role,
            ]
        );

        $this->app->redirect('/admin/users?cree=' . urlencode($username));
    }

    /**
     * Active ou désactive un compte du personnel.
     *
     * Réservé aux administrateurs. Un administrateur ne peut pas se désactiver
     * lui-même, et le dernier administrateur actif reste actif.
     */
    public function toggleUser(string $id): void
    {
        $id = (int) $id;

        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        if (!$this->currentUser->isAdmin()) {
            $this->app->halt(403, 'Seul un administrateur peut activer un compte.');
            return;
        }

        if ($this->currentUser->id() === $id) {
            $this->app->halt(409, 'Vous ne pouvez pas désactiver votre propre compte.');
            return;
        }

        $user = $this->database()->fetchRow(
            'SELECT id, username, role, is_active FROM users WHERE id = ?',
            [$id]
        );

        if ($user === null) {
            $this->app->halt(404, 'Utilisateur introuvable.');
            return;
        }

        $userData = $this->getRowData($user);
        $wasActive = !array_key_exists('is_active', $userData)
            || (int) $userData['is_active'] === 1;
        $role = strtoupper((string) ($userData['role'] ?? ''));

        if ($wasActive && $role === CurrentUser::ROLE_ADMINISTRATEUR) {
            $row = $this->database()->fetchRow(
                'SELECT COUNT(*) AS total
                 FROM users
                 WHERE role = ? AND is_active = 1',
                [CurrentUser::ROLE_ADMINISTRATEUR]
            );

            $admins = $row === null
                ? 0
                : (int) ($this->getRowData($row)['total'] ?? 0);

            if ($admins <= 1) {
                $this->app->halt(
                    409,
                    'Gardez au moins un administrateur actif.'
                );
                return;
            }
        }

        $this->database()->runQuery(
            'UPDATE users SET is_active = ? WHERE id = ?',
            [$wasActive ? 0 : 1, $id]
        );

        $this->audit(
            AuditLogger::ACTION_USER_STATUS_CHANGED,
            'users',
            $id,
            [
                'nom_utilisateur' => (string) ($userData['username'] ?? ''),
                'ancien_etat' => $wasActive ? 'actif' : 'désactivé',
                'nouvel_etat' => $wasActive ? 'désactivé' : 'actif',
            ]
        );

        $this->app->redirect('/admin/users');
    }

    /**
     * @param array<string,string> $input
     */
    private function renderUserForm(array $input, ?string $error): void
    {
        $this->render('users/form', 'Ajouter un utilisateur', [
            'roles' => CurrentUser::roleLabels(),
            'input' => [
                'username' => $input['username'] ?? '',
                'telephone' => $input['telephone'] ?? '',
                'role' => $input['role'] ?? CurrentUser::ROLE_UTILISATEUR,
            ],
            'error' => $error,
            'csrf_token' => $this->csrfToken(),
            'demoData' => false,
        ]);
    }

    /*
     * ERREURS
     */

    public function forbidden(): void
    {
        $this->app->response()->status(403);
        $this->render('errors/403', 'Accès interdit', []);
    }

    public function notFound(): void
    {
        $this->app->response()->status(404);

        $this->app->render('errors/404', [
            'title' => 'Page introuvable',
            'role' => 'Visiteur',
            'permissions' => $this->permissions('visiteur'),
        ]);
    }

    public function serverError(): void
    {
        $this->app->response()->status(500);

        $this->app->render('errors/500', [
            'title' => 'Erreur interne',
            'role' => 'Visiteur',
            'permissions' => $this->permissions('visiteur'),
        ]);
    }

    /*
     * AFFICHAGE
     */

    /**
     * @param array<string,mixed> $data
     */
    private function render(string $template, string $title, array $data): void
    {
        // Rôle réel de la session : un visiteur n'obtient aucune permission.
        // Les pages de gestion sont fermées par AuthMiddleware ; cette table
        // ne fait que masquer ce que le rôle n'a pas le droit de faire.
        $roleKey = $this->currentUser->roleKey() ?? 'visiteur';

        $data['title'] = $title;
        $data['role'] = $this->currentUser->roleLabel() ?? 'Client';
        $data['permissions'] = $this->permissions($roleKey);
        $data['account'] = $this->accountBadge();
        $data['csrf_token'] = $data['csrf_token'] ?? $this->csrfToken();

        $this->app->render($template, $data);
    }

    /**
     * Identité affichée dans la barre du haut : personnel, client ou visiteur.
     *
     * @return array{name:string,kind:string,initials:string}
     */
    private function accountBadge(): array
    {
        $name = $this->currentUser->username();
        $kind = 'staff';

        if ($name === null) {
            $customer = $this->session === null ? null : $this->session->get('customer_username');
            $name = is_string($customer) && $customer !== '' ? $customer : null;
            $kind = $name === null ? 'guest' : 'customer';
        }

        $name = $name ?? 'Visiteur';
        $initials = [];

        // Première lettre de chaque mot, sans mbstring : on isole le caractère
        // UTF-8 complet puis strtoupper, qui ne touche que les octets ASCII.
        foreach (preg_split('/\s+/', $name) ?: [] as $part) {
            if ($part !== '' && preg_match('/^./u', $part, $matches) === 1) {
                $initials[] = strtoupper($matches[0]);
            }

            if (count($initials) === 2) {
                break;
            }
        }

        return [
            'name' => $name,
            'kind' => $kind,
            'initials' => $initials === [] ? 'V' : implode('', $initials),
        ];
    }

    /**
     * @return array<string,bool>
     */
    private function permissions(string $role): array
    {
        return Permissions::forRole($role);
    }
}
