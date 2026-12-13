<?php

/**
 * Application routes.
 *
 * Trois zones, dans cet ordre :
 *   1. Public       — accueil, portail client (connexion, inscription), erreurs
 *   2. Catalogue    — produits en lecture : personnel OU client connecté
 *   3. Personnel    — gestion complète, derrière AuthMiddleware
 *
 * @var \flight\net\Router $router
 * @var \App\Utils\Config $config
 */

use App\Controller\AuditLogController;
use App\Controller\HomeController;
use App\Controller\PostController;
use App\Controller\TrashController;
use App\Controller\VanilaController;
use App\Controller\CustomerAuthController;
use App\Middleware\AdminMiddleware;
use App\Middleware\AuthMiddleware;
use App\Middleware\CatalogMiddleware;
use App\Middleware\SecurityHeadersMiddleware;
use App\Utils\DatabaseFactory;
use flight\net\Router;

$router->group('', function (Router $router) use ($config) {

    /*
     * 1. ZONE PUBLIQUE
     */

    // Accueil : choix du portail (personnel ou client)
    $router->get('/', [HomeController::class, 'index']);

    // Connexion du personnel
    $router->get('/login', [VanilaController::class, 'login']);
    $router->post('/login', [VanilaController::class, 'login']);
    $router->get('/logout', [VanilaController::class, 'logout']);

    // Anciennes adresses du personnel : le compte client vit sur le portail client
    $router->get('/register', [VanilaController::class, 'register']);
    $router->get('/forgot-password', [VanilaController::class, 'forgotPassword']);

    // Portail client
    $router->get('/inscription', [CustomerAuthController::class, 'registerForm']);
    $router->post('/inscription', [CustomerAuthController::class, 'register']);

    $router->get('/connexion', [CustomerAuthController::class, 'loginForm']);
    $router->post('/connexion', [CustomerAuthController::class, 'login']);

    $router->post('/deconnexion', [CustomerAuthController::class, 'logout']);

    $router->get('/mot-de-passe-oublie', [CustomerAuthController::class, 'forgotPasswordForm']);
    $router->post('/mot-de-passe-oublie', [CustomerAuthController::class, 'requestPasswordReset']);

    $router->get('/reinitialiser-mot-de-passe/@token:[a-f0-9]+', [CustomerAuthController::class, 'resetPasswordForm']);
    $router->post('/reinitialiser-mot-de-passe', [CustomerAuthController::class, 'resetPassword']);

    $router->get('/verifier-email/@token:[a-f0-9]+', [CustomerAuthController::class, 'verifyEmail']);
    $router->post('/renvoyer-verification', [CustomerAuthController::class, 'resendVerification']);

    // Erreurs
    $router->get('/403', [VanilaController::class, 'forbidden']);
    $router->get('/404', [VanilaController::class, 'notFound']);
    $router->get('/500', [VanilaController::class, 'serverError']);

    /*
     * 2. CATALOGUE — personnel ou client connecté
     */

    $router->group('', function (Router $router) {
        $router->get('/products', [VanilaController::class, 'products']);
        $router->get('/products/@id:[0-9]+/photo', [VanilaController::class, 'productPhoto']);
    }, [CatalogMiddleware::class]);

    /*
     * 3. ZONE PERSONNEL — connexion obligatoire
     */

    $router->group('', function (Router $router) use ($config) {

        // Produits : gestion
        $router->get('/products/new', [VanilaController::class, 'productForm']);
        $router->post('/products', [VanilaController::class, 'createProduct']);

        $router->get('/products/@id:[0-9]+/edit', [VanilaController::class, 'editProduct']);
        $router->post('/products/@id:[0-9]+', [VanilaController::class, 'updateProduct']);
        $router->post('/products/@id:[0-9]+/delete', [VanilaController::class, 'deleteProduct']);

        $router->get('/products/@id:[0-9]+', [VanilaController::class, 'productDetail']);

        // Clients
        $router->get('/clients', [VanilaController::class, 'clients']);
        $router->get('/clients/new', [VanilaController::class, 'clientForm']);
        $router->post('/clients', [VanilaController::class, 'createClient']);

        $router->get('/clients/@id:[0-9]+/edit', [VanilaController::class, 'editClient']);
        $router->post('/clients/@id:[0-9]+', [VanilaController::class, 'updateClient']);
        $router->post('/clients/@id:[0-9]+/delete', [VanilaController::class, 'deleteClient']);

        $router->get('/clients/@id:[0-9]+', [VanilaController::class, 'clientDetail']);

        // Catégories
        $router->get('/categories', [VanilaController::class, 'categories']);
        $router->get('/categories/new', [VanilaController::class, 'categoryForm']);
        $router->post('/categories', [VanilaController::class, 'createCategory']);

        $router->get('/categories/@id:[0-9]+/edit', [VanilaController::class, 'editCategory']);
        $router->post('/categories/@id:[0-9]+', [VanilaController::class, 'updateCategory']);
        $router->post('/categories/@id:[0-9]+/delete', [VanilaController::class, 'deleteCategory']);

        // Commandes
        $router->get('/orders', [VanilaController::class, 'orders']);
        $router->get('/orders/new', [VanilaController::class, 'orderForm']);
        $router->get('/orders/@id:[0-9]+', [VanilaController::class, 'orderDetail']);
        $router->post('/orders', [VanilaController::class, 'createOrder']);
        $router->post('/orders/cancel', [VanilaController::class, 'cancelOrder']);
        $router->post('/orders/@id:[0-9]+/status', [VanilaController::class, 'updateOrderStatus']);

        // Corbeille : éléments supprimés et restauration
        $router->get('/corbeille', [TrashController::class, 'index']);
        $router->post('/corbeille/products/@id:[0-9]+/restore', [TrashController::class, 'restoreProduct']);
        $router->post('/corbeille/clients/@id:[0-9]+/restore', [TrashController::class, 'restoreClient']);
        $router->post('/corbeille/categories/@id:[0-9]+/restore', [TrashController::class, 'restoreCategory']);

        // Tableau de bord et profil
        $router->get('/dashboard', [VanilaController::class, 'dashboard']);
        $router->get('/vanila', [VanilaController::class, 'dashboard']);
        $router->get('/profile', [VanilaController::class, 'profile']);
        $router->post('/profile/preferences', [VanilaController::class, 'updatePreferences']);

        // Utilisateurs
        $router->get('/users', [VanilaController::class, 'users']);
        $router->get('/users/new', [VanilaController::class, 'userForm']);
        $router->post('/users/@id:[0-9]+/role', [VanilaController::class, 'updateUserRole']);

        // Administration — réservée aux administrateurs (AdminMiddleware).
        // Le journal vit en base : sans base de données, la page n'existe pas.
        if (DatabaseFactory::isEnabled($config)) {
            $router->group('/admin', function (Router $router) {
                $router->get('/journal', [AuditLogController::class, 'index']);
            }, [AdminMiddleware::class]);
        }

    }, [AuthMiddleware::class]);

    /*
     * Démonstration du squelette (posts) et API publique de lecture
     */
    if (DatabaseFactory::isEnabled($config)) {

        $router->get('/posts', [PostController::class, 'index']);
        $router->get('/posts/@id:[0-9]+', [PostController::class, 'show']);

        $router->group('/api', function (Router $router) {
            $router->get('/posts', [PostController::class, 'apiIndex']);
            $router->get('/posts/@id:[0-9]+', [PostController::class, 'apiShow']);
        });
    }

}, [SecurityHeadersMiddleware::class]);
