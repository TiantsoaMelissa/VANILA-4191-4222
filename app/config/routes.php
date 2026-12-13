<?php

/**
 * Application routes.
 *
 * Deux espaces étanches, plus une entrée publique :
 *
 *   /            accueil public : choix de l'espace
 *   /admin/…     espace du personnel  — AuthMiddleware (session de personnel)
 *   /user/…      espace client        — pages d'authentification publiques,
 *                                       catalogue derrière CustomerMiddleware
 *
 * Les anciennes adresses (/login, /dashboard, /connexion, …) redirigent vers
 * leur nouvelle place : voir HomeController::legacy().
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
use App\Controller\CustomerController;
use App\Middleware\AdminMiddleware;
use App\Middleware\AuthMiddleware;
use App\Middleware\CustomerMiddleware;
use App\Middleware\SecurityHeadersMiddleware;
use App\Utils\DatabaseFactory;
use flight\net\Router;

$router->group('', function (Router $router) use ($config) {

    /*
     * ACCUEIL PUBLIC
     */

    $router->get('/', [HomeController::class, 'index']);

    // Pages d'erreur
    $router->get('/403', [VanilaController::class, 'forbidden']);
    $router->get('/404', [VanilaController::class, 'notFound']);
    $router->get('/500', [VanilaController::class, 'serverError']);

    /*
     * ESPACE CLIENT — /user
     */

    $router->group('/user', function (Router $router) {

        // Authentification : pages publiques de l'espace client
        $router->get('/connexion', [CustomerAuthController::class, 'loginForm']);
        $router->post('/connexion', [CustomerAuthController::class, 'login']);

        $router->get('/inscription', [CustomerAuthController::class, 'registerForm']);
        $router->post('/inscription', [CustomerAuthController::class, 'register']);

        $router->post('/deconnexion', [CustomerAuthController::class, 'logout']);

        $router->get('/mot-de-passe-oublie', [CustomerAuthController::class, 'forgotPasswordForm']);
        $router->post('/mot-de-passe-oublie', [CustomerAuthController::class, 'requestPasswordReset']);

        $router->get('/reinitialiser-mot-de-passe/@token:[a-f0-9]+', [CustomerAuthController::class, 'resetPasswordForm']);
        $router->post('/reinitialiser-mot-de-passe', [CustomerAuthController::class, 'resetPassword']);

        $router->get('/verifier-email/@token:[a-f0-9]+', [CustomerAuthController::class, 'verifyEmail']);
        $router->post('/renvoyer-verification', [CustomerAuthController::class, 'resendVerification']);

        // Catalogue et commandes : réservés aux clients connectés
        $router->group('', function (Router $router) {
            $router->get('/products', [CustomerController::class, 'catalog']);
            $router->get('/products/@id:[0-9]+', [CustomerController::class, 'product']);
            $router->get('/products/@id:[0-9]+/photo', [CustomerController::class, 'photo']);

            // Commande en cours : le client ajoute depuis le catalogue ou la
            // fiche d'un produit, puis ouvre « Voir ma commande ».
            $router->post('/panier/@id:[0-9]+/ajouter', [CustomerController::class, 'addToCart']);
            $router->get('/panier', [CustomerController::class, 'cart']);
            $router->post('/panier/@id:[0-9]+', [CustomerController::class, 'updateCartLine']);
            $router->post('/panier/vider', [CustomerController::class, 'clearCart']);

            // Commandes envoyées.
            $router->get('/commandes', [CustomerController::class, 'orders']);
            $router->post('/commandes', [CustomerController::class, 'createOrder']);
            $router->get('/commandes/@id:[0-9]+', [CustomerController::class, 'order']);
            $router->post('/commandes/@id:[0-9]+/annuler', [CustomerController::class, 'cancelOrder']);
            $router->post('/commandes/@id:[0-9]+/reception', [CustomerController::class, 'updateReception']);
        }, [CustomerMiddleware::class]);

    });

    /*
     * ESPACE PERSONNEL — /admin
     */

    // Connexion du personnel : publique, sinon personne ne pourrait entrer
    $router->get('/admin', [VanilaController::class, 'login']);
    $router->get('/admin/login', [VanilaController::class, 'login']);
    $router->post('/admin/login', [VanilaController::class, 'login']);
    $router->get('/admin/logout', [VanilaController::class, 'logout']);

    $router->group('/admin', function (Router $router) use ($config) {

        // Tableau de bord et profil
        $router->get('/dashboard', [VanilaController::class, 'dashboard']);
        $router->get('/profile', [VanilaController::class, 'profile']);
        $router->post('/profile/preferences', [VanilaController::class, 'updatePreferences']);

        // Produits
        $router->get('/products', [VanilaController::class, 'products']);
        $router->get('/products/new', [VanilaController::class, 'productForm']);
        $router->post('/products', [VanilaController::class, 'createProduct']);

        $router->get('/products/@id:[0-9]+/edit', [VanilaController::class, 'editProduct']);
        $router->post('/products/@id:[0-9]+', [VanilaController::class, 'updateProduct']);
        $router->post('/products/@id:[0-9]+/delete', [VanilaController::class, 'deleteProduct']);

        $router->get('/products/@id:[0-9]+/photo', [VanilaController::class, 'productPhoto']);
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

        // Corbeille — administrateurs seulement : la restauration et la
        // suppression définitive sont de sa responsabilité.
        $router->group('/corbeille', function (Router $router) {
            $router->get('', [TrashController::class, 'index']);

            $router->post('/products/@id:[0-9]+/restore', [TrashController::class, 'restoreProduct']);
            $router->post('/clients/@id:[0-9]+/restore', [TrashController::class, 'restoreClient']);
            $router->post('/categories/@id:[0-9]+/restore', [TrashController::class, 'restoreCategory']);

            $router->post('/products/@id:[0-9]+/purge', [TrashController::class, 'purgeProduct']);
            $router->post('/clients/@id:[0-9]+/purge', [TrashController::class, 'purgeClient']);
            $router->post('/categories/@id:[0-9]+/purge', [TrashController::class, 'purgeCategory']);
        }, [AdminMiddleware::class]);

        // Utilisateurs — administrateurs seulement : création des comptes du
        // personnel, changement de rôle, activation et désactivation.
        $router->group('/users', function (Router $router) {
            $router->get('', [VanilaController::class, 'users']);
            $router->get('/new', [VanilaController::class, 'userForm']);
            $router->post('', [VanilaController::class, 'createUser']);
            $router->post('/@id:[0-9]+/role', [VanilaController::class, 'updateUserRole']);
            $router->post('/@id:[0-9]+/etat', [VanilaController::class, 'toggleUser']);
        }, [AdminMiddleware::class]);

        // Journal — administrateurs seulement (AdminMiddleware).
        // Le journal vit en base : sans base de données, la page n'existe pas.
        if (DatabaseFactory::isEnabled($config)) {
            $router->group('', function (Router $router) {
                $router->get('/journal', [AuditLogController::class, 'index']);
            }, [AdminMiddleware::class]);
        }

    }, [AuthMiddleware::class]);

    /*
     * ANCIENNES ADRESSES — redirection vers le bon espace
     */

    foreach (HomeController::LEGACY_PATHS as $path => $target) {
        $router->get($path, [HomeController::class, 'legacy']);
    }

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
