<?php

namespace Laraowl\Client\Sensors;

use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\View\ViewException;
use Laraowl\Client\Clock;
use Laraowl\Client\Facades\LaraowlClient;
use Laraowl\Client\Location;
use Laraowl\Client\Records\Exception;
use Laraowl\Client\State\CommandState;
use Laraowl\Client\State\RequestState;
use Laraowl\Client\Types\Str;
use Spatie\LaravelIgnition\Exceptions\ViewException as IgnitionViewException;
use SplFileObject;
use stdClass;
use Throwable;

use function array_is_list;
use function array_keys;
use function array_map;
use function count;
use function debug_backtrace;
use function gettype;
use function hash;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function json_encode;
use function max;
use function rtrim;

/**
 * @internal
 */
final class ExceptionSensor
{
    /**
     * @var array<string, SplFileObject|null>
     */
    private array $fileObjects = [];

    private int $capturedCodeFrames = 0;

    public function __construct(
        private RequestState|CommandState $executionState,
        private Clock $clock,
        private Location $location,
        private bool $captureSourceCode,
    ) {
        //
    }

    /**
     * @return array{0: Exception, 1: callable(): array<mixed>}
     */
    public function __invoke(Throwable $e, ?bool $handled): array
    {
        $nowMicrotime = $this->clock->microtime();
        [$file, $line] = $this->location->forException($e);
        $normalizedException = match ($e->getPrevious()) {
            null => $e,
            default => match (true) {
                $e instanceof ViewException,
                $e instanceof IgnitionViewException => $e->getPrevious(),
                default => $e,
            },
        };

        $handled ??= $this->wasManuallyReported($normalizedException);

        if (! $handled) {
            $this->executionState->exceptionPreview = $normalizedException->getMessage();
        }

        return [
            $record = new Exception(
                class: $normalizedException::class,
                message: $normalizedException->getMessage(),
                code: $normalizedException->getCode(),
                file: $file,
                line: $line,
                handled: $handled,
            ),
            function () use ($nowMicrotime, $record, $normalizedException) {
                $this->executionState->exceptions++;

                return [
                    'v' => 3,
                    't' => 'exception',
                    'timestamp' => $nowMicrotime,
                    'deploy' => $this->executionState->deploy,
                    'server' => $this->executionState->server,
                    'runtime' => 'php',
                    'runtime_version' => $this->executionState->phpVersion,
                    '_group' => hash('xxh128', $record->class.','.$record->code.','.$record->file.','.$record->line),
                    'trace_id' => $this->executionState->trace,
                    'execution_source' => $this->executionState->source,
                    'execution_id' => $this->executionState->id(),
                    'execution_preview' => $this->executionState->executionPreview(),
                    'execution_stage' => $this->executionState->stage,
                    'user' => $this->executionState->user->id(),
                    'class' => Str::text($record->class),
                    'file' => Str::text($record->file),
                    'line' => $record->line ?? 0,
                    'message' => Str::text($record->message),
                    'code' => Str::text((string) $record->code),
                    'trace' => Str::mediumText($this->serializeTrace($normalizedException)),
                    'handled' => $record->handled,
                    'php_version' => $this->executionState->phpVersion,
                    'laravel_version' => $this->executionState->laravelVersion,
                ];
            },
        ];
    }

    private function wasManuallyReported(Throwable $e): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, limit: 20) as $frame) {
            if ($frame['function'] === 'report' && ! isset($frame['type'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @see https://github.com/php/php-src/blob/f17c2203883ddf53adfcb33d85523d11429729ab/Zend/zend_exceptions.c
     */
    private function serializeTrace(Throwable $e): string
    {
        $trace = [
            // Insert the exception location as the first frame.
            // This matches the behavior of Symfony's exception renderer.
            [
                'file' => $this->location->normalizeFile($e->getFile()).':'.$e->getLine(),
                'source' => '',
                'code' => $this->fetchSourceCode($e->getFile(), $e->getLine()),
            ],
        ];

        foreach ($e->getTrace() as $i => $frame) {
            if ($i < 2 && ($frame['class'] ?? '') === HandleExceptions::class) {
                // Skip internal frames when a PHP error has been converted to an ErrorException
                // This matches the behavior of Laravel's exception renderer.
                continue;
            }

            $file = match (true) {
                ! isset($frame['file']) => '[internal function]',
                ! is_string($frame['file']) => '[unknown file]', // @phpstan-ignore booleanNot.alwaysFalse
                default => $this->location->normalizeFile($frame['file']),
            };

            if (isset($frame['line']) && is_int($frame['line'])) { // @phpstan-ignore booleanAnd.rightAlwaysTrue
                $file .= ':'.$frame['line'];
            }

            $source = '';

            if (isset($frame['class']) && is_string($frame['class'])) { // @phpstan-ignore booleanAnd.rightAlwaysTrue
                $source .= $frame['class'];
            }

            if (isset($frame['type']) && is_string($frame['type'])) { // @phpstan-ignore booleanAnd.rightAlwaysTrue
                $source .= $frame['type'];
            }

            if (isset($frame['function']) && is_string($frame['function'])) { // @phpstan-ignore booleanAnd.rightAlwaysTrue, isset.offset
                $source .= $frame['function'];
            }

            $source .= '(';

            if (isset($frame['args']) && is_array($frame['args']) && count($frame['args']) > 0) { // @phpstan-ignore booleanAnd.rightAlwaysTrue
                $args = array_map(static fn ($argument) => match (gettype($argument)) {
                    'NULL' => 'null',
                    'boolean' => 'bool',
                    'integer' => 'int',
                    'double' => 'float',
                    'array' => 'array',
                    'object' => $argument::class,
                    'resource' => 'resource',
                    'resource (closed)' => 'resource (closed)',
                    'string' => 'string',
                    'unknown type' => '[unknown]',
                }, $frame['args']);

                if (! array_is_list($args)) {
                    $args = array_map(static fn ($value, $key) => "{$key}: {$value}", $args, array_keys($args));
                }

                $source .= implode(', ', $args);
            }

            $source .= ')';

            $trace[] = [
                'file' => $file,
                'source' => $source,
                'code' => $this->fetchSourceCode($frame['file'] ?? null, $frame['line'] ?? null),
            ];
        }

        $this->fileObjects = [];
        $this->capturedCodeFrames = 0;

        return json_encode($trace, flags: JSON_THROW_ON_ERROR);
    }

    private function fetchSourceCode(mixed $file, mixed $line, int $context = 5): ?stdClass
    {
        if (! $this->captureSourceCode || $this->capturedCodeFrames >= 10) {
            return null;
        }

        if (! is_string($file) || ! is_int($line)) {
            return null;
        }

        if (! ($file = realpath($file)) || ! str_ends_with($file, '.php') || ! $this->location->isApplicationFile($file)) {
            return null;
        }

        $fileObject = $this->fileObjects[$file] ??= $this->getFileObject($file);

        if ($fileObject === null) {
            return null;
        }

        try {
            $fileObject->seek(max(0, $line - 1 - $context));

            $code = new stdClass;

            while ($fileObject->key() <= $line - 1 + $context && ! $fileObject->eof()) {
                $number = $fileObject->key() + 1;
                $text = rtrim($fileObject->fgets(), "\r\n");
                $code->{$number} = preg_match('/password|secret|authorization|cookie|token|api[_-]?key|private[ _-]?key|bearer |session|credential|owl_ing_|@/i', $text)
                    ? '[redacted]' : mb_strcut($text, 0, 240);
            }

            $this->capturedCodeFrames++;

            return $code;
        } catch (Throwable $e) {
            LaraowlClient::unrecoverableExceptionOccurred($e);

            return null;
        }
    }

    /**
     * Get a file object for the given file path.
     */
    private function getFileObject(string $file): ?SplFileObject
    {
        try {
            return new SplFileObject($file);
        } catch (Throwable $e) {
            LaraowlClient::unrecoverableExceptionOccurred($e);

            return null;
        }
    }
}
