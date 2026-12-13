<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;

/**
 * Historique des changements de statut d'une commande.
 *
 * @property int $id
 * @property int $order_id
 * @property string|null $old_status
 * @property string $new_status
 * @property string $changed_by_type
 * @property int|null $changed_by_id
 * @property string|null $changed_by_label
 * @property string|null $comment
 * @property string|null $created_at
 */
class OrderStatusHistory extends ActiveRecord
{
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'order_status_history');
    }
}
