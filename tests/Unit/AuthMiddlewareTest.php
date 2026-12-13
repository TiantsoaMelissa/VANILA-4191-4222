<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Middleware\AuthMiddleware;
use App\Middleware\CustomerMiddleware;
use App\Utils\CurrentUser;
use flight\Engine;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeSession;

class AuthMiddlewareTest extends TestCase
{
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
