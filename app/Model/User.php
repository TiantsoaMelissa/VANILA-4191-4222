<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;

/**
 * @property int $id
 * @property string $username
 * @property string $telephone
 * @property string $password_hash
 * @property string $role
 * @property string|null $created_at
 */
class User extends ActiveRecord
{
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'users');
    }
}
