<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\Config;
use App\Utils\CurrentUser;
use flight\Engine;

/**
 * Accueil public et redirections des anciennes adresses.
 *
 * L'accueil est la seule page que voit un visiteur anonyme : elle n'affiche
 * aucune donnée de gestion et mène aux deux espaces, qui sont séparés.
 *   - /admin/login    → espace du personnel
 *   - /user/connexion → espace client
 *
 * No Flight:: facade. No $_ENV. Inject what you need.
 */
class HomeController
{
    /**
     * Anciennes adresses → nouvelle place.
     *
     * '' comme cible signifie « dépend de la session » (voir legacy()).
     *
     * @var array<string,string>
     */
    public const LEGACY_PATHS = [
        '/login' => '/admin/login',
        '/logout' => '/admin/logout',
        '/dashboard' => '/admin/dashboard',
        '/vanila' => '/admin/dashboard',
        '/profile' => '/admin/profile',
        '/clients' => '/admin/clients',
        '/categories' => '/admin/categories',
        '/orders' => '/admin/orders',
        '/users' => '/admin/users',
        '/corbeille' => '/admin/corbeille',
        '/admin/journal' => '/admin/journal',
        '/connexion' => '/user/connexion',
        '/inscription' => '/user/inscription',
        '/register' => '/user/inscription',
        '/forgot-password' => '/user/mot-de-passe-oublie',
        '/mot-de-passe-oublie' => '/user/mot-de-passe-oublie',
        '/products' => '',
    ];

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
        // Déjà connecté : on envoie chacun dans son espace.
        if ($this->currentUser->isAuthenticated()) {
            $this->app->redirect('/admin/dashboard');
            return;
        }

        if ($this->currentUser->customerId() !== null) {
            $this->app->redirect('/user/products');
            return;
        }

        $this->app->render('welcome', [
            'message' => 'Bienvenue chez VANILA',
            'env' => $this->config->env(),
            'debug' => $this->config->isDebug(),
            'title' => 'Accueil',
        ]);
    }

    /**
     * Redirige une ancienne adresse vers sa nouvelle place.
     *
     * Les liens et favoris d'avant la séparation des espaces continuent donc
     * de fonctionner. Une adresse partagée par les deux espaces (le
     * catalogue) suit la session en cours.
     */
    public function legacy(): void
    {
        $this->app->redirect($this->legacyTarget($this->requestPath()));
    }

    private function legacyTarget(string $path): string
    {
        $target = self::LEGACY_PATHS[$path] ?? null;

        if ($target === null) {
            return '/';
        }

        if ($target !== '') {
            return $target;
        }

        // Catalogue : chacun le voit dans son espace.
        if ($this->currentUser->isAuthenticated()) {
            return '/admin/products';
        }

        return '/user/products';
    }

    /** Chemin demandé, sans paramètres ni barre oblique finale. */
    private function requestPath(): string
    {
        try {
            $url = (string) $this->app->request()->url;
        } catch (\Throwable $e) {
            return '/';
        }

        $path = (string) parse_url($url, PHP_URL_PATH);

        if ($path === '') {
            return '/';
        }

        $path = rtrim($path, '/');

        return $path === '' ? '/' : $path;
    }
}
