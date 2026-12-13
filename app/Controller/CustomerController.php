<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\AuditLogger;
use App\Utils\CurrentUser;
use App\Utils\OrderStatus;
use App\Utils\OrderWriter;
use App\Utils\ProductPhoto;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;
use InvalidArgumentException;

/**
 * Espace client (/user) : catalogue, commandes du client, suivi.
 *
 * Monde séparé de celui du personnel — pas de barre latérale de gestion, pas
 * de permissions de gestion. Le client ne voit et ne touche que ses propres
 * commandes : chaque requête d'écriture passe son identifiant de session à
 * OrderWriter, qui refuse une commande qui n'est pas la sienne.
 *
 * Les pages sont fermées par App\Middleware\CustomerMiddleware.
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

    /** @var CurrentUser */
    private $currentUser;

    /** @var OrderWriter|null */
    private $orderWriter;

    /** @var AuditLogger|null */
    private $auditLogger;

    public function __construct(
        Engine $app,
        SimplePdo $db,
        ?Session $session = null,
        ?CurrentUser $currentUser = null,
        ?OrderWriter $orderWriter = null,
        ?AuditLogger $auditLogger = null
    ) {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
        $this->currentUser = $currentUser ?? new CurrentUser($session);
        $this->orderWriter = $orderWriter;
        $this->auditLogger = $auditLogger;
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

    /*
     * COMMANDES DU CLIENT
     */

    /** Formulaire de commande : produits disponibles et mode de réception. */
    public function orderForm(): void
    {
        $this->renderOrderForm([], null);
    }

    /**
     * Enregistre une commande pour le client connecté.
     *
     * Le client de la commande n'est jamais lu dans le formulaire : il vient
     * de la session, donc personne ne peut commander au nom d'un autre.
     */
    public function createOrder(): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $customerId = $this->customerId();

        if ($customerId === null) {
            $this->app->redirect('/user/connexion');
            return;
        }

        /** @var array<mixed,mixed> $quantities */
        $quantities = is_array($data['quantities'] ?? null) ? $data['quantities'] : [];

        $input = [
            'customer_id' => $customerId,
            'reception_type' => (string) ($data['reception_type'] ?? ''),
            'reception_date' => (string) ($data['reception_date'] ?? ''),
            'delivery_address' => (string) ($data['delivery_address'] ?? ''),
            'delivery_phone' => (string) ($data['delivery_phone'] ?? ''),
            'delivery_instructions' => (string) ($data['delivery_instructions'] ?? ''),
            'quantities' => $quantities,
        ];

        try {
            $orderId = $this->writer()->create($input, $this->currentUser->actor());
        } catch (InvalidArgumentException $e) {
            $this->renderOrderForm($data, $e->getMessage());
            return;
        }

        $this->app->redirect('/user/commandes/' . $orderId . '?message=creee');
    }

    /** Liste des commandes du client connecté. */
    public function orders(): void
    {
        $customerId = $this->customerId();

        if ($customerId === null) {
            $this->app->redirect('/user/connexion');
            return;
        }

        $rows = $this->db->fetchAll(
            'SELECT o.id, o.order_date, o.total_price, o.status, o.reception_type,
                    o.reception_date, COUNT(l.id) AS lines_count
             FROM orders o
             LEFT JOIN order_lines l ON l.order_id = o.id
             WHERE o.customer_id = ?
             GROUP BY o.id
             ORDER BY o.id DESC',
            [$customerId]
        );

        $orders = [];

        foreach ($rows as $row) {
            $data = $this->rowData($row);
            $status = strtoupper((string) ($data['status'] ?? ''));

            $orders[] = [
                'id' => (int) ($data['id'] ?? 0),
                'date' => $this->day($data['order_date'] ?? null),
                'total' => $this->money($data['total_price'] ?? 0),
                'status' => $status,
                'status_label' => OrderStatus::label($status),
                'reception' => $this->receptionLabel((string) ($data['reception_type'] ?? '')),
                'reception_date' => $this->day($data['reception_date'] ?? null),
                'lines_count' => (int) ($data['lines_count'] ?? 0),
            ];
        }

        $this->render('user/orders', 'Mes commandes', [
            'orders' => $orders,
            'message' => $this->flash(),
        ]);
    }

    /** Suivi d'une commande : lignes, réception et historique des statuts. */
    public function order(string $id): void
    {
        $customerId = $this->customerId();

        if ($customerId === null) {
            $this->app->redirect('/user/connexion');
            return;
        }

        $orderId = (int) $id;

        $row = $this->db->fetchRow(
            'SELECT id, order_date, total_price, status, reception_type, reception_date,
                    delivery_address, delivery_phone, delivery_instructions
             FROM orders
             WHERE id = ? AND customer_id = ?',
            [$orderId, $customerId]
        );

        if ($row === null) {
            $this->app->halt(404, 'Commande introuvable.');
            return;
        }

        $data = $this->rowData($row);
        $status = strtoupper((string) ($data['status'] ?? ''));

        $lines = [];

        foreach ($this->db->fetchAll(
            'SELECT l.quantity, l.unit_price, p.id AS product_id, p.name
             FROM order_lines l
             INNER JOIN products p ON p.id = l.product_id
             WHERE l.order_id = ?
             ORDER BY p.name ASC',
            [$orderId]
        ) as $lineRow) {
            $line = $this->rowData($lineRow);
            $quantity = (int) ($line['quantity'] ?? 0);
            $price = (int) ($line['unit_price'] ?? 0);

            $lines[] = [
                'product_id' => (int) ($line['product_id'] ?? 0),
                'name' => (string) ($line['name'] ?? ''),
                'quantity' => $quantity,
                'unit_price' => $this->money($price),
                'total' => $this->money($price * $quantity),
            ];
        }

        $receptionDate = (string) ($data['reception_date'] ?? '');

        $this->render('user/order', 'Commande n°' . $orderId, [
            'order' => [
                'id' => $orderId,
                'date' => $this->day($data['order_date'] ?? null),
                'total' => $this->money($data['total_price'] ?? 0),
                'status' => $status,
                'status_label' => OrderStatus::label($status),
                'reception_type' => (string) ($data['reception_type'] ?? ''),
                'reception' => $this->receptionLabel((string) ($data['reception_type'] ?? '')),
                'reception_date' => $this->day($receptionDate),
                'reception_date_input' => $receptionDate === ''
                    ? ''
                    : substr(str_replace(' ', 'T', $receptionDate), 0, 16),
                'delivery_address' => (string) ($data['delivery_address'] ?? ''),
                'delivery_phone' => (string) ($data['delivery_phone'] ?? ''),
                'delivery_instructions' => (string) ($data['delivery_instructions'] ?? ''),
            ],
            'lines' => $lines,
            'history' => $this->statusHistory($orderId),
            'receptionTypes' => $this->receptionTypes(),
            // Le client ne décide que de deux choses : annuler, ou corriger sa
            // réception tant que la commande n'est pas confirmée.
            'canCancel' => OrderStatus::canTransition($status, OrderStatus::ANNULEE),
            'canEditReception' => in_array(
                $status,
                [OrderStatus::EN_ATTENTE_PAIEMENT, OrderStatus::EN_ATTENTE_CONFIRMATION],
                true
            ),
            'message' => $this->flash(),
            'error' => null,
        ]);
    }

    /** Annulation d'une commande par son propre client. */
    public function cancelOrder(string $id): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $customerId = $this->customerId();

        if ($customerId === null) {
            $this->app->redirect('/user/connexion');
            return;
        }

        $orderId = (int) $id;

        try {
            $oldStatus = $this->writer()->changeStatus(
                $orderId,
                OrderStatus::ANNULEE,
                'Annulation par le client',
                $this->currentUser->actor(),
                $customerId
            );
        } catch (InvalidArgumentException $e) {
            $this->app->halt(400, $e->getMessage());
            return;
        }

        $this->audit($orderId, $oldStatus, OrderStatus::ANNULEE);

        $this->app->redirect('/user/commandes/' . $orderId . '?message=annulee');
    }

    /** Correction du mode, de la date ou de l'adresse de réception. */
    public function updateReception(string $id): void
    {
        $data = $this->app->request()->data->getData();

        if (!$this->checkCsrf($data)) {
            $this->app->halt(403, 'Jeton de sécurité invalide.');
            return;
        }

        $customerId = $this->customerId();

        if ($customerId === null) {
            $this->app->redirect('/user/connexion');
            return;
        }

        $orderId = (int) $id;

        try {
            $this->writer()->updateReception(
                $orderId,
                [
                    'reception_type' => (string) ($data['reception_type'] ?? ''),
                    'reception_date' => (string) ($data['reception_date'] ?? ''),
                    'delivery_address' => (string) ($data['delivery_address'] ?? ''),
                    'delivery_phone' => (string) ($data['delivery_phone'] ?? ''),
                    'delivery_instructions' => (string) ($data['delivery_instructions'] ?? ''),
                ],
                $this->currentUser->actor(),
                $customerId
            );
        } catch (InvalidArgumentException $e) {
            $this->app->halt(400, $e->getMessage());
            return;
        }

        $this->app->redirect('/user/commandes/' . $orderId . '?message=reception');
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

    /**
     * Formulaire de commande, avec la saisie conservée en cas d'erreur.
     *
     * @param array<string,mixed> $input
     */
    private function renderOrderForm(array $input, ?string $error): void
    {
        /** @var array<mixed,mixed> $quantities */
        $quantities = is_array($input['quantities'] ?? null) ? $input['quantities'] : [];

        $products = [];

        foreach ($this->db->fetchAll(
            'SELECT p.id, p.name, p.price, p.quantity, c.name AS category
             FROM products p
             INNER JOIN categories c ON c.id = p.category_id AND c.deleted_at IS NULL
             WHERE p.deleted_at IS NULL AND p.available = 1 AND p.quantity > 0
             ORDER BY c.name ASC, p.name ASC'
        ) as $row) {
            $data = $this->rowData($row);
            $id = (int) ($data['id'] ?? 0);

            $products[] = [
                'id' => $id,
                'name' => (string) ($data['name'] ?? ''),
                'category' => (string) ($data['category'] ?? ''),
                'price' => $this->money($data['price'] ?? 0),
                'stock' => (int) ($data['quantity'] ?? 0),
                'quantity' => isset($quantities[$id]) && is_numeric($quantities[$id])
                    ? (int) $quantities[$id]
                    : 0,
            ];
        }

        $this->render('user/order-form', 'Commander', [
            'products' => $products,
            'receptionTypes' => $this->receptionTypes(),
            'input' => [
                'reception_type' => (string) ($input['reception_type'] ?? 'RETRAIT'),
                'reception_date' => (string) ($input['reception_date'] ?? ''),
                'delivery_address' => (string) ($input['delivery_address'] ?? ''),
                'delivery_phone' => (string) ($input['delivery_phone'] ?? ''),
                'delivery_instructions' => (string) ($input['delivery_instructions'] ?? ''),
            ],
            'error' => $error,
        ]);
    }

    /**
     * Historique des statuts d'une commande, du plus récent au plus ancien.
     *
     * @return array<int,array<string,string>>
     */
    private function statusHistory(int $orderId): array
    {
        $history = [];

        foreach ($this->db->fetchAll(
            'SELECT old_status, new_status, comment, created_at
             FROM order_status_history
             WHERE order_id = ?
             ORDER BY id DESC',
            [$orderId]
        ) as $row) {
            $data = $this->rowData($row);
            $old = (string) ($data['old_status'] ?? '');

            $history[] = [
                'from' => $old === '' ? '' : OrderStatus::label($old),
                'to' => OrderStatus::label((string) ($data['new_status'] ?? '')),
                'comment' => (string) ($data['comment'] ?? ''),
                'date' => $this->day($data['created_at'] ?? null),
            ];
        }

        return $history;
    }

    /**
     * Modes de réception proposés au client.
     *
     * @return array<string,string>
     */
    private function receptionTypes(): array
    {
        return [
            'RETRAIT' => 'Retrait en boutique',
            'LIVRAISON' => 'Livraison à domicile',
        ];
    }

    private function receptionLabel(string $type): string
    {
        $types = $this->receptionTypes();

        return $types[strtoupper($type)] ?? $type;
    }

    private function customerId(): ?int
    {
        return $this->currentUser->customerId();
    }

    private function writer(): OrderWriter
    {
        if ($this->orderWriter === null) {
            $this->orderWriter = new OrderWriter($this->db);
        }

        return $this->orderWriter;
    }

    /** Inscrit le changement de statut au journal des actions sensibles. */
    private function audit(int $orderId, string $oldStatus, string $newStatus): void
    {
        if ($this->auditLogger === null) {
            return;
        }

        $this->auditLogger->log(
            AuditLogger::ACTION_ORDER_STATUS_CHANGED,
            $this->currentUser->actor(),
            'orders',
            $orderId,
            [
                'ancien_statut' => $oldStatus,
                'nouveau_statut' => $newStatus,
                'origine' => 'espace client',
            ]
        );
    }

    /** Message court passé par la redirection après une écriture. */
    private function flash(): ?string
    {
        $key = trim((string) ($this->app->request()->query['message'] ?? ''));

        $messages = [
            'creee' => 'Votre commande est enregistrée. Nous vous confirmons la suite rapidement.',
            'annulee' => 'Votre commande est annulée.',
            'reception' => 'Vos informations de réception sont enregistrées.',
        ];

        return $messages[$key] ?? null;
    }

    /**
     * @param array<string,mixed> $data
     */
    private function checkCsrf(array $data): bool
    {
        if ($this->session === null) {
            return false;
        }

        $expected = $this->session->get('csrf_token');
        $given = (string) ($data['csrf_token'] ?? '');

        return is_string($expected)
            && $expected !== ''
            && $given !== ''
            && hash_equals($expected, $given);
    }

    /**
     * @param mixed $value
     */
    private function day($value): string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return '';
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? $value : date('d/m/Y H:i', $timestamp);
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
