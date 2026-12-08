<?php
/**
 * Writes a .env file from .env.example, replacing the values the setup wizard was given and
 * keeping everything else (comments, order and keys the wizard does not know about).
 */

namespace Core\Setup;

class EnvFile
{
    /**
     * @param array<string, string> $values keys to set
     */
    public static function render(string $example, array $values): string
    {
        foreach ($values as $key => $value) {
            if (!preg_match('/^[A-Z][A-Z0-9_]*$/', (string) $key)) {
                throw new \InvalidArgumentException("invalid environment key '{$key}'");
            }
            if (preg_match('/[\r\n]/', (string) $value)) {
                throw new \InvalidArgumentException("value for {$key} may not contain a line break");
            }
        }

        $seen = [];
        $lines = [];
        foreach (preg_split('/\r?\n/', $example) ?: [] as $line) {
            if (preg_match('/^([A-Z][A-Z0-9_]*)=/', $line, $m) && array_key_exists($m[1], $values)) {
                $lines[] = $m[1] . '=' . self::quote((string) $values[$m[1]]);
                $seen[$m[1]] = true;
                continue;
            }
            $lines[] = $line;
        }

        $missing = array_diff_key($values, $seen);
        if ($missing !== []) {
            $lines[] = '';
            $lines[] = '# Added by bin/tpt setup';
            foreach ($missing as $key => $value) {
                $lines[] = $key . '=' . self::quote((string) $value);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Values with spaces or other characters are wrapped in double quotes. The loader (env.php)
     * strips the quotes but does not unescape, so a value with a backslash or a double quote
     * cannot round-trip and is refused.
     */
    public static function quote(string $value): string
    {
        if (strpbrk($value, "\"\\") !== false) {
            throw new \InvalidArgumentException('values may not contain a double quote or a backslash');
        }
        if ($value !== '' && preg_match('/^[A-Za-z0-9_.@:\/+-]+$/', $value)) {
            return $value;
        }
        return '"' . $value . '"';
    }
}
