<?php
/**
 * Direct web request guard for Composer's generated autoloader.
 *
 * Loaded through composer.json "autoload.files" so it is regenerated with
 * the autoloader and survives composer install/dump-autoload.
 */
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME'])) {
    $script = realpath((string)$_SERVER['SCRIPT_FILENAME']);
    $guarded = array_filter([
        realpath(dirname(__DIR__) . '/vendor/autoload.php'),
        realpath(__FILE__),
    ]);

    if ($script !== false && in_array($script, $guarded, true)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        echo "Forbidden.\n";
        exit;
    }
}
