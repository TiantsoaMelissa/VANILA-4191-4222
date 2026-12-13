<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\Config;
use App\Utils\CurrentUser;
use flight\Engine;

/**
 * Page d'accueil publique : choix du portail.
 *
 * C'est la seule page que voit un visiteur anonyme. Elle n'affiche aucune
 * donnée de gestion et renvoie vers les deux portes d'entrée :
 *   - /login    → espace du personnel
 *   - /connexion → espace client
 *
 * No Flight:: facade. No $_ENV. Inject what you need.
 */
class HomeController
{
    /** @var Engine */
    private $app;

    /** @var Config */
    private $config;

    /** @var CurrentUser */
    private $currentUser;

    public function __construct(Engine $app, Config $config, ?CurrentUser $currentUser = null)
    {
        $this->app = $app;
        $this->config = $config;
        $this->currentUser = $currentUser ?? new CurrentUser();
    }

    public function index(): void
    {
        // Déjà connecté : on envoie chacun chez lui plutôt que sur l'accueil.
        if ($this->currentUser->isAuthenticated()) {
            $this->app->redirect('/dashboard');
            return;
        }

        if ($this->currentUser->customerId() !== null) {
            $this->app->redirect('/products');
            return;
        }

        $this->app->render('welcome', [
            'message' => 'Bienvenue chez VANILA',
            'env' => $this->config->env(),
            'debug' => $this->config->isDebug(),
            'title' => 'Accueil',
        ]);
    }
}
