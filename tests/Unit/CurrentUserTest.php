<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\AuditLogger;
use App\Utils\CurrentUser;
use flight\Session;
use PHPUnit\Framework\TestCase;

class CurrentUserTest extends TestCase
{
    /**
     * @param array<string,mixed> $values
     */
    private function session(array $values): Session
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

        return $session;
    }

    public function testWithoutSessionNobodyIsAuthenticated(): void
    {
        $user = new CurrentUser();

        $this->assertFalse($user->isAuthenticated());
        $this->assertFalse($user->isAdmin());
        $this->assertNull($user->id());
        $this->assertNull($user->role());
        $this->assertNull($user->roleKey());
        $this->assertNull($user->roleLabel());
    }

    public function testSignedInAdministratorIsRecognized(): void
    {
        $user = new CurrentUser($this->session([
            'user_id' => 3,
            'user_username' => 'mia',
            'user_role' => 'ADMINISTRATEUR',
        ]));

        $this->assertTrue($user->isAuthenticated());
        $this->assertTrue($user->isAdmin());
        $this->assertSame(3, $user->id());
        $this->assertSame('mia', $user->username());
        $this->assertSame('administrateur', $user->roleKey());
        $this->assertSame('Administrateur', $user->roleLabel());
    }

    public function testManagerIsNotAdmin(): void
    {
        $user = new CurrentUser($this->session([
            'user_id' => '7',
            'user_role' => 'GESTIONNAIRE',
        ]));

        $this->assertSame(7, $user->id());
        $this->assertFalse($user->isAdmin());
    }

    public function testUnknownRoleInSessionFallsBackToTheLowestRole(): void
    {
        $user = new CurrentUser($this->session([
            'user_id' => 1,
            'user_role' => 'SUPERADMIN',
        ]));

        $this->assertSame(CurrentUser::ROLE_UTILISATEUR, $user->role());
        $this->assertFalse($user->isAdmin());
    }

    public function testStaffSessionWinsOverCustomerSessionForTheAuditActor(): void
    {
        $user = new CurrentUser($this->session([
            'user_id' => 3,
            'user_username' => 'mia',
            'user_role' => 'ADMINISTRATEUR',
            'customer_id' => 9,
            'customer_username' => 'client',
        ]));

        $this->assertSame(
            ['type' => AuditLogger::ACTOR_USER, 'id' => 3, 'label' => 'mia'],
            $user->actor()
        );
    }

    public function testCustomerActorIsUsedWhenOnlyAClientIsSignedIn(): void
    {
        $user = new CurrentUser($this->session([
            'customer_id' => 9,
            'customer_username' => 'client',
        ]));

        $this->assertSame(
            ['type' => AuditLogger::ACTOR_CUSTOMER, 'id' => 9, 'label' => 'client'],
            $user->actor()
        );
    }

    public function testVisitorIsLoggedAsAnonymous(): void
    {
        $this->assertSame(
            ['type' => AuditLogger::ACTOR_ANONYMOUS, 'id' => null, 'label' => null],
            (new CurrentUser($this->session([])))->actor()
        );
    }

    public function testKnownRolesAreCaseInsensitive(): void
    {
        $this->assertTrue(CurrentUser::isKnownRole('administrateur'));
        $this->assertTrue(CurrentUser::isKnownRole('GESTIONNAIRE'));
        $this->assertFalse(CurrentUser::isKnownRole('root'));
    }
}
