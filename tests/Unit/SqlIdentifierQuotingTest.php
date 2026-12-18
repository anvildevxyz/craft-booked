<?php

namespace anvildev\booked\tests\Unit;

use anvildev\booked\tests\Support\TestCase;

/**
 * Raw SQL must quote camelCase columns with [[...]].
 *
 * PostgreSQL folds unquoted names to lower case, so `r.endDate` becomes
 * `r.enddate` and the query fails. MySQL does not care, and CI runs no
 * database, so this source check is the guard. The query builder quotes
 * array conditions and plain column names itself. It does not quote raw
 * strings: `new Expression(...)`, aggregates (`max`, `sum`, ...), join
 * conditions, string conditions and any string with an SQL function call.
 */
class SqlIdentifierQuotingTest extends TestCase
{
    private const RAW_SQL_PATTERNS = [
        // new Expression('...'), ->max('...'), ->sum('...'), ...
        '/(?:new\s+\\\\?(?:yii\\\\db\\\\)?Expression|->(?:max|min|sum|average|count))\(\s*([\'"])(.*?)\1/s',
        // ->leftJoin('{{%table}} t', 'a.fooId = t.id')
        '/->(?:innerJoin|leftJoin|rightJoin|join)\(\s*(?:\[[^\]]*\]|[\'"][^\'"]*[\'"])\s*,\s*([\'"])(.*?)\1/s',
        // ->where('...'), ->having('...')
        '/->(?:where|andWhere|orWhere|having|andHaving|orHaving)\(\s*([\'"])(.*?)\1/s',
        // 'r.id = sub.reservationId' anywhere, e.g. the condition of a join to a subquery
        '/([\'"])([^\'"\n]*(?:\b[a-z_]+\.[a-z]+[A-Z]\w*\s*(?:=|<>|!=|<|>)|(?:=|<>|!=|<|>)\s*[a-z_]+\.[a-z]+[A-Z]\w*)[^\'"\n]*)\1/',
        // 'COUNT(DISTINCT userEmail)' anywhere, e.g. in select()
        '/([\'"])([^\'"\n]*\b(?:COUNT|SUM|MAX|MIN|AVG|COALESCE|GREATEST|LEAST|CONCAT|IFNULL|DATE)\s*\([^\'"\n]*)\1/',
    ];

    public function testRawSqlQuotesCamelCaseColumns(): void
    {
        $offenders = [];
        $src = dirname(__DIR__, 2) . '/src';

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            foreach (self::RAW_SQL_PATTERNS as $pattern) {
                preg_match_all($pattern, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
                foreach ($matches as $match) {
                    $sql = $match[2][0];
                    // Craft 6: on Laravel's builder the first argument of
                    // where()/orWhere() is a column name, which the builder
                    // quotes itself. Only a real SQL fragment needs [[...]].
                    if (preg_match('/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?$/', $sql)) {
                        continue;
                    }
                    // Remove what is already safe: quoted names, tables, string values, params, PHP variables.
                    $bare = preg_replace(['/\[\[.*?\]\]/', '/\{\{.*?\}\}/', "/'[^']*'/", '/:[A-Za-z_]+/', '/\$[A-Za-z_]+/'], '', $sql);
                    if (preg_match('/\b[a-z]+[A-Z][A-Za-z0-9]*\b/', $bare, $word)) {
                        $line = substr_count(substr($code, 0, $match[0][1]), "\n") + 1;
                        $offenders[] = substr($file->getPathname(), strlen($src) + 1) . ":{$line} `{$word[0]}` in: {$sql}";
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($offenders)), "Quote these columns with [[...]]:\n" . implode("\n", $offenders));
    }
}
