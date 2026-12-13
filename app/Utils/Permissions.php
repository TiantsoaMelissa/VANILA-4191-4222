<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Table des permissions par rôle, partagée par les contrôleurs et les vues.
 *
 * Les clés alimentent les `{% if permissions.x %}` de app/views/.
 * Le rôle accepté est insensible à la casse (« gestionnaire » ou
 * « GESTIONNAIRE ») ; un rôle inconnu ou null n'obtient aucune permission.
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
            'view_audit_log' => false,
        ];

        $role = $role === null ? '' : strtolower($role);

        if ($role === 'gestionnaire' || $role === 'administrateur') {
            $permissions['manage_clients'] = true;
            $permissions['delete_clients'] = true;
            $permissions['manage_products'] = true;
            $permissions['manage_categories'] = true;
            $permissions['manage_orders'] = true;
            $permissions['view_dashboard'] = true;
        }

        if ($role === 'administrateur') {
            $permissions['manage_users'] = true;
            $permissions['view_audit_log'] = true;
        }

        if ($role === 'utilisateur') {
            $permissions['manage_clients'] = true;
            $permissions['manage_orders'] = true;
        }

        return $permissions;
    }
}
