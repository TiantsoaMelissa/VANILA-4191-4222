<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\CustomerAuthController;
use flight\database\SimplePdo;
use flight\Engine;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeRequest;
use Tests\Support\FakeSession;
use Tests\Support\RequiresSqlite;

/**
 * Renvoi du lien de vérification : une seule demande en attente par client.
 */
class CustomerAuthControllerTest extends TestCase
{
    use RequiresSqlite;

    private function schema(): SimplePdo
    {
        $db = $this->sqlite();

        $db->exec('CREATE TABLE customers (
            id INTEGER PRIMARY KEY,
            username TEXT,
            telephone TEXT,
            email TEXT,
            password_hash TEXT,
            deleted_at TEXT DEFAULT NULL
        )');

        $db->exec('CREATE TABLE customer_email_verifications (
            id INTEGER PRIMARY KEY,
            customer_id INTEGER NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            expires_at TEXT NOT NULL,
            verified_at TEXT DEFAULT NULL,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )');

        $db->exec("INSERT INTO customers (id, username, telephone, email, password_hash) VALUES
            (1, 'Soa', '0340000001', 'soa@example.mg', 'x'),
            (2, 'Naina', '0340000002', 'naina@example.mg', 'x')");

        // Soa attend une vérification ; Naina a déjà vérifié son adresse.
        $db->exec("INSERT INTO customer_email_verifications (customer_id, token_hash, expires_at, verified_at) VALUES
            (1, 'ancien-hash', '2099-01-01 00:00:00', NULL),
            (2, 'hash-verifie', '2099-01-01 00:00:00', '2026-12-01 10:00:00')");

        return $db;
    }

    /**
     * @param array<string,mixed> $post
     * @return Engine&\PHPUnit\Framework\MockObject\MockObject
     */
    private function engine(array $post)
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'redirect', 'halt', 'request'])
            ->getMock();

        $app->method('request')->willReturn(FakeRequest::make('POST', $post));

        return $app;
    }

    private function controller(Engine $app, SimplePdo $db): CustomerAuthController
    {
        return new CustomerAuthController(
            $app,
            $db,
            FakeSession::withValues($this, ['csrf_token' => 'jeton-de-test'])
        );
    }

    private function rowCount(SimplePdo $db, string $sql): int
    {
        $row = $db->fetchRow($sql);

        return $row === null ? 0 : (int) ($row->getData()['total'] ?? 0);
    }

    public function testResendReplacesThePendingTokenInsteadOfAddingOne(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test', 'email' => 'soa@example.mg']);

        $app->expects($this->once())
            ->method('render')
            ->with(
                'auth/login',
                $this->callback(static function (array $data): bool {
                    return is_string($data['verification_token'])
                        && strlen($data['verification_token']) === 64;
                })
            );

        $this->controller($app, $db)->resendVerification();

        $this->assertSame(
            1,
            $this->rowCount($db, 'SELECT COUNT(*) AS total FROM customer_email_verifications WHERE customer_id = 1')
        );
        // L'ancien lien ne fonctionne plus.
        $this->assertSame(
            0,
            $this->rowCount($db, "SELECT COUNT(*) AS total FROM customer_email_verifications WHERE token_hash = 'ancien-hash'")
        );
    }

    public function testRepeatedResendsNeverPileUpTokens(): void
    {
        $db = $this->schema();

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $app = $this->engine(['csrf_token' => 'jeton-de-test', 'email' => 'soa@example.mg']);
            $this->controller($app, $db)->resendVerification();
        }

        $this->assertSame(
            1,
            $this->rowCount($db, 'SELECT COUNT(*) AS total FROM customer_email_verifications WHERE customer_id = 1')
        );
    }

    public function testAnAlreadyVerifiedAccountGetsNoNewLink(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test', 'email' => 'naina@example.mg']);

        $app->expects($this->once())
            ->method('render')
            ->with(
                'auth/login',
                $this->callback(static function (array $data): bool {
                    return $data['verification_token'] === null
                        && is_string($data['message']);
                })
            );

        $this->controller($app, $db)->resendVerification();

        $this->assertSame(
            1,
            $this->rowCount($db, 'SELECT COUNT(*) AS total FROM customer_email_verifications WHERE customer_id = 2')
        );
    }

    public function testAnUnknownAddressGetsTheSameAnswerAndWritesNothing(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test', 'email' => 'inconnu@example.org']);

        $app->expects($this->once())
            ->method('render')
            ->with(
                'auth/login',
                $this->callback(static function (array $data): bool {
                    // Même message que pour une adresse connue : pas d'indice
                    // sur les comptes existants.
                    return $data['verification_token'] === null
                        && $data['message'] === 'Si cette adresse attend une vérification, un nouveau lien a été créé.';
                })
            );

        $this->controller($app, $db)->resendVerification();

        $this->assertSame(
            2,
            $this->rowCount($db, 'SELECT COUNT(*) AS total FROM customer_email_verifications')
        );
    }

    public function testResendWithoutCsrfTokenIsRefused(): void
    {
        $db = $this->schema();
        $app = $this->engine(['email' => 'soa@example.mg']);

        $app->expects($this->once())->method('halt')->with(403, $this->stringContains('sécurité'));
        $app->expects($this->never())->method('render');

        $this->controller($app, $db)->resendVerification();

        $this->assertSame(
            1,
            $this->rowCount($db, "SELECT COUNT(*) AS total FROM customer_email_verifications WHERE token_hash = 'ancien-hash'")
        );
    }

    public function testAnInvalidAddressIsRejectedBeforeAnyWrite(): void
    {
        $db = $this->schema();
        $app = $this->engine(['csrf_token' => 'jeton-de-test', 'email' => 'pas-une-adresse']);

        $app->expects($this->once())
            ->method('render')
            ->with(
                'auth/login',
                $this->callback(static function (array $data): bool {
                    return $data['error'] === 'Veuillez saisir une adresse e-mail valide.';
                })
            );

        $this->controller($app, $db)->resendVerification();

        $this->assertSame(
            1,
            $this->rowCount($db, "SELECT COUNT(*) AS total FROM customer_email_verifications WHERE token_hash = 'ancien-hash'")
        );
    }
}
