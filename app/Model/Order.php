<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;

/**
 * @property int $id
 * @property int $customer_id
 * @property string|null $order_date
 * @property int $total_price
 * @property string $status
 * @property string $reception_type
 * @property string|null $reception_date
 * @property string|null $delivery_address
 * @property string|null $delivery_phone
 * @property string|null $delivery_instructions
 * @property string|null $created_at
 */
class Order extends ActiveRecord
{
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'orders');
    }
}
