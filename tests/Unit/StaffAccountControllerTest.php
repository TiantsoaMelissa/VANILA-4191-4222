<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\VanilaController;
use App\Utils\AuditLogger;
use App\Utils\CurrentUser;
use flight\database\SimplePdo;
use flight\Engine;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeRequest;
use Tests\Support\FakeSession;
use Tests\Support\RequiresSqlite;

/**
 * Gestion des comptes du personnel par l'administrateur : création,
 * changement de rôle, activation et désactivation.
 */
class StaffAccountControllerTest extends TestCase
{
    use RequiresSqlite;

    private function schema(): SimplePdo
    {
        $db = $this->sqlite();

        $db->exec('CREATE TABLE users (
            id INTEGER PRIMARY KEY,
            username TEXT,
            telephone TEXT,
            password_hash TEXT,
            role TEXT,
            is_active INTEGER NOT NULL DEFAULT 1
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

        $db->exec(
            "INSERT INTO users (id, username, telephone, password_hash, role, is_active) VALUES
             (1, 'mia', '0340000001', '" . password_hash('motdepasse', PASSWORD_DEFAULT) . "', 'ADMINISTRATEUR', 1),
             (2, 'lova', '0340000002', 'x', 'GESTIONNAIRE', 1)"
        );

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
        string $role = CurrentUser::ROLE_ADMINISTRATEUR,
        int $id = 1
    ): VanilaController {
        $session = FakeSession::withValues($this, [
            'csrf_token' => 'jeton-de-test',
            'user_id' => $id,
            'user_username' => $id === 1 ? 'mia' : 'lova',
            'user_role' => $role,
        ]);

        return new VanilaController(
            $app,
            $db,
            $session,
            new CurrentUser($session),
            new AuditLogger($db)
        );
    }

    public function testAdministratorCreatesAStaffAccount(): void
    {
        $db = $this->schema();
        $app = $this->engine([
            'csrf_token' => 'jeton-de-test',
            'username' => 'naina',
            'telephone' => '0340000003',
            'role' => 'GESTIONNAIRE',
            'password' => 'motdepasse',
            'password_confirmation' => 'motdepasse',
        ]);

        $app->expects($this->once())
            ->method('redirect')
            ->with($this->stringContains('/admin/users?cree=naina'));

        $this->controller($app, $db)->createUser();

        $row = $db->fetchRow("SELECT role, is_active, password_hash FROM users WHERE username = 'naina'");

        $this->assertNotNull($row);

        $data = $row->getData();

        $this->assertSame('GESTIONNAIRE', $data['role']);
        $this->assertSame(1, (int) $data['is_active']);
        // Le mot de passe est haché, jamais stocké en clair.
        $this->assertNotSame('motdepasse', $data['password_hash']);
        $this->assertTrue(password_verify('motdepasse', (string) $data['password_hash']));
    }

    public function testCreationIsJournaledWithoutThePassword(): void
    {
        $db = $this->schema();
        $app = $this->engine([
            'csrf_token' => 'jeton-de-test',
            'username' => 'naina',
            'telephone' => '0340000003',
            'role' => 'UTILISATEUR',
            'password' => 'motdepasse',
            'password_confirmation' => 'motdepasse',
        ]);

        $this->controller($app, $db)->createUser();

        $row = $db->fetchRow('SELECT action, details FROM audit_logs ORDER BY id DESC');

        $this->assertNotNull($row);

        $data = $row->getData();

        $this->assertSame(AuditLogger::ACTION_USER_CREATED, $data['action']);
        $this->assertStringNotContainsString('motdepasse', (string) $data['details']);
    }

    public function testDuplicateIdentifierIsRefusedWithTheFormBack(): void
    {
        $db = $this->schema();
        $app = $this->engine([
            'csrf_token' => 'jeton-de-test',
            'username' => 'lova',
            'telephone' => '0340000009',
            'role' => 'GESTIONNAIRE',
            'password' => 'motdepasse',
            'password_confirmation' => 'motdepasse',
        ]);

        $app->expects($this->once())
            ->method('render')
            ->with(
                'users/form',
                $this->callback(static function (array $data): bool {
                    return is_string($data['error'])
                        && strpos($data['error'], 'déjà utilisé') !== false
                        && $data['input']['username'] === 'lova';
                })
            );
        $app->expects($this->never())->method('redirect');

        $this->controller($app, $db)->createUser();

        $this->assertSame(2, $this->rowCount($db, 'SELECT COUNT(*) AS c FROM users'));
    }

    public function testTooShortOrMismatchedPasswordIsRefused(): void
    {
        foreach ([['court', 'court'], ['motdepasse', 'autrechose']] as $pair) {
            $db = $this->schema();
            $app = $this->engine([
                'csrf_token' => 'jeton-de-test',
                'username' => 'naina',
                'telephone' => '0340000003',
                'role' => 'GESTIONNAIRE',
                'password' => $pair[0],
                'password_confirmation' => $pair[1],
            ]);

            $app->expects($this->once())->method('render')->with('users/form');

            $this->controller($app, $db)->createUser();

            $this->assertSame(2, $this->rowCount($db, 'SELECT COUNT(*) AS c FROM users'));
        }
    }

    public function testAManagerCannotCreateAnAccount(): void
    {
        $db = $this->schema();
        $app = $this->engine([
            'csrf_token' => 'jeton-de-test',
            'username' => 'naina',
            'telephone' => '0340000003',
            'role' => 'GESTIONNAIRE',
            'password' => 'motdepasse',
            'password_confirmation' => 'motdepasse',
        ]);

        $app->expects($this->once())
            ->method('halt')
            ->with(403, $this->stringContains('administrateur'));

        $this->controller($app, $db, CurrentUser::ROLE_GESTIONNAIRE, 2)->createUser();

        $this->assertSame(2, $this->rowCount($db, 'SELECT COUNT(*) AS c FROM users'));
    }

    public function testCreationWithoutCsrfTokenIsRefused(): void
    {
        $db = $this->schema();
        $app = $this->engine([
            'username' => 'naina',
            'telephone' => '0340000003',
            'role' => 'GESTIONNAIRE',
            'password' => 'motdepasse',
            'password_confirmation' => 'motdepasse',
        ]);

        $app->expects($this->once())->method('halt')->with(403, $this->stringContains('sécurité'));

        $this->controller($app, $db)->createUser();

        $this->assertSame(2, $this->rowCount($db, 'SELECT COUNT(*) AS c FROM users'));
    }

    public function testAdministratorDeactivatesThenReactivatesAnAccount(): void
    {
        $db = $this->schema();

        $app = $this->engine(['csrf_token' => 'jeton-de-test']);
        $app->expects($this->once())->method('redirect')->with('/admin/users');
        $app->expects($this->never())->method('halt');

        $this->controller($app, $db)->toggleUser('2');

        $this->assertSame(0, $this->rowCount($db, 'SELECT is_active AS c FROM users WHERE id = 2'));

        $app2 = $this->engine(['csrf_token' => 'jeton-de-test']);
        $app2->expects($this->once())->method('redirect')->with('/admin/users');

        $this->controller($app2, $db)->toggleUser('2');

        $this->assertSame(1, $this->rowCount($db, 'SELECT is_active AS c FROM users WHERE id = 2'));
    }

    public function testDeactivationIsJournaledWithBothStates(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test']);

        $this->controller($app, $db)->toggleUser('2');

        $row = $db->fetchRow('SELECT action, details FROM audit_logs ORDER BY id DESC');

        $this->assertNotNull($row);

        $data = $row->getData();

        $this->assertSame(AuditLogger::ACTION_USER_STATUS_CHANGED, $data['action']);
        $this->assertStringContainsString('actif', (string) $data['details']);
        $this->assertStringContainsString('désactivé', (string) $data['details']);
    }

    public function testAnAdministratorCannotDeactivateThemselves(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test']);

        $app->expects($this->once())
            ->method('halt')
            ->with(409, $this->stringContains('propre compte'));

        $this->controller($app, $db)->toggleUser('1');

        $this->assertSame(1, $this->rowCount($db, 'SELECT is_active AS c FROM users WHERE id = 1'));
    }

    /** Sans administrateur actif, plus personne ne gère les comptes. */
    public function testTheLastActiveAdministratorStaysActive(): void
    {
        $db = $this->schema();
        $db->exec("UPDATE users SET role = 'ADMINISTRATEUR' WHERE id = 2");

        // mia (1) désactive l'autre administrateur : il n'en resterait qu'un,
        // elle-même, donc l'opération doit passer.
        $app = $this->engine(['csrf_token' => 'jeton-de-test']);
        $app->expects($this->once())->method('redirect')->with('/admin/users');

        $this->controller($app, $db)->toggleUser('2');

        $this->assertSame(0, $this->rowCount($db, 'SELECT is_active AS c FROM users WHERE id = 2'));

        // Depuis le compte 2 réactivé, désactiver mia laisserait zéro admin actif.
        $db->exec('UPDATE users SET is_active = 1 WHERE id = 2');
        $db->exec('UPDATE users SET is_active = 0 WHERE id = 1');

        $app2 = $this->engine(['csrf_token' => 'jeton-de-test']);
        $app2->expects($this->once())
            ->method('halt')
            ->with(409, $this->stringContains('administrateur actif'));

        $this->controller($app2, $db, CurrentUser::ROLE_ADMINISTRATEUR, 1)->toggleUser('2');

        $this->assertSame(1, $this->rowCount($db, 'SELECT is_active AS c FROM users WHERE id = 2'));
    }

    public function testAManagerCannotDeactivateAnAccount(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test']);

        $app->expects($this->once())
            ->method('halt')
            ->with(403, $this->stringContains('administrateur'));

        $this->controller($app, $db, CurrentUser::ROLE_GESTIONNAIRE, 2)->toggleUser('1');

        $this->assertSame(1, $this->rowCount($db, 'SELECT is_active AS c FROM users WHERE id = 1'));
    }

    public function testTheUserListShowsEachAccountState(): void
    {
        $db = $this->schema();
        $db->exec('UPDATE users SET is_active = 0 WHERE id = 2');

        $app = $this->engine([], [], 'GET');

        $app->expects($this->once())
            ->method('render')
            ->with(
                'users/index',
                $this->callback(static function (array $data): bool {
                    $states = [];

                    foreach ($data['users'] as $user) {
                        $states[$user['name']] = $user['is_active'];
                    }

                    return $states === ['lova' => false, 'mia' => true];
                })
            );

        $this->controller($app, $db)->users();
    }

    /** Un compte désactivé garde son mot de passe mais n'ouvre plus de session. */
    public function testADeactivatedAccountCannotSignIn(): void
    {
        $db = $this->schema();
        $db->exec('UPDATE users SET is_active = 0 WHERE id = 1');

        $app = $this->engine([
            'csrf_token' => 'jeton-de-test',
            'username' => 'mia',
            'password' => 'motdepasse',
        ]);

        $app->expects($this->once())
            ->method('render')
            ->with(
                'auth/staff-login',
                $this->callback(static function (array $data): bool {
                    return is_string($data['error'])
                        && strpos($data['error'], 'désactivé') !== false;
                })
            );
        $app->expects($this->never())->method('redirect');

        $this->controller($app, $db)->login();

        $row = $db->fetchRow('SELECT action, details FROM audit_logs ORDER BY id DESC');

        $this->assertNotNull($row);

        $data = $row->getData();

        $this->assertSame(AuditLogger::ACTION_LOGIN_FAILED, $data['action']);
        $this->assertStringContainsString('désactivé', (string) $data['details']);
    }

    public function testAnActiveAccountStillSignsIn(): void
    {
        $db = $this->schema();

        $app = $this->engine([
            'csrf_token' => 'jeton-de-test',
            'username' => 'mia',
            'password' => 'motdepasse',
        ]);

        $app->expects($this->once())->method('redirect')->with('/admin/dashboard');

        $this->controller($app, $db)->login();
    }

    private function rowCount(SimplePdo $db, string $sql): int
    {
        $row = $db->fetchRow($sql);

        if ($row === null) {
            return 0;
        }

        return (int) (array_values($row->getData())[0] ?? 0);
    }
}
