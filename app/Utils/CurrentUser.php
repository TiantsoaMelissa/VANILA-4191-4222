<?php

declare(strict_types=1);

namespace App\Utils;

use flight\Session;

/**
 * Identité de l'utilisateur courant, lue dans la session.
 *
 * Seule porte d'entrée pour savoir « qui agit » : utilisée par les
 * contrôleurs, le garde d'accès administrateur et le journal d'audit.
 * Injecte flight\Session (jamais $_SESSION) — voir app/Middleware/AGENTS.md.
 */
class CurrentUser
{
    public const ROLE_UTILISATEUR = 'UTILISATEUR';
    public const ROLE_GESTIONNAIRE = 'GESTIONNAIRE';
    public const ROLE_ADMINISTRATEUR = 'ADMINISTRATEUR';

    /** @var array<int,string> */
    private const ROLES = [
        self::ROLE_UTILISATEUR,
        self::ROLE_GESTIONNAIRE,
        self::ROLE_ADMINISTRATEUR,
    ];

    /** @var Session|null */
    private $session;

    public function __construct(?Session $session = null)
    {
        $this->session = $session;
    }

    /**
     * Rôles connus et leur libellé.
     *
     * @return array<string,string>
     */
    public static function roleLabels(): array
    {
        return [
            self::ROLE_UTILISATEUR => 'Utilisateur',
            self::ROLE_GESTIONNAIRE => 'Gestionnaire',
            self::ROLE_ADMINISTRATEUR => 'Administrateur',
        ];
    }

    public static function isKnownRole(string $role): bool
    {
        return in_array(strtoupper($role), self::ROLES, true);
    }

    /** Membre du personnel connecté ? */
    public function isAuthenticated(): bool
    {
        return $this->id() !== null;
    }

    public function id(): ?int
    {
        $id = $this->get('user_id');

        if (is_int($id)) {
            return $id > 0 ? $id : null;
        }

        if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
            return (int) $id;
        }

        return null;
    }

    public function username(): ?string
    {
        $username = $this->get('user_username');

        return is_string($username) && $username !== '' ? $username : null;
    }

    /** Rôle en base (majuscules) ; null si personne n'est connecté. */
    public function role(): ?string
    {
        if (!$this->isAuthenticated()) {
            return null;
        }

        $role = $this->get('user_role');

        if (is_string($role) && self::isKnownRole($role)) {
            return strtoupper($role);
        }

        return self::ROLE_UTILISATEUR;
    }

    /** Rôle en minuscules, forme attendue par la table des permissions. */
    public function roleKey(): ?string
    {
        $role = $this->role();

        return $role === null ? null : strtolower($role);
    }

    public function roleLabel(): ?string
    {
        $role = $this->role();

        return $role === null ? null : (self::roleLabels()[$role] ?? $role);
    }

    public function isAdmin(): bool
    {
        return $this->role() === self::ROLE_ADMINISTRATEUR;
    }

    public function customerId(): ?int
    {
        $id = $this->get('customer_id');

        if (is_int($id)) {
            return $id > 0 ? $id : null;
        }

        if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
            return (int) $id;
        }

        return null;
    }

    /**
     * Acteur à enregistrer dans le journal d'audit.
     *
     * @return array{type:string,id:int|null,label:string|null}
     */
    public function actor(): array
    {
        if ($this->isAuthenticated()) {
            return [
                'type' => AuditLogger::ACTOR_USER,
                'id' => $this->id(),
                'label' => $this->username(),
            ];
        }

        $customerId = $this->customerId();

        if ($customerId !== null) {
            $username = $this->get('customer_username');

            return [
                'type' => AuditLogger::ACTOR_CUSTOMER,
                'id' => $customerId,
                'label' => is_string($username) && $username !== '' ? $username : null,
            ];
        }

        return [
            'type' => AuditLogger::ACTOR_ANONYMOUS,
            'id' => null,
            'label' => null,
        ];
    }

    /**
     * @return mixed
     */
    private function get(string $key)
    {
        if ($this->session === null) {
            return null;
        }

        return $this->session->get($key);
    }
}
