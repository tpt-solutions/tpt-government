<?php

declare(strict_types=1);

namespace Core\Declarative;

/**
 * Loads cases for a declarative service from a CSV file.
 *
 * The first row is the header. Its column names must be the field names of the service. A required
 * field must have a column. Optional fields may be left out of the file. Unknown columns are an error,
 * so a misspelt header does not silently drop data.
 *
 * Import is all or nothing at the file level: every row is checked first (dryRun), and nothing is
 * written unless every row passes. Rows are then submitted one at a time through ServiceRuntime. If
 * the database fails part-way through the writes, the result says how many were written; those cases
 * are not rolled back, so check them and remove any duplicates before re-running.
 */
final class CsvImporter
{
    public const MAX_ROWS = 5000;
    public const MAX_BYTES = 5 * 1024 * 1024;

    private const TRUE_WORDS = ['1', 'true', 'yes', 'y'];
    private const FALSE_WORDS = ['0', 'false', 'no', 'n'];

    public function __construct(
        private readonly ServiceDefinition $definition,
        private readonly ServiceRuntime $runtime,
        private readonly int $maxRows = self::MAX_ROWS,
    ) {
    }

    /**
     * Check a CSV file without writing anything.
     *
     * @return array{
     *   rows: int,
     *   valid: int,
     *   errors: list<array{row: int, field: string, message: string}>,
     *   header_errors: list<string>,
     *   imported: int
     * }
     */
    public function dryRun(string $csv): array
    {
        $report = ['rows' => 0, 'valid' => 0, 'errors' => [], 'header_errors' => [], 'imported' => 0];

        if (strlen($csv) > self::MAX_BYTES) {
            $report['header_errors'][] = 'The file is larger than ' . (self::MAX_BYTES / 1024 / 1024) . ' MB';
            return $report;
        }

        $records = $this->parse($csv);
        if ($records === []) {
            $report['header_errors'][] = 'The file is empty';
            return $report;
        }

        $header = array_map(static fn($h) => trim((string) $h), array_shift($records));
        $fieldsByName = [];
        foreach ($this->definition->fields() as $field) {
            $fieldsByName[$field['name']] = $field;
        }

        $duplicates = array_keys(array_filter(array_count_values($header), static fn($n) => $n > 1));
        foreach ($duplicates as $name) {
            $report['header_errors'][] = "Column '{$name}' appears more than once";
        }
        foreach (array_diff($header, array_keys($fieldsByName)) as $unknown) {
            $report['header_errors'][] = "Column '{$unknown}' is not a field of this service";
        }
        foreach ($fieldsByName as $name => $field) {
            if (($field['required'] ?? false) && !in_array($name, $header, true)) {
                $report['header_errors'][] = "Required column '{$name}' is missing";
            }
        }
        if ($report['header_errors'] !== []) {
            return $report;
        }

        if (count($records) > $this->maxRows) {
            $report['header_errors'][] = "The file has more than {$this->maxRows} rows";
            return $report;
        }

        foreach ($records as $index => $record) {
            $rowNumber = $index + 1;
            $report['rows']++;
            if ($record === [null] || $record === []) {
                continue; // a blank line is not a case
            }
            $input = $this->rowToInput($header, $record, $fieldsByName);
            try {
                $this->runtime->validate($this->definition, $input);
                $report['valid']++;
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $message) {
                    $report['errors'][] = ['row' => $rowNumber, 'field' => (string) $field, 'message' => $message];
                }
            }
        }

        return $report;
    }

    /**
     * Check the file, then create a case for every row. Writes nothing if any row fails.
     *
     * @return array the dry-run report, with `imported` set to the number of cases created
     */
    public function import(string $csv, int $actorId): array
    {
        $report = $this->dryRun($csv);
        if ($report['header_errors'] !== [] || $report['errors'] !== []) {
            return $report;
        }

        $records = $this->parse($csv);
        $header = array_map(static fn($h) => trim((string) $h), array_shift($records));
        $fieldsByName = [];
        foreach ($this->definition->fields() as $field) {
            $fieldsByName[$field['name']] = $field;
        }

        foreach ($records as $index => $record) {
            if ($record === [null] || $record === []) {
                continue;
            }
            try {
                $this->runtime->submit($this->definition, $this->rowToInput($header, $record, $fieldsByName), $actorId);
                $report['imported']++;
            } catch (\Throwable $e) {
                $report['errors'][] = [
                    'row' => $index + 1,
                    'field' => '',
                    'message' => 'Could not save this row, so the import stopped: ' . $e->getMessage(),
                ];
                break;
            }
        }

        return $report;
    }

    /** @return list<array<int, string|null>> */
    private function parse(string $csv): array
    {
        // Strip a UTF-8 byte-order mark that spreadsheet programs add
        $csv = str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv;
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $csv);
        rewind($stream);
        $records = [];
        while (($row = fgetcsv($stream, 0, ',', '"', '\\')) !== false) {
            $records[] = $row;
        }
        fclose($stream);
        return $records;
    }

    /**
     * @param string[] $header
     * @param array<int, string|null> $record
     * @param array<string, array<string, mixed>> $fieldsByName
     * @return array<string, mixed>
     */
    private function rowToInput(array $header, array $record, array $fieldsByName): array
    {
        $input = [];
        foreach ($header as $column => $name) {
            $raw = $record[$column] ?? null;
            $raw = $raw === null ? null : trim($raw);
            $input[$name] = $this->typed($raw, $fieldsByName[$name]['type'] ?? 'text');
        }
        return $input;
    }

    /** Turn the text of a CSV cell into the value the runtime expects for the field type. */
    private function typed(?string $value, string $type): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($type === 'checkbox') {
            $lower = strtolower($value);
            if (in_array($lower, self::TRUE_WORDS, true)) {
                return true;
            }
            if (in_array($lower, self::FALSE_WORDS, true)) {
                return false;
            }
            return $value; // left as text so validation reports it
        }
        return $value;
    }
}
