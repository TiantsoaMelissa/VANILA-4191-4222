<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;

/**
 * @property int $id
 * @property int $order_id
 * @property int $product_id
 * @property int $quantity
 * @property int $unit_price
 */
class OrderLine extends ActiveRecord
{
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'order_lines');
    }
}
