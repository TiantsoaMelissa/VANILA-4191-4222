<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\VanilaController;
use App\Utils\AuditLogger;
use App\Utils\CurrentUser;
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

        $app->expects($this->once())->method('redirect')->with('/dashboard');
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
}
