<?php
/**
 * TPT Government Platform - split a migration file into statements.
 *
 * Splits on ';' that is outside a quoted string, a quoted identifier and a
 * comment. Migration files do not use DELIMITER, so this is enough for them.
 * Comment-only fragments are dropped.
 */

/**
 * @return string[] non-empty SQL statements, without their terminating ';'
 */
function tpt_split_sql(string $sql): array
{
    $statements = [];
    $current = '';
    $length = strlen($sql);
    $quote = null;      // the quote character while inside a string or identifier
    $lineComment = false;
    $blockComment = false;

    for ($i = 0; $i < $length; $i++) {
        $ch = $sql[$i];
        $next = $i + 1 < $length ? $sql[$i + 1] : '';

        if ($lineComment) {
            if ($ch === "\n") {
                $lineComment = false;
            }
            $current .= $ch;
            continue;
        }
        if ($blockComment) {
            if ($ch === '*' && $next === '/') {
                $blockComment = false;
                $current .= '*/';
                $i++;
                continue;
            }
            $current .= $ch;
            continue;
        }
        if ($quote !== null) {
            $current .= $ch;
            if ($ch === '\\' && $quote !== '`' && $next !== '') {
                // backslash escape inside a string literal
                $current .= $next;
                $i++;
            } elseif ($ch === $quote) {
                if ($next === $quote) {
                    // doubled quote is an escaped quote
                    $current .= $next;
                    $i++;
                } else {
                    $quote = null;
                }
            }
            continue;
        }

        if ($ch === '-' && $next === '-') {
            $lineComment = true;
            $current .= '--';
            $i++;
            continue;
        }
        if ($ch === '#') {
            $lineComment = true;
            $current .= $ch;
            continue;
        }
        if ($ch === '/' && $next === '*') {
            $blockComment = true;
            $current .= '/*';
            $i++;
            continue;
        }
        if ($ch === "'" || $ch === '"' || $ch === '`') {
            $quote = $ch;
            $current .= $ch;
            continue;
        }
        if ($ch === ';') {
            if (tpt_inside_routine_body($current)) {
                // a ';' inside CREATE PROCEDURE/FUNCTION/TRIGGER/EVENT ... BEGIN ... END
                $current .= $ch;
                continue;
            }
            $statements[] = $current;
            $current = '';
            continue;
        }
        $current .= $ch;
    }
    $statements[] = $current;

    $result = [];
    foreach ($statements as $statement) {
        $trimmed = trim($statement);
        if ($trimmed === '' || tpt_is_comment_only($trimmed)) {
            continue;
        }
        $result[] = $trimmed;
    }
    return $result;
}

/**
 * True when the statement so far is a stored routine, trigger or event whose
 * body has not reached its closing END yet. A ';' in that position belongs to
 * the body. The body is closed by a ';' that follows END, which is how these
 * files are written (`END;`).
 */
function tpt_inside_routine_body(string $statementSoFar): bool
{
    $code = preg_replace('~/\*.*?\*/~s', '', $statementSoFar) ?? '';
    $code = preg_replace('~--[^\n]*|#[^\n]*~', '', $code) ?? '';
    $code = trim($code);
    if (!preg_match('/^CREATE\b.*\b(PROCEDURE|FUNCTION|TRIGGER|EVENT)\b/is', $code)) {
        return false;
    }
    // a single-statement body (CREATE EVENT ... DO CALL x();) has no BEGIN and ends at its ';'
    if (!preg_match('/\bBEGIN\b/i', $code)) {
        return false;
    }
    // the body is still open unless the text so far ends with END
    return !preg_match('/\bEND\s*$/i', $code);
}

/**
 * True when the fragment contains nothing but whitespace and comments.
 */
function tpt_is_comment_only(string $fragment): bool
{
    $stripped = preg_replace('~/\*.*?\*/~s', '', $fragment) ?? '';
    $stripped = preg_replace('~--[^\n]*|#[^\n]*~', '', $stripped) ?? '';
    return trim($stripped) === '';
}
