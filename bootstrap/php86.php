<?php

// Laravel uses Store for its own session IDs. PHP 8.6 emits E_WARNING
// on loading these adapters for methods that become mandatory in PHP 9.
// Limit handling to those declaration messages during the preload only.
if (PHP_VERSION_ID >= 80600 && PHP_VERSION_ID < 80700) {
    $previous = set_error_handler(static function ($level, $message, $file, $line) use (&$previous) {
        if ($level === E_WARNING && str_starts_with($message, 'Class Illuminate\\Session\\')
            && str_contains($message, 'implementing SessionHandlerInterface is missing the ')
            && preg_match('/(create_sid|validateId)\\(\\) method which will be required in PHP 9\\.0$/D', $message)) {
            return true;
        }
        return $previous ? $previous($level, $message, $file, $line) : false;
    });
    try {
        foreach (['Database','File','Array','CacheBased','Cookie','Null'] as $adapter) {
            class_exists('Illuminate\\Session\\'.$adapter.'SessionHandler');
        }
    } finally {
        restore_error_handler();
        unset($previous, $adapter);
    }
}
