<?php

// Optional temporary bridge for the exact installed dependency source files.
// Never edit unsupported dependency versions or suppress runtime diagnostics.
// Run on a disposable staging installation before considering production.
if (PHP_SAPI !== 'cli' || PHP_VERSION_ID < 80600 || PHP_VERSION_ID >= 80700) {
    fwrite(STDERR, "Run this only from PHP 8.6.x CLI.\n");
    exit(1);
}
$mode = $argv[1] ?? '--check';
if (! in_array($mode, ['--check', '--apply', '--restore'], true)) {
    fwrite(STDERR, "Usage: php scripts/php86-vendor-compat.php [--check|--apply|--restore]\n");
    exit(1);
}
$root = dirname(__DIR__);
$manifest = json_decode(file_get_contents(__DIR__.'/php86-vendor-patch.json'), true, 512, JSON_THROW_ON_ERROR);
$plan = [];
$unrecognized = false;
foreach ($manifest as $entry) {
    $relative = $entry['path'];
    $path = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $real = realpath($path);
    $vendor = realpath($root.DIRECTORY_SEPARATOR.'vendor');
    if (! $real || ! $vendor || ! str_starts_with($real, $vendor.DIRECTORY_SEPARATOR) || is_link($path)) {
        echo "MISSING OR INVALID: {$relative}\n";
        $unrecognized = true;
        continue;
    }
    $raw = file_get_contents($path);
    $hash = hash('sha256', $raw);
    $state = $hash === $entry['before'] ? 'original' : ($hash === $entry['after'] ? 'patched' : 'unknown');
    echo strtoupper($state)." {$relative}\n";
    if ($state === 'unknown') {
        $unrecognized = true;
        continue;
    }
    if ($mode === '--check' || ($mode === '--apply' && $state === 'patched') || ($mode === '--restore' && $state === 'original')) {
        continue;
    }
    $restore = $mode === '--restore';
    $new = $raw;
    foreach ($restore ? array_reverse($entry['replacements']) : $entry['replacements'] as $replacement) {
        $from = $restore ? $replacement['new'] : $replacement['old'];
        $to = $restore ? $replacement['old'] : $replacement['new'];
        $new = str_replace($from, $to, $new, $count);
        if ($count !== $replacement['count']) {
            throw new RuntimeException("Unexpected replacement count: {$relative}");
        }
    }
    if (hash('sha256', $new) !== $entry[$restore ? 'before' : 'after']) {
        throw new RuntimeException("Unexpected output hash: {$relative}");
    }
    $plan[] = [$path, $raw, $new, $relative];
}
if ($unrecognized) {
    fwrite(STDERR, "No files changed. Installed sources differ from the audited versions. Use the supported upstream update rather than forcing a patch.\n");
    exit(2);
}
if ($mode === '--check') {
    echo "Check complete. No files changed.\n";
    exit;
}
$written = [];
try {
    foreach ($plan as [$path, $raw, $new, $relative]) {
        if (hash_file('sha256', $path) !== hash('sha256', $raw)) {
            throw new RuntimeException("Source changed after preflight: {$relative}");
        }
        $written[] = [$path, $raw, $relative];
        if (file_put_contents($path, $new, LOCK_EX) !== strlen($new)
            || hash_file('sha256', $path) !== hash('sha256', $new)) {
            throw new RuntimeException("Unable to write verified content: {$relative}");
        }
        echo "UPDATED {$relative}\n";
    }
} catch (Throwable $exception) {
    foreach (array_reverse($written) as [$path, $raw, $relative]) {
        if (file_put_contents($path, $raw, LOCK_EX) !== strlen($raw)
            || hash_file('sha256', $path) !== hash('sha256', $raw)) {
            fwrite(STDERR, "Restore failed for {$relative}; reinstall exact locked dependencies before restarting service.\n");
        }
    }
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(3);
}
echo "Completed. Run the audit and regression tests before restarting the application.\n";
