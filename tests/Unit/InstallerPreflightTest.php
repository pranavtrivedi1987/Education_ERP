<?php

declare(strict_types=1);

namespace EducationERP\\Tests\\Unit;

use EducationERP\\Installer\\InstallerPreflight;
use PHPUnit\\Framework\\TestCase;

final class InstallerPreflightTest extends TestCase
{
    public function testValidDatabaseSettingsAreNormalized(): void
    {
        $result = InstallerPreflight::validateDatabaseSettings([
            'host' => 'localhost',
            'port' => '3307',
            'database' => 'school_erp_dev',
            'username' => 'erp_user',
            'password' => 'secret',
        ]);

        self::assertSame([], $result['errors']);
        self::assertSame(3307, $result['settings']['port']);
        self::assertSame('school_erp_dev', $result['settings']['database']);
    }

    public function testInvalidDatabaseSettingsAreRejected(): void
    {
        $result = InstallerPreflight::validateDatabaseSettings([
            'host' => 'localhost;DROP TABLE users',
            'port' => '99999',
            'database' => 'bad-name;',
            'username' => '',
            'password' => "bad\0password",
        ]);

        self::assertNotEmpty($result['errors']);
    }

    public function testDatabasePasswordIsNotIncludedInValidationErrors(): void
    {
        $password = 'do-not-leak-this';
        $result = InstallerPreflight::validateDatabaseSettings([
            'host' => '',
            'port' => '3306',
            'database' => 'school_erp',
            'username' => 'erp_user',
            'password' => $password,
        ]);

        self::assertStringNotContainsString($password, implode(' ', $result['errors']));
    }
}
