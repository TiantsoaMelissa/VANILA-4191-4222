<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\AuditLogger;
use flight\database\SimplePdo;
use PHPUnit\Framework\TestCase;
use Tests\Support\RequiresSqlite;

class AuditLoggerTest extends TestCase
{
    use RequiresSqlite;

    private function database(): SimplePdo
    {
        $db = $this->sqlite();

        $db->exec('CREATE TABLE audit_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            action TEXT NOT NULL,
            actor_type TEXT NOT NULL,
            actor_id INTEGER,
            actor_label TEXT,
            target_type TEXT,
            target_id INTEGER,
            details TEXT,
            ip_address TEXT,
            created_at TEXT NOT NULL
        )');

        return $db;
    }

    /**
     * @return array<string,mixed>
     */
    private function onlyRow(SimplePdo $db): array
    {
        $row = $db->fetchRow('SELECT * FROM audit_logs');

        $this->assertNotNull($row);

        return $row->getData();
    }

    public function testLogWritesTheActionWithItsActorAndTarget(): void
    {
        $db = $this->database();

        (new AuditLogger($db))->log(
            AuditLogger::ACTION_ROLE_CHANGED,
            ['type' => AuditLogger::ACTOR_USER, 'id' => 7, 'label' => 'mia'],
            'users',
            12,
            ['ancien_role' => 'UTILISATEUR', 'nouveau_role' => 'GESTIONNAIRE'],
            '203.0.113.5'
        );

        $row = $this->onlyRow($db);

        $this->assertSame(AuditLogger::ACTION_ROLE_CHANGED, $row['action']);
        $this->assertSame(AuditLogger::ACTOR_USER, $row['actor_type']);
        $this->assertSame(7, (int) $row['actor_id']);
        $this->assertSame('mia', $row['actor_label']);
        $this->assertSame('users', $row['target_type']);
        $this->assertSame(12, (int) $row['target_id']);
        $this->assertSame('203.0.113.5', $row['ip_address']);
        $this->assertNotSame('', (string) $row['created_at']);

        $details = json_decode((string) $row['details'], true);

        $this->assertSame(
            ['ancien_role' => 'UTILISATEUR', 'nouveau_role' => 'GESTIONNAIRE'],
            $details
        );
    }

    public function testPasswordsAndTokensAreNeverStored(): void
    {
        $db = $this->database();

        (new AuditLogger($db))->log(
            AuditLogger::ACTION_LOGIN_FAILED,
            ['type' => AuditLogger::ACTOR_ANONYMOUS, 'id' => null, 'label' => null],
            'users',
            null,
            [
                'identifiant' => 'mia',
                'password' => 'hunter2',
                'PASSWORD_CONFIRMATION' => 'hunter2',
                'csrf_token' => 'abcd',
                'reset_token' => 'ef01',
                'contexte' => ['token_hash' => 'deadbeef', 'raison' => 'mot de passe invalide'],
            ]
        );

        $row = $this->onlyRow($db);
        $serialized = (string) $row['details'];

        $this->assertStringNotContainsString('hunter2', $serialized);
        $this->assertStringNotContainsString('abcd', $serialized);
        $this->assertStringNotContainsString('ef01', $serialized);
        $this->assertStringNotContainsString('deadbeef', $serialized);

        $this->assertSame(
            [
                'identifiant' => 'mia',
                'contexte' => ['raison' => 'mot de passe invalide'],
            ],
            json_decode($serialized, true)
        );
    }

    public function testSanitizeDetailsDropsSecretsAtEveryLevel(): void
    {
        $clean = AuditLogger::sanitizeDetails([
            'ok' => 1,
            'Mot_De_Passe' => 'x',
            'api_key' => 'x',
            'nested' => ['secret' => 'x', 'kept' => true],
        ]);

        $this->assertSame(
            ['ok' => 1, 'nested' => ['kept' => true]],
            $clean
        );
    }

    public function testUnknownActorTypeFallsBackToSystem(): void
    {
        $db = $this->database();

        (new AuditLogger($db))->log(
            AuditLogger::ACTION_HARD_DELETE,
            ['type' => 'ROOT', 'id' => 1, 'label' => 'x']
        );

        $this->assertSame(AuditLogger::ACTOR_SYSTEM, $this->onlyRow($db)['actor_type']);
    }

    public function testMissingActorIsLoggedAsSystemWithoutDetails(): void
    {
        $db = $this->database();

        (new AuditLogger($db))->log(AuditLogger::ACTION_SOFT_DELETE);

        $row = $this->onlyRow($db);

        $this->assertSame(AuditLogger::ACTOR_SYSTEM, $row['actor_type']);
        $this->assertNull($row['actor_id']);
        $this->assertNull($row['details']);
        $this->assertNull($row['ip_address']);
    }

    public function testKnownActionsAreTheOnesOfferedAsFilters(): void
    {
        $this->assertTrue(AuditLogger::isKnownAction(AuditLogger::ACTION_LOGIN_FAILED));
        $this->assertFalse(AuditLogger::isKnownAction('DROP_TABLE'));
        $this->assertSame(
            array_keys(AuditLogger::actionLabels()),
            [
                AuditLogger::ACTION_LOGIN_FAILED,
                AuditLogger::ACTION_ROLE_CHANGED,
                AuditLogger::ACTION_SOFT_DELETE,
                AuditLogger::ACTION_HARD_DELETE,
                AuditLogger::ACTION_ORDER_STATUS_CHANGED,
                AuditLogger::ACTION_RESTORE,
                AuditLogger::ACTION_USER_CREATED,
                AuditLogger::ACTION_USER_STATUS_CHANGED,
            ]
        );
    }
}
