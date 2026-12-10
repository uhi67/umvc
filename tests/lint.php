<?php
/**
 * PHP syntax linter for the UMVC library.
 *
 * Runs `php -l` on every PHP file of the project (except vendor and runtime directories).
 * Usage: `php tests/lint.php [dir ...]` or `composer lint`
 * Exit code is 1 if any file has a syntax error.
 */

$root = dirname(__DIR__);
$dirs = array_slice($argv, 1) ?: ['commands', 'config', 'def', 'lib', 'messages', 'models', 'tests', 'views', 'www'];
$excluded = ['vendor', 'runtime', 'tests/_output', '.git', '.idea'];

$excludedPaths = array_map(fn($dir) => realpath($root . '/' . $dir) ?: null, $excluded);
$excludedPaths = array_filter($excludedPaths);

$files = [];
foreach ($dirs as $dir) {
    $path = realpath($root . '/' . $dir);
    if (!$path) {
        fwrite(STDERR, "Directory not found: $dir\n");
        exit(2);
    }
    if (is_file($path)) {
        $files[] = $path;
        continue;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            function (SplFileInfo $file) use ($excludedPaths) {
                if ($file->isDir()) {
                    return !in_array($file->getRealPath(), $excludedPaths, true);
                }
                return $file->getExtension() === 'php';
            }
        )
    );
    foreach ($iterator as $file) {
        $files[] = $file->getRealPath();
    }
}
$files = array_unique($files);
sort($files);

$errors = 0;
foreach ($files as $file) {
    exec(escapeshellarg(PHP_BINARY) . ' -n -d display_errors=1 -d log_errors=0 -d error_reporting=-1 -l ' . escapeshellarg($file) . ' 2>&1', $output, $exitCode);
    if ($exitCode !== 0) {
        $errors++;
        echo implode(PHP_EOL, array_filter($output, fn($line) => trim($line) !== '' && !str_starts_with($line, 'Errors parsing'))), PHP_EOL;
    }
    $output = [];
}

$count = count($files);
if ($errors) {
    echo "Lint failed: $errors of $count files have syntax errors.", PHP_EOL;
    exit(1);
}
echo "Lint OK: $count files checked, no syntax errors.", PHP_EOL;
exit(0);
