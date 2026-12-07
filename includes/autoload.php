<?php
/**
 * Minimal autoloader for the hbook-ai-api plugin.
 *
 * Maps HBookAiApi\Foo_Bar to includes/class-foo-bar.php. WordPress-free
 * apart from the direct-access guard below (the host unit tests define
 * ABSPATH) so the same classes load under plain PHP for unit tests.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit; // Direct access not allowed.
}

if (defined('HBOOK_AI_API_AUTOLOAD')) {
    return;
}
define('HBOOK_AI_API_AUTOLOAD', true);

spl_autoload_register(static function (string $class): void {
    $prefix = 'HBookAiApi\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $dashed = preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $relative);
    $file = __DIR__ . '/class-' . strtolower($dashed) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
