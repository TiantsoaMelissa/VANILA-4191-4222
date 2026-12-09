<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Category;
use flight\database\SimplePdo;
use flight\Engine;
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

    public function __construct(
        Engine $app,
        ?SimplePdo $db = null,
        ?Session $session = null
    ) {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
    }

    /*
     * OUTILS
     */

    private function database(): SimplePdo
    {
        $db = $this->db;

        if (!$db instanceof SimplePdo) {
            $this->app->halt(500, 'Connexion à la base de données indisponible.');
            throw new RuntimeException('Connexion à la base de données indisponible.');
        }

        return $db;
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

    /**
     * @param array<string,mixed>|Collection $row
     * @return array<string,mixed>
     */
    private function getRowData($row): array
    {
        return is_array($row) ? $row : $row->getData();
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

        /**
     * @param array<string,mixed>|null $client
     * @param array<string,mixed> $old
     * @return array<string,mixed>
     */
    private function clientFormData(
        ?array $client,
        string $formAction,
        ?string $error,
        array $old = []
    ): array {
        return [
            'client' => $client,
            'formAction' => $formAction,
            'csrf_token' => $this->csrfToken(),
            'error' => $error,
            'old' => $old,
        ];
    }

    /*
     * AUTHENTIFICATION
     */

    public function login(): void
    {
        $this->renderAuth('auth/login', 'Connexion');
    }

    public function register(): void
    {
        $this->renderAuth('auth/register', 'Inscription');
    }

    public function forgotPassword(): void
    {
        $this->renderAuth('auth/forgot-password', 'Mot de passe oublié');
    }

    public function logout(): void
    {
        $this->app->redirect('/login');
    }

    /*
     * TABLEAU DE BORD
     */

    public function dashboard(): void
    {
        $this->render('dashboard', 'Tableau de bord', [
            'stats' => [
                ['label' => 'Clients', 'value' => '128', 'icon' => 'users'],
                ['label' => 'Commandes', 'value' => '46', 'icon' => 'bag'],
                ['label' => 'En attente', 'value' => '8', 'icon' => 'clock'],
                ['label' => 'Chiffre d\'affaires', 'value' => '3 840 000 Ar', 'icon' => 'money'],
            ],
            'demoData' => true,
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
        $this->render(
            'clients/form',
            'Ajouter un client',
            $this->clientFormData(
                null,
                '/clients',
                null,
                [
                    'name' => '',
                    'phone' => '',
                    'email' => '',
                    'address' => '',
                ]
            )
        );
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

        $old = [
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'address' => $address,
        ];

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
                'SELECT id FROM customers
                 WHERE telephone = ? OR username = ? OR (? <> \'\' AND email = ?)',
                [$phone, $name, $email, $email]
            );

            if ($existing !== null) {
                $error = 'Ce nom, ce téléphone ou cette adresse e-mail existe déjà.';
            }
        }

        if ($error !== null) {
            $this->render(
                'clients/form',
                'Ajouter un client',
                $this->clientFormData(null, '/clients', $error, $old)
            );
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

            $this->app->redirect('/clients');
        } catch (PDOException $e) {
            $this->render(
                'clients/form',
                'Ajouter un client',
                $this->clientFormData(
                    null,
                    '/clients',
                    'Une erreur est survenue lors de la création du client.',
                    $old
                )
            );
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
             WHERE id = ?',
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

        $this->render(
            'clients/form',
            'Modifier un client',
            $this->clientFormData($client, '/clients/' . $id, null)
        );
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

        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $clientData = $this->getRowData($row);

        $client = [
            'id' => $clientData['id'] ?? $id,
            'name' => $clientData['username'] ?? '',
            'phone' => $clientData['telephone'] ?? '',
            'email' => $clientData['email'] ?? '',
            'address' => $clientData['address'] ?? '',
        ];

        $name = trim((string) ($data['name'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        $address = trim((string) ($data['address'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $passwordConfirm = (string) ($data['password_confirm'] ?? '');

        $old = [
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'address' => $address,
        ];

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
            $this->render(
                'clients/form',
                'Modifier un client',
                $this->clientFormData($client, '/clients/' . $id, $error, $old)
            );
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

            $this->app->redirect('/clients/' . $id);
        } catch (PDOException $e) {
            $this->render(
                'clients/form',
                'Modifier un client',
                $this->clientFormData(
                    $client,
                    '/clients/' . $id,
                    'Une erreur est survenue lors de la modification.',
                    $old
                )
            );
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
             WHERE id = ?',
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

        // Les vrais noms des colonnes de la table orders sont order_date et total_price.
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

            $orderId = (int) ($order['id'] ?? 0);

            $orders[] = [
                'id' => $orderId,
                'number' => 'VNL-' . str_pad(
                    (string) $orderId,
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
            'SELECT id FROM customers WHERE id = ?',
            [$id]
        );

        if ($client === null) {
            $this->app->halt(404, 'Client introuvable.');
            return;
        }

        $orders = $this->database()->fetchRow(
            'SELECT id FROM orders WHERE customer_id = ? LIMIT 1',
            [$id]
        );

        if ($orders !== null) {
            $this->app->halt(
                409,
                'Ce client possède des commandes. Sa suppression est impossible.'
            );
            return;
        }

        $this->database()->runQuery(
            'DELETE FROM customers WHERE id = ?',
            [$id]
        );

        $this->app->redirect('/clients');
    }

    /*
     * PRODUITS
     */

    public function products(): void
    {
        $this->render('products/index', 'Produits', [
            'products' => [
                ['id' => 1, 'name' => 'Gâteau vanille', 'category' => 'Gâteaux', 'price' => '38 000 Ar', 'available' => true],
                ['id' => 2, 'name' => 'Tarte aux fruits', 'category' => 'Tartes', 'price' => '28 000 Ar', 'available' => true],
                ['id' => 3, 'name' => 'Croissant au beurre', 'category' => 'Viennoiseries', 'price' => '4 500 Ar', 'available' => false],
            ],
            'demoData' => true,
        ]);
    }

    public function productDetail(): void
    {
        $this->render('products/show', 'Détail du produit', [
            'product' => [
                'id' => 1,
                'name' => 'Gâteau vanille',
                'category' => 'Gâteaux',
                'price' => '38 000 Ar',
                'available' => true,
                'description' => 'Génoise légère, crème vanille et décor artisanal.',
            ],
            'demoData' => true,
        ]);
    }

    public function productForm(): void
    {
        $this->render('products/form', 'Ajouter un produit', [
            'demoData' => true,
        ]);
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
            'demoData' => false,
        ]);
    }

    public function categoryForm(): void
    {
        $this->render('categories/form', 'Ajouter une catégorie', [
            'category' => null,
            'formAction' => '/categories',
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

        $name = trim((string) ($data['name'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));

        if ($name === '' || strlen($name) > 100) {
            $this->render('categories/form', 'Ajouter une catégorie', [
                'category' => null,
                'formAction' => '/categories',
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
                'INSERT INTO categories (name, description) VALUES (?, ?)',
                [$name, $description]
            );

            $this->app->redirect('/categories');
        } catch (PDOException $e) {
            $this->render('categories/form', 'Ajouter une catégorie', [
                'category' => null,
                'formAction' => '/categories',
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
            'SELECT id, name, description FROM categories WHERE id = ?',
            [$id]
        );

        if ($category === null) {
            $this->app->halt(404, 'Catégorie introuvable.');
            return;
        }

        $this->render('categories/form', 'Modifier une catégorie', [
            'category' => $category,
            'formAction' => '/categories/' . $id,
            'error' => null,
            'old' => [],
        ]);
    }

    public function updateCategory(string $id): void
    {
        $id = (int) $id;

        $category = $this->database()->fetchRow(
            'SELECT id, name, description FROM categories WHERE id = ?',
            [$id]
        );

        if ($category === null) {
            $this->app->halt(404, 'Catégorie introuvable.');
            return;
        }

        $data = $this->app->request()->data->getData();

        $name = trim((string) ($data['name'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));

        if ($name === '' || strlen($name) > 100) {
            $this->render('categories/form', 'Modifier une catégorie', [
                'category' => $category,
                'formAction' => '/categories/' . $id,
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

            $this->app->redirect('/categories');
        } catch (PDOException $e) {
            $this->render('categories/form', 'Modifier une catégorie', [
                'category' => $category,
                'formAction' => '/categories/' . $id,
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

        $this->database()->runQuery(
            'DELETE FROM categories WHERE id = ?',
            [$id]
        );

        $this->app->redirect('/categories');
    }

    /*
     * COMMANDES
     */

    public function orders(): void
    {
        $this->render('orders/index', 'Commandes', [
            'orders' => [
                ['number' => 'VNL-0046', 'client' => 'Mialy Rasoanaivo', 'order_date' => '06/12/2026', 'pickup' => '10/12/2026', 'total' => '145 000 Ar', 'status' => 'Prête'],
                ['number' => 'VNL-0045', 'client' => 'Naina Rakoto', 'order_date' => '05/12/2026', 'pickup' => '09/12/2026', 'total' => '72 000 Ar', 'status' => 'En préparation'],
                ['number' => 'VNL-0044', 'client' => 'Soa Andriamiarina', 'order_date' => '05/12/2026', 'pickup' => '07/12/2026', 'total' => '28 500 Ar', 'status' => 'Confirmée'],
            ],
            'demoData' => true,
        ]);
    }

    public function orderForm(): void
    {
        $this->render('orders/form', 'Créer une commande', [
            'clients' => [
                ['id' => 1, 'name' => 'Mialy Rasoanaivo'],
                ['id' => 2, 'name' => 'Naina Rakoto'],
            ],
            'products' => [
                ['id' => 1, 'name' => 'Gâteau vanille', 'price' => 38000],
                ['id' => 2, 'name' => 'Tarte aux fruits', 'price' => 28000],
                ['id' => 3, 'name' => 'Croissant au beurre', 'price' => 4500],
            ],
            'demoData' => true,
        ]);
    }

    public function orderDetail(): void
    {
        $this->render('orders/show', 'Commande VNL-0046', [
            'order' => [
                'number' => 'VNL-0046',
                'client' => 'Mialy Rasoanaivo',
                'phone' => '+261 32 12 345 67',
                'order_date' => '06/12/2026',
                'pickup' => '10/12/2026',
                'status' => 'Prête',
                'notes' => 'Décoration rose poudré, inscrire Joyeux anniversaire',
            ],
            'lines' => [
                ['name' => 'Gâteau vanille', 'quantity' => 2, 'unit' => 38000],
                ['name' => 'Tarte aux fruits', 'quantity' => 2, 'unit' => 28000],
                ['name' => 'Croissant au beurre', 'quantity' => 3, 'unit' => 4500],
            ],
            'demoData' => true,
        ]);
    }

    /*
     * PROFIL ET UTILISATEURS
     */

    public function profile(): void
    {
        $this->render('profile', 'Mon profil', [
            'profile' => [
                'name' => 'Hery Rakoto',
                'email' => 'hery@vanila.mg',
                'role' => 'Gestionnaire',
            ],
            'demoData' => true,
        ]);
    }

    public function users(): void
    {
        $this->render('users/index', 'Utilisateurs', [
            'users' => [
                ['name' => 'Hery Rakoto', 'email' => 'hery@vanila.mg', 'role' => 'Gestionnaire', 'active' => true],
                ['name' => 'Lova Rabe', 'email' => 'lova@vanila.mg', 'role' => 'Utilisateur', 'active' => true],
                ['name' => 'Mia Razafy', 'email' => 'mia@vanila.mg', 'role' => 'Administrateur', 'active' => true],
            ],
            'demoData' => true,
        ]);
    }

    public function userForm(): void
    {
        $this->render('users/form', 'Ajouter un utilisateur', [
            'demoData' => true,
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
        $data['title'] = $title;
        $data['role'] = 'Gestionnaire';
        $data['permissions'] = $this->permissions('gestionnaire');

        $this->app->render($template, $data);
    }

    private function renderAuth(string $template, string $title): void
    {
        $this->app->render($template, [
            'title' => $title,
        ]);
    }

    /**
     * @return array<string,bool>
     */
    private function permissions(string $role): array
    {
        $permissions = [
            'manage_clients' => false,
            'delete_clients' => false,
            'manage_products' => false,
            'manage_categories' => false,
            'manage_orders' => false,
            'view_dashboard' => false,
            'manage_users' => false,
        ];

        if ($role === 'gestionnaire' || $role === 'administrateur') {
            $permissions['manage_clients'] = true;
            $permissions['delete_clients'] = true;
            $permissions['manage_products'] = true;
            $permissions['manage_categories'] = true;
            $permissions['manage_orders'] = true;
            $permissions['view_dashboard'] = true;
        }

        if ($role === 'administrateur') {
            $permissions['manage_users'] = true;
        }

        if ($role === 'utilisateur') {
            $permissions['manage_clients'] = true;
            $permissions['manage_orders'] = true;
        }

        return $permissions;
    }
}