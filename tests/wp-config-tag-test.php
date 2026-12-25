<?php
/**
 * Run: php tests/wp-config-tag-test.php
 * DropIn::withConfigTag(): the WP_CACHE line lands after declare(strict_types=1), so wp-config.php
 * still parses. existing-checked: tests/settings-test.php - covers Settings only, DropIn needs its own file.
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
require __DIR__ . '/../src/Settings.php';
require __DIR__ . '/../src/Cache/DropIn.php';

use Rapida\Cache\DropIn;

$fails = 0;
$tag   = "define( 'WP_CACHE', true ); // Added by Rapida";
$cases = [
    'plain'          => "<?php\ndefine('DB_NAME', 'x');\n",
    'strict types'   => "<?php\ndeclare(strict_types=1);\ndefine('DB_NAME', 'x');\n",
    'comment first'  => "<?php\n/**\n * Config.\n */\n\ndeclare( strict_types = 1 );\n\n// db\ndefine('DB_NAME', 'x');\n",
    'line comment'   => "<?php // config\n# note\ndeclare(strict_types=1); define('DB_NAME', 'x');\n",
];
foreach ($cases as $label => $src) {
    $out  = DropIn::withConfigTag($src);
    $file = tempnam(sys_get_temp_dir(), 'rcfg');
    file_put_contents($file, (string) $out);
    exec('php -l ' . escapeshellarg($file) . ' 2>&1', $lint, $code);
    unlink($file);
    $ok = $out !== null && $code === 0 && substr_count($out, $tag) === 1 && str_contains($out, "define('DB_NAME', 'x');");
    if (str_contains($src, 'declare')) {
        $ok = $ok && strpos($out, 'declare') < strpos($out, $tag);
    }
    if (! $ok) {
        $fails++;
        echo "FAIL {$label}:\n{$out}\n";
    }
}
if (DropIn::withConfigTag("no tag here") !== null) {
    $fails++;
    echo "FAIL no opening tag\n";
}
echo $fails === 0 ? "wp-config tag: all checks pass\n" : "{$fails} failed\n";
exit($fails === 0 ? 0 : 1);
