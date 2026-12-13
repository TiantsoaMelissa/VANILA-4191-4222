<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\CustomerController;
use flight\database\SimplePdo;
use flight\Engine;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeRequest;
use Tests\Support\FakeSession;
use Tests\Support\RequiresSqlite;

/**
 * Catalogue de l'espace client : lecture seule, et seulement ce qui est en vente.
 */
class CustomerControllerTest extends TestCase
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
            description TEXT,
            price INTEGER,
            quantity INTEGER,
            available INTEGER DEFAULT 1,
            photo TEXT DEFAULT NULL,
            deleted_at TEXT DEFAULT NULL
        )');

        $db->exec("INSERT INTO categories (id, name, deleted_at) VALUES
            (1, 'Gâteaux', NULL),
            (2, 'Archive', '2026-12-01 10:00:00')");

        $db->exec("INSERT INTO products (id, category_id, name, description, price, quantity, available, deleted_at) VALUES
            (1, 1, 'Forêt noire', 'Chocolat et cerises', 45000, 4, 1, NULL),
            (2, 1, 'Éclair', 'Crème pâtissière', 4000, 0, 1, NULL),
            (3, 1, 'Retiré de la vente', '', 1000, 5, 0, NULL),
            (4, 1, 'Supprimé', '', 1000, 5, 1, '2026-12-01 10:00:00'),
            (5, 2, 'Catégorie archivée', '', 1000, 5, 1, NULL)");

        return $db;
    }

    /**
     * @param array<string,mixed> $query
     * @return Engine&\PHPUnit\Framework\MockObject\MockObject
     */
    private function engine(array $query = [])
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'halt', 'request'])
            ->getMock();

        $app->method('request')->willReturn(FakeRequest::make('GET', [], $query));

        return $app;
    }

    private function controller(Engine $app, SimplePdo $db): CustomerController
    {
        return new CustomerController($app, $db, FakeSession::withValues($this, [
            'customer_id' => 9,
            'customer_username' => 'Soa',
            'csrf_token' => 'jeton-de-test',
        ]));
    }

    public function testCatalogueShowsOnlyProductsOnSale(): void
    {
        $app = $this->engine();

        $app->expects($this->once())
            ->method('render')
            ->with(
                'user/catalog',
                $this->callback(static function (array $data): bool {
                    $names = array_column($data['products'], 'name');

                    // Tri alphabétique de SQLite : les accents passent après
                    // les lettres non accentuées (ordre des octets UTF-8).
                    return $names === ['Forêt noire', 'Éclair']
                        && $data['pagination']['total'] === 2
                        && count($data['categories']) === 1
                        && $data['customer']['name'] === 'Soa';
                })
            );

        $this->controller($app, $this->schema())->catalog();
    }

    public function testCatalogueMarksAProductWithoutStock(): void
    {
        $app = $this->engine(['search' => 'Éclair']);

        $app->expects($this->once())
            ->method('render')
            ->with(
                'user/catalog',
                $this->callback(static function (array $data): bool {
                    return count($data['products']) === 1
                        && $data['products'][0]['in_stock'] === false
                        && $data['products'][0]['price'] === '4 000 Ar';
                })
            );

        $this->controller($app, $this->schema())->catalog();
    }

    public function testCatalogueFiltersByCategory(): void
    {
        $app = $this->engine(['category' => '2']);

        $app->expects($this->once())
            ->method('render')
            ->with(
                'user/catalog',
                $this->callback(static function (array $data): bool {
                    // La catégorie archivée ne sort rien.
                    return $data['products'] === [] && $data['pagination']['total'] === 0;
                })
            );

        $this->controller($app, $this->schema())->catalog();
    }

    public function testProductPageShowsTheProduct(): void
    {
        $app = $this->engine();

        $app->expects($this->once())
            ->method('render')
            ->with(
                'user/product',
                $this->callback(static function (array $data): bool {
                    return $data['product']['name'] === 'Forêt noire'
                        && $data['product']['price'] === '45 000 Ar'
                        && $data['product']['in_stock'] === true;
                })
            );

        $app->expects($this->never())->method('halt');

        $this->controller($app, $this->schema())->product('1');
    }

    public function testAProductOutOfTheCatalogueIsNotFound(): void
    {
        foreach (['3', '4', '5', '99'] as $id) {
            $app = $this->engine();
            $app->expects($this->once())->method('halt')->with(404, $this->stringContains('introuvable'));
            $app->expects($this->never())->method('render');

            $this->controller($app, $this->schema())->product($id);
        }
    }
}
