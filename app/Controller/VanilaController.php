<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Category;
use flight\database\SimplePdo;
use flight\Engine;
use PDOException;

/**
 * Frontend controller.
 * Demo data is not persisted and must be replaced by real backend data.
 */
class VanilaController
{
    /** @var Engine */
    private $app;

    /** @var SimplePdo|null */
    private $db;

    /**
     * @param Engine $app
     */
    public function __construct(Engine $app, ?SimplePdo $db = null)
    {
        $this->app = $app;
        $this->db = $db;
    }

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

    public function clients(): void
    {
        $this->render('clients/index', 'Clients', [
            'clients' => [
                ['id' => 1, 'name' => 'Mialy Rasoanaivo', 'email' => 'mialy@example.com', 'phone' => '+261 32 12 345 67', 'created' => '12/11/2026'],
                ['id' => 2, 'name' => 'Naina Rakoto', 'email' => 'naina@example.com', 'phone' => '+261 34 98 765 43', 'created' => '08/11/2026'],
                ['id' => 3, 'name' => 'Soa Andriamiarina', 'email' => 'soa@example.com', 'phone' => '+261 33 45 678 90', 'created' => '29/10/2026'],
            ],
            'demoData' => true,
        ]);
    }

    public function clientForm(): void
    {
        $this->render('clients/form', 'Ajouter un client', ['demoData' => true]);
    }

    public function clientDetail(): void
    {
        $this->render('clients/show', 'Fiche client', [
            'client' => ['id' => 1, 'name' => 'Mialy Rasoanaivo', 'email' => 'mialy@example.com', 'phone' => '+261 32 12 345 67', 'address' => 'Antaninarenina, Antananarivo', 'created' => '12/11/2026'],
            'orders' => [
                ['number' => 'VNL-0046', 'date' => '06/12/2026', 'total' => '145 000 Ar', 'status' => 'Prête'],
            ],
            'demoData' => true,
        ]);
    }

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
            'product' => ['id' => 1, 'name' => 'Gâteau vanille', 'category' => 'Gâteaux', 'price' => '38 000 Ar', 'available' => true, 'description' => 'Génoise légère, crème vanille et décor artisanal.'],
            'demoData' => true,
        ]);
    }

    public function productForm(): void
    {
        $this->render('products/form', 'Ajouter un produit', ['demoData' => true]);
    }

    /*
     * AFFICHER LES CATÉGORIES
     */
    public function categories(): void
    {
        $categories = [];

        if ($this->db !== null) {
            $category = new Category($this->db);
            $categories = $category->orderByColumn('name', 'ASC')->findAll();
        }

        $this->render('categories/index', 'Catégories', [
            'categories' => $categories,
            'demoData' => false,
        ]);
    }

    /*
     * AFFICHER LE FORMULAIRE D'AJOUT
     */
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

    /*
     * ENREGISTRER UNE NOUVELLE CATÉGORIE
     */
    public function createCategory(): void
    {
        if ($this->db === null) {
            $this->app->halt(500, 'Connexion à la base de données indisponible.');
            return;
        }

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
            $this->db->runQuery(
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

    /*
     * AFFICHER LE FORMULAIRE DE MODIFICATION
     */
    public function editCategory(string $id): void
    {
        $id = (int) $id;

        if ($this->db === null) {
            $this->app->halt(500, 'Connexion à la base de données indisponible.');
            return;
        }

        $category = $this->db->fetchRow(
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

    /*
     * ENREGISTRER LES MODIFICATIONS
     */
    public function updateCategory(string $id): void
    {
        $id = (int) $id;

        if ($this->db === null) {
            $this->app->halt(500, 'Connexion à la base de données indisponible.');
            return;
        }

        $category = $this->db->fetchRow(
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
            $this->db->runQuery(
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

    /*
     * SUPPRIMER UNE CATÉGORIE
     */
    public function deleteCategory(string $id): void
    {
        $id = (int) $id;

        if ($this->db === null) {
            $this->app->halt(500, 'Connexion à la base de données indisponible.');
            return;
        }

        $this->db->runQuery(
            'DELETE FROM categories WHERE id = ?',
            [$id]
        );

        $this->app->redirect('/categories');
    }

    public function orders(): void
    {
        $this->render('orders/index', 'Commandes', [
            'orders' => [
                ['number' => 'VNL-0046', 'client' => 'Mialy Rasoanaivo', 'order_date' => '06/12/2026', 'pickup' => '10/12/2026', 'total' => '145 000 Ar', 'status' => 'Prête'],
                ['number' => 'VNL-0045', 'client' => 'Naina Rakoto', 'order_date' => '05/12/2026', 'pickup' => '09/12/2026', 'total' => '72 000 Ar', 'status' => 'Enpréparation'],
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
        $this->render('users/form', 'Ajouter un utilisateur', ['demoData' => true]);
    }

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
        $this->app->render($template, ['title' => $title]);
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