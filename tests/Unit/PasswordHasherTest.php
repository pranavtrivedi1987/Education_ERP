<?php

declare(strict_types=1);

namespace EducationERP\Tests\Unit;

use EducationERP\Core\Security\PasswordHasher;
use PHPUnit\Framework\TestCase;

final class PasswordHasherTest extends TestCase
{
    public function testHashesAndVerifiesPasswords(): void
    {
        $hash = PasswordHasher::hash('A-long-test-password!');

        self::assertNotSame('A-long-test-password!', $hash);
        self::assertTrue(PasswordHasher::verify('A-long-test-password!', $hash));
        self::assertFalse(PasswordHasher::verify('wrong-password', $hash));
    }

    public function testHashDoesNotNeedRehashImmediately(): void
    {
        $hash = PasswordHasher::hash('Another-test-password!');

        self::assertFalse(PasswordHasher::needsRehash($hash));
    }

    public function testRejectsEmptyPassword(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        PasswordHasher::hash('');
    }
}
