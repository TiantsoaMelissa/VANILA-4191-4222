<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\AuditLogger;
use App\Utils\CurrentUser;
use App\Utils\Permissions;
use flight\database\SimplePdo;
use flight\Engine;

/**
 * Journal des actions sensibles (/admin/journal).
 *
 * L'accès administrateur est contrôlé par App\Middleware\AdminMiddleware,
 * attaché au groupe /admin dans app/config/routes.php.
 */
class AuditLogController
{
    private const PER_PAGE = 20;

    /** @var Engine */
    private $app;

    /** @var SimplePdo */
    private $db;

    /** @var CurrentUser */
    private $currentUser;

    public function __construct(Engine $app, SimplePdo $db, CurrentUser $currentUser)
    {
        $this->app = $app;
        $this->db = $db;
        $this->currentUser = $currentUser;
    }

    public function index(): void
    {
        $query = $this->app->request()->query;

        $action = (string) ($query['action'] ?? '');
        $actor = (string) ($query['actor'] ?? '');
        $dateFrom = (string) ($query['date_from'] ?? '');
        $dateTo = (string) ($query['date_to'] ?? '');

        if (!AuditLogger::isKnownAction($action)) {
            $action = '';
        }

        if (!self::isValidDate($dateFrom)) {
            $dateFrom = '';
        }

        if (!self::isValidDate($dateTo)) {
            $dateTo = '';
        }

        [$actorType, $actorId] = self::parseActor($actor);

        if ($actorType === null) {
            $actor = '';
        }

        $where = ' WHERE 1 = 1';
        /** @var array<int,int|string> $params */
        $params = [];

        if ($action !== '') {
            $where .= ' AND action = ?';
            $params[] = $action;
        }

        if ($actorType !== null) {
            $where .= ' AND actor_type = ?';
            $params[] = $actorType;

            if ($actorId !== null) {
                $where .= ' AND actor_id = ?';
                $params[] = $actorId;
            } else {
                $where .= ' AND actor_id IS NULL';
            }
        }

        if ($dateFrom !== '') {
            $where .= ' AND created_at >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }

        if ($dateTo !== '') {
            $where .= ' AND created_at <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }

        $countRow = $this->db->fetchRow(
            'SELECT COUNT(*) AS total FROM audit_logs' . $where,
            $params
        );

        $total = 0;

        if ($countRow !== null) {
            $countData = $this->rowData($countRow);
            $total = (int) ($countData['total'] ?? 0);
        }

        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        $currentPage = max(1, (int) ($query['page'] ?? 1));
        $currentPage = min($currentPage, $totalPages);
        $offset = ($currentPage - 1) * self::PER_PAGE;

        $rows = $this->db->fetchAll(
            'SELECT id, action, actor_type, actor_id, actor_label, target_type, target_id,
                    details, ip_address, created_at
             FROM audit_logs'
            . $where
            . ' ORDER BY created_at DESC, id DESC'
            . ' LIMIT ' . self::PER_PAGE . ' OFFSET ' . $offset,
            $params
        );

        $labels = AuditLogger::actionLabels();
        $entries = [];

        foreach ($rows as $row) {
            $data = $this->rowData($row);
            $rawAction = (string) ($data['action'] ?? '');

            $entries[] = [
                'id' => (int) ($data['id'] ?? 0),
                'action' => $rawAction,
                'action_label' => $labels[$rawAction] ?? $rawAction,
                'actor' => self::actorLabel(
                    (string) ($data['actor_type'] ?? AuditLogger::ACTOR_SYSTEM),
                    isset($data['actor_label']) ? (string) $data['actor_label'] : '',
                    isset($data['actor_id']) ? (int) $data['actor_id'] : null
                ),
                'target' => self::targetLabel(
                    isset($data['target_type']) ? (string) $data['target_type'] : '',
                    isset($data['target_id']) ? (int) $data['target_id'] : null
                ),
                'details' => self::formatDetails($data['details'] ?? null),
                'ip_address' => (string) ($data['ip_address'] ?? ''),
                'created_at' => self::formatDateTime($data['created_at'] ?? null),
            ];
        }

        $this->app->render('admin/journal', [
            'title' => 'Journal des actions sensibles',
            'role' => $this->currentUser->roleLabel() ?? 'Visiteur',
            'permissions' => Permissions::forRole($this->currentUser->roleKey()),
            'entries' => $entries,
            'actions' => $labels,
            'actors' => $this->actorOptions(),
            'filters' => [
                'action' => $action,
                'actor' => $actor,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'pagination' => [
                'currentPage' => $currentPage,
                'totalPages' => $totalPages,
                'total' => $total,
            ],
            'demoData' => false,
        ]);
    }

    /**
     * Acteurs présents dans le journal, pour le filtre « utilisateur ».
     *
     * @return array<int,array{value:string,label:string}>
     */
    private function actorOptions(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DISTINCT actor_type, actor_id, actor_label
             FROM audit_logs
             ORDER BY actor_type ASC, actor_label ASC'
        );

        $options = [];
        $seen = [];

        foreach ($rows as $row) {
            $data = $this->rowData($row);
            $type = (string) ($data['actor_type'] ?? '');

            if ($type === '') {
                continue;
            }

            $id = isset($data['actor_id']) && $data['actor_id'] !== null
                ? (int) $data['actor_id']
                : null;

            $value = $type . ':' . ($id === null ? '' : $id);

            if (isset($seen[$value])) {
                continue;
            }

            $seen[$value] = true;

            $options[] = [
                'value' => $value,
                'label' => self::actorLabel(
                    $type,
                    isset($data['actor_label']) ? (string) $data['actor_label'] : '',
                    $id
                ),
            ];
        }

        return $options;
    }

    /**
     * « USER:3 » → ['USER', 3] ; « ANONYMOUS: » → ['ANONYMOUS', null].
     *
     * @return array{0:string|null,1:int|null}
     */
    public static function parseActor(string $actor): array
    {
        if ($actor === '' || strpos($actor, ':') === false) {
            return [null, null];
        }

        [$type, $id] = explode(':', $actor, 2);
        $type = strtoupper($type);

        $validTypes = [
            AuditLogger::ACTOR_USER,
            AuditLogger::ACTOR_CUSTOMER,
            AuditLogger::ACTOR_ANONYMOUS,
            AuditLogger::ACTOR_SYSTEM,
        ];

        if (!in_array($type, $validTypes, true)) {
            return [null, null];
        }

        if ($id === '' || !ctype_digit($id) || (int) $id <= 0) {
            return [$type, null];
        }

        return [$type, (int) $id];
    }

    public static function isValidDate(string $date): bool
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $date)) {
            return false;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $date));

        return checkdate($month, $day, $year);
    }

    private static function actorLabel(string $type, string $label, ?int $id): string
    {
        $names = [
            AuditLogger::ACTOR_USER => 'Personnel',
            AuditLogger::ACTOR_CUSTOMER => 'Client',
            AuditLogger::ACTOR_ANONYMOUS => 'Visiteur anonyme',
            AuditLogger::ACTOR_SYSTEM => 'Système',
        ];

        $prefix = $names[$type] ?? $type;

        if ($label !== '') {
            return $prefix . ' · ' . $label;
        }

        if ($id !== null) {
            return $prefix . ' #' . $id;
        }

        return $prefix;
    }

    private static function targetLabel(string $type, ?int $id): string
    {
        if ($type === '') {
            return '';
        }

        return $id === null ? $type : $type . ' #' . $id;
    }

    /**
     * @param mixed $details
     * @return array<string,string>
     */
    private static function formatDetails($details): array
    {
        if (!is_string($details) || $details === '') {
            return [];
        }

        $decoded = json_decode($details, true);

        if (!is_array($decoded)) {
            return [];
        }

        $flat = [];

        foreach ($decoded as $key => $value) {
            if (is_array($value)) {
                $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $value = $encoded === false ? '' : $encoded;
            } elseif (is_bool($value)) {
                $value = $value ? 'oui' : 'non';
            } elseif ($value === null) {
                $value = '—';
            }

            $flat[(string) $key] = (string) $value;
        }

        return $flat;
    }

    /**
     * @param mixed $value
     */
    private static function formatDateTime($value): string
    {
        if (!is_string($value) || $value === '') {
            return '';
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? '' : date('d/m/Y H:i:s', $timestamp);
    }

    /**
     * @param array<string,mixed>|\flight\util\Collection $row
     * @return array<string,mixed>
     */
    private function rowData($row): array
    {
        return is_array($row) ? $row : $row->getData();
    }
}
