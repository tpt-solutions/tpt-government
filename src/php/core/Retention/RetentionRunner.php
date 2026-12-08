<?php
/**
 * Retention and deletion driven by per-service policy (I9).
 *
 * A policy names a table, its date column and the number of days to keep a row. Rows older than
 * that are deleted, or have their personal columns blanked. A row whose case is under a legal hold
 * is never touched.
 *
 *   dryRun()  lists exactly the rows that would change, per policy, and writes nothing.
 *   execute() changes exactly the rows in a dry-run plan. A row that became held after the plan was
 *             made is skipped, and the skip is counted. Each run is recorded in retention_runs.
 *
 * Table and column names come from policy configuration, never from user input. They are checked
 * against a strict identifier pattern before use.
 */

namespace Core\Retention;

use Core\Database;

class RetentionRunner
{
    private const IDENTIFIER = '/^[a-z_][a-z0-9_]*$/i';

    private Database $db;

    /** @var callable(): string[] returns the case references currently under legal hold */
    private $heldCases;

    /**
     * @param callable(): string[] $heldCases
     */
    public function __construct(Database $db, callable $heldCases)
    {
        $this->db = $db;
        $this->heldCases = $heldCases;
    }

    /**
     * @param array{table: string, date_column: string, keep_days: int, action?: string, case_column?: string, anonymise_columns?: string[], id_column?: string} $policy
     * @return array{policy: array<string, mixed>, ids: int[], held_skipped: int}
     */
    public function dryRun(array $policy, ?\DateTimeImmutable $now = null): array
    {
        $policy = $this->normalise($policy);
        $cutoff = ($now ?? new \DateTimeImmutable('now'))->modify("-{$policy['keep_days']} days")->format('Y-m-d H:i:s');

        $held = array_flip(array_map('strval', ($this->heldCases)()));
        $rows = $this->db->select(
            "SELECT {$policy['id_column']} AS id, {$policy['case_column']} AS case_ref
               FROM {$policy['table']}
              WHERE {$policy['date_column']} < ?
           ORDER BY {$policy['id_column']}",
            [$cutoff]
        );

        $ids = [];
        $heldSkipped = 0;
        foreach ($rows as $row) {
            $caseRef = $row['case_ref'];
            if ($caseRef !== null && isset($held[(string) $caseRef])) {
                $heldSkipped++;
                continue;
            }
            $ids[] = (int) $row['id'];
        }

        return ['policy' => $policy, 'ids' => $ids, 'held_skipped' => $heldSkipped];
    }

    /**
     * Apply a plan made by dryRun(). Holds are checked again, because a hold may have been placed since.
     *
     * @param array{policy: array<string, mixed>, ids: int[], held_skipped: int} $plan
     * @return array{affected: int, held_skipped: int, mode: string}
     */
    public function execute(array $plan, int $runBy): array
    {
        $policy = $plan['policy'];
        $held = array_flip(array_map('strval', ($this->heldCases)()));
        $ids = [];
        $skipped = (int) $plan['held_skipped'];

        $caseRefs = $this->caseRefsFor($policy, array_map('intval', $plan['ids']));
        foreach ($plan['ids'] as $id) {
            $caseRef = $caseRefs[(int) $id] ?? null;
            if ($caseRef !== null && isset($held[$caseRef])) {
                $skipped++;
                continue;
            }
            $ids[] = (int) $id;
        }

        $affected = 0;
        if ($ids !== []) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $ownsTransaction = !$this->db->inTransaction();
            if ($ownsTransaction) {
                $this->db->beginTransaction();
            }
            try {
                if ($policy['action'] === 'delete') {
                    $stmt = $this->db->query(
                        "DELETE FROM {$policy['table']} WHERE {$policy['id_column']} IN ({$placeholders})",
                        $ids
                    );
                } else {
                    $set = implode(', ', array_map(fn(string $c) => "{$c} = NULL", $policy['anonymise_columns']));
                    $stmt = $this->db->query(
                        "UPDATE {$policy['table']} SET {$set} WHERE {$policy['id_column']} IN ({$placeholders})",
                        $ids
                    );
                }
                $affected = $stmt->rowCount();
                $this->recordRun($policy, $runBy, 'live', $affected, $skipped);
                if ($ownsTransaction) {
                    $this->db->commit();
                }
            } catch (\Throwable $e) {
                if ($ownsTransaction && $this->db->inTransaction()) {
                    $this->db->rollback();
                }
                throw $e;
            }
        } else {
            $this->recordRun($policy, $runBy, 'live', 0, $skipped);
        }

        return ['affected' => $affected, 'held_skipped' => $skipped, 'mode' => 'live'];
    }

    /**
     * @param array<string, mixed> $policy
     * @return array<string, mixed>
     */
    private function normalise(array $policy): array
    {
        $policy['action'] = $policy['action'] ?? 'delete';
        $policy['case_column'] = $policy['case_column'] ?? 'case_ref';
        $policy['id_column'] = $policy['id_column'] ?? 'id';
        $policy['anonymise_columns'] = $policy['anonymise_columns'] ?? [];

        foreach (['table', 'date_column', 'case_column', 'id_column'] as $key) {
            if (!isset($policy[$key]) || !preg_match(self::IDENTIFIER, (string) $policy[$key])) {
                throw new \InvalidArgumentException("retention policy has an invalid {$key}");
            }
        }
        if (!in_array($policy['action'], ['delete', 'anonymise'], true)) {
            throw new \InvalidArgumentException("retention action must be delete or anonymise");
        }
        if ($policy['action'] === 'anonymise') {
            if ($policy['anonymise_columns'] === []) {
                throw new \InvalidArgumentException('anonymise needs the columns to blank');
            }
            foreach ($policy['anonymise_columns'] as $column) {
                if (!preg_match(self::IDENTIFIER, (string) $column)) {
                    throw new \InvalidArgumentException("invalid anonymise column '{$column}'");
                }
            }
        }
        if (!isset($policy['keep_days']) || (int) $policy['keep_days'] < 0) {
            throw new \InvalidArgumentException('keep_days must be zero or more');
        }
        $policy['keep_days'] = (int) $policy['keep_days'];
        return $policy;
    }

    /**
     * Case reference for each row id, in one query.
     *
     * @param array<string, mixed> $policy
     * @param int[] $ids
     * @return array<int, string|null>
     */
    private function caseRefsFor(array $policy, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->select(
            "SELECT {$policy['id_column']} AS id, {$policy['case_column']} AS case_ref
               FROM {$policy['table']} WHERE {$policy['id_column']} IN ({$placeholders})",
            $ids
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['id']] = $row['case_ref'] === null ? null : (string) $row['case_ref'];
        }
        return $map;
    }

    /**
     * @param array<string, mixed> $policy
     */
    private function recordRun(array $policy, int $runBy, string $mode, int $affected, int $skipped): void
    {
        $this->db->insert('retention_runs', [
            'policy_table' => $policy['table'],
            'action' => $policy['action'],
            'mode' => $mode,
            'affected' => $affected,
            'held_skipped' => $skipped,
            'run_by' => $runBy,
            'run_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
