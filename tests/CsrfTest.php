<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;

/**
 * Prueba de la protección CSRF (nucleo/helpers.php). No requiere base de
 * datos: opera solo sobre $_SESSION, igual que en producción.
 */
class CsrfTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    public function test_token_is_generated_once_and_persisted(): void
    {
        $first = csrf_token();
        $second = csrf_token();

        self::assertSame($first, $second);
        self::assertSame(64, strlen($first));
    }

    public function test_field_contains_the_current_token(): void
    {
        $token = csrf_token();
        $field = csrf_field();

        self::assertStringContainsString('name="_csrf_token"', $field);
        self::assertStringContainsString($token, $field);
    }

    public function test_matching_token_is_accepted(): void
    {
        $token = csrf_token();

        self::assertTrue(verify_csrf_token($token));
    }

    public function test_wrong_token_is_rejected(): void
    {
        csrf_token();

        self::assertFalse(verify_csrf_token('token-incorrecto'));
    }

    public function test_missing_token_is_rejected(): void
    {
        csrf_token();

        self::assertFalse(verify_csrf_token(null));
    }

    public function test_no_session_token_rejects_everything(): void
    {
        self::assertFalse(verify_csrf_token('cualquier-cosa'));
    }
}
