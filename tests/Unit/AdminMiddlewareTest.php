<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Middleware\AdminMiddleware;
use App\Utils\CurrentUser;
use flight\Engine;
use flight\Session;
use PHPUnit\Framework\TestCase;

class AdminMiddlewareTest extends TestCase
{
    /**
     * @param array<string,mixed> $values
     */
    private function currentUser(array $values): CurrentUser
    {
        $session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();

        $session->method('get')
            ->willReturnCallback(
                /**
                 * @param mixed $default
                 * @return mixed
                 */
                static function (string $key, $default = null) use ($values) {
                    return $values[$key] ?? $default;
                }
            );

        return new CurrentUser($session);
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

    public function testVisitorIsSentToTheLoginPage(): void
    {
        $app = $this->engine();

        $app->expects($this->once())->method('redirect')->with('/admin/login');
        $app->expects($this->never())->method('halt');

        (new AdminMiddleware($app, $this->currentUser([])))->before([]);
    }

    public function testSignedInNonAdminIsForbidden(): void
    {
        $app = $this->engine();

        $app->expects($this->never())->method('redirect');
        $app->expects($this->once())
            ->method('halt')
            ->with(403, $this->stringContains('administrateurs'));

        $currentUser = $this->currentUser([
            'user_id' => 5,
            'user_role' => CurrentUser::ROLE_GESTIONNAIRE,
        ]);

        (new AdminMiddleware($app, $currentUser))->before([]);
    }

    public function testAdministratorPassesThrough(): void
    {
        $app = $this->engine();

        $app->expects($this->never())->method('redirect');
        $app->expects($this->never())->method('halt');

        $currentUser = $this->currentUser([
            'user_id' => 1,
            'user_role' => CurrentUser::ROLE_ADMINISTRATEUR,
        ]);

        (new AdminMiddleware($app, $currentUser))->before([]);
    }

    public function testACustomerSessionDoesNotOpenTheAdminArea(): void
    {
        $app = $this->engine();

        $app->expects($this->once())->method('redirect')->with('/admin/login');

        (new AdminMiddleware($app, $this->currentUser(['customer_id' => 9])))->before([]);
    }
}
