<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\TrashController;
use App\Utils\CurrentUser;
use flight\database\SimplePdo;
use flight\Engine;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeRequest;
use Tests\Support\FakeSession;
use Tests\Support\RequiresSqlite;

class TrashControllerTest extends TestCase
{
    use RequiresSqlite;

    private const DELETED_AT = '2026-12-13 10:00:00';

    private function schema(): SimplePdo
    {
        $db = $this->sqlite();

        $db->exec('CREATE TABLE categories (
            id INTEGER PRIMARY KEY,
            name TEXT,
            description TEXT,
            deleted_at TEXT DEFAULT NULL
        )');

        $db->exec('CREATE TABLE products (
            id INTEGER PRIMARY KEY,
            category_id INTEGER,
            name TEXT,
            photo TEXT DEFAULT NULL,
            deleted_at TEXT DEFAULT NULL
        )');

        $db->exec('CREATE TABLE customers (
            id INTEGER PRIMARY KEY,
            username TEXT,
            telephone TEXT,
            deleted_at TEXT DEFAULT NULL
        )');

        $db->exec('CREATE TABLE orders (
            id INTEGER PRIMARY KEY,
            customer_id INTEGER
        )');

        $db->exec('CREATE TABLE customer_email_verifications (
            id INTEGER PRIMARY KEY,
            customer_id INTEGER
        )');

        $db->exec('CREATE TABLE customer_password_resets (
            id INTEGER PRIMARY KEY,
            customer_id INTEGER
        )');

        $db->exec('CREATE TABLE order_lines (
            id INTEGER PRIMARY KEY,
            order_id INTEGER,
            product_id INTEGER,
            quantity INTEGER
        )');

        $db->exec("INSERT INTO categories (id, name, deleted_at) VALUES
            (1, 'Gâteaux', NULL),
            (2, 'Viennoiseries', '" . self::DELETED_AT . "')");

        // Produit 2 : parti à la corbeille avec sa catégorie (même horodatage).
        // Produit 3 : supprimé séparément, il doit y rester.
        $db->exec("INSERT INTO products (id, category_id, name, deleted_at) VALUES
            (1, 1, 'Éclair', NULL),
            (2, 2, 'Croissant', '" . self::DELETED_AT . "'),
            (3, 2, 'Pain au chocolat', '2026-12-01 08:00:00')");

        $db->exec("INSERT INTO customers (id, username, telephone, deleted_at) VALUES
            (1, 'Soa', '0340000001', NULL),
            (2, 'Naina', '0340000002', '" . self::DELETED_AT . "')");

        $db->exec('INSERT INTO orders (id, customer_id) VALUES (1, 2), (2, 2)');

        return $db;
    }

    /**
     * @param array<string,mixed> $post
     * @return Engine&\PHPUnit\Framework\MockObject\MockObject
     */
    private function engine(array $post = [])
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'redirect', 'halt', 'request'])
            ->getMock();

        $app->method('request')->willReturn(FakeRequest::make('POST', $post));

        return $app;
    }

    private function controller(Engine $app, SimplePdo $db): TrashController
    {
        $session = FakeSession::withValues($this, [
            'csrf_token' => 'jeton-de-test',
            'user_id' => 1,
            'user_username' => 'mia',
            'user_role' => CurrentUser::ROLE_ADMINISTRATEUR,
        ]);

        return new TrashController($app, $db, $session, new CurrentUser($session));
    }

    private function managerController(Engine $app, SimplePdo $db): TrashController
    {
        $session = FakeSession::withValues($this, [
            'csrf_token' => 'jeton-de-test',
            'user_id' => 2,
            'user_username' => 'lova',
            'user_role' => CurrentUser::ROLE_GESTIONNAIRE,
        ]);

        return new TrashController($app, $db, $session, new CurrentUser($session));
    }

    public function testIndexListsEveryDeletedItem(): void
    {
        $db = $this->schema();
        $app = $this->engine();

        $app->expects($this->once())
            ->method('render')
            ->with(
                'trash/index',
                $this->callback(static function (array $data): bool {
                    return count($data['products']) === 2
                        && count($data['clients']) === 1
                        && count($data['categories']) === 1
                        && $data['total'] === 4
                        && $data['clients'][0]['orders'] === 2
                        && $data['categories'][0]['products'] === 1;
                })
            );

        $this->controller($app, $db)->index();
    }

    public function testRestoringACategoryBringsBackOnlyItsCascadedProducts(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test']);

        $app->expects($this->once())->method('redirect')->with('/admin/corbeille');
        $app->expects($this->never())->method('halt');

        $this->controller($app, $db)->restoreCategory('2');

        $this->assertNull($this->value($db, 'SELECT deleted_at FROM categories WHERE id = 2'));
        $this->assertNull($this->value($db, 'SELECT deleted_at FROM products WHERE id = 2'));
        $this->assertSame(
            '2026-12-01 08:00:00',
            $this->value($db, 'SELECT deleted_at FROM products WHERE id = 3')
        );
    }

    public function testRestoringAProductAlsoRestoresItsTrashedCategory(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test']);

        $app->expects($this->once())->method('redirect')->with('/admin/corbeille');

        // Produit 3 : supprimé seul, mais sa catégorie est à la corbeille.
        $this->controller($app, $db)->restoreProduct('3');

        $this->assertNull($this->value($db, 'SELECT deleted_at FROM products WHERE id = 3'));
        $this->assertNull($this->value($db, 'SELECT deleted_at FROM categories WHERE id = 2'));
        // La restauration en chaîne ne ramène pas les autres produits.
        $this->assertSame(
            self::DELETED_AT,
            $this->value($db, 'SELECT deleted_at FROM products WHERE id = 2')
        );
    }

    public function testRestoringAClientKeepsItsOrders(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test']);

        $app->expects($this->once())->method('redirect')->with('/admin/corbeille');

        $this->controller($app, $db)->restoreClient('2');

        $this->assertNull($this->value($db, 'SELECT deleted_at FROM customers WHERE id = 2'));
        $this->assertSame('2', (string) $this->value($db, 'SELECT COUNT(*) AS c FROM orders WHERE customer_id = 2'));
    }

    public function testRestoreWithoutCsrfTokenIsRefused(): void
    {
        $db = $this->schema();
        $app = $this->engine();

        $app->expects($this->once())->method('halt')->with(403, $this->stringContains('sécurité'));
        $app->expects($this->never())->method('redirect');

        $this->controller($app, $db)->restoreCategory('2');

        $this->assertSame(
            self::DELETED_AT,
            $this->value($db, 'SELECT deleted_at FROM categories WHERE id = 2')
        );
    }

    public function testRestoringSomethingThatIsNotInTheTrashIsANotFound(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test']);

        $app->expects($this->once())->method('halt')->with(404, $this->stringContains('corbeille'));

        $this->controller($app, $db)->restoreCategory('1');
    }

    /**
     * Le niveau 3-2 réserve la suppression définitive à l'administrateur.
     */
    public function testAManagerCannotPurgeAnything(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test']);

        $app->expects($this->once())
            ->method('halt')
            ->with(403, $this->stringContains('administrateur'));

        $this->managerController($app, $db)->purgeCategory('2');

        $this->assertSame(
            self::DELETED_AT,
            $this->value($db, 'SELECT deleted_at FROM categories WHERE id = 2')
        );
    }

    public function testPurgingAClientWithoutOrdersRemovesTheRow(): void
    {
        $db = $this->schema();
        $db->exec('DELETE FROM orders');

        $app = $this->engine(['csrf_token' => 'jeton-de-test']);
        $app->expects($this->once())->method('redirect')->with('/admin/corbeille');
        $app->expects($this->never())->method('halt');

        $this->controller($app, $db)->purgeClient('2');

        $this->assertSame(
            '0',
            (string) $this->value($db, 'SELECT COUNT(*) AS c FROM customers WHERE id = 2')
        );
    }

    /** Une commande garde son client : la purge est refusée, pas silencieuse. */
    public function testPurgingAClientThatStillHasOrdersIsRefused(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test']);

        $app->expects($this->once())
            ->method('halt')
            ->with(409, $this->stringContains('commandes'));
        $app->expects($this->never())->method('redirect');

        $this->controller($app, $db)->purgeClient('2');

        $this->assertSame(
            '1',
            (string) $this->value($db, 'SELECT COUNT(*) AS c FROM customers WHERE id = 2')
        );
    }

    public function testPurgingAProductListedInAnOrderIsRefused(): void
    {
        $db = $this->schema();
        $db->exec('INSERT INTO order_lines (id, order_id, product_id, quantity) VALUES (1, 1, 3, 2)');

        $app = $this->engine(['csrf_token' => 'jeton-de-test']);

        $app->expects($this->once())
            ->method('halt')
            ->with(409, $this->stringContains('commandes'));

        $this->controller($app, $db)->purgeProduct('3');

        $this->assertSame(
            '1',
            (string) $this->value($db, 'SELECT COUNT(*) AS c FROM products WHERE id = 3')
        );
    }

    public function testPurgingAnUnusedProductRemovesTheRow(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test']);

        $app->expects($this->once())->method('redirect')->with('/admin/corbeille');
        $app->expects($this->never())->method('halt');

        $this->controller($app, $db)->purgeProduct('3');

        $this->assertSame(
            '0',
            (string) $this->value($db, 'SELECT COUNT(*) AS c FROM products WHERE id = 3')
        );
    }

    /** Une catégorie qui tient encore des produits n'est pas purgeable. */
    public function testPurgingACategoryThatStillHoldsProductsIsRefused(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test']);

        $app->expects($this->once())
            ->method('halt')
            ->with(409, $this->stringContains('produit'));

        $this->controller($app, $db)->purgeCategory('2');

        $this->assertSame(
            '1',
            (string) $this->value($db, 'SELECT COUNT(*) AS c FROM categories WHERE id = 2')
        );
    }

    public function testPurgeWithoutCsrfTokenIsRefused(): void
    {
        $db = $this->schema();
        $app = $this->engine();

        $app->expects($this->once())->method('halt')->with(403, $this->stringContains('sécurité'));

        $this->controller($app, $db)->purgeProduct('3');

        $this->assertSame(
            '1',
            (string) $this->value($db, 'SELECT COUNT(*) AS c FROM products WHERE id = 3')
        );
    }

    /**
     * @return mixed
     */
    private function value(SimplePdo $db, string $sql)
    {
        $row = $db->fetchRow($sql);

        if ($row === null) {
            return null;
        }

        $data = $row->getData();

        return array_values($data)[0] ?? null;
    }
}
