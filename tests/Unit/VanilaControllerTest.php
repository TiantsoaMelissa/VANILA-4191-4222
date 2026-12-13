<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\VanilaController;
use flight\Engine;
use PHPUnit\Framework\TestCase;
use flight\database\SimplePdo;
use Tests\Support\FakeRequest;
use Tests\Support\RequiresSqlite;

class VanilaControllerTest extends TestCase
{
    use RequiresSqlite;

    public function testDashboardRendersDemoDataAndManagerPermissions(): void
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
                        && $data['demoData'] === true
                        && $data['permissions']['manage_clients'] === true
                        && $data['permissions']['manage_users'] === false;
                })
            );

        (new VanilaController($app))->dashboard();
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
            telephone TEXT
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
