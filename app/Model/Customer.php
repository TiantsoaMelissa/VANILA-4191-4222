<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;

/**
 * @property int $id
 * @property string $username
 * @property string $telephone
 * @property string $password_hash
 * @property string|null $created_at
 */
class Customer extends ActiveRecord
{
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'customers');
    }
}
