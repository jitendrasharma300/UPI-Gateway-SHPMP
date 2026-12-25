<?php

namespace App\Support;

final class SetupGate
{
    public static function enabled(): bool
    {
        $storage = dirname(__DIR__, 2).'/storage/';
        $flag = $storage.'enable-install';
        $created = @filemtime($flag);
        return ! file_exists($storage.'installed') && ! is_link($flag)
            && is_file($flag) && $created !== false
            && $created <= time() && $created > time() - 1800;
    }
}
