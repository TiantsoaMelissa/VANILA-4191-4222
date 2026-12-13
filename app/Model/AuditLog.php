<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;

/**
 * Entrée du journal des actions sensibles.
 *
 * @property int $id
 * @property string $action
 * @property string $actor_type
 * @property int|null $actor_id
 * @property string|null $actor_label
 * @property string|null $target_type
 * @property int|null $target_id
 * @property string|null $details
 * @property string|null $ip_address
 * @property string|null $created_at
 */
class AuditLog extends ActiveRecord
{
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'audit_logs');
    }
}
