<?php

// Static analysis contracts for optional packages. Never loaded at runtime.

namespace Livewire;

abstract class Component {}
class LivewireManager {}
class Livewire
{
    public static function listen(string $event, callable $listener): void {}
}

namespace Spatie\LaravelIgnition\Exceptions;

class ViewException extends \ErrorException {}
