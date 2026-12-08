<?php
/**
 * Publish and verify the daily transparency log (I4).
 *
 * Usage:
 *   php scripts/transparency.php publish <records.json> <bundle.json>
 *       Reads an array of aggregate records, prints the day's Merkle root, and writes a bundle
 *       with the root and one proof per record. Publish the root; the bundle is for the record holders.
 *   php scripts/transparency.php verify <bundle.json> [<index>]
 *       Checks one record (or every record when no index is given) against the root in the bundle.
 *       Prints "true" or "false" for each check. Exit 0 when all pass, 1 otherwise.
 *
 * The verifier needs only the bundle. It never calls the server, so a published root can be checked
 * by anyone holding a record and its proof.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once dirname(__DIR__) . '/src/php/core/Transparency/MerkleLog.php';

use Core\Transparency\MerkleLog;

function transparency_usage(): void
{
    fwrite(STDERR, "Usage:\n  php scripts/transparency.php publish <records.json> <bundle.json>\n");
    fwrite(STDERR, "  php scripts/transparency.php verify <bundle.json> [<index>]\n");
    exit(2);
}

function transparency_read_json(string $path): array
{
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        fwrite(STDERR, "Not a JSON object or array: {$path}\n");
        exit(2);
    }
    return $data;
}

$command = $argv[1] ?? '';

if ($command === 'publish') {
    if (!isset($argv[2], $argv[3])) {
        transparency_usage();
    }
    $records = transparency_read_json($argv[2]);
    try {
        $tree = MerkleLog::build(array_values($records));
    } catch (\InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }

    $proofs = [];
    foreach (array_keys(array_values($records)) as $index) {
        $proofs[] = MerkleLog::proof($tree, $index);
    }

    $bundle = [
        'root' => $tree['root'],
        'count' => $tree['count'],
        'records' => array_values($records),
        'proofs' => $proofs,
    ];
    file_put_contents($argv[3], json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "root: {$tree['root']}\n";
    echo "records: {$tree['count']}\n";
    exit(0);
}

if ($command === 'verify') {
    if (!isset($argv[2])) {
        transparency_usage();
    }
    $bundle = transparency_read_json($argv[2]);
    $root = (string) ($bundle['root'] ?? '');
    $records = $bundle['records'] ?? [];
    $proofs = $bundle['proofs'] ?? [];

    $indexes = isset($argv[3]) ? [(int) $argv[3]] : array_keys($records);
    $allPass = true;
    foreach ($indexes as $index) {
        if (!isset($records[$index], $proofs[$index])) {
            echo "false\n";
            $allPass = false;
            continue;
        }
        $ok = MerkleLog::verify($records[$index], $proofs[$index], $root);
        echo ($ok ? 'true' : 'false') . "\n";
        $allPass = $allPass && $ok;
    }
    exit($allPass && $indexes !== [] ? 0 : 1);
}

transparency_usage();
