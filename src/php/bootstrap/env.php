<?php
/**
 * TPT Government Platform - environment loading shared by the web entry point,
 * the migration runner and bin/tpt.
 */

if (!function_exists('tpt_load_env')) {
    /**
     * Load KEY=VALUE pairs from a .env file into the process environment.
     * Variables that are already set (e.g. by Docker or Kubernetes) are never
     * overwritten, so the platform's environment always wins.
     */
    function tpt_load_env(string $file): void
    {
        if (!is_file($file) || !is_readable($file)) {
            return;
        }

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
                continue;
            }

            [$key, $value] = array_map('trim', explode('=', $line, 2));
            $value = trim($value, "\"'");

            if (getenv($key) === false) {
                putenv("$key=$value");
                $_ENV[$key] = $value;
            }
        }
    }
}
