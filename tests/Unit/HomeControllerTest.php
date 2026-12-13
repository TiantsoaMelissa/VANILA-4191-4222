<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\HomeController;
use App\Utils\Config;
use App\Utils\CurrentUser;
use flight\Engine;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeRequest;
use Tests\Support\FakeSession;

class HomeControllerTest extends TestCase
{
    private function config(): Config
    {
        return new Config([
            'app' => [
                'env' => 'testing',
                'debug' => true,
            ],
        ]);
    }

    /**
     * @param array<string,mixed> $session
     */
    private function currentUser(array $session): CurrentUser
    {
        return new CurrentUser(FakeSession::withValues($this, $session));
    }

    public function testIndexRendersWelcomeViaEngine(): void
    {
        // render() is a mapped Engine method (via __call), not a real method
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render'])
            ->getMock();

        $app->expects($this->once())
            ->method('render')
            ->with(
                'welcome',
                $this->callback(static function (array $data): bool {
                    return isset($data['message'], $data['env'], $data['debug'])
                        && $data['env'] === 'testing'
                        && $data['debug'] === true;
                })
            );

        (new HomeController($app, $this->config()))->index();
    }

    public function testSignedInStaffIsSentToItsOwnSpace(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'redirect'])
            ->getMock();

        $app->expects($this->once())->method('redirect')->with('/admin/dashboard');
        $app->expects($this->never())->method('render');

        $controller = new HomeController($app, $this->config(), $this->currentUser(['user_id' => 1]));
        $controller->index();
    }

    public function testSignedInCustomerIsSentToTheCatalogue(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'redirect'])
            ->getMock();

        $app->expects($this->once())->method('redirect')->with('/user/products');
        $app->expects($this->never())->method('render');

        $controller = new HomeController($app, $this->config(), $this->currentUser(['customer_id' => 9]));
        $controller->index();
    }

    /**
     * @return array<int,array{0:string,1:string,2:array<string,mixed>}>
     */
    public function legacyPathProvider(): array
    {
        return [
            ['/login', '/admin/login', []],
            ['/dashboard', '/admin/dashboard', []],
            ['/clients', '/admin/clients', []],
            ['/corbeille', '/admin/corbeille', []],
            ['/connexion', '/user/connexion', []],
            ['/register', '/user/inscription', []],
            ['/forgot-password', '/user/mot-de-passe-oublie', []],
            // Le catalogue existe dans les deux espaces : la session tranche.
            ['/products', '/user/products', []],
            ['/products', '/admin/products', ['user_id' => 1]],
            ['/products', '/user/products', ['customer_id' => 4]],
            // Avec une barre finale ou des paramètres, la cible est la même.
            ['/dashboard/', '/admin/dashboard', []],
            ['/clients?page=2', '/admin/clients', []],
            // Adresse inconnue : retour à l'accueil.
            ['/nulle-part', '/', []],
        ];
    }

    /**
     * @dataProvider legacyPathProvider
     * @param array<string,mixed> $session
     */
    public function testOldAddressesRedirectToTheirNewPlace(string $path, string $expected, array $session): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['redirect', 'request'])
            ->getMock();

        $app->method('request')->willReturn(FakeRequest::make('GET', [], [], '203.0.113.5', $path));
        $app->expects($this->once())->method('redirect')->with($expected);

        (new HomeController($app, $this->config(), $this->currentUser($session)))->legacy();
    }

    public function testEveryLegacyPathHasATarget(): void
    {
        foreach (HomeController::LEGACY_PATHS as $path => $target) {
            $this->assertStringStartsWith('/', $path);
            // '' = cible calculée selon la session (le catalogue).
            $this->assertTrue($target === '' || strpos($target, '/admin/') === 0 || strpos($target, '/user/') === 0, $path);
        }
    }
}
