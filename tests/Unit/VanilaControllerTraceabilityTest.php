<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\VanilaController;
use App\Utils\AuditLogger;
use App\Utils\CurrentUser;
use App\Utils\OrderStatus;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;
use flight\util\Collection;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeRequest;

/**
 * Traçabilité : journal des actions sensibles et historique des statuts.
 */
class VanilaControllerTraceabilityTest extends TestCase
{
    /** @var array<int,array{sql:string,params:array<int,mixed>}> */
    private $writes = [];

    /** @var array<string,Collection|null> Réponses fetchRow par fragment de SQL */
    private $rows = [];

    /** @var array<int,Collection> Réponses fetchAll */
    private $lines = [];

    /** @var array<string,mixed> Session simulée */
    private $sessionValues = [];

    /** @var array<string,mixed> Valeurs écrites en session */
    private $sessionWrites = [];

    protected function setUp(): void
    {
        $this->writes = [];
        $this->rows = [];
        $this->lines = [];
        $this->sessionValues = [];
        $this->sessionWrites = [];
    }

    /**
     * @param array<string,mixed> $post
     * @return Engine&MockObject
     */
    private function engine(array $post, string $method = 'POST')
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'redirect', 'halt'])
            ->getMock();

        $app->method('request')->willReturn(FakeRequest::make($method, $post));

        return $app;
    }

    /**
     * @return SimplePdo&MockObject
     */
    private function database()
    {
        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'runQuery',
                'fetchRow',
                'fetchAll',
                'beginTransaction',
                'commit',
                'rollBack',
                'inTransaction',
                'query',
                'lastInsertId',
            ])
            ->getMock();

        $db->method('lastInsertId')->willReturn('7');

        // createOrder vérifie le stock réservé via SELECT changes()
        $changes = $this->createMock(PDOStatement::class);
        $changes->method('fetchColumn')->willReturn('1');
        $db->method('query')->willReturn($changes);

        $db->method('beginTransaction')->willReturn(true);
        $db->method('commit')->willReturn(true);
        $db->method('rollBack')->willReturn(true);
        $db->method('inTransaction')->willReturn(false);

        $db->method('runQuery')->willReturnCallback(
            /**
             * @param array<int,mixed> $params
             */
            function (string $sql, array $params = []): PDOStatement {
                $this->writes[] = ['sql' => $sql, 'params' => $params];

                return $this->createMock(PDOStatement::class);
            }
        );

        $db->method('fetchRow')->willReturnCallback(
            /**
             * @param array<int,mixed> $params
             */
            function (string $sql, array $params = []): ?Collection {
                foreach ($this->rows as $needle => $row) {
                    if (strpos($sql, (string) $needle) !== false) {
                        return $row;
                    }
                }

                return null;
            }
        );

        $db->method('fetchAll')->willReturnCallback(
            /**
             * @param array<int,mixed> $params
             * @return array<int,Collection>
             */
            function (string $sql, array $params = []): array {
                return $this->lines;
            }
        );

        return $db;
    }

    private function session(): Session
    {
        $session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get', 'set', 'delete', 'regenerate'])
            ->getMock();

        $session->method('get')->willReturnCallback(
            /**
             * @param mixed $default
             * @return mixed
             */
            function (string $key, $default = null) {
                return $this->sessionValues[$key] ?? $default;
            }
        );

        $session->method('set')->willReturnCallback(
            /**
             * @param mixed $value
             */
            function (string $key, $value) use ($session): Session {
                $this->sessionWrites[$key] = $value;
                $this->sessionValues[$key] = $value;

                return $session;
            }
        );

        $session->method('delete')->willReturn($session);
        $session->method('regenerate')->willReturn($session);

        return $session;
    }

    /**
     * Retourne les écritures dont le SQL contient $needle.
     *
     * @return array<int,array{sql:string,params:array<int,mixed>}>
     */
    private function writesMatching(string $needle): array
    {
        return array_values(array_filter(
            $this->writes,
            static function (array $write) use ($needle): bool {
                return strpos($write['sql'], $needle) !== false;
            }
        ));
    }

    private function signIn(string $role = CurrentUser::ROLE_ADMINISTRATEUR, int $id = 3): void
    {
        $this->sessionValues = [
            'csrf_token' => 'tok',
            'user_id' => $id,
            'user_username' => 'mia',
            'user_role' => $role,
        ];
    }

    /*
     * ÉTAPE 3 — CONNEXIONS ÉCHOUÉES
     */

    public function testFailedStaffLoginIsJournaledWithoutThePassword(): void
    {
        $this->sessionValues['csrf_token'] = 'tok';
        $this->rows['FROM users'] = new Collection([
            'id' => 5,
            'username' => 'mia',
            'password_hash' => password_hash('le-bon-mot-de-passe', PASSWORD_DEFAULT),
            'role' => CurrentUser::ROLE_ADMINISTRATEUR,
        ]);

        $app = $this->engine([
            'csrf_token' => 'tok',
            'username' => 'mia',
            'password' => 'mauvais',
        ]);

        $app->expects($this->once())
            ->method('render')
            ->with('auth/staff-login', $this->callback(static function (array $data): bool {
                return $data['error'] === 'Identifiant ou mot de passe incorrect.';
            }));

        $app->expects($this->never())->method('redirect');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController(
            $app,
            $db,
            $session,
            new CurrentUser($session),
            new AuditLogger($db)
        ))->login();

        $journal = $this->writesMatching('INSERT INTO audit_logs');

        $this->assertCount(1, $journal);
        $this->assertSame(AuditLogger::ACTION_LOGIN_FAILED, $journal[0]['params'][0]);
        $this->assertSame(AuditLogger::ACTOR_USER, $journal[0]['params'][1]);
        $this->assertSame(5, $journal[0]['params'][2]);
        $this->assertSame('203.0.113.5', $journal[0]['params'][7]);

        $details = (string) $journal[0]['params'][6];

        $this->assertStringNotContainsString('mauvais', $details);
        $this->assertSame(
            [
                'portail' => 'personnel',
                'identifiant' => 'mia',
                'raison' => 'mot de passe invalide',
            ],
            json_decode($details, true)
        );
    }

    public function testFailedLoginOnAnUnknownAccountIsJournaledAsAnonymous(): void
    {
        $this->sessionValues['csrf_token'] = 'tok';

        $app = $this->engine([
            'csrf_token' => 'tok',
            'username' => 'inconnu',
            'password' => 'peu-importe',
        ]);

        $app->expects($this->once())->method('render');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->login();

        $journal = $this->writesMatching('INSERT INTO audit_logs');

        $this->assertCount(1, $journal);
        $this->assertSame(AuditLogger::ACTOR_ANONYMOUS, $journal[0]['params'][1]);
        $this->assertNull($journal[0]['params'][2]);

        $this->assertSame(
            'identifiant inconnu',
            json_decode((string) $journal[0]['params'][6], true)['raison']
        );
    }

    public function testSuccessfulStaffLoginOpensASessionAndIsNotJournaled(): void
    {
        $this->sessionValues['csrf_token'] = 'tok';
        $this->rows['FROM users'] = new Collection([
            'id' => 5,
            'username' => 'mia',
            'password_hash' => password_hash('bon-mot-de-passe', PASSWORD_DEFAULT),
            'role' => CurrentUser::ROLE_ADMINISTRATEUR,
        ]);

        $app = $this->engine([
            'csrf_token' => 'tok',
            'username' => 'mia',
            'password' => 'bon-mot-de-passe',
        ]);

        $app->expects($this->once())->method('redirect')->with('/admin/dashboard');
        $app->expects($this->never())->method('render');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->login();

        $this->assertSame(
            [
                'user_id' => 5,
                'user_username' => 'mia',
                'user_role' => CurrentUser::ROLE_ADMINISTRATEUR,
            ],
            $this->sessionWrites
        );

        $this->assertSame([], $this->writesMatching('INSERT INTO audit_logs'));
    }

    public function testLoginRejectsAMissingCsrfToken(): void
    {
        $this->sessionValues['csrf_token'] = 'tok';

        $app = $this->engine(['username' => 'mia', 'password' => 'x']);

        $app->expects($this->once())->method('halt')->with(403, $this->anything());
        $app->expects($this->never())->method('render');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->login();

        $this->assertSame([], $this->writes);
    }

    /*
     * ÉTAPE 3 — SUPPRESSIONS
     */

    public function testSoftDeletingAProductIsJournaled(): void
    {
        $this->signIn();
        $this->rows['FROM products'] = new Collection(['id' => 8, 'name' => 'Éclair']);

        $app = $this->engine(['csrf_token' => 'tok']);
        $app->expects($this->once())->method('redirect')->with('/admin/products');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->deleteProduct('8');

        $this->assertCount(1, $this->writesMatching('UPDATE products SET deleted_at'));

        $journal = $this->writesMatching('INSERT INTO audit_logs');

        $this->assertCount(1, $journal);
        $this->assertSame(AuditLogger::ACTION_SOFT_DELETE, $journal[0]['params'][0]);
        $this->assertSame('products', $journal[0]['params'][4]);
        $this->assertSame(8, $journal[0]['params'][5]);
        $this->assertSame(
            ['entite' => 'produit', 'nom' => 'Éclair'],
            json_decode((string) $journal[0]['params'][6], true)
        );
    }

    public function testSoftDeletingAClientIsJournaled(): void
    {
        $this->signIn();
        $this->rows['FROM customers'] = new Collection([
            'id' => 4,
            'username' => 'client',
            'telephone' => '0340000001',
        ]);

        $app = $this->engine(['csrf_token' => 'tok']);
        $app->expects($this->once())->method('redirect')->with('/admin/clients');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->deleteClient('4');

        $journal = $this->writesMatching('INSERT INTO audit_logs');

        $this->assertCount(1, $journal);
        $this->assertSame(AuditLogger::ACTION_SOFT_DELETE, $journal[0]['params'][0]);
        $this->assertSame('customers', $journal[0]['params'][4]);
        $this->assertSame(4, $journal[0]['params'][5]);
    }

    public function testSoftDeletingACategoryIsJournaledAndNeedsACsrfToken(): void
    {
        $this->signIn();
        $this->rows['FROM categories'] = new Collection(['id' => 2, 'name' => 'Gâteaux']);

        $app = $this->engine(['csrf_token' => 'tok']);
        $app->expects($this->once())->method('redirect')->with('/admin/categories');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->deleteCategory('2');

        $journal = $this->writesMatching('INSERT INTO audit_logs');

        $this->assertCount(1, $journal);
        $this->assertSame(AuditLogger::ACTION_SOFT_DELETE, $journal[0]['params'][0]);
        $this->assertSame('categories', $journal[0]['params'][4]);

        // Sans jeton, aucune suppression
        $this->writes = [];
        $app2 = $this->engine([]);
        $app2->expects($this->once())->method('halt')->with(403, $this->anything());

        $session2 = $this->session();
        $db2 = $this->database();

        (new VanilaController($app2, $db2, $session2, new CurrentUser($session2), new AuditLogger($db2)))
            ->deleteCategory('2');

        $this->assertSame([], $this->writes);
    }

    /*
     * ÉTAPE 3 — CHANGEMENTS DE RÔLE
     */

    public function testRoleChangeByAnAdministratorIsJournaled(): void
    {
        $this->signIn();
        $this->rows['FROM users'] = new Collection([
            'id' => 12,
            'username' => 'lova',
            'role' => CurrentUser::ROLE_UTILISATEUR,
        ]);

        $app = $this->engine([
            'csrf_token' => 'tok',
            'role' => 'gestionnaire',
        ]);

        $app->expects($this->once())->method('redirect')->with('/admin/users');
        $app->expects($this->never())->method('halt');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->updateUserRole('12');

        $update = $this->writesMatching('UPDATE users SET role');

        $this->assertCount(1, $update);
        $this->assertSame([CurrentUser::ROLE_GESTIONNAIRE, 12], $update[0]['params']);

        $journal = $this->writesMatching('INSERT INTO audit_logs');

        $this->assertCount(1, $journal);
        $this->assertSame(AuditLogger::ACTION_ROLE_CHANGED, $journal[0]['params'][0]);
        $this->assertSame(
            [
                'nom_utilisateur' => 'lova',
                'ancien_role' => CurrentUser::ROLE_UTILISATEUR,
                'nouveau_role' => CurrentUser::ROLE_GESTIONNAIRE,
            ],
            json_decode((string) $journal[0]['params'][6], true)
        );
    }

    public function testRoleChangeIsRefusedToNonAdministrators(): void
    {
        $this->signIn(CurrentUser::ROLE_GESTIONNAIRE);

        $app = $this->engine(['csrf_token' => 'tok', 'role' => 'administrateur']);

        $app->expects($this->once())->method('halt')->with(403, $this->anything());
        $app->expects($this->never())->method('redirect');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->updateUserRole('12');

        $this->assertSame([], $this->writes);
    }

    public function testAnAdministratorCannotChangeTheirOwnRole(): void
    {
        $this->signIn(CurrentUser::ROLE_ADMINISTRATEUR, 3);

        $app = $this->engine(['csrf_token' => 'tok', 'role' => 'utilisateur']);

        $app->expects($this->once())->method('halt')->with(409, $this->anything());

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->updateUserRole('3');

        $this->assertSame([], $this->writes);
    }

    public function testUnknownRoleIsRefused(): void
    {
        $this->signIn();

        $app = $this->engine(['csrf_token' => 'tok', 'role' => 'root']);

        $app->expects($this->once())->method('halt')->with(400, $this->anything());

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->updateUserRole('12');

        $this->assertSame([], $this->writes);
    }

    /*
     * ÉTAPE 4 — HISTORIQUE DES STATUTS
     */

    public function testAllowedStatusChangeWritesHistoryAndJournal(): void
    {
        $this->signIn();
        $this->rows['FROM orders'] = new Collection([
            'id' => 7,
            'status' => OrderStatus::CONFIRMEE,
        ]);

        $app = $this->engine([
            'csrf_token' => 'tok',
            'status' => OrderStatus::EN_PREPARATION,
            'comment' => 'Four lancé',
        ]);

        $app->expects($this->once())->method('redirect')->with('/admin/orders/7');
        $app->expects($this->never())->method('halt');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->updateOrderStatus('7');

        $update = $this->writesMatching('UPDATE orders SET status');

        $this->assertCount(1, $update);
        $this->assertSame([OrderStatus::EN_PREPARATION, 7], $update[0]['params']);

        $history = $this->writesMatching('INSERT INTO order_status_history');

        $this->assertCount(1, $history);
        $this->assertSame(7, $history[0]['params'][0]);
        $this->assertSame(OrderStatus::CONFIRMEE, $history[0]['params'][1]);
        $this->assertSame(OrderStatus::EN_PREPARATION, $history[0]['params'][2]);
        $this->assertSame(AuditLogger::ACTOR_USER, $history[0]['params'][3]);
        $this->assertSame(3, $history[0]['params'][4]);
        $this->assertSame('mia', $history[0]['params'][5]);
        $this->assertSame('Four lancé', $history[0]['params'][6]);
        $this->assertNotSame('', (string) $history[0]['params'][7]);

        $journal = $this->writesMatching('INSERT INTO audit_logs');

        $this->assertCount(1, $journal);
        $this->assertSame(AuditLogger::ACTION_ORDER_STATUS_CHANGED, $journal[0]['params'][0]);
        $this->assertSame(
            [
                'ancien_statut' => OrderStatus::CONFIRMEE,
                'nouveau_statut' => OrderStatus::EN_PREPARATION,
                'commentaire' => 'Four lancé',
            ],
            json_decode((string) $journal[0]['params'][6], true)
        );
    }

    public function testCreatingAnOrderOpensItsStatusHistory(): void
    {
        $this->signIn();
        $this->rows['FROM customers'] = new Collection(['id' => 4]);
        $this->rows['FROM products'] = new Collection([
            'id' => 1,
            'name' => 'Éclair',
            'price' => 5000,
            'quantity' => 10,
        ]);

        $app = $this->engine([
            'csrf_token' => 'tok',
            'client_id' => '4',
            'reception_type' => 'RETRAIT',
            'reception_date' => '2026-12-20 10:00',
            'quantities' => ['1' => '2'],
        ]);

        $app->expects($this->once())->method('redirect')->with('/admin/orders/7');
        $app->expects($this->never())->method('halt');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->createOrder();

        $history = $this->writesMatching('INSERT INTO order_status_history');

        $this->assertCount(1, $history);
        $this->assertSame(7, $history[0]['params'][0]);
        $this->assertNull($history[0]['params'][1]);
        $this->assertSame(OrderStatus::EN_ATTENTE_PAIEMENT, $history[0]['params'][2]);
        $this->assertSame(AuditLogger::ACTOR_USER, $history[0]['params'][3]);
        $this->assertSame('Création de la commande', $history[0]['params'][6]);
    }

    public function testForbiddenTransitionChangesNothing(): void
    {
        $this->signIn();
        $this->rows['FROM orders'] = new Collection([
            'id' => 7,
            'status' => OrderStatus::EN_ATTENTE_PAIEMENT,
        ]);

        $app = $this->engine([
            'csrf_token' => 'tok',
            'status' => OrderStatus::TERMINEE,
        ]);

        $app->expects($this->once())
            ->method('halt')
            ->with(400, $this->stringContains('Transition refusée'));
        $app->expects($this->never())->method('redirect');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->updateOrderStatus('7');

        $this->assertSame([], $this->writesMatching('UPDATE orders SET status'));
        $this->assertSame([], $this->writesMatching('INSERT INTO order_status_history'));
        $this->assertSame([], $this->writesMatching('INSERT INTO audit_logs'));
    }

    public function testAFinalStatusCannotBeLeft(): void
    {
        $this->signIn();
        $this->rows['FROM orders'] = new Collection([
            'id' => 7,
            'status' => OrderStatus::ANNULEE,
        ]);

        $app = $this->engine([
            'csrf_token' => 'tok',
            'status' => OrderStatus::CONFIRMEE,
        ]);

        $app->expects($this->once())->method('halt')->with(400, $this->anything());

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->updateOrderStatus('7');

        $this->assertSame([], $this->writesMatching('UPDATE orders SET status'));
    }

    public function testUnknownStatusIsRefusedBeforeAnyQuery(): void
    {
        $this->signIn();

        $app = $this->engine(['csrf_token' => 'tok', 'status' => 'LIVREE']);

        $app->expects($this->once())->method('halt')->with(400, 'Statut inconnu.');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->updateOrderStatus('7');

        $this->assertSame([], $this->writes);
    }

    public function testCancellingRestocksProductsAndRecordsHistory(): void
    {
        $this->signIn();
        $this->rows['FROM orders'] = new Collection([
            'id' => 7,
            'status' => OrderStatus::CONFIRMEE,
        ]);
        $this->lines = [
            new Collection(['product_id' => 1, 'quantity' => 2]),
            new Collection(['product_id' => 4, 'quantity' => 3]),
        ];

        $app = $this->engine(['csrf_token' => 'tok', 'order_id' => '7']);

        $app->expects($this->once())->method('redirect')->with('/admin/orders');

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->cancelOrder();

        $restock = $this->writesMatching('SET quantity = quantity +');

        $this->assertCount(2, $restock);
        $this->assertSame([2, 1], $restock[0]['params']);
        $this->assertSame([3, 4], $restock[1]['params']);

        $history = $this->writesMatching('INSERT INTO order_status_history');

        $this->assertCount(1, $history);
        $this->assertSame(OrderStatus::CONFIRMEE, $history[0]['params'][1]);
        $this->assertSame(OrderStatus::ANNULEE, $history[0]['params'][2]);
        $this->assertNull($history[0]['params'][6]);

        $this->assertCount(1, $this->writesMatching('INSERT INTO audit_logs'));
    }

    public function testCancellingAnAlreadyCancelledOrderIsRefused(): void
    {
        $this->signIn();
        $this->rows['FROM orders'] = new Collection([
            'id' => 7,
            'status' => OrderStatus::ANNULEE,
        ]);

        $app = $this->engine(['csrf_token' => 'tok', 'order_id' => '7']);

        $app->expects($this->once())
            ->method('halt')
            ->with(400, $this->stringContains('déjà'));

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->cancelOrder();

        $this->assertSame([], $this->writesMatching('UPDATE orders SET status'));
    }

    public function testAVisitorStatusChangeIsRecordedAsAnonymous(): void
    {
        $this->sessionValues['csrf_token'] = 'tok';
        $this->rows['FROM orders'] = new Collection([
            'id' => 7,
            'status' => OrderStatus::PRETE,
        ]);

        $app = $this->engine([
            'csrf_token' => 'tok',
            'status' => OrderStatus::TERMINEE,
        ]);

        $session = $this->session();
        $db = $this->database();

        (new VanilaController($app, $db, $session, new CurrentUser($session), new AuditLogger($db)))
            ->updateOrderStatus('7');

        $history = $this->writesMatching('INSERT INTO order_status_history');

        $this->assertCount(1, $history);
        $this->assertSame(AuditLogger::ACTOR_ANONYMOUS, $history[0]['params'][3]);
        $this->assertNull($history[0]['params'][4]);
    }
}
