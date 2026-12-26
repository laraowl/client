<?php

use Laraowl\Client\AutoDelivery;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
require_once __DIR__.'/AutoDelivery.php';
try {
    /** @var array{dir:string,url:string,token:string,timeout:float,persist:bool} $settings */
    $settings = json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    AutoDelivery::run($settings);
} catch (Throwable) {
    // Queued records remain private and the next request can resume delivery.
    exit(1);
}
