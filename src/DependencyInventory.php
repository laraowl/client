<?php

namespace Laraowl\Client;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\Cache;
use Throwable;

use function app;
use function array_column;
use function array_merge;
use function base_path;
use function class_exists;
use function config;
use function count;
use function file_get_contents;
use function get_loaded_extensions;
use function gethostname;
use function hash;
use function in_array;
use function is_string;
use function json_decode;
use function json_encode;
use function ltrim;
use function phpversion;
use function preg_match;
use function sort;
use function strlen;
use function strtolower;

/** Scheduler only. No dependency manifest or repository URLs leave this process. */
final class DependencyInventory
{
    public static function collect(): array
    {
        $items = [];
        $omitted = 0;
        $source = 'installed';
        $add = static function (string $name, $version, string $kind) use (&$items, &$omitted) {
            $version = is_string($version) ? ltrim($version, 'v') : '';
            if (count($items) >= 1000 || ! preg_match('/^[a-z0-9_.\/-]{1,150}$/D', $name)
                || ! preg_match('/^\d+(?:\.\d+){0,3}(?:[-+]?[a-zA-Z][a-zA-Z0-9.-]*)?$/D', $version) || strlen($version) > 64) {
                $omitted++;

                return;
            }
            $items[] = [$name, $version, $kind];
        };
        if (config('laraowl.inventory.runtime', true)) {
            $add('php', PHP_VERSION, 'runtime');
            $add('laravel/framework', app()->version(), 'framework');
            foreach (get_loaded_extensions() as $ext) {
                if (in_array(strtolower($ext), ['curl', 'intl', 'openssl', 'pdo', 'redis', 'sodium', 'zip', 'mbstring', 'gd', 'imagick', 'xdebug', 'mysqli', 'pdo_mysql', 'pdo_pgsql', 'sqlite3', 'opcache'], true)) {
                    $add('ext-'.strtolower($ext), phpversion($ext), 'extension');
                }
            }
        }
        if (config('laraowl.inventory.packages', true)) {
            $public = array_merge(['nesbot/carbon', 'laraowl/client', 'guzzlehttp/guzzle', 'symfony/http-foundation', 'symfony/http-kernel', 'symfony/console', 'monolog/monolog', 'laravel/sanctum', 'laravel/passport', 'laravel/tinker', 'league/flysystem', 'phpmailer/phpmailer', 'composer/semver', 'psr/log', 'illuminate/support'], config('laraowl.inventory.public', []));
            $direct = json_decode((string) @file_get_contents(base_path('composer.json')), true)['require'] ?? [];
            if (class_exists(InstalledVersions::class)) {
                $packages = InstalledVersions::getRawData()['versions'] ?? [];
            } else {
                $source = 'lock';
                $packages = array_column(json_decode((string) @file_get_contents(base_path('composer.lock')), true)['packages'] ?? [], null, 'name');
            }
            foreach ($packages as $name => $info) {
                if ($name === 'laravel/framework' || ($info['dev_requirement'] ?? false)) {
                    continue;
                }
                if (! in_array($name, $public, true)) {
                    $omitted++;

                    continue;
                }
                $add($name, $info['pretty_version'] ?? $info['version'] ?? '', isset($direct[$name]) ? 'direct' : 'transitive');
            }
        }
        sort($items);

        return ['source' => $source, 'ecosystem' => 'Packagist', 'items' => $items, 'omitted' => $omitted];
    }

    public static function send(Core $core): void
    {
        if (! config('laraowl.inventory.enabled', true) || ! $core->enabled()) {
            return;
        }
        try {
            $data = self::collect();
            if (! $data['items']) {
                return;
            }
            $data['instance'] = hash('sha256', config('laraowl.inventory.instance') ?: (gethostname() ?: 'default'));
            $data['digest'] = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            $key = 'laraowl:inventory:'.hash('sha256', config('laraowl.token').$data['instance'].json_encode(config('laraowl.environment')));
            try {
                if (Cache::get($key) === $data['digest']) {
                    unset($data['items']);
                }
            } catch (Throwable) {
            }
            $core->record('custom-event', ['inventory_v1' => $data]);
            if (isset($data['items'])) {
                Cache::put($key, $data['digest'], 86400);
            }
        } catch (Throwable) {
            // Never fail the host scheduler or log local package information.
        }
    }
}
