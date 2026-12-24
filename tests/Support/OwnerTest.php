<?php

declare(strict_types=1);

namespace MxPackages\Tests\Support;

use MxPackages\Support\Owner;
use PHPUnit\Framework\TestCase;

final class OwnerTest extends TestCase
{
    public function testRootOnForeignSiteNeedsConsent(): void
    {
        self::assertStringContainsString('--allow-root', (string) Owner::refusal(0, 33, false));
        self::assertNull(Owner::refusal(0, 33, true));
        self::assertNull(Owner::refusal(0, 0, false));
        self::assertNull(Owner::refusal(1000, 33, false));
    }

    public function testMismatchIsWarnedAbout(): void
    {
        self::assertNotNull(Owner::warning(1000, 33));
        self::assertNotNull(Owner::warning(0, 33));
        self::assertNull(Owner::warning(33, 33));
    }
}
