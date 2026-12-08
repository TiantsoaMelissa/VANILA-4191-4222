<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;

/**
 * @property int $id
 * @property int $category_id
 * @property string $name
 * @property string|null $description
 * @property int $price
 * @property string|null $photo
 * @property int $quantity
 * @property int $available
 * @property string|null $created_at
 */
class Product extends ActiveRecord
{
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'products');
    }
}
