<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\ProductPhoto;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

/**
 * Espace client (/user) : catalogue en lecture.
 *
 * Monde séparé de celui du personnel — pas de barre latérale de gestion, pas
 * de permissions, aucune écriture. Les pages sont fermées par
 * App\Middleware\CustomerMiddleware.
 */
class CustomerController
{
    private const PER_PAGE = 9;

    /** @var Engine */
    private $app;

    /** @var SimplePdo */
    private $db;

    /** @var Session|null */
    private $session;

    public function __construct(Engine $app, SimplePdo $db, ?Session $session = null)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
    }

    /** Catalogue : produits disponibles, recherche et filtre par catégorie. */
    public function catalog(): void
    {
        $query = $this->app->request()->query;

        $search = trim((string) ($query['search'] ?? ''));
        $categoryId = (int) ($query['category'] ?? 0);

        $sql = 'FROM products p
                INNER JOIN categories c ON c.id = p.category_id AND c.deleted_at IS NULL
                WHERE p.deleted_at IS NULL AND p.available = 1';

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

        $total = 0;
        $countRow = $this->db->fetchRow('SELECT COUNT(*) AS total ' . $sql, $params);

        if ($countRow !== null) {
            $total = (int) ($this->rowData($countRow)['total'] ?? 0);
        }

        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, (int) ($query['page'] ?? 1)), $totalPages);
        $offset = ($page - 1) * self::PER_PAGE;

        $rows = $this->db->fetchAll(
            'SELECT p.id, p.name, p.price, p.photo, p.quantity, c.name AS category '
            . $sql
            . ' ORDER BY p.name ASC LIMIT ' . self::PER_PAGE . ' OFFSET ' . $offset,
            $params
        );

        $products = [];

        foreach ($rows as $row) {
            $data = $this->rowData($row);

            $products[] = [
                'id' => (int) ($data['id'] ?? 0),
                'name' => (string) ($data['name'] ?? ''),
                'category' => (string) ($data['category'] ?? ''),
                'price' => $this->money($data['price'] ?? 0),
                'photo' => !empty($data['photo']),
                'in_stock' => (int) ($data['quantity'] ?? 0) > 0,
            ];
        }

        $categories = [];

        foreach ($this->db->fetchAll('SELECT id, name FROM categories WHERE deleted_at IS NULL ORDER BY name ASC') as $row) {
            $data = $this->rowData($row);

            $categories[] = [
                'id' => (int) ($data['id'] ?? 0),
                'name' => (string) ($data['name'] ?? ''),
            ];
        }

        $this->render('user/catalog', 'Nos créations', [
            'products' => $products,
            'categories' => $categories,
            'filters' => [
                'search' => $search,
                'category' => $categoryId,
            ],
            'pagination' => [
                'currentPage' => $page,
                'totalPages' => $totalPages,
                'total' => $total,
            ],
        ]);
    }

    /** Fiche d'un produit du catalogue. */
    public function product(string $id): void
    {
        $row = $this->db->fetchRow(
            'SELECT p.id, p.name, p.description, p.price, p.photo, p.quantity, c.name AS category
             FROM products p
             INNER JOIN categories c ON c.id = p.category_id AND c.deleted_at IS NULL
             WHERE p.id = ? AND p.deleted_at IS NULL AND p.available = 1',
            [(int) $id]
        );

        if ($row === null) {
            $this->app->halt(404, 'Produit introuvable.');
            return;
        }

        $data = $this->rowData($row);

        $this->render('user/product', (string) ($data['name'] ?? 'Produit'), [
            'product' => [
                'id' => (int) ($data['id'] ?? 0),
                'name' => (string) ($data['name'] ?? ''),
                'description' => (string) ($data['description'] ?? ''),
                'category' => (string) ($data['category'] ?? ''),
                'price' => $this->money($data['price'] ?? 0),
                'photo' => !empty($data['photo']),
                'in_stock' => (int) ($data['quantity'] ?? 0) > 0,
            ],
        ]);
    }

    /** Photo d'un produit, servie depuis le stockage privé. */
    public function photo(string $id): void
    {
        $photo = (new ProductPhoto($this->db))->read((int) $id);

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

    /**
     * @param array<string,mixed> $data
     */
    private function render(string $template, string $title, array $data): void
    {
        $username = $this->session === null ? null : $this->session->get('customer_username');

        $data['title'] = $title;
        $data['customer'] = [
            'name' => is_string($username) && $username !== '' ? $username : 'Client',
        ];
        $data['csrf_token'] = $this->csrfToken();

        $this->app->render($template, $data);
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
     * @param mixed $price
     */
    private function money($price): string
    {
        return number_format((float) $price, 0, ',', ' ') . ' Ar';
    }

    /**
     * @param mixed $row
     * @return array<string,mixed>
     */
    private function rowData($row): array
    {
        if (is_object($row) && method_exists($row, 'getData')) {
            /** @var array<string,mixed> $data */
            $data = $row->getData();

            return $data;
        }

        return is_array($row) ? $row : [];
    }
}
