<?php
/*
 *   $Id$
 *
 *   AbanteCart, Ideal OpenSource Ecommerce Solution
 *   http://www.AbanteCart.com
 *
 *   Copyright © 2011-2026 Belavier Commerce LLC
 *
 *   This source file is subject to Open Software License (OSL 3.0)
 *   License details are bundled with this package in the file LICENSE.txt.
 *   It is also available at this URL:
 *   <http://www.opensource.org/licenses/OSL-3.0>
 *
 *  UPGRADE NOTE:
 *    Do not edit or add to this file if you wish to upgrade AbanteCart to newer
 *    versions in the future. If you wish to customize AbanteCart for your
 *    needs, please refer to http://www.AbanteCart.com for more information.
 */
if (!defined('DIR_CORE')) {
    header('Location: static_pages/');
}

/**
 * Class ASqlDumpValidator
 *
 * Splits an uploaded SQL dump into single statements with a MySQL-compatible lexer
 * and checks every statement against a whitelist before anything is executed.
 * Accepted: dumps produced by AbanteCart (ABackup), mysqldump/mariadb-dump and phpMyAdmin
 * (data and table structure only).
 * Rejected: anything that can touch the file system (INTO OUTFILE, LOAD_FILE, DATA DIRECTORY,
 * general_log tricks), run code (UDF, PREPARE/EXECUTE, routines, triggers, events),
 * change server/global state or reach other databases.
 */
class ASqlDumpValidator
{
    const string T_WORD = 'word';
    const string T_STRING = 'string';
    const string T_IDENT = 'ident';
    const string T_USERVAR = 'uservar';
    const string T_SYSVAR = 'sysvar';
    const string T_PUNCT = 'punct';

    /** @var string current database name. Only it can be used as a qualifier of table names */
    public $dbName = '';

    /** @var array allowed statement beginnings (sequence of upper-cased words) */
    public $allowedHeads = [
        ['START', 'TRANSACTION'],
        ['BEGIN'],
        ['COMMIT'],
        ['ROLLBACK'],
        ['SET'],
        ['DROP', 'TABLE'],
        ['CREATE', 'TABLE'],
        ['TRUNCATE'],
        ['ALTER', 'TABLE'],
        ['INSERT'],
        ['REPLACE'],
        ['LOCK', 'TABLES'],
        ['LOCK', 'TABLE'],
        ['UNLOCK', 'TABLES'],
        ['DELETE'],
        ['UPDATE'],
    ];

    /** @var array words (outside literals and quoted identifiers) that are never allowed */
    public $forbiddenWords = [
        'SELECT', 'OUTFILE', 'DUMPFILE', 'INFILE', 'LOAD_FILE', 'LOAD', 'DIRECTORY',
        'PREPARE', 'EXECUTE', 'DEALLOCATE', 'CALL', 'HANDLER', 'DO',
        'SONAME', 'INSTALL', 'UNINSTALL', 'PLUGIN', 'COMPONENT',
        'TRIGGER', 'PROCEDURE', 'FUNCTION', 'EVENT', 'VIEW', 'DEFINER',
        'DATABASE', 'SCHEMA', 'USE', 'GRANT', 'REVOKE', 'USER', 'ROLE', 'PASSWORD',
        'SHUTDOWN', 'RESTART', 'KILL', 'FLUSH', 'RESET', 'PURGE', 'MASTER', 'REPLICA', 'SLAVE',
        'TABLESPACE', 'DISCARD', 'IMPORT', 'CONNECTION', 'UNION', 'SERVER',
        'SLEEP', 'BENCHMARK', 'SYS_EXEC', 'SYS_EVAL', 'GET_LOCK',
    ];

    /** @var array storage engines allowed in CREATE/ALTER TABLE */
    public $allowedEngines = ['INNODB', 'MYISAM', 'MEMORY', 'HEAP', 'ARIA'];

    /** @var array session variables allowed in SET statements (lower case) */
    public $allowedSysVars = [
        'foreign_key_checks',
        'unique_checks',
        'sql_mode',
        'time_zone',
        'autocommit',
        'sql_notes',
        'sql_quote_show_create',
        'note_verbosity',
        'character_set_client',
        'character_set_results',
        'character_set_connection',
        'collation_connection',
    ];

    /** @var array charsets allowed for the connection. Multibyte charsets like gbk/sjis/big5 are
     * forbidden on purpose: they can hide a quote character behind a backslash and desynchronize the parsing
     */
    public $allowedCharsets = ['UTF8', 'UTF8MB3', 'UTF8MB4', 'LATIN1', 'ASCII', 'BINARY', 'DEFAULT'];

    /** @var array sql modes that change lexing of literals and identifiers */
    public $forbiddenSqlModes = ['ANSI', 'ANSI_QUOTES', 'NO_BACKSLASH_ESCAPES'];

    /** @var array errors of the last call */
    public $errors = [];

    /** @var array values of user variables assigned with literals: name => token */
    protected $userVars = [];

    /**
     * @param string $dbName
     */
    public function __construct($dbName = '')
    {
        $this->dbName = (string)$dbName;
    }

    /**
     * Splits and validates sql dump.
     *
     * @param string $sql
     *
     * @return array|false - list of raw sql statements ready to run or false on any error (see $this->errors)
     */
    public function process($sql)
    {
        $this->errors = [];
        $this->userVars = [];
        $statements = $this->split((string)$sql);
        if ($this->errors) {
            return false;
        }

        $output = [];
        foreach ($statements as $i => $stmt) {
            if (!$stmt['tokens']) {
                //comments only
                continue;
            }
            $error = $this->validateStatement($stmt['tokens']);
            if ($error) {
                $this->errors[] = 'Statement #' . ($i + 1) . ': ' . $error
                    . '. SQL: ' . $this->snippet($stmt['sql']);
                //collect up to 10 errors to give the full picture
                if (count($this->errors) >= 10) {
                    break;
                }
                continue;
            }
            $output[] = $stmt['sql'];
        }

        return $this->errors ? false : $output;
    }

    /**
     * Lexer. Splits sql by semicolons outside literals and comments.
     * Content of executable comments (/*! ... *\/) is treated as code.
     *
     * @param string $sql
     *
     * @return array [['sql' => raw statement text, 'tokens' => [[type, value], ...]], ...]
     */
    public function split($sql)
    {
        $statements = [];
        $tokens = [];
        $len = strlen($sql);
        $start = 0;
        $i = 0;
        $inExecComment = false;

        while ($i < $len) {
            $c = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            // whitespaces
            if ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r" || $c === "\f" || $c === "\v") {
                $i++;
                continue;
            }

            if ($c === "\0") {
                $this->errors[] = 'NUL byte found outside of string literal at offset ' . $i;
                return [];
            }

            // single line comments
            if ($c === '#'
                || ($c === '-' && $next === '-' && ($i + 2 >= $len || ord($sql[$i + 2]) <= 32))
            ) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $len : $end + 1;
                continue;
            }

            // multi-line and executable comments
            if ($c === '/' && $next === '*') {
                if ($inExecComment) {
                    $this->errors[] = 'Nested comment inside of executable comment at offset ' . $i;
                    return [];
                }
                $isExec = false;
                $j = $i + 2;
                if ($j < $len && $sql[$j] === '!') {
                    $isExec = true;
                    $j++;
                } elseif ($j + 1 < $len && ($sql[$j] === 'M' || $sql[$j] === 'm') && $sql[$j + 1] === '!') {
                    // MariaDB-only executable comment
                    $isExec = true;
                    $j += 2;
                }
                if ($isExec) {
                    $digits = '';
                    while ($j < $len && ctype_digit($sql[$j]) && strlen($digits) < 6) {
                        $digits .= $sql[$j];
                        $j++;
                    }
                    // version 999999 is never executed by a server (mariadb-dump sandbox mode marker)
                    if ($digits !== '999999') {
                        $inExecComment = true;
                        $i = $j;
                        continue;
                    }
                }
                $end = strpos($sql, '*/', $i + 2);
                if ($end === false) {
                    $this->errors[] = 'Unterminated comment at offset ' . $i;
                    return [];
                }
                $i = $end + 2;
                continue;
            }

            if ($c === '*' && $next === '/' && $inExecComment) {
                $inExecComment = false;
                $i += 2;
                continue;
            }

            // string literals
            if ($c === "'" || $c === '"') {
                $j = $i + 1;
                $value = '';
                $closed = false;
                while ($j < $len) {
                    $ch = $sql[$j];
                    if ($ch === '\\') {
                        $value .= $j + 1 < $len ? $sql[$j + 1] : '';
                        $j += 2;
                        continue;
                    }
                    if ($ch === $c) {
                        if ($j + 1 < $len && $sql[$j + 1] === $c) {
                            $value .= $c;
                            $j += 2;
                            continue;
                        }
                        $closed = true;
                        $j++;
                        break;
                    }
                    $value .= $ch;
                    $j++;
                }
                if (!$closed) {
                    $this->errors[] = 'Unterminated string literal at offset ' . $i;
                    return [];
                }
                $tokens[] = [self::T_STRING, $value];
                $i = $j;
                continue;
            }

            // quoted identifiers
            if ($c === '`') {
                $j = $i + 1;
                $value = '';
                $closed = false;
                while ($j < $len) {
                    if ($sql[$j] === '`') {
                        if ($j + 1 < $len && $sql[$j + 1] === '`') {
                            $value .= '`';
                            $j += 2;
                            continue;
                        }
                        $closed = true;
                        $j++;
                        break;
                    }
                    $value .= $sql[$j];
                    $j++;
                }
                if (!$closed) {
                    $this->errors[] = 'Unterminated quoted identifier at offset ' . $i;
                    return [];
                }
                $tokens[] = [self::T_IDENT, $value];
                $i = $j;
                continue;
            }

            // variables
            if ($c === '@') {
                if ($next === '@') {
                    $j = $i + 2;
                    $name = '';
                    while ($j < $len && $this->isWordChar($sql[$j], true)) {
                        $name .= $sql[$j];
                        $j++;
                    }
                    if ($name === '') {
                        $this->errors[] = 'Unsupported system variable syntax at offset ' . $i;
                        return [];
                    }
                    $tokens[] = [self::T_SYSVAR, strtolower($name)];
                    $i = $j;
                    continue;
                }
                $j = $i + 1;
                $name = '';
                while ($j < $len && $this->isWordChar($sql[$j], true)) {
                    $name .= $sql[$j];
                    $j++;
                }
                if ($name === '') {
                    $this->errors[] = 'Unsupported user variable syntax at offset ' . $i;
                    return [];
                }
                $tokens[] = [self::T_USERVAR, strtolower($name)];
                $i = $j;
                continue;
            }

            // words: keywords, unquoted identifiers, numbers
            if ($this->isWordChar($c)) {
                $j = $i;
                while ($j < $len && $this->isWordChar($sql[$j])) {
                    $j++;
                }
                $tokens[] = [self::T_WORD, strtoupper(substr($sql, $i, $j - $i))];
                $i = $j;
                continue;
            }

            // statement delimiter
            if ($c === ';') {
                if ($inExecComment) {
                    $this->errors[] = 'Statement delimiter inside of executable comment at offset ' . $i;
                    return [];
                }
                $statements[] = [
                    'sql'    => trim(substr($sql, $start, $i - $start)),
                    'tokens' => $tokens,
                ];
                $tokens = [];
                $i++;
                $start = $i;
                continue;
            }

            if ($c === '\\') {
                //client-side commands like \! or \. are not allowed
                $this->errors[] = 'Unexpected backslash outside of string literal at offset ' . $i;
                return [];
            }

            $tokens[] = [self::T_PUNCT, $c];
            $i++;
        }

        if ($inExecComment) {
            $this->errors[] = 'Unterminated executable comment';
            return [];
        }

        $tail = trim(substr($sql, $start));
        if ($tail !== '' || $tokens) {
            $statements[] = [
                'sql'    => $tail,
                'tokens' => $tokens,
            ];
        }
        return $statements;
    }

    /**
     * @param array $tokens
     *
     * @return string - error text or empty string if statement is allowed
     */
    public function validateStatement(array $tokens)
    {
        $head = $this->getHead($tokens);
        if (!$head) {
            $first = $tokens[0];
            return 'Statement type "' . $first[1] . '" is not allowed';
        }

        $count = count($tokens);
        foreach ($tokens as $k => $t) {
            if ($t[0] == self::T_WORD) {
                if ($t[1] == 'DELIMITER') {
                    return 'DELIMITER command is not supported';
                }
                if (in_array($t[1], $this->forbiddenWords)) {
                    return 'Forbidden keyword "' . $t[1] . '"';
                }
                // storage engine
                if ($t[1] == 'ENGINE') {
                    $v = $tokens[$k + 1] ?? null;
                    if ($v && $v[0] == self::T_PUNCT && $v[1] == '=') {
                        $v = $tokens[$k + 2] ?? null;
                    }
                    if (!$v || !in_array($v[0], [self::T_WORD, self::T_STRING, self::T_IDENT])
                        || !in_array(strtoupper($v[1]), $this->allowedEngines)
                    ) {
                        return 'Storage engine "' . ($v[1] ?? '') . '" is not allowed';
                    }
                }
            }
            // system variables are allowed in SET statements only
            if ($t[0] == self::T_SYSVAR && $head[0] != 'SET') {
                return 'System variable @@' . $t[1] . ' is not allowed here';
            }
            // qualified names: db.table
            if ($t[0] == self::T_PUNCT && $t[1] == '.' && $k > 0 && $k + 1 < $count) {
                $left = $tokens[$k - 1];
                $right = $tokens[$k + 1];
                if (in_array($left[0], [self::T_WORD, self::T_IDENT])
                    && in_array($right[0], [self::T_WORD, self::T_IDENT])
                ) {
                    //decimal number
                    if ($left[0] == self::T_WORD && ctype_digit($left[1])
                        && $right[0] == self::T_WORD && ctype_digit($right[1][0])
                    ) {
                        continue;
                    }
                    if (strcasecmp($left[1], $this->dbName) !== 0) {
                        return 'Reference to another database or qualified name "'
                            . $left[1] . '.' . $right[1] . '" is not allowed';
                    }
                }
            }
        }

        if ($head[0] == 'SET') {
            return $this->validateSet(array_slice($tokens, 1));
        }
        return '';
    }

    /**
     * @param array $tokens
     *
     * @return array|false
     */
    protected function getHead(array $tokens)
    {
        foreach ($this->allowedHeads as $head) {
            $match = true;
            foreach ($head as $n => $word) {
                if (!isset($tokens[$n]) || $tokens[$n][0] != self::T_WORD || $tokens[$n][1] != $word) {
                    $match = false;
                    break;
                }
            }
            if ($match) {
                return $head;
            }
        }
        return false;
    }

    /**
     * Validates list of assignments of SET statement
     *
     * @param array $tokens - tokens after SET keyword
     *
     * @return string
     */
    protected function validateSet(array $tokens)
    {
        $parts = [];
        $current = [];
        foreach ($tokens as $t) {
            if ($t[0] == self::T_PUNCT && $t[1] == ',') {
                $parts[] = $current;
                $current = [];
                continue;
            }
            $current[] = $t;
        }
        $parts[] = $current;

        foreach ($parts as $part) {
            if (!$part) {
                return 'Empty assignment in SET statement';
            }
            $t = $part[0];
            //scope
            if ($t[0] == self::T_WORD) {
                if (in_array($t[1], ['GLOBAL', 'PERSIST', 'PERSIST_ONLY'])) {
                    return 'Changing of global server variables is not allowed';
                }
                if (in_array($t[1], ['SESSION', 'LOCAL'])) {
                    array_shift($part);
                    $t = $part[0] ?? null;
                    if (!$t) {
                        return 'Wrong SET statement';
                    }
                }
            }

            // SET NAMES charset [COLLATE collation]
            if ($t[0] == self::T_WORD && $t[1] == 'NAMES') {
                $v = $part[1] ?? null;
                if (!$this->isAllowedCharset($v)) {
                    return 'Charset "' . ($v[1] ?? '') . '" is not allowed';
                }
                $rest = array_slice($part, 2);
                if ($rest && !(count($rest) == 2 && $rest[0][0] == self::T_WORD && $rest[0][1] == 'COLLATE')) {
                    return 'Wrong SET NAMES statement';
                }
                if ($rest && !$this->isAllowedCollation($rest[1])) {
                    return 'Collation "' . $rest[1][1] . '" is not allowed';
                }
                continue;
            }
            // SET CHARACTER SET charset | SET CHARSET charset
            if ($t[0] == self::T_WORD && in_array($t[1], ['CHARACTER', 'CHARSET'])) {
                $v = $t[1] == 'CHARSET' ? ($part[1] ?? null) : ($part[2] ?? null);
                if ($t[1] == 'CHARACTER' && (($part[1][1] ?? '') != 'SET')) {
                    return 'Wrong SET CHARACTER SET statement';
                }
                if (count($part) != ($t[1] == 'CHARSET' ? 2 : 3) || !$this->isAllowedCharset($v)) {
                    return 'Charset "' . ($v[1] ?? '') . '" is not allowed';
                }
                continue;
            }

            // var = value
            if (count($part) < 3) {
                return 'Wrong SET statement';
            }
            $op = $part[1];
            $valueTokens = array_slice($part, 2);
            if ($op[0] == self::T_PUNCT && $op[1] == ':' && ($part[2][1] ?? '') == '=') {
                $valueTokens = array_slice($part, 3);
            } elseif (!($op[0] == self::T_PUNCT && $op[1] == '=')) {
                return 'Wrong SET statement';
            }
            // allow one sign before number: SET @a = -1
            if (count($valueTokens) == 2
                && $valueTokens[0][0] == self::T_PUNCT
                && in_array($valueTokens[0][1], ['-', '+'])
                && $valueTokens[1][0] == self::T_WORD
                && is_numeric($valueTokens[1][1])
            ) {
                $valueTokens = [$valueTokens[1]];
            }
            if (count($valueTokens) != 1) {
                return 'Only plain values are allowed in SET statement';
            }
            $value = $valueTokens[0];
            if (!in_array($value[0], [self::T_WORD, self::T_STRING, self::T_USERVAR, self::T_SYSVAR])) {
                return 'Wrong value in SET statement';
            }
            if ($value[0] == self::T_SYSVAR) {
                $name = $this->sysVarName($value[1]);
                if ($name === false || !in_array($name, $this->allowedSysVars)) {
                    return 'Reading of system variable @@' . $value[1] . ' is not allowed';
                }
            }

            if ($t[0] == self::T_USERVAR) {
                // remember literal value to check it when variable will be assigned to a system variable
                $this->userVars[$t[1]] = $value[0] == self::T_USERVAR
                    ? ($this->userVars[$value[1]] ?? null)
                    : ($value[0] == self::T_SYSVAR ? null : $value);
                continue;
            }

            if ($t[0] == self::T_SYSVAR) {
                $name = $this->sysVarName($t[1]);
            } elseif ($t[0] == self::T_WORD) {
                $name = strtolower($t[1]);
            } else {
                return 'Wrong variable name in SET statement';
            }
            if ($name === false) {
                return 'Changing of global server variables is not allowed';
            }
            if (!in_array($name, $this->allowedSysVars)) {
                return 'Changing of variable "' . $name . '" is not allowed';
            }

            //resolve user variable to its literal value
            if ($value[0] == self::T_USERVAR) {
                $value = $this->userVars[$value[1]] ?? null;
                if (!$value) {
                    //unassigned or copied from a system variable
                    continue;
                }
            }
            if ($value[0] == self::T_SYSVAR) {
                continue;
            }

            if (in_array($name, ['character_set_client', 'character_set_connection', 'character_set_results'])
                && !$this->isAllowedCharset($value)
            ) {
                return 'Charset "' . $value[1] . '" is not allowed';
            }
            if ($name == 'collation_connection' && !$this->isAllowedCollation($value)) {
                return 'Collation "' . $value[1] . '" is not allowed';
            }
            if ($name == 'sql_mode') {
                //numeric bitmask can enable any mode
                if ($value[0] == self::T_WORD && !in_array($value[1], ['DEFAULT', '0'])) {
                    return 'SQL mode must be a string literal';
                }
                $modes = array_map('trim', explode(',', strtoupper((string)$value[1])));
                $bad = array_intersect($modes, $this->forbiddenSqlModes);
                if ($bad) {
                    return 'SQL mode "' . implode(',', $bad) . '" is not allowed';
                }
            }
        }
        return '';
    }

    /**
     * @param string $name - name of system variable without @@
     *
     * @return string|false - false for global scope
     */
    protected function sysVarName($name)
    {
        $name = strtolower($name);
        if (preg_match('/^(global|persist|persist_only)\./', $name)) {
            return false;
        }
        return preg_replace('/^(session|local)\./', '', $name);
    }

    /**
     * @param array|null $token
     *
     * @return bool
     */
    protected function isAllowedCharset($token)
    {
        if (!$token || !in_array($token[0], [self::T_WORD, self::T_STRING, self::T_IDENT])) {
            return false;
        }
        return in_array(strtoupper($token[1]), $this->allowedCharsets);
    }

    /**
     * @param array|null $token
     *
     * @return bool
     */
    protected function isAllowedCollation($token)
    {
        if (!$token || !in_array($token[0], [self::T_WORD, self::T_STRING, self::T_IDENT])) {
            return false;
        }
        $value = strtoupper($token[1]);
        if ($value == 'DEFAULT' || $value == 'BINARY') {
            return true;
        }
        foreach ($this->allowedCharsets as $charset) {
            if (str_starts_with($value, $charset . '_')) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string $c
     * @param bool $forVariable
     *
     * @return bool
     */
    protected function isWordChar($c, $forVariable = false)
    {
        if (ctype_alnum($c) || $c === '_' || $c === '$' || ord($c) >= 0x80) {
            return true;
        }
        // @@session.var_name, @a.b
        return $forVariable && $c === '.';
    }

    /**
     * @param string $sql
     *
     * @return string
     */
    protected function snippet($sql)
    {
        $sql = preg_replace('/\s+/', ' ', $sql);
        return mb_strlen($sql) > 150 ? mb_substr($sql, 0, 150) . '...' : $sql;
    }
}
