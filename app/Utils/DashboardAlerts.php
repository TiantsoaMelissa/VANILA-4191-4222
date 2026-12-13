<?php

declare(strict_types=1);

namespace App\Utils;

use flight\database\SimplePdo;

/**
 * Alertes et chiffres du tableau de bord.
 *
 * Toute la lecture SQL du tableau de bord vit ici, pour que le contrôleur
 * reste un assembleur. Deux alertes :
 *
 *   - stock bas      : produit actif dont la quantité passe sous le seuil
 *   - commande en retard : date de réception dépassée depuis plus que le
 *                      délai de tolérance, statut non terminal
 *
 * Les seuils viennent de la configuration (clé `alerts`), jamais du code
 * appelant : un seul endroit à changer.
 */
class DashboardAlerts
{
    public const DEFAULT_LOW_STOCK_THRESHOLD = 5;
    public const DEFAULT_OUT_OF_STOCK_THRESHOLD = 0;
    public const DEFAULT_LATE_ORDER_GRACE_HOURS = 2;
    public const DEFAULT_MAX_ROWS = 5;

    /** @var SimplePdo */
    private $db;

    /** @var Config|null */
    private $config;

    public function __construct(SimplePdo $db, ?Config $config = null)
    {
        $this->db = $db;
        $this->config = $config;
    }

    /** Seuil de stock bas (quantité restante incluse dans l'alerte). */
    public function lowStockThreshold(): int
    {
        return $this->intSetting('alerts.low_stock_threshold', self::DEFAULT_LOW_STOCK_THRESHOLD, 0);
    }

    /** En dessous ou égal à ce seuil, le produit est « en rupture ». */
    public function outOfStockThreshold(): int
    {
        return $this->intSetting('alerts.out_of_stock_threshold', self::DEFAULT_OUT_OF_STOCK_THRESHOLD, 0);
    }

    /** Tolérance avant de déclarer une commande en retard. */
    public function lateOrderGraceHours(): int
    {
        return $this->intSetting('alerts.late_order_grace_hours', self::DEFAULT_LATE_ORDER_GRACE_HOURS, 0);
    }

    /** Nombre de lignes affichées par alerte. */
    public function maxRows(): int
    {
        return $this->intSetting('alerts.max_rows', self::DEFAULT_MAX_ROWS, 1);
    }

    /**
     * Produits actifs dont le stock est au niveau d'alerte.
     *
     * @return array<int,array{id:int,name:string,quantity:int,category:string,out_of_stock:bool}>
     */
    public function lowStockProducts(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT p.id, p.name, p.quantity, c.name AS category
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id AND c.deleted_at IS NULL
             WHERE p.deleted_at IS NULL
               AND p.available = 1
               AND p.quantity <= ?
             ORDER BY p.quantity ASC, p.name ASC
             LIMIT ' . $this->maxRows(),
            [$this->lowStockThreshold()]
        );

        $products = [];
        $outOfStock = $this->outOfStockThreshold();

        foreach ($rows as $row) {
            $data = $this->rowData($row);
            $quantity = (int) ($data['quantity'] ?? 0);

            $products[] = [
                'id' => (int) ($data['id'] ?? 0),
                'name' => (string) ($data['name'] ?? ''),
                'quantity' => $quantity,
                'category' => (string) ($data['category'] ?? ''),
                'out_of_stock' => $quantity <= $outOfStock,
            ];
        }

        return $products;
    }

    /** Nombre total de produits au niveau d'alerte (sans la limite d'affichage). */
    public function lowStockCount(): int
    {
        return $this->count(
            'SELECT COUNT(*) AS total
             FROM products
             WHERE deleted_at IS NULL AND available = 1 AND quantity <= ?',
            [$this->lowStockThreshold()]
        );
    }

    /**
     * Commandes dont la date de réception est dépassée et qui ne sont ni
     * terminées ni annulées.
     *
     * @return array<int,array{id:int,client:string,status:string,reception_date:string,hours_late:int}>
     */
    public function lateOrders(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT o.id, o.status, o.reception_date, c.username AS client
             FROM orders o
             LEFT JOIN customers c ON c.id = o.customer_id
             WHERE o.status NOT IN (?, ?)
               AND o.reception_date IS NOT NULL
               AND o.reception_date < ?
             ORDER BY o.reception_date ASC
             LIMIT ' . $this->maxRows(),
            [OrderStatus::TERMINEE, OrderStatus::ANNULEE, $this->lateThreshold()]
        );

        $orders = [];
        $now = time();

        foreach ($rows as $row) {
            $data = $this->rowData($row);
            $receptionDate = (string) ($data['reception_date'] ?? '');
            $timestamp = strtotime($receptionDate);

            $orders[] = [
                'id' => (int) ($data['id'] ?? 0),
                'client' => (string) ($data['client'] ?? ''),
                'status' => OrderStatus::label((string) ($data['status'] ?? '')),
                'reception_date' => $receptionDate,
                'hours_late' => $timestamp === false ? 0 : (int) floor(($now - $timestamp) / 3600),
            ];
        }

        return $orders;
    }

    /** Nombre total de commandes en retard. */
    public function lateOrderCount(): int
    {
        return $this->count(
            'SELECT COUNT(*) AS total
             FROM orders
             WHERE status NOT IN (?, ?)
               AND reception_date IS NOT NULL
               AND reception_date < ?',
            [OrderStatus::TERMINEE, OrderStatus::ANNULEE, $this->lateThreshold()]
        );
    }

    /**
     * Chiffres de tête : clients actifs, commandes, en attente, chiffre
     * d'affaires encaissé (paiements réussis).
     *
     * @return array{clients:int,orders:int,pending:int,revenue:int}
     */
    public function totals(): array
    {
        $pending = [
            OrderStatus::EN_ATTENTE_PAIEMENT,
            OrderStatus::EN_ATTENTE_CONFIRMATION,
        ];

        return [
            'clients' => $this->count('SELECT COUNT(*) AS total FROM customers WHERE deleted_at IS NULL'),
            'orders' => $this->count(
                'SELECT COUNT(*) AS total FROM orders WHERE status <> ?',
                [OrderStatus::ANNULEE]
            ),
            'pending' => $this->count(
                'SELECT COUNT(*) AS total FROM orders WHERE status IN (?, ?)',
                $pending
            ),
            'revenue' => $this->count(
                'SELECT COALESCE(SUM(total_price), 0) AS total FROM orders WHERE status = ?',
                [OrderStatus::TERMINEE]
            ),
        ];
    }

    /**
     * Commandes par jour sur les sept derniers jours (aujourd'hui en dernier).
     *
     * @return array{labels:array<int,string>,values:array<int,int>}
     */
    public function weeklyOrders(): array
    {
        $days = ['Dim', 'Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam'];
        $labels = [];
        $values = [];

        for ($offset = 6; $offset >= 0; $offset--) {
            $day = strtotime('-' . $offset . ' day');
            $date = date('Y-m-d', $day === false ? time() : $day);

            $labels[] = $days[(int) date('w', $day === false ? time() : $day)];
            $values[] = $this->count(
                'SELECT COUNT(*) AS total
                 FROM orders
                 WHERE status <> ? AND date(order_date) = ?',
                [OrderStatus::ANNULEE, $date]
            );
        }

        return [
            'labels' => $labels,
            'values' => $values,
        ];
    }

    /**
     * Dernières commandes enregistrées, pour le bloc « activité récente ».
     *
     * @return array<int,array{id:int,client:string,status:string,date:string}>
     */
    public function recentOrders(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT o.id, o.status, o.order_date, c.username AS client
             FROM orders o
             LEFT JOIN customers c ON c.id = o.customer_id
             ORDER BY o.order_date DESC, o.id DESC
             LIMIT ' . $this->maxRows()
        );

        $orders = [];

        foreach ($rows as $row) {
            $data = $this->rowData($row);

            $orders[] = [
                'id' => (int) ($data['id'] ?? 0),
                'client' => (string) ($data['client'] ?? ''),
                'status' => OrderStatus::label((string) ($data['status'] ?? '')),
                'date' => (string) ($data['order_date'] ?? ''),
            ];
        }

        return $orders;
    }

    /** Instant avant lequel une commande non terminée est en retard. */
    private function lateThreshold(): string
    {
        return date('Y-m-d H:i:s', time() - ($this->lateOrderGraceHours() * 3600));
    }

    /**
     * @param array<int,mixed> $params
     */
    private function count(string $sql, array $params = []): int
    {
        $row = $this->db->fetchRow($sql, $params);

        if ($row === null) {
            return 0;
        }

        return (int) ($this->rowData($row)['total'] ?? 0);
    }

    private function intSetting(string $key, int $default, int $minimum): int
    {
        if ($this->config === null) {
            return $default;
        }

        $value = $this->config->get($key, $default);

        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            return $default;
        }

        return max($minimum, (int) $value);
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
