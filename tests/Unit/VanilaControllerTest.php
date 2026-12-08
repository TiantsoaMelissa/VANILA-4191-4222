<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\VanilaController;
use flight\Engine;
use PHPUnit\Framework\TestCase;

class VanilaControllerTest extends TestCase
{
    public function testDashboardRendersDemoDataAndManagerPermissions(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render'])
            ->getMock();

        $app->expects($this->once())
            ->method('render')
            ->with(
                'dashboard',
                $this->callback(static function (array $data): bool {
                    return $data['title'] === 'Tableau de bord'
                        && $data['demoData'] === true
                        && $data['permissions']['manage_clients'] === true
                        && $data['permissions']['manage_users'] === false;
                })
            );

        (new VanilaController($app))->dashboard();
    }

    public function testOrderFormRendersProductsAndClients(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render'])
            ->getMock();

        $app->expects($this->once())
            ->method('render')
            ->with(
                'orders/form',
                $this->callback(static function (array $data): bool {
                    return count($data['clients']) === 2
                        && count($data['products']) === 3
                        && $data['demoData'] === true;
                })
            );

        (new VanilaController($app))->orderForm();
    }

    public function testLoginUsesAuthenticationLayoutContract(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render'])
            ->getMock();

        $app->expects($this->once())
            ->method('render')
            ->with('auth/login', ['title' => 'Connexion']);

        (new VanilaController($app))->login();
    }
}
