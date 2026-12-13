<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\UserPreferences;
use flight\database\SimplePdo;
use PHPUnit\Framework\TestCase;
use Tests\Support\RequiresSqlite;

class UserPreferencesTest extends TestCase
{
    use RequiresSqlite;

    private function schema(): SimplePdo
    {
        $db = $this->sqlite();

        $db->exec('CREATE TABLE user_preferences (
            id INTEGER PRIMARY KEY,
            user_id INTEGER NOT NULL,
            preference_key TEXT NOT NULL,
            preference_value TEXT NOT NULL,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )');

        $db->exec('CREATE UNIQUE INDEX idx_user_preferences_unique
            ON user_preferences(user_id, preference_key)');

        return $db;
    }

    public function testDefaultsApplyWhenNothingIsStored(): void
    {
        $preferences = new UserPreferences($this->schema());

        $this->assertSame(UserPreferences::defaults(), $preferences->all(1));
        $this->assertSame(8, $preferences->productsPerPage(1));
        $this->assertSame('newest', $preferences->productsSort(1));
        $this->assertTrue($preferences->showDashboardAlerts(1));
    }

    public function testSavedPreferencesAreReadBack(): void
    {
        $db = $this->schema();
        $preferences = new UserPreferences($db);

        $preferences->save(1, [
            UserPreferences::PRODUCTS_PER_PAGE => '24',
            UserPreferences::PRODUCTS_SORT => 'price_asc',
            UserPreferences::SHOW_DASHBOARD_ALERTS => 'non',
        ]);

        $this->assertSame(24, $preferences->productsPerPage(1));
        $this->assertSame('price_asc', $preferences->productsSort(1));
        $this->assertFalse($preferences->showDashboardAlerts(1));
    }

    public function testSavingTwiceUpdatesTheRowInsteadOfDuplicatingIt(): void
    {
        $db = $this->schema();
        $preferences = new UserPreferences($db);

        $preferences->save(1, [UserPreferences::PRODUCTS_PER_PAGE => '12']);
        $preferences->save(1, [UserPreferences::PRODUCTS_PER_PAGE => '24']);
        $preferences->save(1, [UserPreferences::PRODUCTS_PER_PAGE => '24']);

        $row = $db->fetchRow('SELECT COUNT(*) AS total FROM user_preferences WHERE user_id = 1');

        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->getData()['total']);
        $this->assertSame(24, $preferences->productsPerPage(1));
    }

    public function testUnknownKeysAndValuesAreIgnored(): void
    {
        $db = $this->schema();
        $preferences = new UserPreferences($db);

        $preferences->save(1, [
            UserPreferences::PRODUCTS_PER_PAGE => '999',
            'theme_secret' => 'rouge',
        ]);

        $row = $db->fetchRow('SELECT COUNT(*) AS total FROM user_preferences');

        $this->assertNotNull($row);
        $this->assertSame(0, (int) $row->getData()['total']);
        $this->assertSame(8, $preferences->productsPerPage(1));
    }

    public function testPreferencesAreKeptPerUser(): void
    {
        $db = $this->schema();
        $preferences = new UserPreferences($db);

        $preferences->save(1, [UserPreferences::PRODUCTS_PER_PAGE => '24']);
        $preferences->save(2, [UserPreferences::PRODUCTS_PER_PAGE => '12']);

        $this->assertSame(24, $preferences->productsPerPage(1));
        $this->assertSame(12, $preferences->productsPerPage(2));
    }

    public function testAnonymousVisitorGetsDefaultsAndWritesNothing(): void
    {
        $db = $this->schema();
        $preferences = new UserPreferences($db);

        $preferences->save(null, [UserPreferences::PRODUCTS_PER_PAGE => '24']);

        $row = $db->fetchRow('SELECT COUNT(*) AS total FROM user_preferences');

        $this->assertNotNull($row);
        $this->assertSame(0, (int) $row->getData()['total']);
        $this->assertSame(UserPreferences::defaults(), $preferences->all(null));
    }

    public function testStoredValueOutsideTheAllowedListFallsBackToTheDefault(): void
    {
        $db = $this->schema();

        // Valeur écrite directement en base, hors du formulaire.
        $db->runQuery(
            'INSERT INTO user_preferences (user_id, preference_key, preference_value) VALUES (?, ?, ?)',
            [1, UserPreferences::PRODUCTS_PER_PAGE, '999']
        );

        $this->assertSame(8, (new UserPreferences($db))->productsPerPage(1));
    }

    public function testWithoutADatabaseEverythingFallsBackToDefaults(): void
    {
        $preferences = new UserPreferences(null);

        $this->assertSame(UserPreferences::defaults(), $preferences->all(1));
        $this->assertSame(UserPreferences::defaults(), $preferences->save(1, [
            UserPreferences::PRODUCTS_PER_PAGE => '24',
        ]));
    }
}
