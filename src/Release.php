<?php

namespace Laraowl\Client;

use Symfony\Component\Process\Process;
use Throwable;

use function array_filter;
use function class_exists;
use function env;
use function file_exists;
use function file_get_contents;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function preg_match;
use function substr;
use function trim;

/** Resolve once at config-cache time or application startup, never inside a sensor. */
final class Release
{
    /** @return array<string, string> */
    public static function detect(string $base): array
    {
        $read = static function (string ...$keys): string {
            foreach ($keys as $key) {
                $value = env($key);
                if (is_string($value) && preg_match('/\A[\w.+\/-]{1,128}\z/', $value)) {
                    return $value;
                }
            }

            return '';
        };
        $name = $read('LARAOWL_RELEASE', 'LARAOWL_DEPLOY');
        $sha = $read('LARAOWL_COMMIT', 'GITHUB_SHA', 'CI_COMMIT_SHA', 'GIT_COMMIT', 'SOURCE_COMMIT');
        $branch = $read('LARAOWL_BRANCH', 'CI_COMMIT_BRANCH', 'GITHUB_HEAD_REF', 'GIT_BRANCH');
        $tag = $read('CI_COMMIT_TAG');
        if (env('GITHUB_REF_TYPE') === 'tag') {
            $tag = $tag ?: $read('GITHUB_REF_NAME');
        } else {
            $branch = $branch ?: $read('GITHUB_REF_NAME');
        }

        // Use the application's checkout only. Never read remotes or inspect vendor metadata.
        if (file_exists($base.'/.git') && class_exists(Process::class)) {
            $git = static function (string ...$args) use ($base): string {
                try {
                    $process = new Process(['git', '--no-optional-locks', ...$args], $base, null, null, 0.4);
                    $process->run();

                    return $process->isSuccessful() ? trim($process->getOutput()) : '';
                } catch (Throwable) {
                    return '';
                }
            };
            $head = $git('rev-parse', 'HEAD');
            if ($head !== '' && ($sha === '' || $sha === $head)) {
                $sha = $head;
                $branch = $branch ?: $git('branch', '--show-current');
                if (! $name && ! $tag) {
                    $tag = $git('describe', '--tags', '--exact-match', 'HEAD');
                }
            }
        }
        if (! preg_match('/\A[0-9a-f]{7,64}\z/i', $sha)) {
            $sha = '';
        }
        $build = $read('CI_PIPELINE_ID', 'GITHUB_RUN_ID', 'BUILD_NUMBER');
        $name = $name ?: $tag ?: ($build !== '' ? 'build-'.$build : substr($sha, 0, 12));
        if ($name === '' && is_file($base.'/composer.json')) {
            $package = json_decode((string) @file_get_contents($base.'/composer.json'), true);
            $name = is_array($package) ? ($package['version'] ?? '') : '';
        }

        return array_filter([
            'deploy' => $name, 'commit_sha' => $sha, 'branch' => $branch,
            'repository' => $read('LARAOWL_REPOSITORY', 'GITHUB_REPOSITORY'),
        ], static fn ($v) => is_string($v) && preg_match('/\A[\w.+\/-]{1,128}\z/', $v));
    }
}
