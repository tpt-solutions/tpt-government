<?php
/**
 * Verifiable public transparency log (I4).
 *
 * Each day's aggregate records (counts, decisions, service times) are hashed into a Merkle tree.
 * The published root commits to every record. Anyone holding a record and its proof can check that
 * the record was in the published day without trusting this server, and any change to the record
 * makes the check fail.
 *
 * Records must be aggregate. Keys that name personal data are refused, so the published tree
 * cannot leak it, even after it is hashed.
 *
 * Hashing follows RFC 6962 domain separation: leaves and interior nodes use different prefixes,
 * so a leaf cannot be passed off as an interior node.
 */

namespace Core\Transparency;

class MerkleLog
{
    /** Keys that must never appear in a published record, at any depth. */
    public const PERSONAL_DATA_KEYS = [
        'name', 'first_name', 'last_name', 'full_name', 'email', 'phone', 'mobile', 'address',
        'postcode', 'address_line', 'date_of_birth', 'dob', 'birth_date', 'national_id',
        'ni_number', 'passport', 'licence_number', 'license_number', 'plate', 'registration',
        'user_id', 'applicant_id', 'owner_email', 'ip', 'ip_address',
    ];

    /**
     * Canonical JSON for a record: keys sorted at every level, no insignificant whitespace.
     * Records that differ only in key order hash the same.
     */
    public static function canonicalize(array $record): string
    {
        self::assertAggregate($record);
        return json_encode(self::sortRecursive($record), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Build the tree for one day's records.
     *
     * @param array<int, array<string, mixed>> $records
     * @return array{root: string, count: int, leaves: string[], levels: string[][]}
     */
    public static function build(array $records): array
    {
        $leaves = [];
        foreach ($records as $record) {
            $leaves[] = self::leafHash(self::canonicalize($record));
        }
        if ($leaves === []) {
            return ['root' => hash('sha256', ''), 'count' => 0, 'leaves' => [], 'levels' => []];
        }

        $levels = [$leaves];
        $current = $leaves;
        while (count($current) > 1) {
            $next = [];
            for ($i = 0; $i < count($current); $i += 2) {
                $left = $current[$i];
                // an odd node is paired with itself
                $right = $current[$i + 1] ?? $left;
                $next[] = self::nodeHash($left, $right);
            }
            $levels[] = $next;
            $current = $next;
        }

        return ['root' => $current[0], 'count' => count($records), 'leaves' => $leaves, 'levels' => $levels];
    }

    /**
     * Proof for the record at $index: the sibling hashes from leaf to root.
     *
     * @return array<int, array{hash: string, side: 'left'|'right'}>
     */
    public static function proof(array $tree, int $index): array
    {
        if (!isset($tree['levels'][0][$index])) {
            throw new \OutOfRangeException("No record at index {$index}");
        }
        $proof = [];
        $position = $index;
        foreach ($tree['levels'] as $level) {
            if (count($level) === 1) {
                break;
            }
            $isRight = $position % 2 === 1;
            $siblingIndex = $isRight ? $position - 1 : $position + 1;
            // an odd node was paired with itself
            $sibling = $level[$siblingIndex] ?? $level[$position];
            $proof[] = ['hash' => $sibling, 'side' => $isRight ? 'left' : 'right'];
            $position = intdiv($position, 2);
        }
        return $proof;
    }

    /**
     * Check that a record is in the tree with this root.
     *
     * @param array<string, mixed> $record
     * @param array<int, array{hash: string, side: string}> $proof
     */
    public static function verify(array $record, array $proof, string $root): bool
    {
        try {
            $hash = self::leafHash(self::canonicalize($record));
        } catch (\Throwable) {
            return false;
        }
        foreach ($proof as $step) {
            if (!isset($step['hash'], $step['side']) || !in_array($step['side'], ['left', 'right'], true)) {
                return false;
            }
            $hash = $step['side'] === 'left'
                ? self::nodeHash($step['hash'], $hash)
                : self::nodeHash($hash, $step['hash']);
        }
        return hash_equals($root, $hash);
    }

    private static function leafHash(string $canonical): string
    {
        return hash('sha256', "\x00" . $canonical);
    }

    private static function nodeHash(string $left, string $right): string
    {
        return hash('sha256', "\x01" . hex2bin($left) . hex2bin($right));
    }

    /**
     * Refuse any key that names personal data, at any depth.
     *
     * @throws \InvalidArgumentException
     */
    public static function assertAggregate(array $record): void
    {
        foreach ($record as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::PERSONAL_DATA_KEYS, true)) {
                throw new \InvalidArgumentException("Personal data key '{$key}' cannot be published");
            }
            if (is_array($value)) {
                self::assertAggregate($value);
            }
        }
    }

    private static function sortRecursive(array $data): array
    {
        ksort($data);
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::sortRecursive($value);
            }
        }
        return $data;
    }
}
