<?php

declare(strict_types=1);

namespace Tests\Support;

use flight\Session;
use PHPUnit\Framework\TestCase;

/**
 * Session simulée pour les tests : un simple tableau clé → valeur.
 *
 * Évite d'ouvrir une vraie session PHP (impossible en CLI sans en-têtes) tout
 * en passant le type attendu par les contrôleurs et par CurrentUser.
 */
final class FakeSession
{
    /**
     * @param array<string,mixed> $values
     * @return Session&\PHPUnit\Framework\MockObject\MockObject
     */
    public static function withValues(TestCase $test, array $values)
    {
        $store = $values;

        /** @var Session&\PHPUnit\Framework\MockObject\MockObject $session */
        $session = $test->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get', 'set', 'delete', 'regenerate'])
            ->getMock();

        $session->method('get')->willReturnCallback(
            /**
             * @param mixed $default
             * @return mixed
             */
            static function (string $key, $default = null) use (&$store) {
                return $store[$key] ?? $default;
            }
        );

        $session->method('set')->willReturnCallback(
            /**
             * @param mixed $value
             * @return mixed
             */
            static function (string $key, $value = null) use (&$store, $session) {
                $store[$key] = $value;

                return $session;
            }
        );

        $session->method('delete')->willReturnCallback(
            static function (string $key) use (&$store, $session) {
                unset($store[$key]);

                return $session;
            }
        );

        return $session;
    }
}
