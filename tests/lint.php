<?php
declare(strict_types=1);
$count = 0;
foreach (['src','examples','tests'] as $directory) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/' . $directory, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') continue;
        $command = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname());
        exec($command, $output, $code);
        if ($code !== 0) { fwrite(STDERR, implode("\n", $output) . "\n"); exit(1); }
        $output = []; $count++;
    }
}
echo "PHP lint passed: $count files.\n";
