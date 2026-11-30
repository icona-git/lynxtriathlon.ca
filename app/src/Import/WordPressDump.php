<?php

namespace App\Import;

use RuntimeException;

/**
 * Reads rows out of a mysqldump file (WP Engine's `wp-content/mysql.sql`) without a database server.
 *
 * Only the tables asked for are parsed, and only the columns asked for are kept, so the importer never holds
 * what it has no use for (password hashes in wp_users, plugin secrets in wp_options). The dump must be the
 * format mysqldump writes: one `CREATE TABLE` per table with one backquoted column per line, and
 * `INSERT INTO `table` VALUES (...),(...);` lines without column lists. Values are strings or NULL; numbers
 * come back as strings too.
 */
final class WordPressDump
{
    /** mysqldump's backslash escapes. */
    private const ESCAPES = ['0' => "\0", "'" => "'", '"' => '"', 'b' => "\x08", 'n' => "\n", 'r' => "\r",
        't' => "\t", 'Z' => "\x1a", '\\' => '\\'];

    /**
     * @param array<string, list<string>|null> $tables table name => the columns to keep (null keeps them all)
     * @param array<string, callable(array<string, ?string>): bool> $filters table name => keep this row? Rows a
     *     filter refuses are dropped before their columns are kept or stored.
     * @return array<string, list<array<string, ?string>>> table name => rows
     */
    public static function read(string $path, array $tables, array $filters = []): array
    {
        $handle = @fopen($path, 'r');
        if (!$handle) {
            throw new RuntimeException("cannot read the dump at {$path}");
        }
        $columns = [];
        $rows = array_fill_keys(array_keys($tables), []);
        $current = null;
        try {
            while (($line = fgets($handle)) !== false) {
                if (preg_match('/^CREATE TABLE `([^`]+)`/', $line, $m)) {
                    $current = $m[1];
                    $columns[$current] = [];
                    continue;
                }
                if ($current !== null) {
                    if (preg_match('/^\s+`([^`]+)`/', $line, $m)) {
                        $columns[$current][] = $m[1];
                        continue;
                    }
                    if (str_starts_with($line, ')')) {
                        $current = null;
                    }
                    continue;
                }
                if (!preg_match('/^INSERT INTO `([^`]+)` VALUES /', $line, $m) || !array_key_exists($m[1], $tables)) {
                    continue;
                }
                $table = $m[1];
                if (empty($columns[$table])) {
                    throw new RuntimeException("rows for {$table} come before its CREATE TABLE");
                }
                $keep = $tables[$table] === null ? null : array_flip($tables[$table]);
                foreach (self::parseValues($line, strlen($m[0])) as $values) {
                    if (count($values) !== count($columns[$table])) {
                        throw new RuntimeException("a {$table} row has " . count($values) . ' values for '
                            . count($columns[$table]) . ' columns');
                    }
                    $row = array_combine($columns[$table], $values);
                    if (isset($filters[$table]) && !$filters[$table]($row)) {
                        continue;
                    }
                    $rows[$table][] = $keep === null ? $row : array_intersect_key($row, $keep);
                }
            }
        } finally {
            fclose($handle);
        }
        foreach (array_keys($tables) as $table) {
            if (!isset($columns[$table])) {
                throw new RuntimeException("the dump has no table {$table}");
            }
        }
        return $rows;
    }

    /**
     * The tuples of one INSERT line, from offset $i (just after "VALUES ").
     *
     * @return list<list<?string>>
     */
    public static function parseValues(string $sql, int $i = 0): array
    {
        $tuples = [];
        $n = strlen($sql);
        while ($i < $n) {
            $i += strspn($sql, " ,\r\n", $i);
            if ($i >= $n || $sql[$i] === ';') {
                break;
            }
            if ($sql[$i] !== '(') {
                throw new RuntimeException('unexpected "' . substr($sql, $i, 20) . '" in the dump');
            }
            $i++;
            $tuple = [];
            while (true) {
                if ($sql[$i] === "'") {
                    $i++;
                    $value = '';
                    while (true) {
                        $run = strcspn($sql, "\\'", $i);
                        $value .= substr($sql, $i, $run);
                        $i += $run;
                        if ($i >= $n) {
                            throw new RuntimeException('a string in the dump never ends');
                        }
                        if ($sql[$i] === '\\') {
                            $next = $sql[$i + 1];
                            $value .= self::ESCAPES[$next] ?? $next;
                            $i += 2;
                        } elseif (($sql[$i + 1] ?? '') === "'") {
                            $value .= "'";
                            $i += 2;
                        } else {
                            $i++;
                            break;
                        }
                    }
                    $tuple[] = $value;
                } else {
                    $run = strcspn($sql, ',)', $i);
                    $token = trim(substr($sql, $i, $run));
                    $tuple[] = $token === 'NULL' ? null : $token;
                    $i += $run;
                }
                if ($sql[$i] === ',') {
                    $i++;
                    continue;
                }
                if ($sql[$i] !== ')') {
                    throw new RuntimeException('unexpected "' . substr($sql, $i, 20) . '" in the dump');
                }
                $i++;
                break;
            }
            $tuples[] = $tuple;
        }
        return $tuples;
    }
}
