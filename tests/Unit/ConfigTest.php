<?php

declare(strict_types=1);

namespace EducationERP\Tests\Unit;

use EducationERP\Core\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    protected function setUp(): void
    {
        Config::load([]);
    }

    public function testReadsNestedConfigurationValues(): void
    {
        Config::load([
            'app' => [
                'name' => 'Education ERP',
                'debug' => false,
            ],
        ]);

        self::assertSame('Education ERP', Config::get('app.name'));
        self::assertFalse(Config::get('app.debug'));
    }

    public function testReturnsDefaultForMissingConfiguration(): void
    {
        self::assertSame('fallback', Config::get('missing.value', 'fallback'));
    }

    public function testReturnsWholeConfigurationWhenKeyIsEmpty(): void
    {
        $expected = ['app' => ['locale' => 'en']];
        Config::load($expected);

        self::assertSame($expected, Config::get(''));
    }
}
