<?php

/**
 * Checks that every relative link in the project's Markdown files points to a file that exists.
 * External links (http, https, mailto) and pure anchors (#section) are not checked.
 *
 * Usage: php scripts/check-links.php
 * Exit code 0: all links resolve. 1: at least one is broken.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$skip = ['vendor', 'node_modules', 'coverage', 'scratch_e2e', '.git', 'tests/_output'];

$files = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if (!$file->isFile() || strtolower($file->getExtension()) !== 'md') {
        continue;
    }
    $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
    foreach ($skip as $prefix) {
        if (str_starts_with($relative, $prefix . '/')) {
            continue 2;
        }
    }
    $files[] = $file->getPathname();
}
sort($files);

$broken = [];
$checked = 0;
foreach ($files as $path) {
    $text = (string) file_get_contents($path);
    // Inline links [text](target). Image links ![alt](target) are included.
    preg_match_all('/\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $text, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches[1] as [$target, $offset]) {
        if (preg_match('~^(https?:|mailto:|tel:|#)~i', $target)) {
            continue;
        }
        $pathPart = explode('#', $target, 2)[0];
        $pathPart = rawurldecode($pathPart);
        if ($pathPart === '') {
            continue;
        }
        $checked++;
        $resolved = str_starts_with($pathPart, '/')
            ? $root . $pathPart
            : dirname($path) . '/' . $pathPart;
        if (!file_exists($resolved)) {
            $line = substr_count($text, "\n", 0, $offset) + 1;
            $broken[] = sprintf('%s:%d -> %s', substr($path, strlen($root) + 1), $line, $target);
        }
    }
}

echo "Checked {$checked} relative link(s) in " . count($files) . " Markdown file(s).\n";
foreach ($broken as $line) {
    echo "BROKEN: {$line}\n";
}
echo $broken === [] ? "All links resolve.\n" : count($broken) . " broken link(s).\n";
exit($broken === [] ? 0 : 1);
