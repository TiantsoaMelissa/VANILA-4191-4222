<?php

declare(strict_types=1);

namespace App\Utils;

use flight\database\SimplePdo;

/**
 * Écrit le journal des actions sensibles (table audit_logs).
 *
 * Volontairement sans dépendance HTTP : l'appelant fournit l'acteur
 * (voir CurrentUser::actor()) et éventuellement l'adresse IP.
 *
 * Règle de sécurité (SECURITY.md) : aucun mot de passe ni jeton n'est
 * enregistré. Les clés sensibles des détails sont supprimées avant écriture.
 */
class AuditLogger
{
    public const ACTOR_USER = 'USER';
    public const ACTOR_CUSTOMER = 'CUSTOMER';
    public const ACTOR_ANONYMOUS = 'ANONYMOUS';
    public const ACTOR_SYSTEM = 'SYSTEM';

    public const ACTION_LOGIN_FAILED = 'LOGIN_FAILED';
    public const ACTION_ROLE_CHANGED = 'ROLE_CHANGED';
    public const ACTION_SOFT_DELETE = 'SOFT_DELETE';
    public const ACTION_HARD_DELETE = 'HARD_DELETE';
    public const ACTION_ORDER_STATUS_CHANGED = 'ORDER_STATUS_CHANGED';
    public const ACTION_RESTORE = 'RESTORE';
    public const ACTION_USER_CREATED = 'USER_CREATED';
    public const ACTION_USER_STATUS_CHANGED = 'USER_STATUS_CHANGED';

    /** Clés jamais enregistrées, quelle que soit la casse. */
    private const FORBIDDEN_DETAIL_KEYS = [
        'password',
        'password_hash',
        'password_confirmation',
        'passwd',
        'mot_de_passe',
        'token',
        'token_hash',
        'csrf_token',
        'reset_token',
        'verification_token',
        'secret',
        'api_key',
        'authorization',
        'session_id',
    ];

    /** @var array<int,string> */
    private const ACTOR_TYPES = [
        self::ACTOR_USER,
        self::ACTOR_CUSTOMER,
        self::ACTOR_ANONYMOUS,
        self::ACTOR_SYSTEM,
    ];

    /** @var array<int,string> */
    private const ACTIONS = [
        self::ACTION_LOGIN_FAILED,
        self::ACTION_ROLE_CHANGED,
        self::ACTION_SOFT_DELETE,
        self::ACTION_HARD_DELETE,
        self::ACTION_ORDER_STATUS_CHANGED,
        self::ACTION_RESTORE,
        self::ACTION_USER_CREATED,
        self::ACTION_USER_STATUS_CHANGED,
    ];

    /** @var SimplePdo */
    private $db;

    public function __construct(SimplePdo $db)
    {
        $this->db = $db;
    }

    /**
     * Libellés lisibles des actions, pour l'affichage et les filtres.
     *
     * @return array<string,string>
     */
    public static function actionLabels(): array
    {
        return [
            self::ACTION_LOGIN_FAILED => 'Connexion échouée',
            self::ACTION_ROLE_CHANGED => 'Changement de rôle',
            self::ACTION_SOFT_DELETE => 'Suppression logique',
            self::ACTION_HARD_DELETE => 'Suppression définitive',
            self::ACTION_ORDER_STATUS_CHANGED => 'Changement de statut de commande',
            self::ACTION_RESTORE => 'Restauration depuis la corbeille',
            self::ACTION_USER_CREATED => 'Création d\'un compte du personnel',
            self::ACTION_USER_STATUS_CHANGED => 'Activation ou désactivation d\'un compte',
        ];
    }

    public static function isKnownAction(string $action): bool
    {
        return in_array($action, self::ACTIONS, true);
    }

    /**
     * Enregistre une action sensible.
     *
     * @param string $action Une des constantes ACTION_*
     * @param array{type?:string,id?:int|null,label?:string|null}|null $actor
     * @param array<string,mixed> $details Contexte non sensible (jamais de secret)
     */
    public function log(
        string $action,
        ?array $actor = null,
        ?string $targetType = null,
        ?int $targetId = null,
        array $details = [],
        ?string $ipAddress = null
    ): void {
        $actorType = isset($actor['type']) ? (string) $actor['type'] : self::ACTOR_SYSTEM;

        if (!in_array($actorType, self::ACTOR_TYPES, true)) {
            $actorType = self::ACTOR_SYSTEM;
        }

        $actorId = isset($actor['id']) && $actor['id'] !== null ? (int) $actor['id'] : null;
        $actorLabel = isset($actor['label']) && $actor['label'] !== null
            ? $this->truncate((string) $actor['label'], 150)
            : null;

        $sanitized = self::sanitizeDetails($details);
        $encoded = null;

        if ($sanitized !== []) {
            $json = json_encode($sanitized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $encoded = $json === false ? null : $json;
        }

        $this->db->runQuery(
            'INSERT INTO audit_logs
                (action, actor_type, actor_id, actor_label, target_type, target_id, details, ip_address, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $this->truncate($action, 60),
                $actorType,
                $actorId,
                $actorLabel,
                $targetType === null ? null : $this->truncate($targetType, 50),
                $targetId,
                $encoded,
                $ipAddress === null ? null : $this->truncate($ipAddress, 45),
                date('Y-m-d H:i:s'),
            ]
        );
    }

    /**
     * Retire les clés sensibles (mots de passe, jetons…) à tous les niveaux.
     *
     * @param array<array-key,mixed> $details
     * @return array<array-key,mixed>
     */
    public static function sanitizeDetails(array $details): array
    {
        $clean = [];

        foreach ($details as $key => $value) {
            if (is_string($key) && self::isForbiddenKey($key)) {
                continue;
            }

            if (is_array($value)) {
                $clean[$key] = self::sanitizeDetails($value);
                continue;
            }

            if (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    private static function isForbiddenKey(string $key): bool
    {
        $normalized = strtolower($key);

        foreach (self::FORBIDDEN_DETAIL_KEYS as $forbidden) {
            if (strpos($normalized, $forbidden) !== false) {
                return true;
            }
        }

        return false;
    }

    private function truncate(string $value, int $length): string
    {
        return strlen($value) > $length ? substr($value, 0, $length) : $value;
    }
}
