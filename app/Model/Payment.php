<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;

/**
 * @property int $id
 * @property int $order_id
 * @property string $method
 * @property string|null $provider
 * @property int $amount
 * @property string $status
 * @property string|null $transaction_reference
 * @property string|null $payment_date
 * @property string|null $created_at
 */
class Payment extends ActiveRecord
{
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'payments');
    }
}
