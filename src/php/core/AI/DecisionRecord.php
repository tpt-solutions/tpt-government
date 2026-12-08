<?php
/**
 * Explainable, human-overridable AI decisions (I3).
 *
 * Every AI-assisted classification or recommendation is stored here with the model and version,
 * a hash of the input (not the input itself), the output, a short rationale and a confidence.
 * A named person must then accept it or override it, with a reason for an override.
 *
 * The only way to act on an AI output is applyToCase(). It refuses unless a person has decided,
 * and it records who applied the decision in the same transaction as the change.
 */

namespace Core\AI;

use Core\Database;

class DecisionRecord
{
    public const STATUS_PROPOSED = 'proposed';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_OVERRIDDEN = 'overridden';

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /**
     * Record an AI output. Nothing changes on the case at this point.
     *
     * @param array<string, mixed> $input  the model input; only its hash is stored
     * @param array<string, mixed> $output the model output, stored as JSON
     * @return int the decision id
     */
    public function propose(
        string $caseRef,
        string $model,
        string $modelVersion,
        array $input,
        array $output,
        string $rationale,
        float $confidence
    ): int {
        if ($caseRef === '' || $model === '' || $modelVersion === '') {
            throw new \InvalidArgumentException('case reference, model and model version are required');
        }
        if ($confidence < 0.0 || $confidence > 1.0) {
            throw new \InvalidArgumentException('confidence must be between 0 and 1');
        }
        if (trim($rationale) === '') {
            throw new \InvalidArgumentException('a rationale is required');
        }

        $this->db->insert('ai_decisions', [
            'case_ref' => $caseRef,
            'model' => $model,
            'model_version' => $modelVersion,
            'input_hash' => hash('sha256', $this->canonicalJson($input)),
            'output_json' => $this->canonicalJson($output),
            'rationale' => $rationale,
            'confidence' => round($confidence, 4),
            'status' => self::STATUS_PROPOSED,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * A person accepts the AI output, or overrides it with their own output and a reason.
     *
     * @param array<string, mixed>|null $finalOutput required for an override
     */
    public function decide(
        int $decisionId,
        int $userId,
        string $action,
        ?string $reason = null,
        ?array $finalOutput = null
    ): void {
        if ($userId <= 0) {
            // AI output cannot decide itself. A decision needs an identified person.
            throw new \InvalidArgumentException('a decision must be made by an identified user');
        }
        $decision = $this->find($decisionId);
        if ($decision === null) {
            throw new \RuntimeException("AI decision {$decisionId} not found");
        }
        if ($decision['status'] !== self::STATUS_PROPOSED) {
            throw new \RuntimeException("AI decision {$decisionId} has already been decided");
        }

        if ($action === 'accept') {
            $status = self::STATUS_ACCEPTED;
            $finalJson = null;
        } elseif ($action === 'override') {
            if ($finalOutput === null || trim((string) $reason) === '') {
                throw new \InvalidArgumentException('an override needs the reviewer\'s output and a reason');
            }
            $status = self::STATUS_OVERRIDDEN;
            $finalJson = $this->canonicalJson($finalOutput);
        } else {
            throw new \InvalidArgumentException("unknown action '{$action}'");
        }

        $stmt = $this->db->query(
            'UPDATE ai_decisions
                SET status = ?, decided_by = ?, decision_reason = ?, final_output_json = ?, decided_at = ?
              WHERE id = ? AND status = ?',
            [$status, $userId, $reason, $finalJson, date('Y-m-d H:i:s'), $decisionId, self::STATUS_PROPOSED]
        );
        // zero rows means another decision landed first
        if ($stmt->rowCount() !== 1) {
            throw new \RuntimeException("AI decision {$decisionId} was decided by someone else");
        }
    }

    /**
     * Act on a decision. $applier receives the output that a person chose (the AI output when
     * accepted, the reviewer's output when overridden) and makes the change. The applied-by
     * record is written in the same transaction, so a failed change leaves no trace of having happened.
     *
     * @param callable(array<string, mixed>): void $applier
     * @throws \RuntimeException when no person has decided
     */
    public function applyToCase(int $decisionId, int $userId, callable $applier): void
    {
        if ($userId <= 0) {
            throw new \InvalidArgumentException('applying a decision needs an identified user');
        }
        $decision = $this->find($decisionId);
        if ($decision === null) {
            throw new \RuntimeException("AI decision {$decisionId} not found");
        }
        if (!$this->isHumanDecided($decision)) {
            throw new \RuntimeException("AI decision {$decisionId} has no human decision; it cannot change the case");
        }
        if ($decision['applied_at'] !== null) {
            throw new \RuntimeException("AI decision {$decisionId} has already been applied");
        }

        $output = $decision['status'] === self::STATUS_OVERRIDDEN
            ? json_decode((string) $decision['final_output_json'], true)
            : json_decode((string) $decision['output_json'], true);

        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }
        try {
            $applier(is_array($output) ? $output : []);
            $stmt = $this->db->query(
                'UPDATE ai_decisions SET applied_by = ?, applied_at = ? WHERE id = ? AND applied_at IS NULL',
                [$userId, date('Y-m-d H:i:s'), $decisionId]
            );
            if ($stmt->rowCount() !== 1) {
                throw new \RuntimeException("AI decision {$decisionId} was applied by someone else");
            }
            if ($ownsTransaction) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

    /**
     * Every decision for a case, for an audit export. Input is represented only by its hash.
     *
     * @return array<int, array<string, mixed>>
     */
    public function exportForAudit(string $caseRef): array
    {
        $rows = $this->db->select(
            'SELECT * FROM ai_decisions WHERE case_ref = ? ORDER BY id',
            [$caseRef]
        );
        return array_map(fn(array $row) => [
            'id' => (int) $row['id'],
            'case_ref' => $row['case_ref'],
            'model' => $row['model'],
            'model_version' => $row['model_version'],
            'input_sha256' => $row['input_hash'],
            'output' => json_decode((string) $row['output_json'], true),
            'confidence' => (float) $row['confidence'],
            'rationale' => $row['rationale'],
            'status' => $row['status'],
            'decided_by' => $row['decided_by'] !== null ? (int) $row['decided_by'] : null,
            'decision_reason' => $row['decision_reason'],
            'final_output' => $row['final_output_json'] !== null ? json_decode((string) $row['final_output_json'], true) : null,
            'decided_at' => $row['decided_at'],
            'applied_by' => $row['applied_by'] !== null ? (int) $row['applied_by'] : null,
            'applied_at' => $row['applied_at'],
        ], $rows);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $decisionId): ?array
    {
        return $this->db->selectOne('SELECT * FROM ai_decisions WHERE id = ?', [$decisionId]);
    }

    /**
     * @param array<string, mixed> $decision
     */
    private function isHumanDecided(array $decision): bool
    {
        return in_array($decision['status'], [self::STATUS_ACCEPTED, self::STATUS_OVERRIDDEN], true)
            && (int) ($decision['decided_by'] ?? 0) > 0;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function canonicalJson(array $data): string
    {
        $sort = function (array $value) use (&$sort): array {
            ksort($value);
            foreach ($value as $k => $v) {
                if (is_array($v)) {
                    $value[$k] = $sort($v);
                }
            }
            return $value;
        };
        return json_encode($sort($data), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
