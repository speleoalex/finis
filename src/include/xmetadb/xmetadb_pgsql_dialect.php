<?php
namespace Xmetadb;

/**
 * SQL written for MySQL, run on PostgreSQL.
 *
 * The SQL written by hand (string restrictions of GetRecords(), queries passed to
 * dbQuery(); in FINIS the dbview lists, rules and appendquery) is written for MySQL.
 * xmetadb_pgsql_translate() rewrites it:
 * - `name` becomes "name"; a bare name of a column (or of the table) with capital
 *   letters is quoted too, so its case is kept as in MySQL;
 * - 'text' and "text" are MySQL strings (backslash escapes, '' and ""): a value
 *   escaped with addslashes() stays a value, it does not end the string;
 * - AS alias keeps its case (COUNT(*) AS C is read as $row['C']);
 * - a column that is not text compared with LIKE is compared as text (PostgreSQL has
 *   no LIKE for numbers and dates);
 * - CAST(x AS DECIMAL|SIGNED|INT...) is 0 for a value that is not a number, as in MySQL,
 *   not an error; CHAR, DATETIME and DOUBLE become TEXT, TIMESTAMP and DOUBLE PRECISION;
 * - WHERE 1 and WHERE (1) become TRUE;
 * - LIMIT a,b becomes LIMIT b OFFSET a;
 * - ORDER BY puts NULL first in ascending order and last in descending order, as MySQL.
 * Functions and the rest of the syntax are left as they are.
 *
 * @package xmetadb
 */

/**
 * @param string $sql query (or "WHERE condition") written for MySQL
 * @param array $columns column name => PostgreSQL type of the table the query reads
 * @param string $table name of that table
 * @return string|false false when the query has a NUL byte or a string that is not closed
 */
function xmetadb_pgsql_translate($sql, $columns = array(), $table = "")
{
    $tokens = xmetadb_pgsql_tokens($sql);
    if ($tokens === false)
        return false;
    return xmetadb_pgsql_emit($tokens, 0, count($tokens), $columns, $table);
}

/**
 * Splits a MySQL query into tokens: array(type, text), type sp (spaces and comments),
 * str (the value of a string), id (a `name`), word, num or op (any other character)
 *
 * @param string $sql
 * @return array|false
 */
function xmetadb_pgsql_tokens($sql)
{
    if (strpos($sql, "\0") !== false)
        return false;
    $pattern = '/\s+|--[^\n]*|\/\*.*?\*\/|\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+"|`(?:[^`]++|``)*+`|[A-Za-z_][A-Za-z0-9_$]*|[0-9]+(?:\.[0-9]+)?|./s';
    if (!preg_match_all($pattern, $sql, $m))
        return $sql === "" ? array() : false;
    $tokens = array();
    foreach ($m[0] as $text)
    {
        $c = $text[0];
        if (ctype_space($c) || substr($text, 0, 2) == "--" || substr($text, 0, 2) == "/*")
            $tokens[] = array("sp", $text);
        elseif ($c == "'" || $c == '"' || $c == "`")
        {
            // a lone quote is a string or a name that is not closed
            if (strlen($text) < 2)
                return false;
            if ($c == "`")
                $tokens[] = array("id", str_replace("``", "`", substr($text, 1, -1)));
            else
                $tokens[] = array("str", xmetadb_pgsql_unquote($text));
        }
        elseif (ctype_alpha($c) || $c == "_")
            $tokens[] = array("word", $text);
        elseif (ctype_digit($c))
            $tokens[] = array("num", $text);
        else
            $tokens[] = array("op", $text);
    }
    return $tokens;
}

/**
 * Value of a MySQL string literal
 *
 * @param string $literal with its quotes
 * @return string
 */
function xmetadb_pgsql_unquote($literal)
{
    $q = $literal[0];
    // \% and \_ keep the backslash, as in MySQL: they are escapes of a LIKE pattern
    $map = array("0" => "", "b" => "\x08", "n" => "\n", "r" => "\r", "t" => "\t", "Z" => "\x1a", "%" => "\\%", "_" => "\\_");
    return preg_replace_callback('/\\\\(.)|' . $q . $q . '/s', function ($m) use ($q, $map)
    {
        if ($m[0] === $q . $q)
            return $q;
        return isset($map[$m[1]]) ? $map[$m[1]] : $m[1];
    }, substr($literal, 1, -1));
}

/**
 * PostgreSQL string literal; E'' only when the value has a backslash, so the
 * result does not depend on standard_conforming_strings
 *
 * @param string $value
 * @return string
 */
function xmetadb_pgsql_literal($value)
{
    $value = str_replace("\0", "", (string) $value);
    if (strpos($value, "\\") === false)
        return "'" . str_replace("'", "''", $value) . "'";
    return "E'" . str_replace(array("\\", "'"), array("\\\\", "''"), $value) . "'";
}

/**
 * Quoted PostgreSQL name (case kept)
 *
 * @param string $name
 * @return string
 */
function xmetadb_pgsql_name($name)
{
    return '"' . str_replace(array("\0", '"'), array("", '""'), (string) $name) . '"';
}

/**
 * @param array $t tokens
 * @param int $i
 * @param int $to end of the range
 * @return int index of the next token that is not a space, -1 when there is none
 */
function xmetadb_pgsql_next($t, $i, $to)
{
    for ($i++; $i < $to; $i++)
    {
        if ($t[$i][0] != "sp")
            return $i;
    }
    return -1;
}

/**
 * @param array $t tokens
 * @param int $i
 * @param int $from start of the range
 * @return int index of the previous token that is not a space, -1 when there is none
 */
function xmetadb_pgsql_prev($t, $i, $from)
{
    for ($i--; $i >= $from; $i--)
    {
        if ($t[$i][0] != "sp")
            return $i;
    }
    return -1;
}

/**
 * @param array $token
 * @param array $words upper case
 * @return bool
 */
function xmetadb_pgsql_is_word($token, $words)
{
    return $token[0] == "word" && in_array(strtoupper($token[1]), $words);
}

/**
 * Writes the tokens $from..$to-1 for PostgreSQL
 *
 * @param array $t tokens
 * @param int $from
 * @param int $to
 * @param array $columns column name => type
 * @param string $table
 * @return string
 */
function xmetadb_pgsql_emit($t, $from, $to, $columns, $table)
{
    $out = "";
    $depth = 0;
    $order = false; // depth of the ORDER BY being written
    $desc = $nulls = false; // the current ORDER BY item ends with DESC / has NULLS
    $alias = -1;
    for ($i = $from; $i < $to; $i++)
    {
        list($type, $text) = $t[$i];
        if ($type == "sp")
        {
            $out .= $text;
            continue;
        }
        if ($type == "op" && $text == ")")
            $depth--;
        // end of an ORDER BY item
        if ($order !== false && ($depth < $order || ($depth == $order && (($type == "op" && ($text == "," || $text == ";")) || xmetadb_pgsql_is_word($t[$i], array("LIMIT", "OFFSET", "FETCH", "FOR", "UNION"))))))
        {
            if (!$nulls)
                $out .= $desc ? " NULLS LAST " : " NULLS FIRST ";
            $desc = $nulls = false;
            if ($depth < $order || $text != ",")
                $order = false;
        }
        if ($order !== false && $depth == $order)
        {
            $desc = xmetadb_pgsql_is_word($t[$i], array("DESC"));
            $nulls = $nulls || xmetadb_pgsql_is_word($t[$i], array("NULLS"));
        }
        $next = xmetadb_pgsql_next($t, $i, $to);
        $prev = xmetadb_pgsql_prev($t, $i, $from);
        if ($type == "op")
        {
            $out .= $text;
            if ($text == "(")
                $depth++;
            continue;
        }
        if ($type == "str")
        {
            $out .= $i == $alias ? xmetadb_pgsql_name($text) : xmetadb_pgsql_literal($text);
            continue;
        }
        if ($type == "num")
        {
            if (($text === "1" || $text === "0") && xmetadb_pgsql_is_condition($t, $i, $from, $to))
                $text = $text === "1" ? "TRUE" : "FALSE";
            $out .= $text;
            continue;
        }
        $up = strtoupper($text);
        if ($type == "word" && $up == "BY" && $prev >= 0 && xmetadb_pgsql_is_word($t[$prev], array("ORDER")))
        {
            $out .= $text;
            $order = $depth;
            $desc = $nulls = false;
            continue;
        }
        if ($type == "word" && $up == "CAST" && false !== ($cast = xmetadb_pgsql_cast($t, $i, $to, $columns, $table)))
        {
            $out .= $cast[0];
            $i = $cast[1];
            $desc = false;
            continue;
        }
        if ($type == "word" && $up == "LIMIT" && $next >= 0 && $t[$next][0] == "num")
        {
            $comma = xmetadb_pgsql_next($t, $next, $to);
            $count = $comma >= 0 ? xmetadb_pgsql_next($t, $comma, $to) : -1;
            if ($comma >= 0 && $t[$comma][1] == "," && $count >= 0 && $t[$count][0] == "num")
            {
                $out .= "LIMIT {$t[$count][1]} OFFSET {$t[$next][1]}";
                $i = $count;
                continue;
            }
        }
        if ($type == "word" && $up == "AS" && $next >= 0 && in_array($t[$next][0], array("word", "id", "str")) && !xmetadb_pgsql_is_word($t[$next], array("SELECT", "WITH", "VALUES")))
            $alias = $next;
        // names
        $call = $next >= 0 && $t[$next][1] == "(";
        $known = ($type == "id" || !$call) && $i != $alias && (isset($columns[$text]) || ($text === $table && $table !== ""));
        if ($type == "id" || $i == $alias || ($known && $text !== strtolower($text)))
            $name = xmetadb_pgsql_name($text);
        else
            $name = $text;
        // column LIKE ...: compare the text of numbers and dates
        if ($known && isset($columns[$text]) && !xmetadb_pgsql_is_text($columns[$text]) && ($prev < 0 || $t[$prev][1] != ".") && xmetadb_pgsql_before_like($t, $next, $to))
            $name = "CAST(" . xmetadb_pgsql_name($text) . " AS TEXT)";
        $out .= $name;
    }
    if ($order !== false && !$nulls)
        $out .= $desc ? " NULLS LAST" : " NULLS FIRST";
    return $out;
}

/**
 * @param string $type PostgreSQL type of a column
 * @return bool true for the types LIKE works on
 */
function xmetadb_pgsql_is_text($type)
{
    return (bool) preg_match('/^(text|character|citext|name)\b/', $type);
}

/**
 * @param array $t tokens
 * @param int $next index of the token after a name
 * @param int $to
 * @return bool the name is followed by LIKE, NOT LIKE, ILIKE or NOT ILIKE
 */
function xmetadb_pgsql_before_like($t, $next, $to)
{
    if ($next >= 0 && xmetadb_pgsql_is_word($t[$next], array("NOT")))
        $next = xmetadb_pgsql_next($t, $next, $to);
    return $next >= 0 && xmetadb_pgsql_is_word($t[$next], array("LIKE", "ILIKE"));
}

/**
 * Tells whether the number $i is a whole condition (WHERE 1, AND (0)...)
 *
 * @param array $t tokens
 * @param int $i
 * @param int $from
 * @param int $to
 * @return bool
 */
function xmetadb_pgsql_is_condition($t, $i, $from, $to)
{
    $p = xmetadb_pgsql_prev($t, $i, $from);
    while ($p >= 0 && $t[$p][0] == "op" && $t[$p][1] == "(")
        $p = xmetadb_pgsql_prev($t, $p, $from);
    if ($p < 0 || !xmetadb_pgsql_is_word($t[$p], array("WHERE", "AND", "OR", "NOT", "HAVING", "ON", "WHEN")))
        return false;
    $n = xmetadb_pgsql_next($t, $i, $to);
    return $n < 0 || ($t[$n][0] == "op" && ($t[$n][1] == ")" || $t[$n][1] == ";"))
        || xmetadb_pgsql_is_word($t[$n], array("AND", "OR", "ORDER", "GROUP", "LIMIT", "HAVING", "THEN"));
}

/**
 * CAST(expression AS type) starting at the token $i
 *
 * @param array $t tokens
 * @param int $i index of CAST
 * @param int $to
 * @param array $columns
 * @param string $table
 * @return array|false array(sql, index of the closing parenthesis), false when the
 *                     tokens are not a CAST this function understands
 */
function xmetadb_pgsql_cast($t, $i, $to, $columns, $table)
{
    $open = xmetadb_pgsql_next($t, $i, $to);
    if ($open < 0 || $t[$open][1] != "(")
        return false;
    $depth = 0;
    $as = -1;
    for ($close = $open; $close < $to; $close++)
    {
        if ($t[$close][0] == "op" && $t[$close][1] == "(")
            $depth++;
        elseif ($t[$close][0] == "op" && $t[$close][1] == ")" && --$depth == 0)
            break;
        elseif ($depth == 1 && $as < 0 && xmetadb_pgsql_is_word($t[$close], array("AS")))
            $as = $close;
    }
    if ($close >= $to || $as < 0)
        return false;
    $type = "";
    for ($k = $as + 1; $k < $close; $k++)
    {
        if ($t[$k][0] == "str" || $t[$k][0] == "id")
            return false;
        $type .= $t[$k][1];
    }
    $type = strtoupper(trim(preg_replace('/\s+/', ' ', $type)));
    if (!preg_match('/^[A-Z][A-Z ]*(\( *[0-9]+ *(, *[0-9]+ *)?\))?$/', $type))
        return false;
    if (preg_match('/^(SIGNED|UNSIGNED)( INTEGER| INT)?$/', $type))
        $type = "BIGINT";
    $map = array("DOUBLE" => "DOUBLE PRECISION", "DATETIME" => "TIMESTAMP", "CHAR" => "TEXT");
    if (isset($map[$type]))
        $type = $map[$type];
    $expr = xmetadb_pgsql_emit($t, $open + 1, $as, $columns, $table);
    if (preg_match('/^(BIGINT|INT|INTEGER|SMALLINT)$/', $type))
        $number = '[-+]?[0-9]+';
    elseif (preg_match('/^(DECIMAL|NUMERIC|DOUBLE PRECISION|FLOAT|REAL)\b/', $type))
        $number = '[-+]?[0-9]*[.]?[0-9]+';
    else
        return array("CAST($expr AS $type)", $close);
    // MySQL reads the number at the start of the text, 0 when there is none
    $text = "CAST(($expr) AS TEXT)";
    return array("CASE WHEN $text IS NULL THEN NULL ELSE COALESCE(CAST(substring($text from '^[[:space:]]*($number)') AS $type), 0) END", $close);
}
