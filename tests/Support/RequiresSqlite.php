<?php

declare(strict_types=1);

namespace Tests\Support;

use flight\database\SimplePdo;
use PDO;

/**
 * Base de données SQLite en mémoire pour les tests qui en ont besoin.
 *
 * Le test est ignoré (et non échoué) quand l'extension pdo_sqlite manque sur
 * la machine : la logique métier reste couverte par les tests purs.
 */
trait RequiresSqlite
{
    protected function sqlite(): SimplePdo
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('Extension pdo_sqlite absente.');
        }

        return new SimplePdo('sqlite::memory:');
    }
}
