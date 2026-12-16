<?php

namespace Laraowl\Client;

use function bin2hex;
use function preg_match;
use function random_bytes;
use function str_replace;
use function strtolower;
use function substr;
use function trim;

final class TraceParent
{
    /** @return array{string,string}|null */
    public static function parse(string $header): ?array
    {
        if (! preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-[0-9a-f]{2}$/D', $header, $parts)
            || trim($parts[1], '0') === '' || trim($parts[2], '0') === '') {
            return null;
        }

        $hex = $parts[1];

        return [substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20), $parts[2]];
    }

    public static function make(string $trace, bool $sampled): ?string
    {
        $hex = str_replace('-', '', strtolower($trace));
        if (! preg_match('/^[a-f0-9]{32}$/D', $hex) || trim($hex, '0') === '') {
            return null;
        }

        return '00-'.$hex.'-'.bin2hex(random_bytes(8)).($sampled ? '-01' : '-00');
    }
}
