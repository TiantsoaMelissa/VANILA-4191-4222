<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\VanilaController;
use flight\Engine;
use PHPUnit\Framework\TestCase;
use flight\database\SimplePdo;
use Tests\Support\FakeRequest;
use Tests\Support\FakeSession;
use Tests\Support\RequiresSqlite;

class VanilaControllerTest extends TestCase
{
    use RequiresSqlite;

    public function testProductsLowStockFilterUsesConfiguredThresholdAndKeepsQuantity(): void
    {
        $db = $this->sqlite();
        $db->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT, deleted_at TEXT)');
        $db->exec('CREATE TABLE products (id INTEGER PRIMARY KEY, category_id INTEGER, name TEXT, price REAL, quantity INTEGER, available INTEGER, photo TEXT, created_at TEXT, deleted_at TEXT)');
        $db->exec("INSERT INTO categories VALUES (1, 'Gâteaux', NULL)");
        $db->exec("INSERT INTO products VALUES (1, 1, 'Bas', 1000, 3, 1, NULL, '2026-01-01', NULL), (2, 1, 'Normal', 1000, 9, 1, NULL, '2026-01-02', NULL), (3, 1, 'Indispo', 1000, 1, 0, NULL, '2026-01-03', NULL)");
        $app = $this->getMockBuilder(Engine::class)->disableOriginalConstructor()->addMethods(['render', 'request'])->getMock();
        $app->method('request')->willReturn(FakeRequest::make('GET', [], ['filter' => 'low_stock']));
        $app->expects($this->once())->method('render')->with('products/index', $this->callback(static function (array $data): bool {
            return array_column($data['products'], 'name') === ['Bas']
                && $data['products'][0]['quantity'] === 3
                && $data['filters']['filter'] === 'low_stock';
        }));

        (new VanilaController($app, $db))->products();
    }

    public function testOrdersLateFilterUsesDashboardThresholdOnServer(): void
    {
        $db = $this->sqlite();
        $db->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY, username TEXT)');
        $db->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, customer_id INTEGER, order_date TEXT, reception_date TEXT, total_price INTEGER, status TEXT)');
        $db->exec("INSERT INTO customers VALUES (1, 'Client')");
        $past = date('Y-m-d H:i:s', time() - 86400);
        $future = date('Y-m-d H:i:s', time() + 86400);
        $db->exec("INSERT INTO orders VALUES (1, 1, '$past', '$past', 1000, 'CONFIRMEE'), (2, 1, '$past', '$future', 2000, 'CONFIRMEE'), (3, 1, '$past', '$past', 3000, 'TERMINEE')");
        $app = $this->getMockBuilder(Engine::class)->disableOriginalConstructor()->addMethods(['render', 'request'])->getMock();
        $app->method('request')->willReturn(FakeRequest::make('GET', [], ['filter' => 'late']));
        $app->expects($this->once())->method('render')->with('orders/index', $this->callback(static function (array $data): bool {
            return array_column($data['orders'], 'id') === [1] && $data['filter'] === 'late';
        }));

        (new VanilaController($app, $db))->orders();
    }

    public function testAnonymousSessionGetsNoPermission(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render'])
            ->getMock();

        $app->expects($this->once())
            ->method('render')
            ->with(
                'dashboard',
                $this->callback(static function (array $data): bool {
                    return $data['title'] === 'Tableau de bord'
                        && $data['permissions']['manage_clients'] === false
                        && $data['permissions']['manage_products'] === false
                        && $data['permissions']['view_dashboard'] === false
                        && $data['account']['kind'] === 'guest';
                })
            );

        (new VanilaController($app))->dashboard();
    }

    public function testManagerSessionGetsTheManagementPermissions(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render'])
            ->getMock();

        $app->expects($this->once())
            ->method('render')
            ->with(
                'dashboard',
                $this->callback(static function (array $data): bool {
                    return $data['permissions']['manage_clients'] === true
                        && $data['permissions']['manage_categories'] === true
                        && $data['permissions']['manage_users'] === false
                        && $data['account']['kind'] === 'staff'
                        && $data['account']['name'] === 'lova'
                        && $data['account']['initials'] === 'L';
                })
            );

        $session = FakeSession::withValues($this, [
            'user_id' => 2,
            'user_username' => 'lova',
            'user_role' => 'GESTIONNAIRE',
        ]);

        (new VanilaController($app, null, $session))->dashboard();
    }

    public function testCustomerSessionIsShownAsACustomer(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render'])
            ->getMock();

        $app->expects($this->once())
            ->method('render')
            ->with(
                'dashboard',
                $this->callback(static function (array $data): bool {
                    return $data['account']['kind'] === 'customer'
                        && $data['account']['name'] === 'Rakoto Soa'
                        && $data['account']['initials'] === 'RS'
                        && $data['permissions']['manage_clients'] === false;
                })
            );

        $session = FakeSession::withValues($this, [
            'customer_id' => 9,
            'customer_username' => 'Rakoto Soa',
        ]);

        (new VanilaController($app, null, $session))->dashboard();
    }

    public function testStaffRegistrationIsSentToTheCustomerPortal(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['redirect'])
            ->getMock();

        $app->expects($this->exactly(2))
            ->method('redirect')
            ->withConsecutive(['/user/inscription'], ['/user/mot-de-passe-oublie']);

        $controller = new VanilaController($app);
        $controller->register();
        $controller->forgotPassword();
    }


    public function testOrderFormRendersProductsAndClients(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render'])
            ->getMock();

        $db = $this->sqlite();

        $db->exec('CREATE TABLE customers (
            id INTEGER PRIMARY KEY,
            username TEXT,
            telephone TEXT,
            deleted_at TEXT DEFAULT NULL
        )');

        $db->exec('CREATE TABLE products (
            id INTEGER PRIMARY KEY,
            name TEXT,
            price REAL,
            quantity INTEGER,
            deleted_at TEXT,
            available INTEGER
        )');

        $db->exec("INSERT INTO customers (id, username, telephone) VALUES
            (1, 'Client A', '0340000001'),
            (2, 'Client B', '0340000002')");

        $db->exec("INSERT INTO products (id, name, price, quantity, deleted_at, available) VALUES
            (1, 'Produit A', 1000, 10, NULL, 1),
            (2, 'Produit B', 2000, 20, NULL, 1),
            (3, 'Produit C', 3000, 30, NULL, 1)");

        $app->expects($this->once())
            ->method('render')
            ->with(
                'orders/form',
                $this->callback(static function (array $data): bool {
                    return count($data['clients']) === 2
                        && count($data['products']) === 3
                        && $data['demoData'] === false;
                })
            );

        (new VanilaController($app, $db))->orderForm();
    }


    public function testStaffLoginFormUsesAuthenticationLayoutContract(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request'])
            ->getMock();

        $app->method('request')->willReturn(FakeRequest::make('GET'));

        $app->expects($this->once())
            ->method('render')
            ->with('auth/staff-login', [
                'title' => 'Connexion',
                'csrf_token' => '',
                'error' => null,
            ]);

        (new VanilaController($app))->login();
    }
}
