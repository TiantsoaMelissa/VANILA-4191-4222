<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\AuditLogger;
use App\Utils\CurrentUser;
use App\Utils\Permissions;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

/**
 * Corbeille : éléments supprimés logiquement et restauration.
 *
 * Trois tables portent une colonne deleted_at : products, customers,
 * categories. Rien n'est effacé définitivement ici ; la restauration remet
 * deleted_at à NULL et rétablit les données liées (voir restoreProduct et
 * restoreCategory).
 */
class TrashController
{
    /** @var Engine */
    private $app;

    /** @var SimplePdo */
    private $db;

    /** @var Session|null */
    private $session;

    /** @var CurrentUser */
    private $currentUser;

    /** @var AuditLogger|null */
    private $auditLogger;

    public function __construct(
        Engine $app,
        SimplePdo $db,
        ?Session $session = null,
        ?CurrentUser $currentUser = null,
        ?AuditLogger $auditLogger = null
    ) {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
        $this->currentUser = $currentUser ?? new CurrentUser($session);
        $this->auditLogger = $auditLogger;
    }

    /**
     * Liste des éléments supprimés, les plus récents d'abord.
     */
    public function index(): void
    {
        $products = [];

        $rows = $this->db->fetchAll(
            'SELECT p.id, p.name, p.deleted_at, c.name AS category, c.deleted_at AS category_deleted_at
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.deleted_at IS NOT NULL
             ORDER BY p.deleted_at DESC'
        );

        foreach ($rows as $row) {
            $data = $this->rowData($row);

            $products[] = [
                'id' => (int) ($data['id'] ?? 0),
                'name' => (string) ($data['name'] ?? ''),
                'category' => (string) ($data['category'] ?? ''),
                'deleted_at' => (string) ($data['deleted_at'] ?? ''),
                'category_trashed' => ($data['category_deleted_at'] ?? null) !== null,
            ];
        }

        $clients = [];

        $rows = $this->db->fetchAll(
            'SELECT c.id, c.username, c.telephone, c.deleted_at,
                    (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id) AS order_count
             FROM customers c
             WHERE c.deleted_at IS NOT NULL
             ORDER BY c.deleted_at DESC'
        );

        foreach ($rows as $row) {
            $data = $this->rowData($row);

            $clients[] = [
                'id' => (int) ($data['id'] ?? 0),
                'name' => (string) ($data['username'] ?? ''),
                'phone' => (string) ($data['telephone'] ?? ''),
                'deleted_at' => (string) ($data['deleted_at'] ?? ''),
                'orders' => (int) ($data['order_count'] ?? 0),
            ];
        }

        $categories = [];

        $rows = $this->db->fetchAll(
            'SELECT c.id, c.name, c.deleted_at,
                    (SELECT COUNT(*) FROM products p
                     WHERE p.category_id = c.id AND p.deleted_at = c.deleted_at) AS product_count
             FROM categories c
             WHERE c.deleted_at IS NOT NULL
             ORDER BY c.deleted_at DESC'
        );

        foreach ($rows as $row) {
            $data = $this->rowData($row);

            $categories[] = [
                'id' => (int) ($data['id'] ?? 0),
                'name' => (string) ($data['name'] ?? ''),
                'deleted_at' => (string) ($data['deleted_at'] ?? ''),
                'products' => (int) ($data['product_count'] ?? 0),
            ];
        }

        $roleKey = $this->currentUser->roleKey() ?? 'visiteur';

        $this->app->render('trash/index', [
            'title' => 'Corbeille',
            'role' => $this->currentUser->roleLabel() ?? 'Visiteur',
            'permissions' => Permissions::forRole($roleKey),
            'account' => [
                'name' => $this->currentUser->username() ?? 'Visiteur',
                'kind' => $this->currentUser->isAuthenticated() ? 'staff' : 'guest',
                'initials' => strtoupper(substr($this->currentUser->username() ?? 'V', 0, 1)),
            ],
            'csrf_token' => $this->csrfToken(),
            'products' => $products,
            'clients' => $clients,
            'categories' => $categories,
            'total' => count($products) + count($clients) + count($categories),
            'demoData' => false,
        ]);
    }

    /**
     * Restaure un produit.
     *
     * Donnée liée : sa catégorie. Un produit visible dont la catégorie est à la
     * corbeille n'apparaîtrait nulle part (la liste des produits joint les
     * catégories actives), donc la catégorie est restaurée avec lui.
     */
    public function restoreProduct(string $id): void
    {
        $id = (int) $id;

        if (!$this->guard()) {
            return;
        }

        $row = $this->db->fetchRow(
            'SELECT p.id, p.name, p.category_id, c.deleted_at AS category_deleted_at
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.id = ? AND p.deleted_at IS NOT NULL',
            [$id]
        );

        if ($row === null) {
            $this->app->halt(404, 'Produit introuvable dans la corbeille.');
            return;
        }

        $data = $this->rowData($row);
        $restoredCategory = false;

        if (($data['category_deleted_at'] ?? null) !== null) {
            $this->db->runQuery(
                'UPDATE categories SET deleted_at = NULL WHERE id = ?',
                [(int) ($data['category_id'] ?? 0)]
            );

            $restoredCategory = true;
        }

        $this->db->runQuery(
            'UPDATE products SET deleted_at = NULL WHERE id = ?',
            [$id]
        );

        $this->audit('products', $id, [
            'entite' => 'produit',
            'nom' => (string) ($data['name'] ?? ''),
            'categorie_restauree' => $restoredCategory,
        ]);

        $this->app->redirect('/admin/corbeille');
    }

    /**
     * Restaure un client.
     *
     * Donnée liée : ses commandes, qui n'ont jamais quitté la base — elles
     * redeviennent simplement visibles avec la fiche. Le nombre est journalisé
     * pour que la trace dise ce que la restauration a remis en circulation.
     */
    public function restoreClient(string $id): void
    {
        $id = (int) $id;

        if (!$this->guard()) {
            return;
        }

        $row = $this->db->fetchRow(
            'SELECT id, username FROM customers WHERE id = ? AND deleted_at IS NOT NULL',
            [$id]
        );

        if ($row === null) {
            $this->app->halt(404, 'Client introuvable dans la corbeille.');
            return;
        }

        $data = $this->rowData($row);

        $countRow = $this->db->fetchRow(
            'SELECT COUNT(*) AS total FROM orders WHERE customer_id = ?',
            [$id]
        );

        $orders = $countRow === null ? 0 : (int) ($this->rowData($countRow)['total'] ?? 0);

        $this->db->runQuery(
            'UPDATE customers SET deleted_at = NULL WHERE id = ?',
            [$id]
        );

        $this->audit('customers', $id, [
            'entite' => 'client',
            'nom_utilisateur' => (string) ($data['username'] ?? ''),
            'commandes_rattachees' => $orders,
        ]);

        $this->app->redirect('/admin/corbeille');
    }

    /**
     * Restaure une catégorie et les produits partis à la corbeille avec elle.
     *
     * Donnée liée : les produits dont deleted_at vaut exactement celui de la
     * catégorie ont été supprimés par la cascade ; eux seuls reviennent. Un
     * produit supprimé séparément reste dans la corbeille.
     */
    public function restoreCategory(string $id): void
    {
        $id = (int) $id;

        if (!$this->guard()) {
            return;
        }

        $row = $this->db->fetchRow(
            'SELECT id, name, deleted_at FROM categories WHERE id = ? AND deleted_at IS NOT NULL',
            [$id]
        );

        if ($row === null) {
            $this->app->halt(404, 'Catégorie introuvable dans la corbeille.');
            return;
        }

        $data = $this->rowData($row);
        $deletedAt = (string) ($data['deleted_at'] ?? '');

        $countRow = $this->db->fetchRow(
            'SELECT COUNT(*) AS total FROM products WHERE category_id = ? AND deleted_at = ?',
            [$id, $deletedAt]
        );

        $products = $countRow === null ? 0 : (int) ($this->rowData($countRow)['total'] ?? 0);

        $this->db->runQuery(
            'UPDATE products SET deleted_at = NULL WHERE category_id = ? AND deleted_at = ?',
            [$id, $deletedAt]
        );

        $this->db->runQuery(
            'UPDATE categories SET deleted_at = NULL WHERE id = ?',
            [$id]
        );

        $this->audit('categories', $id, [
            'entite' => 'categorie',
            'nom' => (string) ($data['name'] ?? ''),
            'produits_restaures' => $products,
        ]);

        $this->app->redirect('/admin/corbeille');
    }

    /** Jeton CSRF obligatoire sur toute restauration. */
    private function guard(): bool
    {
        $data = $this->app->request()->data->getData();

        $token = $this->session === null ? null : $this->session->get('csrf_token');

        $valid = isset($data['csrf_token'])
            && is_string($token)
            && is_string($data['csrf_token'])
            && hash_equals($token, $data['csrf_token']);

        if (!$valid) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return false;
        }

        return true;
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
     * @param array<string,mixed> $details
     */
    private function audit(string $targetType, int $targetId, array $details): void
    {
        if ($this->auditLogger === null) {
            return;
        }

        $ip = null;

        try {
            $requestIp = $this->app->request()->ip;
            $ip = $requestIp === '' ? null : $requestIp;
        } catch (\Throwable $e) {
            $ip = null;
        }

        $this->auditLogger->log(
            AuditLogger::ACTION_RESTORE,
            $this->currentUser->actor(),
            $targetType,
            $targetId,
            $details,
            $ip
        );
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
