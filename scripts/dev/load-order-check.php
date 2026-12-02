<?php declare(strict_types=1);

/**
 * Loads the plugin file the way WordPress does when this module comes before the modeller (alphabetical order):
 * no modeller class is known yet. Neither loading the file nor plugins_loaded without the modeller may end in a fatal error.
 * ⚠️ *Why: on 26.11.2026 a class constant naming the modeller's rights table, resolved by `new self()` at load, took the
 * whole site down («Class not found» on every page).*
 */

define('ABSPATH', __DIR__ . '/');

$hooks = [];
function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool { global $hooks; $hooks[$hook][$priority][] = $callback; return true; }
function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): bool { return add_action($hook, $callback, $priority, $args); }
function esc_html__(string $text, string $domain = 'default'): string { return $text; }

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

// Forget every Taxmod class the dev install brings: the modeller is not loaded yet.
foreach (Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
    $map = new ReflectionProperty($loader, 'classMap');
    $map->setValue($loader, array_filter($map->getValue($loader), static fn (string $class): bool => ! str_starts_with($class, 'Taxmod\\'), ARRAY_FILTER_USE_KEY));
    foreach (['prefixDirsPsr4', 'prefixLengthsPsr4'] as $name) {
        $property = new ReflectionProperty($loader, $name);
        $value = $property->getValue($loader);
        unset($value['Taxmod\\Core\\'], $value['Taxmod\\WordPress\\'], $value['Taxmod\\']);
        if (isset($value['T'])) {
            unset($value['T']['Taxmod\\Core\\'], $value['T']['Taxmod\\WordPress\\'], $value['T']['Taxmod\\']);
        }
        $property->setValue($loader, $value);
    }
}

$failed = 0;
$check = static function (string $what, callable $step) use (&$failed): void {
    try {
        $step();
        echo "  OK   {$what}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  FAIL {$what} — " . $e::class . ': ' . $e->getMessage() . "\n";
    }
};

$main = glob($root . '/*.php');
$file = array_values(array_filter($main, static fn (string $f): bool => str_contains((string) file_get_contents($f, false, null, 0, 600), 'Plugin Name:')))[0];

$check('the plugin file loads before the modeller', static function () use ($file): void { require $file; });
$check('plugins_loaded without the modeller', static function (): void {
    global $hooks;
    $run = $hooks['plugins_loaded'] ?? [];
    ksort($run);
    foreach ($run as $callbacks) {
        foreach ($callbacks as $callback) {
            $callback();
        }
    }
});

// R1 (D-1501): the core reads every typed number with the modeller's DecimalText::typed, which came with 0.2.303. The gate in
// Plugin::boot must not let an older modeller through, or the first quantity ends in «Class not found».
$check('the modeller gate asks at least 0.2.303 while the code reads numbers with DecimalText::typed', static function () use ($root): void {
    $uses = (string) shell_exec('grep -rl "DecimalText::typed" ' . escapeshellarg($root . '/src'));
    preg_match("/Plugin::VERSION, '([0-9.]+)', '<'\)/", (string) file_get_contents($root . '/src/WordPress/Plugin.php'), $gate);
    if (trim($uses) !== '' && version_compare($gate[1] ?? '0', '0.2.303', '<')) {
        throw new RuntimeException('gate ' . ($gate[1] ?? '?') . ' < 0.2.303');
    }
});

echo $failed === 0 ? "load-order-check: green\n" : "load-order-check: {$failed} red\n";
exit($failed === 0 ? 0 : 1);
