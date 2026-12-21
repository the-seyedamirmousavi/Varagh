<?php

namespace Tests\Unit;

use App\Support\PhpSecurity;
use PHPUnit\Framework\TestCase;

/** Which PHP versions still have PHP2Shell (CVE-2026-109618/109619) and what to move to. */
class PhpSecurityTest extends TestCase
{
    public function test_versions_before_the_fix_are_told_where_to_go(): void
    {
        $this->assertSame('8.4.27', PhpSecurity::upgradeTo('8.4.26'));
        $this->assertSame('8.3.36', PhpSecurity::upgradeTo('8.3.20'));
        $this->assertSame('8.2.35', PhpSecurity::upgradeTo('8.2.0'));
        $this->assertSame('8.5.12', PhpSecurity::upgradeTo('8.5.11'));
        $this->assertSame('8.4.27', PhpSecurity::upgradeTo('8.1.31'), 'an unsupported branch moves to 8.4');
        $this->assertSame('8.4.27', PhpSecurity::upgradeTo('7.4.33'));
    }

    public function test_fixed_and_newer_versions_are_left_alone(): void
    {
        foreach (['8.4.27', '8.4.30', '8.3.36', '8.2.35', '8.5.12', '8.6.0'] as $v) {
            $this->assertNull(PhpSecurity::upgradeTo($v), $v);
        }
    }
}
