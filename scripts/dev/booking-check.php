<?php declare(strict_types=1);

/**
 * The Verbucher guard (his word 2026-11-30 19:18 «Buchung … LUW»): every write filter of the stock — a filter whose method books
 * through `self::writing()` — is registered through `self::booked()`, and every write ability runs through `Plugin::booking()`.
 * A new write path that skips it would book without the lock and without one act, and a second click could double the stock.
 */

$root   = dirname(__DIR__, 2);
$plugin = (string) file_get_contents($root . '/src/WordPress/Plugin.php');
$failed = 0;

preg_match_all('/public static function (\w+)\(mixed \$previous/', $plugin, $methods, PREG_OFFSET_CAPTURE);

foreach ($methods[1] as $i => [$name, $at]) {
    $end  = $methods[1][$i + 1][1] ?? strlen($plugin);
    $body = substr($plugin, $at, $end - $at);

    if (! str_contains($body, 'self::writing()')) {
        continue;
    }

    if (preg_match("/add_filter\(self::\w+, self::booked\(\[self::class, '" . preg_quote($name, '/') . "'\]\)/", $plugin) === 1) {
        echo "  OK   filter {$name} books through the Verbucher\n";
    } else {
        echo "  FAIL filter {$name} writes but is not registered through self::booked()\n";
        $failed++;
    }
}

foreach (glob($root . '/src/WordPress/*Ability.php') ?: [] as $file) {
    $source = (string) file_get_contents($file);

    if (! preg_match('/readonly\'\s*=>\s*false/', $source)) {
        continue;
    }

    if (preg_match("/'execute_callback'\s*=>[^\n]*Plugin::booking\(/", $source) === 1) {
        echo '  OK   ability ' . basename($file, '.php') . " books through the Verbucher\n";
    } else {
        echo '  FAIL ability ' . basename($file, '.php') . " writes but does not run through Plugin::booking()\n";
        $failed++;
    }
}

// D-1692 (booking ≤ 500 ms): inside the lock the booking reads the model through the read memory — without it one «Umbuchen»
// read single nodes 349 times (Earth, 03.12.).
// B10 (2.0): the lock also names the running booking around the same remembering call.
if (str_contains($plugin, "ModelDoor::serially('stock', static fn (): mixed => \\Taxmod\\WordPress\\ModelDoor::remembering(\$work))")
    || preg_match("/ModelDoor::serially\\('stock', static function \\(\\) use \\(\\\$work\\): mixed \\{.*?return \\\\Taxmod\\\\WordPress\\\\ModelDoor::remembering\\(\\\$work\\);/s", $plugin) === 1) {
    echo "  OK   the lock runs the booking with the read memory (D-1692)\n";
} else {
    echo "  FAIL the lock runs the booking without the read memory (D-1692)\n";
    $failed++;
}

echo $failed === 0 ? "booking-check: green\n" : "booking-check: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
