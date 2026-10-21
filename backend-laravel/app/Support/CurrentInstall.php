<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * The installation of the app that sent this request (header X-Install-Id, the same anonymous id the usage
 * reports carry). This version has no accounts, so discounts for "the first 100 installs" are decided by it.
 * The id is chosen by the phone, so it identifies, it does not prove: a determined person can reinstall.
 */
final class CurrentInstall
{
    public static function id(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }
        $id = request()->header('X-Install-Id');

        return is_string($id) && Str::isUuid($id) ? strtolower($id) : null;
    }
}
