<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Middleware\AuthMiddleware;
use App\Middleware\CustomerMiddleware;
use App\Utils\CurrentUser;
use flight\database\SimplePdo;
use flight\Engine;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeSession;
use Tests\Support\RequiresSqlite;

class AuthMiddlewareTest extends TestCase
{
    use RequiresSqlite;

    /**
     * @param array<string,mixed> $values
     */
    private function currentUser(array $values): CurrentUser
    {
        return new CurrentUser(FakeSession::withValues($this, $values));
    }

    /**
     * @return Engine&\PHPUnit\Framework\MockObject\MockObject
     */
    private function engine()
    {
        return $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['redirect', 'halt'])
            ->getMock();
    }

    public function testAnonymousVisitorIsSentToTheStaffLogin(): void
    {
        $app = $this->engine();
        $app->expects($this->once())->method('redirect')->with('/admin/login');

        (new AuthMiddleware($app, $this->currentUser([])))->before([]);
    }

    public function testCustomerSessionDoesNotOpenTheStaffArea(): void
    {
        $app = $this->engine();
        $app->expects($this->once())->method('redirect')->with('/admin/login');

        (new AuthMiddleware($app, $this->currentUser(['customer_id' => 7])))->before([]);
    }

    public function testSignedInStaffPassesThrough(): void
    {
        $app = $this->engine();
        $app->expects($this->never())->method('redirect');

        $currentUser = $this->currentUser([
            'user_id' => 3,
            'user_role' => CurrentUser::ROLE_UTILISATEUR,
        ]);

        (new AuthMiddleware($app, $currentUser))->before([]);
    }

    /**
     * La désactivation d'un compte prend effet tout de suite : la session
     * ouverte est fermée à la requête suivante.
     */
    public function testADeactivatedStaffSessionIsClosed(): void
    {
        $db = $this->usersTable();
        $db->exec('UPDATE users SET is_active = 0 WHERE id = 3');

        $session = FakeSession::withValues($this, [
            'user_id' => 3,
            'user_role' => CurrentUser::ROLE_GESTIONNAIRE,
        ]);

        $app = $this->engine();
        $app->expects($this->once())->method('redirect')->with('/admin/login');

        (new AuthMiddleware($app, new CurrentUser($session), $db, $session))->before([]);
    }

    public function testAnActiveStaffSessionIsLeftAlone(): void
    {
        $db = $this->usersTable();

        $session = FakeSession::withValues($this, [
            'user_id' => 3,
            'user_role' => CurrentUser::ROLE_GESTIONNAIRE,
        ]);

        $app = $this->engine();
        $app->expects($this->never())->method('redirect');

        (new AuthMiddleware($app, new CurrentUser($session), $db, $session))->before([]);
    }

    private function usersTable(): SimplePdo
    {
        $db = $this->sqlite();

        $db->exec('CREATE TABLE users (
            id INTEGER PRIMARY KEY,
            username TEXT,
            role TEXT,
            is_active INTEGER NOT NULL DEFAULT 1
        )');

        $db->exec("INSERT INTO users (id, username, role) VALUES (3, 'lova', 'GESTIONNAIRE')");

        return $db;
    }

    public function testCustomerSpaceSendsAnonymousVisitorToTheCustomerLogin(): void
    {
        $app = $this->engine();
        $app->expects($this->once())->method('redirect')->with('/user/connexion');

        (new CustomerMiddleware($app, $this->currentUser([])))->before([]);
    }

    public function testCustomerSpaceAcceptsACustomer(): void
    {
        $app = $this->engine();
        $app->expects($this->never())->method('redirect');

        (new CustomerMiddleware($app, $this->currentUser(['customer_id' => 7])))->before([]);
    }

    public function testStaffSessionDoesNotOpenTheCustomerSpace(): void
    {
        // Les deux espaces sont étanches : une session de personnel n'ouvre
        // pas /user, et une session client n'ouvre pas /admin.
        $app = $this->engine();
        $app->expects($this->once())->method('redirect')->with('/user/connexion');

        (new CustomerMiddleware($app, $this->currentUser(['user_id' => 1])))->before([]);
    }
}
