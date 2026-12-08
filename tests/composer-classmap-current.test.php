<?php
/**
 * The committed Composer classmap lists every FOG class under src/, and
 * nothing else under the FOG\ prefix.
 *
 * vendor/composer/autoload_classmap.php is a cache that `composer
 * dump-autoload` writes. Nothing regenerates it on a merge, so it drifted:
 * about 99 classes were missing (#2524). The PSR-4 rule still finds a
 * missing class, so the drift cost nothing at runtime -- which is exactly why
 * nobody noticed it growing.
 *
 * This compares the SET of class => file pairs, not the file's bytes. CI
 * deliberately does not enforce vendor/composer byte for byte, because two
 * Composer versions write it differently (see the note above the class list
 * in commons/init.php). The mapping is the part that must not drift.
 *
 * The expected set is every src/**.php file, named by its path. That holds
 * because tests/psr4-layout.test.php enforces one type per file at its PSR-4
 * home.
 *
 * Fix a failure with: (cd packages/web && composer dump-autoload --optimize)
 *
 * DB-free: reads the tree.
 *
 * Usage: php tests/composer-classmap-current.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$web = dirname(__DIR__) . '/packages/web';
$src = $web . '/src';
$map = require $web . '/vendor/composer/autoload_classmap.php';

// Expected: FOG\<relative path with \ for /> => absolute file path.
$expected = [];
$files = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)
);
foreach ($files as $file) {
    if ('php' !== $file->getExtension()) {
        continue;
    }
    $relative = substr($file->getPathname(), strlen($src) + 1, -4);
    $expected['FOG\\' . str_replace('/', '\\', $relative)] = realpath($file->getPathname());
}

// Actual: the classmap's FOG\ entries, paths resolved the same way.
$actual = [];
foreach ($map as $class => $path) {
    if (0 === strpos($class, 'FOG\\')) {
        $actual[$class] = realpath($path) ?: $path;
    }
}

$fail = 0;
foreach (array_diff_key($expected, $actual) as $class => $path) {
    printf("  FAIL  missing from the classmap: %s\n", $class);
    $fail++;
}
foreach (array_diff_key($actual, $expected) as $class => $path) {
    printf("  FAIL  in the classmap but not in src/: %s\n", $class);
    $fail++;
}
foreach (array_intersect_key($expected, $actual) as $class => $path) {
    if ($actual[$class] !== $path) {
        printf("  FAIL  %s maps to %s, not %s\n", $class, $actual[$class], $path);
        $fail++;
    }
}

if (0 === count($expected)) {
    echo "  FAIL  found no classes under src/ -- this check is checking nothing\n";
    $fail++;
}

if ($fail) {
    printf("\n%d problem(s). Regenerate: (cd packages/web && composer dump-autoload --optimize)\n", $fail);
    exit(1);
}
printf("PASS (%d FOG classes match the classmap)\n", count($expected));
exit(0);
