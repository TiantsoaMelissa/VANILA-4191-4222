<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\AuditLogController;
use App\Utils\AuditLogger;
use App\Utils\CurrentUser;
use flight\database\SimplePdo;
use flight\Engine;
use flight\util\Collection;
use flight\Session;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeRequest;

class AuditLogControllerTest extends TestCase
{
    /** @var array<int,array{sql:string,params:array<int,mixed>}> */
    private $queries = [];

    /**
     * @param array<string,mixed> $query
     * @param array<int,array<string,mixed>> $rows
     * @return array<array-key,mixed> Données passées au rendu
     */
    private function renderJournal(array $query, int $total = 0, array $rows = []): array
    {
        $this->queries = [];

        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request'])
            ->getMock();

        $app->method('request')->willReturn(FakeRequest::make('GET', [], $query));

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow', 'fetchAll'])
            ->getMock();

        $db->method('fetchRow')
            ->willReturnCallback(
                /**
                 * @param array<int,mixed> $params
                 */
                function (string $sql, array $params = []) use ($total): Collection {
                    $this->queries[] = ['sql' => $sql, 'params' => $params];

                    return new Collection(['total' => $total]);
                }
            );

        $db->method('fetchAll')
            ->willReturnCallback(
                /**
                 * @param array<int,mixed> $params
                 * @return array<int,Collection>
                 */
                function (string $sql, array $params = []) use ($rows): array {
                    $this->queries[] = ['sql' => $sql, 'params' => $params];

                    if (strpos($sql, 'DISTINCT') !== false) {
                        return [];
                    }

                    return array_map(
                        static function (array $row): Collection {
                            return new Collection($row);
                        },
                        $rows
                    );
                }
            );

        $session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();

        $session->method('get')
            ->willReturnCallback(
                /**
                 * @param mixed $default
                 * @return mixed
                 */
                static function (string $key, $default = null) {
                    $values = [
                        'user_id' => 1,
                        'user_username' => 'mia',
                        'user_role' => CurrentUser::ROLE_ADMINISTRATEUR,
                    ];

                    return $values[$key] ?? $default;
                }
            );

        /** @var array<array-key,mixed> $captured */
        $captured = [];

        $app->expects($this->once())
            ->method('render')
            ->with(
                'admin/journal',
                $this->callback(static function (array $data) use (&$captured): bool {
                    $captured = $data;

                    return true;
                })
            );

        (new AuditLogController($app, $db, new CurrentUser($session)))->index();

        return $captured;
    }

    public function testParseActorReadsTypeAndId(): void
    {
        $this->assertSame([AuditLogger::ACTOR_USER, 3], AuditLogController::parseActor('USER:3'));
        $this->assertSame([AuditLogger::ACTOR_CUSTOMER, 9], AuditLogController::parseActor('CUSTOMER:9'));
        $this->assertSame([AuditLogger::ACTOR_ANONYMOUS, null], AuditLogController::parseActor('ANONYMOUS:'));
    }

    public function testParseActorRejectsGarbage(): void
    {
        $this->assertSame([null, null], AuditLogController::parseActor(''));
        $this->assertSame([null, null], AuditLogController::parseActor('USER'));
        $this->assertSame([null, null], AuditLogController::parseActor("ROOT:1"));
        $this->assertSame([AuditLogger::ACTOR_USER, null], AuditLogController::parseActor("USER:1 OR 1=1"));
    }

    public function testIsValidDateAcceptsOnlyRealIsoDates(): void
    {
        $this->assertTrue(AuditLogController::isValidDate('2026-12-13'));
        $this->assertFalse(AuditLogController::isValidDate('2026-02-30'));
        $this->assertFalse(AuditLogController::isValidDate('13/12/2026'));
        $this->assertFalse(AuditLogController::isValidDate("2026-12-13' OR '1'='1"));
    }

    public function testFiltersBecomeBoundParameters(): void
    {
        $data = $this->renderJournal([
            'action' => AuditLogger::ACTION_ROLE_CHANGED,
            'actor' => 'USER:3',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-13',
        ]);

        $count = $this->queries[0];

        $this->assertStringContainsString('AND action = ?', $count['sql']);
        $this->assertStringContainsString('AND actor_type = ?', $count['sql']);
        $this->assertStringContainsString('AND actor_id = ?', $count['sql']);
        $this->assertStringContainsString('AND created_at >= ?', $count['sql']);
        $this->assertStringContainsString('AND created_at <= ?', $count['sql']);

        $this->assertSame(
            [
                AuditLogger::ACTION_ROLE_CHANGED,
                AuditLogger::ACTOR_USER,
                3,
                '2026-12-01 00:00:00',
                '2026-12-13 23:59:59',
            ],
            $count['params']
        );

        $this->assertSame(
            [
                'action' => AuditLogger::ACTION_ROLE_CHANGED,
                'actor' => 'USER:3',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-13',
            ],
            $data['filters']
        );
    }

    public function testInvalidFiltersAreDroppedInsteadOfQueried(): void
    {
        $data = $this->renderJournal([
            'action' => 'DROP TABLE users',
            'actor' => 'ROOT:1',
            'date_from' => 'hier',
            'date_to' => '2026-02-30',
        ]);

        $this->assertSame([], $this->queries[0]['params']);
        $this->assertSame(
            ['action' => '', 'actor' => '', 'date_from' => '', 'date_to' => ''],
            $data['filters']
        );
    }

    public function testPaginationIsClampedToTheAvailablePages(): void
    {
        $data = $this->renderJournal(['page' => 99], 45);

        $this->assertSame(3, $data['pagination']['totalPages']);
        $this->assertSame(3, $data['pagination']['currentPage']);
        $this->assertSame(45, $data['pagination']['total']);
        $this->assertStringContainsString('LIMIT 20 OFFSET 40', $this->queries[1]['sql']);
    }

    public function testPageZeroOrNegativeFallsBackToTheFirstPage(): void
    {
        $data = $this->renderJournal(['page' => -5], 45);

        $this->assertSame(1, $data['pagination']['currentPage']);
        $this->assertStringContainsString('LIMIT 20 OFFSET 0', $this->queries[1]['sql']);
    }

    public function testEntriesAreHumanReadableAndKeepNoSecret(): void
    {
        $data = $this->renderJournal([], 1, [[
            'id' => 12,
            'action' => AuditLogger::ACTION_SOFT_DELETE,
            'actor_type' => AuditLogger::ACTOR_USER,
            'actor_id' => 3,
            'actor_label' => 'mia',
            'target_type' => 'products',
            'target_id' => 8,
            'details' => '{"entite":"produit","nom":"Éclair"}',
            'ip_address' => '203.0.113.5',
            'created_at' => '2026-12-13 09:30:00',
        ]]);

        $entry = $data['entries'][0];

        $this->assertSame('Suppression logique', $entry['action_label']);
        $this->assertSame('Personnel · mia', $entry['actor']);
        $this->assertSame('products #8', $entry['target']);
        $this->assertSame(['entite' => 'produit', 'nom' => 'Éclair'], $entry['details']);
        $this->assertSame('13/12/2026 09:30:00', $entry['created_at']);
    }

    public function testOnlyAdministratorsSeeTheAuditLogPermission(): void
    {
        $data = $this->renderJournal([]);

        $this->assertTrue($data['permissions']['view_audit_log']);
        $this->assertSame('Administrateur', $data['role']);
        $this->assertFalse($data['demoData']);
        $this->assertStringContainsString(
            'ORDER BY created_at DESC',
            $this->queries[1]['sql']
        );
    }
}
