<?php

namespace Laraowl\Client\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

use function base_path;
use function is_string;
use function preg_match;
use function preg_replace_callback;
use function rtrim;
use function strpbrk;

class InstallCommand extends Command
{
    protected $signature = 'laraowl:install';

    protected $description = 'Install and configure the Laraowl client';

    public function handle(): void
    {
        $this->info('Installing Laraowl Client...');

        $this->publishConfiguration();

        $this->askForConfiguration();

        $this->info('Laraowl installed successfully.');
    }

    protected function publishConfiguration(): void
    {
        $this->call('vendor:publish', [
            '--tag' => 'laraowl-config',
            '--force' => true,
        ]);
    }

    protected function askForConfiguration(): void
    {
        if (! $this->confirm('Do you want to configure your credentials now?', true)) {
            return;
        }

        $url = $this->ask('Laraowl Server URL', 'https://laraowl.laraowl.com');
        $token = $this->secret('Project Token');

        if (! is_string($url) || ! is_string($token) || $token === '') {
            throw new InvalidArgumentException('A server URL and project token are required.');
        }

        $this->updateEnv($url, $token);
    }

    protected function updateEnv(string $url, string $token): void
    {
        $envPath = base_path('.env');

        if (! File::exists($envPath)) {
            return;
        }

        $content = File::get($envPath);

        foreach (['LARAOWL_SERVER_URL' => $url, 'LARAOWL_TOKEN' => $token] as $key => $value) {
            if (strpbrk($value, "\r\n") !== false) {
                throw new InvalidArgumentException('Expected a single line.');
            }
            $line = "{$key}={$value}";
            $pattern = "/^{$key}=.*$/m";
            $content = preg_match($pattern, $content)
                ? (preg_replace_callback($pattern, static fn () => $line, $content) ?? $content)
                : rtrim($content)."\n".$line."\n";
        }

        File::put($envPath, $content);

        $this->info('Environment variables updated.');
    }
}
