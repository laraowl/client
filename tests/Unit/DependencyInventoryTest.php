<?php

namespace Laraowl\Client\Tests\Unit;

use Composer\InstalledVersions;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Laraowl\Client\DependencyInventory;
use Laraowl\Client\TelemetryPrivacy;
use PHPUnit\Framework\TestCase;

use function array_column;
use function config;
use function dirname;
use function hash;
use function json_encode;

final class DependencyInventoryTest extends TestCase
{
    public function test_discovery_includes_livewire_and_registry_packages_but_respects_denials(): void
    {
        $old = Container::getInstance();
        $raw = InstalledVersions::getRawData();
        try {
            $app = new Application(dirname(__DIR__, 2));
            $app->instance('config', new Repository);
            $sample = $raw;
            $sample['versions'] = [
                'livewire/livewire' => ['pretty_version' => 'v4.4.2'],
                'example/private' => ['pretty_version' => '1.0.0'],
                'psr/container' => $raw['versions']['psr/container'],
            ];
            InstalledVersions::reload($sample);
            config(['laraowl.inventory.runtime' => false]);
            $data = DependencyInventory::collect();
            self::assertSame(['livewire/livewire', 'psr/container'], array_column($data['items'], 0));
            self::assertSame(1, $data['omitted']);
            config(['laraowl.inventory.exclude' => ['livewire/livewire'], 'laraowl.inventory.public' => ['livewire/livewire'], 'laraowl.inventory.discover' => false]);
            self::assertSame([], DependencyInventory::collect()['items']);
        } finally {
            InstalledVersions::reload($raw);
            Container::setInstance($old);
        }
    }

    public function test_public_inventory_survives_privacy_and_respects_capture_preferences(): void
    {
        $old = Container::getInstance();
        try {
            $app = new Application(dirname(__DIR__, 2));
            $app->instance('config', new Repository);
            $data = DependencyInventory::collect();
            $data['digest'] = hash('sha256', json_encode($data));
            $data['instance'] = hash('sha256', 'qa');
            $row = ['t' => 'custom-event', 'payload' => ['inventory_v1' => $data]];
            $privacy = new TelemetryPrivacy;
            $result = $privacy->diagnostics($privacy->clean($row), ['capture_payload' => false]);
            self::assertSame($row, $result);
            self::assertContains('php', array_column($data['items'], 0));
            self::assertNotContains('phpunit/phpunit', array_column($data['items'], 0));
            self::assertStringNotContainsString('://', json_encode($data));
            config(['laraowl.inventory.runtime' => false, 'laraowl.inventory.packages' => false]);
            self::assertSame([], DependencyInventory::collect()['items']);
        } finally {
            Container::setInstance($old);
        }
    }
}
