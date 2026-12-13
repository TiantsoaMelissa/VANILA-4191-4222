<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\CustomerController;
use App\Utils\AuditLogger;
use App\Utils\CurrentUser;
use App\Utils\OrderStatus;
use App\Utils\OrderWriter;
use flight\database\SimplePdo;
use flight\Engine;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeRequest;
use Tests\Support\FakeSession;
use Tests\Support\RequiresSqlite;

/**
 * Commandes passées depuis l'espace client : le client commande, suit et
 * règle ses propres commandes, et seulement les siennes.
 */
class CustomerOrderControllerTest extends TestCase
{
    use RequiresSqlite;

    private const CUSTOMER_ID = 9;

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
            price INTEGER,
            quantity INTEGER,
            available INTEGER DEFAULT 1,
            photo TEXT DEFAULT NULL,
            deleted_at TEXT DEFAULT NULL
        )');

        $db->exec('CREATE TABLE customers (
            id INTEGER PRIMARY KEY,
            username TEXT,
            deleted_at TEXT DEFAULT NULL
        )');

        $db->exec("CREATE TABLE orders (
            id INTEGER PRIMARY KEY,
            customer_id INTEGER,
            order_date TEXT DEFAULT '2026-12-13 09:00:00',
            total_price INTEGER DEFAULT 0,
            status TEXT DEFAULT 'EN_ATTENTE_PAIEMENT',
            reception_type TEXT,
            reception_date TEXT,
            delivery_address TEXT,
            delivery_phone TEXT,
            delivery_instructions TEXT
        )");

        $db->exec('CREATE TABLE order_lines (
            id INTEGER PRIMARY KEY,
            order_id INTEGER,
            product_id INTEGER,
            quantity INTEGER,
            unit_price INTEGER
        )');

        $db->exec('CREATE TABLE order_status_history (
            id INTEGER PRIMARY KEY,
            order_id INTEGER,
            old_status TEXT,
            new_status TEXT,
            changed_by_type TEXT,
            changed_by_id INTEGER,
            changed_by_label TEXT,
            comment TEXT,
            created_at TEXT
        )');

        $db->exec('CREATE TABLE audit_logs (
            id INTEGER PRIMARY KEY,
            action TEXT,
            actor_type TEXT,
            actor_id INTEGER,
            actor_label TEXT,
            target_type TEXT,
            target_id INTEGER,
            details TEXT,
            ip_address TEXT,
            created_at TEXT
        )');

        $db->exec("INSERT INTO categories (id, name) VALUES (1, 'Gâteaux')");

        $db->exec("INSERT INTO products (id, category_id, name, price, quantity, available, deleted_at) VALUES
            (1, 1, 'Forêt noire', 45000, 4, 1, NULL),
            (2, 1, 'Éclair', 4000, 0, 1, NULL),
            (3, 1, 'Retiré de la vente', 1000, 5, 0, NULL)");

        $db->exec("INSERT INTO customers (id, username) VALUES
            (9, 'Soa'),
            (10, 'Naina')");

        return $db;
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed> $query
     * @return Engine&\PHPUnit\Framework\MockObject\MockObject
     */
    private function engine(array $post = [], array $query = [], string $method = 'POST')
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'redirect', 'halt', 'request'])
            ->getMock();

        $app->method('request')->willReturn(FakeRequest::make($method, $post, $query));

        return $app;
    }

    private function controller(
        Engine $app,
        SimplePdo $db,
        int $customerId = self::CUSTOMER_ID
    ): CustomerController {
        $session = FakeSession::withValues($this, [
            'customer_id' => $customerId,
            'customer_username' => 'Soa',
            'csrf_token' => 'jeton-de-test',
        ]);

        return new CustomerController(
            $app,
            $db,
            $session,
            new CurrentUser($session),
            new OrderWriter($db),
            new AuditLogger($db)
        );
    }

    /**
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private function orderPost(array $extra = []): array
    {
        return array_merge([
            'csrf_token' => 'jeton-de-test',
            'reception_type' => 'RETRAIT',
            'reception_date' => '2026-12-20 10:00',
            'quantities' => [1 => 2],
        ], $extra);
    }

    public function testTheFormOffersOnlyWhatIsActuallyInStock(): void
    {
        $db = $this->schema();
        $app = $this->engine([], [], 'GET');

        $app->expects($this->once())
            ->method('render')
            ->with(
                'user/order-form',
                $this->callback(static function (array $data): bool {
                    $names = array_column($data['products'], 'name');

                    // Éclair : plus de stock. « Retiré de la vente » : available = 0.
                    return $names === ['Forêt noire'];
                })
            );

        $this->controller($app, $db)->orderForm();
    }

    public function testTheClientPlacesAnOrderAndTheStockIsReserved(): void
    {
        $db = $this->schema();
        $app = $this->engine($this->orderPost());

        $app->expects($this->once())
            ->method('redirect')
            ->with($this->stringContains('/user/commandes/1'));

        $this->controller($app, $db)->createOrder();

        $order = $db->fetchRow('SELECT customer_id, total_price, status FROM orders WHERE id = 1');

        $this->assertNotNull($order);

        $data = $order->getData();

        $this->assertSame(self::CUSTOMER_ID, (int) $data['customer_id']);
        $this->assertSame(90000, (int) $data['total_price']);
        $this->assertSame(OrderStatus::EN_ATTENTE_PAIEMENT, $data['status']);

        // 4 en stock, 2 commandés.
        $this->assertSame(2, $this->value($db, 'SELECT quantity FROM products WHERE id = 1'));

        // La commande naît avec sa première ligne d'historique.
        $this->assertSame(1, $this->value($db, 'SELECT COUNT(*) FROM order_status_history WHERE order_id = 1'));
    }

    /**
     * Le client de la commande vient de la session : un identifiant glissé
     * dans le formulaire est ignoré.
     */
    public function testTheClientCannotOrderForSomeoneElse(): void
    {
        $db = $this->schema();
        $app = $this->engine($this->orderPost(['customer_id' => 10]));

        $app->expects($this->once())->method('redirect');

        $this->controller($app, $db)->createOrder();

        $this->assertSame(
            self::CUSTOMER_ID,
            $this->value($db, 'SELECT customer_id FROM orders WHERE id = 1')
        );
    }

    public function testOrderingMoreThanTheStockIsRefusedWithTheFormBack(): void
    {
        $db = $this->schema();
        $app = $this->engine($this->orderPost(['quantities' => [1 => 9]]));

        $app->expects($this->once())
            ->method('render')
            ->with(
                'user/order-form',
                $this->callback(static function (array $data): bool {
                    return is_string($data['error'])
                        && strpos($data['error'], 'Stock insuffisant') !== false;
                })
            );
        $app->expects($this->never())->method('redirect');

        $this->controller($app, $db)->createOrder();

        $this->assertSame(0, $this->value($db, 'SELECT COUNT(*) FROM orders'));
        $this->assertSame(4, $this->value($db, 'SELECT quantity FROM products WHERE id = 1'));
    }

    public function testADeliveryWithoutAddressIsRefused(): void
    {
        $db = $this->schema();
        $app = $this->engine($this->orderPost(['reception_type' => 'LIVRAISON']));

        $app->expects($this->once())
            ->method('render')
            ->with('user/order-form', $this->callback(static function (array $data): bool {
                return is_string($data['error']);
            }));

        $this->controller($app, $db)->createOrder();

        $this->assertSame(0, $this->value($db, 'SELECT COUNT(*) FROM orders'));
    }

    public function testAnEmptyOrderIsRefused(): void
    {
        $db = $this->schema();
        $app = $this->engine($this->orderPost(['quantities' => [1 => 0]]));

        $app->expects($this->once())->method('render')->with('user/order-form');

        $this->controller($app, $db)->createOrder();

        $this->assertSame(0, $this->value($db, 'SELECT COUNT(*) FROM orders'));
    }

    public function testOrderingWithoutCsrfTokenIsRefused(): void
    {
        $db = $this->schema();
        $post = $this->orderPost();
        unset($post['csrf_token']);

        $app = $this->engine($post);
        $app->expects($this->once())->method('halt')->with(403, $this->stringContains('sécurité'));

        $this->controller($app, $db)->createOrder();

        $this->assertSame(0, $this->value($db, 'SELECT COUNT(*) FROM orders'));
    }

    public function testTheListShowsOnlyTheClientsOwnOrders(): void
    {
        $db = $this->schema();
        $db->exec("INSERT INTO orders (id, customer_id, reception_type) VALUES
            (1, 9, 'RETRAIT'),
            (2, 10, 'RETRAIT')");

        $app = $this->engine([], [], 'GET');

        $app->expects($this->once())
            ->method('render')
            ->with(
                'user/orders',
                $this->callback(static function (array $data): bool {
                    return array_column($data['orders'], 'id') === [1];
                })
            );

        $this->controller($app, $db)->orders();
    }

    public function testOpeningSomeoneElsesOrderIsANotFound(): void
    {
        $db = $this->schema();
        $db->exec("INSERT INTO orders (id, customer_id, reception_type) VALUES (2, 10, 'RETRAIT')");

        $app = $this->engine([], [], 'GET');
        $app->expects($this->once())->method('halt')->with(404, $this->stringContains('introuvable'));

        $this->controller($app, $db)->order('2');
    }

    public function testTheDetailShowsTheLinesAndTheStatusHistory(): void
    {
        $db = $this->schema();
        $this->controller($this->engine($this->orderPost()), $db)->createOrder();

        $app = $this->engine([], [], 'GET');

        $app->expects($this->once())
            ->method('render')
            ->with(
                'user/order',
                $this->callback(static function (array $data): bool {
                    return count($data['lines']) === 1
                        && $data['lines'][0]['quantity'] === 2
                        && count($data['history']) === 1
                        && $data['canCancel'] === true
                        && $data['canEditReception'] === true;
                })
            );

        $this->controller($app, $db)->order('1');
    }

    public function testTheClientCancelsAndTheStockComesBack(): void
    {
        $db = $this->schema();
        $this->controller($this->engine($this->orderPost()), $db)->createOrder();

        $app = $this->engine(['csrf_token' => 'jeton-de-test']);
        $app->expects($this->once())
            ->method('redirect')
            ->with($this->stringContains('/user/commandes/1'));

        $this->controller($app, $db)->cancelOrder('1');

        $this->assertSame(
            OrderStatus::ANNULEE,
            (string) $this->raw($db, 'SELECT status FROM orders WHERE id = 1')
        );
        $this->assertSame(4, $this->value($db, 'SELECT quantity FROM products WHERE id = 1'));
    }

    public function testCancellationIsJournaled(): void
    {
        $db = $this->schema();
        $this->controller($this->engine($this->orderPost()), $db)->createOrder();

        $this->controller($this->engine(['csrf_token' => 'jeton-de-test']), $db)->cancelOrder('1');

        $row = $db->fetchRow('SELECT action, actor_type, details FROM audit_logs ORDER BY id DESC');

        $this->assertNotNull($row);

        $data = $row->getData();

        $this->assertSame(AuditLogger::ACTION_ORDER_STATUS_CHANGED, $data['action']);
        $this->assertSame(AuditLogger::ACTOR_CUSTOMER, $data['actor_type']);
        $this->assertStringContainsString('ANNULEE', (string) $data['details']);
    }

    public function testTheClientCannotCancelSomeoneElsesOrder(): void
    {
        $db = $this->schema();
        $this->controller($this->engine($this->orderPost()), $db, 10)->createOrder();

        $app = $this->engine(['csrf_token' => 'jeton-de-test']);
        $app->expects($this->once())->method('halt')->with(400, $this->stringContains('introuvable'));

        $this->controller($app, $db)->cancelOrder('1');

        $this->assertSame(
            OrderStatus::EN_ATTENTE_PAIEMENT,
            (string) $this->raw($db, 'SELECT status FROM orders WHERE id = 1')
        );
    }

    public function testTheClientCorrectsTheReceptionOfAnOpenOrder(): void
    {
        $db = $this->schema();
        $this->controller($this->engine($this->orderPost()), $db)->createOrder();

        $app = $this->engine([
            'csrf_token' => 'jeton-de-test',
            'reception_type' => 'LIVRAISON',
            'reception_date' => '2026-12-22 15:30',
            'delivery_address' => 'Lot II M 12 Antananarivo',
            'delivery_phone' => '0340000009',
            'delivery_instructions' => 'Sonner deux fois',
        ]);

        $app->expects($this->once())
            ->method('redirect')
            ->with($this->stringContains('/user/commandes/1'));

        $this->controller($app, $db)->updateReception('1');

        $row = $db->fetchRow(
            'SELECT reception_type, reception_date, delivery_address FROM orders WHERE id = 1'
        );

        $this->assertNotNull($row);

        $data = $row->getData();

        $this->assertSame('LIVRAISON', $data['reception_type']);
        $this->assertSame('2026-12-22 15:30:00', $data['reception_date']);
        $this->assertSame('Lot II M 12 Antananarivo', $data['delivery_address']);

        // Le changement laisse une trace dans le suivi de la commande.
        $this->assertSame(
            2,
            $this->value($db, 'SELECT COUNT(*) FROM order_status_history WHERE order_id = 1')
        );
    }

    /** Une fois la commande confirmée, la réception n'est plus au client. */
    public function testTheReceptionIsLockedOnceTheOrderIsConfirmed(): void
    {
        $db = $this->schema();
        $this->controller($this->engine($this->orderPost()), $db)->createOrder();
        $db->exec("UPDATE orders SET status = 'CONFIRMEE' WHERE id = 1");

        $app = $this->engine([
            'csrf_token' => 'jeton-de-test',
            'reception_type' => 'RETRAIT',
            'reception_date' => '2026-12-25 10:00',
        ]);

        $app->expects($this->once())
            ->method('halt')
            ->with(400, $this->stringContains('ne sont plus modifiables'));

        $this->controller($app, $db)->updateReception('1');

        $this->assertSame(
            '2026-12-20 10:00:00',
            (string) $this->raw($db, 'SELECT reception_date FROM orders WHERE id = 1')
        );
    }

    public function testACancelledOrderCannotBeCancelledAgain(): void
    {
        $db = $this->schema();
        $this->controller($this->engine($this->orderPost()), $db)->createOrder();
        $this->controller($this->engine(['csrf_token' => 'jeton-de-test']), $db)->cancelOrder('1');

        $app = $this->engine(['csrf_token' => 'jeton-de-test']);
        $app->expects($this->once())->method('halt')->with(400, $this->stringContains('déjà'));

        $this->controller($app, $db)->cancelOrder('1');

        // Le stock n'est pas rendu deux fois.
        $this->assertSame(4, $this->value($db, 'SELECT quantity FROM products WHERE id = 1'));
    }

    private function value(SimplePdo $db, string $sql): int
    {
        return (int) $this->raw($db, $sql);
    }

    /**
     * @return mixed
     */
    private function raw(SimplePdo $db, string $sql)
    {
        $row = $db->fetchRow($sql);

        if ($row === null) {
            return null;
        }

        return array_values($row->getData())[0] ?? null;
    }
}
