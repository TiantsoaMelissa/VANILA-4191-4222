<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Table des permissions par rôle, partagée par les contrôleurs et les vues.
 *
 * Les clés alimentent les `{% if permissions.x %}` de app/views/.
 * Le rôle accepté est insensible à la casse (« gestionnaire » ou
 * « GESTIONNAIRE ») ; un rôle inconnu ou null n'obtient aucune permission.
 *
 * Trois rôles, en cercles concentriques :
 *
 *   utilisateur    saisie courante : clients et commandes
 *   gestionnaire   tout le commercial : + produits, catégories, tableau de bord
 *   administrateur droits du gestionnaire + responsabilités : comptes du
 *                  personnel, journal des actions sensibles, corbeille
 *                  (restauration et suppression définitive)
 *
 * La corbeille et la suppression définitive sont réservées à l'administrateur :
 * ce sont les seules opérations qui font réapparaître ou disparaître
 * définitivement des données.
 */
class Permissions
{
    /**
     * @return array<string,bool>
     */
    public static function forRole(?string $role): array
    {
        $permissions = [
            'manage_clients' => false,
            'delete_clients' => false,
            'manage_products' => false,
            'manage_categories' => false,
            'manage_orders' => false,
            'view_dashboard' => false,
            'manage_users' => false,
            'create_users' => false,
            'toggle_users' => false,
            'view_audit_log' => false,
            'view_trash' => false,
            'restore_items' => false,
            'purge_trash' => false,
        ];

        $role = $role === null ? '' : strtolower($role);

        if ($role === 'utilisateur') {
            $permissions['manage_clients'] = true;
            $permissions['manage_orders'] = true;
        }

        if ($role === 'gestionnaire' || $role === 'administrateur') {
            $permissions['manage_clients'] = true;
            $permissions['delete_clients'] = true;
            $permissions['manage_products'] = true;
            $permissions['manage_categories'] = true;
            $permissions['manage_orders'] = true;
            $permissions['view_dashboard'] = true;
        }

        // L'administrateur a tout ce qu'a le gestionnaire, plus ses
        // responsabilités propres.
        if ($role === 'administrateur') {
            $permissions['manage_users'] = true;
            $permissions['create_users'] = true;
            $permissions['toggle_users'] = true;
            $permissions['view_audit_log'] = true;
            $permissions['view_trash'] = true;
            $permissions['restore_items'] = true;
            $permissions['purge_trash'] = true;
        }

        return $permissions;
    }
}
