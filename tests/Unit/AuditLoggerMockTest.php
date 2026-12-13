<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\AuditLogger;
use flight\database\SimplePdo;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * Vérifie ce qui part vers la base, sans extension PDO SQLite.
 */
class AuditLoggerMockTest extends TestCase
{
    public function testInsertCarriesNoSecretAndNormalizesTheActor(): void
    {
        /** @var array<int,array{0:string,1:array<int,mixed>}> $calls */
        $calls = [];

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['runQuery'])
            ->getMock();

        $db->method('runQuery')
            ->willReturnCallback(
                function (string $sql, array $params = []) use (&$calls): PDOStatement {
                    $calls[] = [$sql, $params];

                    return $this->createMock(PDOStatement::class);
                }
            );

        (new AuditLogger($db))->log(
            AuditLogger::ACTION_LOGIN_FAILED,
            ['type' => 'ROOT', 'id' => 4, 'label' => 'mia'],
            'users',
            4,
            ['identifiant' => 'mia', 'password' => 'hunter2', 'token' => 'abcd'],
            '203.0.113.5'
        );

        $this->assertCount(1, $calls);

        [$sql, $params] = $calls[0];

        $this->assertStringContainsString('INSERT INTO audit_logs', $sql);
        $this->assertSame(AuditLogger::ACTION_LOGIN_FAILED, $params[0]);
        // Type d'acteur inconnu → SYSTEM
        $this->assertSame(AuditLogger::ACTOR_SYSTEM, $params[1]);
        $this->assertSame(4, $params[2]);
        $this->assertSame('mia', $params[3]);
        $this->assertSame('users', $params[4]);
        $this->assertSame(4, $params[5]);
        $this->assertSame('203.0.113.5', $params[7]);

        $details = (string) $params[6];

        $this->assertStringNotContainsString('hunter2', $details);
        $this->assertStringNotContainsString('abcd', $details);
        $this->assertSame(['identifiant' => 'mia'], json_decode($details, true));
    }
}
