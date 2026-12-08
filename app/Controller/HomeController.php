<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\Config;
use flight\Engine;

/**
 * Welcome page controller — canonical controller example for the skeleton.
 *
 * No Flight:: facade. No $_ENV. Inject what you need.
 */
class HomeController
{
    /** @var Engine */
    private $app;

    /** @var Config */
    private $config;

    /**
     * @param Engine $app
     */
    public function __construct(Engine $app, Config $config)
    {
        $this->app = $app;
        $this->config = $config;
    }

    public function index(): void
    {
        $this->app->render('welcome', [
            'message' => 'Bienvenue chez VANILA',
            'env' => $this->config->env(),
            'debug' => $this->config->isDebug(),
            'title' => 'Accueil',
            'role' => 'Visiteur',
            'permissions' => [
                'view_dashboard' => false,
                'manage_clients' => false,
                'manage_products' => false,
                'manage_categories' => false,
                'manage_orders' => false,
                'manage_users' => false,
                'delete_clients' => false,
            ],
        ]);
    }
}
