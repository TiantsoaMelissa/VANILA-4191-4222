<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Config;
use App\Utils\DashboardAlerts;
use App\Utils\OrderStatus;
use flight\database\SimplePdo;
use PHPUnit\Framework\TestCase;
use Tests\Support\RequiresSqlite;

class DashboardAlertsTest extends TestCase
{
    use RequiresSqlite;

    private function schema(): SimplePdo
    {
        $db = $this->sqlite();

        $db->exec('CREATE TABLE categories (
            id INTEGER PRIMARY KEY,
            name TEXT,
            deleted_at TEXT DEFAULT NULL
        )');

        $db->exec('CREATE TABLE products (
            id INTEGER PRIMARY KEY,
            category_id INTEGER,
            name TEXT,
            quantity INTEGER,
            available INTEGER DEFAULT 1,
            deleted_at TEXT DEFAULT NULL
        )');

        $db->exec('CREATE TABLE customers (
            id INTEGER PRIMARY KEY,
            username TEXT,
            deleted_at TEXT DEFAULT NULL
        )');

        $db->exec('CREATE TABLE orders (
            id INTEGER PRIMARY KEY,
            customer_id INTEGER,
            status TEXT,
            total_price INTEGER DEFAULT 0,
            reception_date TEXT,
            order_date TEXT
        )');

        $db->exec("INSERT INTO categories (id, name) VALUES (1, 'Gâteaux')");

        $db->exec("INSERT INTO products (id, category_id, name, quantity, available, deleted_at) VALUES
            (1, 1, 'Rupture', 0, 1, NULL),
            (2, 1, 'Stock bas', 3, 1, NULL),
            (3, 1, 'Stock correct', 40, 1, NULL),
            (4, 1, 'Indisponible', 0, 0, NULL),
            (5, 1, 'Supprimé', 0, 1, '2026-12-01 10:00:00')");

        $db->exec("INSERT INTO customers (id, username, deleted_at) VALUES
            (1, 'Soa', NULL),
            (2, 'Naina', NULL),
            (3, 'Supprimé', '2026-12-01 10:00:00')");

        $past = date('Y-m-d H:i:s', time() - 86400);
        $future = date('Y-m-d H:i:s', time() + 86400);
        $today = date('Y-m-d H:i:s');

        $db->exec("INSERT INTO orders (id, customer_id, status, total_price, reception_date, order_date) VALUES
            (1, 1, '" . OrderStatus::CONFIRMEE . "', 10000, '" . $past . "', '" . $today . "'),
            (2, 1, '" . OrderStatus::EN_PREPARATION . "', 20000, '" . $past . "', '" . $today . "'),
            (3, 2, '" . OrderStatus::TERMINEE . "', 30000, '" . $past . "', '" . $today . "'),
            (4, 2, '" . OrderStatus::ANNULEE . "', 40000, '" . $past . "', '" . $today . "'),
            (5, 2, '" . OrderStatus::CONFIRMEE . "', 50000, '" . $future . "', '" . $today . "'),
            (6, 2, '" . OrderStatus::EN_ATTENTE_PAIEMENT . "', 60000, NULL, '" . $today . "')");

        return $db;
    }

    private function alerts(SimplePdo $db, ?Config $config = null): DashboardAlerts
    {
        return new DashboardAlerts($db, $config);
    }

    public function testLowStockUsesTheConfiguredThreshold(): void
    {
        $db = $this->schema();

        $products = $this->alerts($db)->lowStockProducts();

        // Seuil par défaut 5 : rupture (0) et stock bas (3), ni le produit
        // indisponible, ni le produit supprimé, ni le stock correct.
        $this->assertSame(['Rupture', 'Stock bas'], array_column($products, 'name'));
        $this->assertTrue($products[0]['out_of_stock']);
        $this->assertFalse($products[1]['out_of_stock']);
        $this->assertSame(2, $this->alerts($db)->lowStockCount());
    }

    public function testRaisingTheThresholdWidensTheAlert(): void
    {
        $db = $this->schema();

        $alerts = $this->alerts($db, new Config([
            'alerts' => ['low_stock_threshold' => 50],
        ]));

        $this->assertSame(50, $alerts->lowStockThreshold());
        $this->assertSame(3, $alerts->lowStockCount());
    }

    public function testAnInvalidThresholdFallsBackToTheDefault(): void
    {
        $db = $this->schema();

        $alerts = $this->alerts($db, new Config([
            'alerts' => ['low_stock_threshold' => 'beaucoup'],
        ]));

        $this->assertSame(DashboardAlerts::DEFAULT_LOW_STOCK_THRESHOLD, $alerts->lowStockThreshold());
    }

    public function testLateOrdersIgnoreFinishedCancelledAndFutureOrders(): void
    {
        $db = $this->schema();

        $late = $this->alerts($db)->lateOrders();

        $this->assertSame([1, 2], array_column($late, 'id'));
        $this->assertSame(2, $this->alerts($db)->lateOrderCount());
        $this->assertGreaterThanOrEqual(20, $late[0]['hours_late']);
    }

    public function testAGenerousGraceDelayClearsTheLateAlert(): void
    {
        $db = $this->schema();

        $alerts = $this->alerts($db, new Config([
            'alerts' => ['late_order_grace_hours' => 48],
        ]));

        $this->assertSame(48, $alerts->lateOrderGraceHours());
        $this->assertSame(0, $alerts->lateOrderCount());
        $this->assertSame([], $alerts->lateOrders());
    }

    public function testTotalsCountOnlyLiveRows(): void
    {
        $totals = $this->alerts($this->schema())->totals();

        $this->assertSame(2, $totals['clients']);      // le client supprimé ne compte pas
        $this->assertSame(5, $totals['orders']);       // la commande annulée ne compte pas
        $this->assertSame(1, $totals['pending']);      // en attente de paiement
        $this->assertSame(30000, $totals['revenue']);  // seules les commandes terminées
    }

    public function testWeeklyOrdersCoversSevenDays(): void
    {
        $weekly = $this->alerts($this->schema())->weeklyOrders();

        $this->assertCount(7, $weekly['labels']);
        $this->assertCount(7, $weekly['values']);
        // Les commandes du jeu de test sont datées d'aujourd'hui, dernier point.
        $this->assertSame(5, $weekly['values'][6]);
    }

    public function testMaxRowsLimitsTheDisplayedLines(): void
    {
        $db = $this->schema();

        $alerts = $this->alerts($db, new Config([
            'alerts' => ['low_stock_threshold' => 50, 'max_rows' => 1],
        ]));

        $this->assertCount(1, $alerts->lowStockProducts());
        // Le compteur reste complet, seule la liste est tronquée.
        $this->assertSame(3, $alerts->lowStockCount());
    }
}
