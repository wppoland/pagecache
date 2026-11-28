<?php
/**
 * PSR-4 autoloader for src/.
 *
 * @package Rapida
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

spl_autoload_register(static function (string $class): void {
    if (strncmp('Rapida\\', $class, 7) !== 0) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 7)) . '.php';
    if (is_readable($file)) {
        require_once $file;
    }
});
