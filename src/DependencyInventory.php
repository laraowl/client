<?php

namespace Laraowl\Client;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\Cache;
use ReflectionClass;
use Throwable;

use function app;
use function array_merge;
use function base_path;
use function class_exists;
use function config;
use function count;
use function dirname;
use function file_get_contents;
use function get_loaded_extensions;
use function gethostname;
use function hash;
use function in_array;
use function is_array;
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
    // Match the installed version and reference, not just a vendor name.
    // A private repository, fork or path override must not inherit stale metadata.
    /**
     * @param  array<string, array<string, mixed>>  $packages
     * @return array<string, true>
     */
    private static function discovered(array $packages, string $source): array
    {
        if (! config('laraowl.inventory.discover', true)) {
            return [];
        }
        $metadata = $packages;
        if ($source === 'installed') {
            $file = dirname((string) (new ReflectionClass(InstalledVersions::class))->getFileName()).'/installed.json';
            $metadata = self::packages($file);
        }
        $public = [];
        foreach ($packages as $name => $item) {
            $row = $metadata[$name] ?? [];
            $dist = $row['dist'] ?? [];
            $origin = $row['source'] ?? [];
            if (! is_array($dist) || ! is_array($origin)) {
                continue;
            }
            if (($row['notification-url'] ?? null) !== 'https://packagist.org/downloads/'
                || ($dist['type'] ?? '') === 'path'
                || ($row['version'] ?? null) !== ($item['pretty_version'] ?? $item['version'] ?? '')
                || ($source === 'installed' && (! isset($item['reference'])
                    || $item['reference'] !== ($origin['reference'] ?? $dist['reference'] ?? null)))) {
                continue;
            }
            $public[$name] = true;
        }

        return $public;
    }

    /** @return array<string, array<string, mixed>> */
    private static function packages(string $file): array
    {
        $data = json_decode((string) @file_get_contents($file), true);
        $packages = [];
        if (is_array($data) && is_array($data['packages'] ?? null)) {
            foreach ($data['packages'] as $row) {
                if (is_array($row) && is_string($row['name'] ?? null)) {
                    $packages[$row['name']] = $row;
                }
            }
        }

        return $packages;
    }

    /** @return array{source:string,ecosystem:string,items:list<array{string,string,string}>,omitted:int} */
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
            $public = array_merge(['livewire/livewire', 'nesbot/carbon', 'laraowl/client', 'guzzlehttp/guzzle', 'symfony/http-foundation', 'symfony/http-kernel', 'symfony/console', 'monolog/monolog', 'laravel/sanctum', 'laravel/passport', 'laravel/tinker', 'league/flysystem', 'phpmailer/phpmailer', 'composer/semver', 'psr/log', 'illuminate/support'], (array) config('laraowl.inventory.public', []));
            $manifest = json_decode((string) @file_get_contents(base_path('composer.json')), true);
            $direct = is_array($manifest) && is_array($manifest['require'] ?? null) ? $manifest['require'] : [];
            if (class_exists(InstalledVersions::class)) {
                $packages = InstalledVersions::getRawData()['versions'];
            } else {
                $source = 'lock';
                $packages = self::packages(base_path('composer.lock'));
            }
            $discovered = self::discovered($packages, $source);
            $excluded = (array) config('laraowl.inventory.exclude', []);
            foreach ($packages as $name => $info) {
                if ($name === 'laravel/framework' || ($info['dev_requirement'] ?? false)) {
                    continue;
                }
                if (in_array($name, $excluded, true) || (! isset($discovered[$name]) && ! in_array($name, $public, true))) {
                    $omitted++;

                    continue;
                }
                $add($name, $info['pretty_version'] ?? $info['version'] ?? '', isset($direct[$name]) ? 'direct' : 'transitive');
            }
        }
        sort($items);

        return ['source' => $source, 'ecosystem' => 'Packagist', 'items' => $items, 'omitted' => $omitted];
    }

    /**
     * @template T of State\CommandState|State\RequestState
     *
     * @param  Core<T>  $core
     */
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
            $instance = config('laraowl.inventory.instance');
            $token = config('laraowl.token');
            $data['instance'] = hash('sha256', is_string($instance) && $instance !== '' ? $instance : (gethostname() ?: 'default'));
            $data['digest'] = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            $key = 'laraowl:inventory:'.hash('sha256', (is_string($token) ? $token : '').$data['instance'].json_encode(config('laraowl.environment')));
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
