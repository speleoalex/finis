<?php
namespace Xmetadb;

include_once __DIR__ . "/xmetadb_pgsql_dialect.php";

/**
 * PostgreSQL driver for xmetadb (PHP extension pdo_pgsql, PostgreSQL 10 or later).
 *
 * Descriptor of the table:
 *   <driver>pgsql</driver>
 *   <host>localhost</host> <port>5432</port> <database>fndatabase</database>
 *   <user>user</user> <password>password</password> <sqltable>name</sqltable>
 * The parameters xmetadb_pgsqlhost, xmetadb_pgsqldatabase, xmetadb_pgsqlusername,
 * xmetadb_pgsqlpassword and xmetadb_pgsqlport replace the connection of the descriptor
 * when the first three are set, as in the mysql driver: a site moved to another server
 * changes only its configuration. An empty host is the local socket of libpq.
 *
 * The table is in the current schema of the user (search_path). The values are sent as
 * parameters of prepared statements; the SQL that FINIS writes for MySQL (string
 * restrictions, dbQuery()) goes through xmetadb_pgsql_translate().
 *
 * @package xmetadb
 */
class XMETATable_pgsql extends \stdClass
{

    var $xmltable;
    var $tablename;
    var $databasename;
    var $fields;
    var $path;
    var $primarykey;
    var $xmldescriptor;
    var $numrecords;
    var $params;
    /** @var \PDO|false */
    var $conn = false;
    /** @var string name of the SQL table (dbview writes it in its queries) */
    var $sqltable;
    /** @var array column => array('type' => PostgreSQL type, 'nullable' => bool, 'sequence' => name or "") */
    var $columns = array();
    var $maxautoincrement = array();

    function __construct(&$xmltable, $params = false)
    {
        $this->params = is_array($params) ? $params : array();
        $this->xmltable = &$xmltable;
        $this->tablename = &$xmltable->tablename;
        $this->databasename = &$xmltable->databasename;
        $this->fields = &$xmltable->fields;
        $this->path = &$xmltable->path;
        $this->primarykey = &$xmltable->primarykey;
        $this->xmldescriptor = &$xmltable->xmldescriptor;
        $this->numrecords = &$xmltable->numrecords;
        $settings = $this->Settings();
        $this->sqltable = $settings['sqltable'];
        $this->conn = xmetadb_pgsql_connect($settings);
        if ($this->conn)
            $this->SyncTable();
    }

    /**
     * Connection settings of the table
     *
     * @return array host, port, database, user, password, timezone, sqltable
     */
    function Settings()
    {
        $xml = $this->xmldescriptor;
        $p = $this->params;
        $s = array();
        foreach (array("host", "port", "database", "user", "password") as $k)
            $s[$k] = get_xml_single_element($k, $xml);
        if (!empty($p['xmetadb_pgsqlhost']) && !empty($p['xmetadb_pgsqldatabase']) && !empty($p['xmetadb_pgsqlusername']))
        {
            $s['host'] = $p['xmetadb_pgsqlhost'];
            $s['database'] = $p['xmetadb_pgsqldatabase'];
            $s['user'] = $p['xmetadb_pgsqlusername'];
            $s['password'] = isset($p['xmetadb_pgsqlpassword']) ? $p['xmetadb_pgsqlpassword'] : "";
            $s['port'] = isset($p['xmetadb_pgsqlport']) ? $p['xmetadb_pgsqlport'] : "";
        }
        if ($s['database'] == "")
            $s['database'] = $this->databasename;
        $s['timezone'] = isset($p['xmetadb_timezone']) ? $p['xmetadb_timezone'] : "";
        $s['sqltable'] = !empty($p['sqltable']) ? $p['sqltable'] : get_xml_single_element("sqltable", $xml);
        if ($s['sqltable'] == "")
            $s['sqltable'] = $this->tablename;
        return $s;
    }

    /**
     * Reads the columns of the table, creates it (copying the records of its xmlphp
     * data folder) when it does not exist and adds the fields missing from it.
     * Existing columns are never changed. Read once per request and table.
     */
    function SyncTable()
    {
        static $cache = array();
        $key = spl_object_hash($this->conn) . "\n" . $this->sqltable;
        if (!isset($cache[$key]))
            $cache[$key] = $this->ReadColumns();
        if ($cache[$key] === false)
            return;
        if ($cache[$key]['kind'] == "")
        {
            // a failed CREATE may be a table that another request has just created
            $created = $this->CreateTable();
            $cache[$key] = $this->ReadColumns();
            if ($cache[$key] === false || $cache[$key]['kind'] == "")
                return;
            $this->columns = $cache[$key]['columns'];
            $records = $created ? xmetadb_readDatabase("{$this->path}/{$this->databasename}/{$this->tablename}", $this->tablename, false, false) : false;
            foreach (is_array($records) ? $records : array() as $record)
                $this->InsertRecord($record);
        }
        // a view (or another relation that is not a table) is used as it is
        if (in_array($cache[$key]['kind'], array("r", "p")))
        {
            $added = false;
            foreach ($this->fields as $name => $field)
            {
                if (!isset($cache[$key]['columns'][$name]) && $field->type != "innertable")
                {
                    if (!$this->Run("ALTER TABLE " . xmetadb_pgsql_name($this->sqltable) . " ADD COLUMN " . $this->ColumnDefinition(get_object_vars($field))))
                        return;
                    $added = true;
                }
            }
            if ($added)
                $cache[$key] = $this->ReadColumns();
        }
        if (is_array($cache[$key]))
            $this->columns = $cache[$key]['columns'];
    }

    /**
     * @return array|false array('kind' => relkind of the table, "" when it does not exist,
     *                     'columns' => see $columns), false when the query fails
     */
    function ReadColumns()
    {
        $table = xmetadb_pgsql_name($this->sqltable);
        $rows = $this->Run("SELECT a.attname AS name, format_type(a.atttypid, a.atttypmod) AS type, CAST(NOT a.attnotnull AS INTEGER) AS nullable,"
            . " pg_get_serial_sequence(?, a.attname) AS sequence, c.relkind AS kind"
            . " FROM pg_class c LEFT JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped"
            . " WHERE c.oid = to_regclass(?) ORDER BY a.attnum", array($table, $table));
        if ($rows === false)
            return false;
        $ret = array('kind' => "", 'columns' => array());
        foreach ($rows as $row)
        {
            $ret['kind'] = $row['kind'];
            if ($row['name'] !== "")
                $ret['columns'][$row['name']] = array('type' => $row['type'], 'nullable' => $row['nullable'] == 1, 'sequence' => $row['sequence']);
        }
        return $ret;
    }

    /**
     * @return bool
     */
    function CreateTable()
    {
        $columns = array();
        $pk = array();
        foreach ($this->fields as $field)
        {
            $field = get_object_vars($field);
            if (isset($field['type']) && $field['type'] == "innertable")
                continue;
            $columns[] = $this->ColumnDefinition($field);
            if (isset($field['primarykey']) && $field['primarykey'] == "1")
                $pk[] = xmetadb_pgsql_name($field['name']);
        }
        if ($pk)
            $columns[] = "PRIMARY KEY (" . implode(", ", $pk) . ")";
        return $this->Run("CREATE TABLE " . xmetadb_pgsql_name($this->sqltable) . " (" . implode(", ", $columns) . ")") !== false;
    }

    /**
     * Column of a field, with the NULL rules of the mysql driver: numbers, dates and
     * TEXT are NULL, strings NOT NULL DEFAULT ''. An integer autoincrement field is an
     * identity column.
     *
     * @param array $field
     * @return string
     */
    function ColumnDefinition($field)
    {
        $coltype = xmetadb_sql_column_type($field);
        $sql = xmetadb_pgsql_name($field['name']) . " " . xmetadb_pgsql_type($coltype['sql']);
        if (isset($field['extra']) && $field['extra'] == "autoincrement" && $coltype['integer'])
            return "$sql GENERATED BY DEFAULT AS IDENTITY";
        return $sql . ($coltype['nullable'] ? " NULL" : " NOT NULL DEFAULT ''");
    }

    /**
     * Runs a query
     *
     * @param string $sql PostgreSQL
     * @param array $params values of the ? of the query
     * @return array|bool rows (NULL is ""), true for a statement without result, false on error
     */
    function Run($sql, $params = array())
    {
        if (!$this->conn)
            return false;
        try
        {
            if ($params)
            {
                $st = $this->conn->prepare($sql);
                $st->execute(array_values($params));
            }
            else
            {
                $st = $this->conn->query($sql);
            }
            if ($st->columnCount() == 0)
                return true;
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $i => $row)
                $rows[$i] = $this->fix_null($row);
            return $rows;
        } catch (\PDOException $e)
        {
            trigger_error("xmetadb PostgreSQL ({$this->sqltable}): " . $e->getMessage(), E_USER_WARNING);
            return false;
        }
    }

    /**
     * Runs a query written for MySQL (see xmetadb_pgsql_translate()), as dbview does
     *
     * @param string $query
     * @return array|bool
     */
    function dbQuery($query)
    {
        $sql = xmetadb_pgsql_translate($query, $this->ColumnTypes(), $this->sqltable);
        if ($sql === false)
        {
            trigger_error("xmetadb PostgreSQL ({$this->sqltable}): query not valid", E_USER_WARNING);
            return false;
        }
        return $this->Run($sql);
    }

    /**
     * @return array column => PostgreSQL type
     */
    function ColumnTypes()
    {
        $ret = array();
        foreach ($this->columns as $name => $column)
            $ret[$name] = $column['type'];
        return $ret;
    }

    /**
     * convert NULL in ""
     * @param array $res
     * @return array
     */
    function fix_null($res)
    {
        foreach ($res as $k => $v)
        {
            if ($v === null)
                $res[$k] = "";
        }
        return $res;
    }

    /**
     * @param string $field
     * @return bool
     */
    function IsText($field)
    {
        return isset($this->columns[$field]) && xmetadb_pgsql_is_text($this->columns[$field]['type']);
    }

    /**
     * WHERE of a restriction: array field => LIKE pattern (as the other SQL drivers), or a
     * condition written for MySQL
     *
     * @param array|string|false $restr
     * @return array|false array(sql, parameters), false when the condition is not valid
     */
    function Where($restr)
    {
        if (is_array($restr) && count($restr) > 0)
        {
            $parts = array();
            foreach ($restr as $field => $value)
            {
                $name = xmetadb_pgsql_name($field);
                $parts[] = ($this->IsText($field) ? $name : "CAST($name AS TEXT)") . " LIKE ?";
            }
            return array(" WHERE " . implode(" AND ", $parts), array_map('strval', array_values($restr)));
        }
        if (is_string($restr) && trim($restr) !== "")
        {
            $sql = xmetadb_pgsql_translate("WHERE $restr", $this->ColumnTypes(), $this->sqltable);
            if ($sql === false)
            {
                trigger_error("xmetadb PostgreSQL ({$this->sqltable}): condition not valid", E_USER_WARNING);
                return false;
            }
            return array(" $sql", array());
        }
        return array("", array());
    }

    /**
     * WHERE that matches exactly the record with this primary key (= is exact in
     * PostgreSQL, also for the case of the letters)
     *
     * @param string|array $pvalue array field => value for a primary key of more fields
     * @return array|false array(sql, parameters), false when no record can have this key
     */
    function PkWhere($pvalue)
    {
        $pk = $this->primarykey;
        if (!is_array($pk))
        {
            if ($pk == "" || is_array($pvalue))
                return false;
            $pvalue = array($pk => $pvalue);
            $pk = array($pk);
        }
        if (!is_array($pvalue))
            return false;
        $parts = array();
        $params = array();
        foreach ($pk as $field)
        {
            if (!isset($pvalue[$field]))
                return false;
            $value = (string) $pvalue[$field];
            if (isset($this->columns[$field]) && preg_match('/^(smallint|integer|bigint)$/', $this->columns[$field]['type']) && !preg_match('/^-?[0-9]{1,18}$/', $value))
                return false;
            $parts[] = xmetadb_pgsql_name($field) . " = ?";
            $params[] = $value;
        }
        return array(" WHERE " . implode(" AND ", $parts), $params);
    }

    /**
     * Placeholder of a value written in a column. An empty value is NULL in a nullable
     * column (as in the mysql driver) and the default of a NOT NULL column that is not
     * text; the zero date of MySQL is an empty date.
     *
     * @param string $field
     * @param mixed $value
     * @param array $params the value is added here
     * @return string
     */
    function Value($field, $value, &$params)
    {
        $value = $value === null ? "" : (string) $value;
        $type = $this->columns[$field]['type'];
        if (preg_match('/^(date|timestamp)/', $type) && preg_match('/^0000-00-00/', $value))
            $value = "";
        if ($value === "" && $this->columns[$field]['nullable'])
            return "NULL";
        if ($value === "" && !xmetadb_pgsql_is_text($type))
            return "DEFAULT";
        $params[] = $value;
        return "?";
    }

    /**
     * get records in table
     *
     * @param array|string|false $restr
     * @param int|false $min offset, from 0
     * @param int|false $length
     * @param string|false $order "field1,field2:DESC"
     * @param bool $reverse descending order of a single field
     * @param array|string|false $fields array or "field1|field2"
     * @return array|false
     */
    function GetRecords($restr = false, $min = false, $length = false, $order = false, $reverse = false, $fields = false)
    {
        $where = $this->Where($restr);
        if ($where === false)
            return false;
        $select = array();
        if ($fields)
        {
            foreach (is_array($fields) ? $fields : preg_split('/[|,]/', $fields) as $field)
            {
                if (trim($field) !== "")
                    $select[] = xmetadb_pgsql_name(trim($field));
            }
        }
        $sql = "SELECT " . ($select ? implode(", ", $select) : "*") . " FROM " . xmetadb_pgsql_name($this->sqltable) . $where[0] . $this->OrderBy($order, $reverse);
        if ($length !== false)
            $sql .= " LIMIT " . max(0, intval($length));
        if ($min !== false)
            $sql .= " OFFSET " . max(0, intval($min));
        return $this->Run($sql, $where[1]);
    }

    /**
     * ORDER BY with the fields of the descriptor only, NULL first in ascending order as in
     * MySQL
     *
     * @param string|false $order
     * @param bool $reverse
     * @return string
     */
    function OrderBy($order, $reverse)
    {
        if ($order === false || $order === "" || $order === null)
            return "";
        $items = explode(",", $order);
        $sql = array();
        foreach ($items as $item)
        {
            $parts = explode(":", $item);
            $field = trim($parts[0]);
            if (!isset($this->fields[$field]))
                continue;
            $desc = (isset($parts[1]) && strtoupper(trim($parts[1])) == "DESC") || ($reverse && count($items) == 1);
            $sql[] = xmetadb_pgsql_name($field) . ($desc ? " DESC NULLS LAST" : " ASC NULLS FIRST");
        }
        return $sql ? " ORDER BY " . implode(", ", $sql) : "";
    }

    /**
     * get single record
     *
     * @param array|string|false $restr
     * @return array|null
     */
    function GetRecord($restr = false)
    {
        $rec = $this->GetRecords($restr, 0, 1);
        return isset($rec[0]) ? $rec[0] : null;
    }

    /**
     * GetNumRecords
     * return records count
     *
     * @param array|string|null $restr
     * @return int
     */
    function GetNumRecords($restr = null)
    {
        $where = $this->Where($restr);
        if ($where === false)
            return 0;
        $rows = $this->Run("SELECT COUNT(*) AS c FROM " . xmetadb_pgsql_name($this->sqltable) . $where[0], $where[1]);
        return isset($rows[0]['c']) ? intval($rows[0]['c']) : 0;
    }

    /**
     * alias GetRecordByPk
     *
     * @param string|array $pvalue
     * @return array|null|false
     */
    function GetRecordByPrimaryKey($pvalue)
    {
        return $this->GetRecordByPk($pvalue);
    }

    /**
     * returns the record given the primary key
     *
     * @param string|array $pvalue
     * @return array|null|false null when no record has this key, false when the query fails
     */
    function GetRecordByPk($pvalue)
    {
        $where = $this->PkWhere($pvalue);
        if ($where === false)
            return $this->conn ? null : false;
        $rows = $this->Run("SELECT * FROM " . xmetadb_pgsql_name($this->sqltable) . $where[0], $where[1]);
        if ($rows === false)
            return false;
        return isset($rows[0]) ? $rows[0] : null;
    }

    /**
     * InsertRecord
     * Adds a record
     *
     * @param array $values
     * @return array|false the saved record
     */
    function InsertRecord($values)
    {
        if (!$this->conn || !$this->columns)
            return false;
        if (!is_array($this->primarykey) && !isset($values[$this->primarykey]))
            $values[$this->primarykey] = "";
        $names = array();
        $marks = array();
        $params = array();
        $explicit = array();
        foreach ($values as $k => $v)
        {
            if (!isset($this->fields[$k]) || !isset($this->columns[$k]))
                continue;
            if (isset($this->fields[$k]->extra) && $this->fields[$k]->extra == "autoincrement")
            {
                if ((string) $v === "")
                {
                    // the identity column gives the value
                    if ($this->columns[$k]['sequence'] != "")
                        continue;
                    $v = $this->GetAutoincrement($k);
                }
                elseif ($this->columns[$k]['sequence'] != "")
                    $explicit[] = $k;
                else
                    unset($this->maxautoincrement[$k]);
            }
            $names[] = xmetadb_pgsql_name($k);
            $marks[] = $this->Value($k, $v, $params);
        }
        $table = xmetadb_pgsql_name($this->sqltable);
        $sql = $names ? "INSERT INTO $table (" . implode(", ", $names) . ") VALUES (" . implode(", ", $marks) . ")" : "INSERT INTO $table DEFAULT VALUES";
        $rows = $this->Run("$sql RETURNING *", $params);
        if (empty($rows[0]))
            return false;
        // a value written in an identity column: the next ones come after it
        foreach ($explicit as $k)
        {
            $name = xmetadb_pgsql_name($k);
            $this->Run("SELECT setval(CAST(? AS regclass), GREATEST(MAX($name), COALESCE(pg_sequence_last_value(CAST(? AS regclass)), 1))) FROM $table", array($this->columns[$k]['sequence'], $this->columns[$k]['sequence']));
        }
        $this->gestfiles($rows[0]);
        return $rows[0];
    }

    /**
     * UpdateRecordBypk
     * updates the record given the primary key
     *
     * @param array $values
     * @param string|array $pkey
     * @param string|array $pvalue
     * @return array|string|false the record after the update, false when no record has
     *                            this key, an error string when the update fails
     */
    function UpdateRecordBypk($values, $pkey, $pvalue)
    {
        $oldvalues = $this->GetRecordByPk($pvalue);
        if (!is_array($oldvalues))
            return false;
        $sets = array();
        $params = array();
        foreach ($values as $k => $v)
        {
            if (isset($this->fields[$k]) && isset($this->columns[$k]))
                $sets[] = xmetadb_pgsql_name($k) . " = " . $this->Value($k, $v, $params);
        }
        if (!$sets)
            return $oldvalues;
        $where = $this->PkWhere($pvalue);
        $rows = $this->Run("UPDATE " . xmetadb_pgsql_name($this->sqltable) . " SET " . implode(", ", $sets) . $where[0] . " RETURNING *", array_merge($params, $where[1]));
        if ($rows === false)
            return "PostgreSQL update failed";
        if (empty($rows[0]))
            return false;
        $this->gestfiles($values, $oldvalues);
        return $rows[0];
    }

    /**
     * DelRecord
     * Deletes a record and the folder of its files
     *
     * @param string|array $pkvalue
     * @return bool
     */
    function DelRecord($pkvalue)
    {
        $where = $this->PkWhere($pkvalue);
        if ($where === false)
            return false;
        $rows = $this->Run("DELETE FROM " . xmetadb_pgsql_name($this->sqltable) . $where[0] . " RETURNING 1 AS deleted", $where[1]);
        if ($rows === false)
            return false;
        if ($rows && !is_array($pkvalue))
            xmetadb_remove_record_dir("{$this->path}/{$this->databasename}/{$this->tablename}", $pkvalue);
        return true;
    }

    /**
     * truncate table (the identity columns start again from 1, as MySQL does)
     *
     * @return bool
     */
    function Truncate()
    {
        return $this->Run("TRUNCATE TABLE " . xmetadb_pgsql_name($this->sqltable) . " RESTART IDENTITY") !== false;
    }

    /**
     * GetAutoincrement
     * next value of an autoincrement field that is not an identity column: the
     * largest number in it + 1
     *
     * @param string $field
     * @return int
     */
    function GetAutoincrement($field)
    {
        if (!isset($this->maxautoincrement[$field]))
        {
            $name = "CAST(" . xmetadb_pgsql_name($field) . " AS TEXT)";
            $rows = $this->Run("SELECT MAX(CAST($name AS BIGINT)) AS m FROM " . xmetadb_pgsql_name($this->sqltable) . " WHERE $name ~ '^[0-9]{1,18}$'");
            $this->maxautoincrement[$field] = isset($rows[0]['m']) ? intval($rows[0]['m']) : 0;
        }
        return ++$this->maxautoincrement[$field];
    }

    /**
     *
     * @param array $values
     * @param array|null $oldvalues
     */
    function gestfiles($values, $oldvalues = null)
    {
        $this->xmltable->gestfiles($values, $oldvalues);
    }
}

/**
 * PostgreSQL type of a column type of xmetadb_sql_column_type()
 *
 * @param string $sql MySQL type
 * @return string
 */
function xmetadb_pgsql_type($sql)
{
    $map = array("DATETIME" => "TIMESTAMP(0)", "TINYINT" => "SMALLINT", "DOUBLE" => "DOUBLE PRECISION", "FLOAT" => "REAL", "MEDIUMTEXT" => "TEXT", "LONGTEXT" => "TEXT");
    if (isset($map[$sql]))
        return $map[$sql];
    // CHAR of PostgreSQL gives back the padding spaces, MySQL removes them
    return preg_replace('/^CHAR\(/', 'VARCHAR(', $sql);
}

/**
 * Connection shared by the tables with the same server, database and user.
 * A missing database is created, as the mysql driver does, when the user may.
 * When there is no connection a web request ends with xmetadb_database_unavailable()
 * (without the database the site would show the pages to an anonymous user);
 * on the command line the driver returns false.
 *
 * @param array $s see XMETATable_pgsql::Settings()
 * @return \PDO|false
 */
function xmetadb_pgsql_connect($s)
{
    static $connections = array();
    $key = "{$s['host']}\n{$s['port']}\n{$s['database']}\n{$s['user']}";
    if (array_key_exists($key, $connections))
        return $connections[$key];
    $error = "";
    $conn = xmetadb_pgsql_open($s, $s['database'], $error);
    // the message names the database when it does not exist (in any language)
    if (!$conn && strpos($error, "\"{$s['database']}\"") !== false && ($admin = xmetadb_pgsql_open($s, "postgres", $error2)))
    {
        try
        {
            $admin->exec("CREATE DATABASE " . xmetadb_pgsql_name($s['database']));
        } catch (\PDOException $e)
        {
            error_log("xmetadb: PostgreSQL CREATE DATABASE failed: " . $e->getMessage());
        }
        $admin = null;
        $conn = xmetadb_pgsql_open($s, $s['database'], $error);
    }
    if ($conn)
    {
        try
        {
            // dates are read as Y-m-d whatever the DateStyle of the server
            $conn->exec("SET client_encoding TO 'UTF8'; SET DateStyle TO ISO, YMD");
            if ($s['timezone'] != "")
                $conn->prepare("SELECT set_config('TimeZone', ?, false)")->execute(array($s['timezone']));
        } catch (\PDOException $e)
        {
            trigger_error("xmetadb PostgreSQL: " . $e->getMessage(), E_USER_WARNING);
        }
    }
    else
    {
        error_log("xmetadb: PostgreSQL connection failed: $error");
        if (PHP_SAPI !== "cli")
            xmetadb_database_unavailable();
        trigger_error("PostgreSQL connection failed", E_USER_WARNING);
    }
    return $connections[$key] = $conn;
}

/**
 * Opens a connection. A server with too many clients is asked again for about 5
 * seconds: the other requests usually close their connections sooner.
 *
 * @param array $s settings
 * @param string $database
 * @param string $error the message of the last failure
 * @return \PDO|false
 */
function xmetadb_pgsql_open($s, $database, &$error)
{
    if (!class_exists("PDO") || !in_array("pgsql", \PDO::getAvailableDrivers()))
    {
        $error = "the PHP extension pdo_pgsql is not available";
        return false;
    }
    $quote = function ($value)
    {
        return "'" . addcslashes((string) $value, "'\\") . "'";
    };
    $dsn = "pgsql:dbname=" . $quote($database);
    if ($s['host'] != "")
        $dsn .= ";host=" . $quote($s['host']);
    if ($s['port'] != "")
        $dsn .= ";port=" . intval($s['port']);
    $options = array(\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_STRINGIFY_FETCHES => true, \PDO::ATTR_TIMEOUT => 5);
    $waited = 0;
    $delay = 100000;
    while (true)
    {
        try
        {
            return new \PDO($dsn, $s['user'] !== "" ? $s['user'] : null, $s['password'] !== "" ? $s['password'] : null, $options);
        } catch (\PDOException $e)
        {
            $error = $e->getMessage();
        }
        if (!preg_match('/too many clients|remaining connection slots/i', $error) || $waited >= 5000000)
            return false;
        usleep($delay);
        $waited += $delay;
        $delay = min($delay * 2, 1000000);
    }
}

class_alias('Xmetadb\XMETATable_pgsql', 'XMETATable_pgsql');
