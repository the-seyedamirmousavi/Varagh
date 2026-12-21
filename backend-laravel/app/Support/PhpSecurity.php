<?php

namespace App\Support;

/**
 * Whether the PHP the server runs has the known critical holes. PHP2Shell (CVE-2026-109618 and CVE-2026-109619,
 * 21 Oct 2026) lets anyone run code on the server through any PHP page; only a newer PHP fixes it, which the host's
 * control panel chooses, not this application. The panel shows a warning until it is done.
 */
final class PhpSecurity
{
    /** The first fixed release of each supported branch. */
    private const FIXED = ['8.2' => '8.2.35', '8.3' => '8.3.36', '8.4' => '8.4.27', '8.5' => '8.5.12'];

    /**
     * The version to move to, or null when [$version] (PHP_VERSION by default) is already fixed. A branch the PHP
     * project no longer supports (8.1 and older) is told to move to 8.4.
     */
    public static function upgradeTo(?string $version = null): ?string
    {
        $version ??= PHP_VERSION;
        $branch = implode('.', array_slice(explode('.', $version), 0, 2));
        $fixed = self::FIXED[$branch] ?? null;
        if ($fixed === null) {
            return version_compare($version, '8.2', '<') ? self::FIXED['8.4'] : null; // newer than we know: assume fixed
        }

        return version_compare($version, $fixed, '<') ? $fixed : null;
    }
}
