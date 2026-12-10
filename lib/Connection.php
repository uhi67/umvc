<?php
/** @noinspection PhpIllegalPsrClassPathInspection */

/** @noinspection PhpUnused */

namespace educalliance\umvc;

use Exception;
use PDO;
use PDOStatement;
use Throwable;

/**
 * Low-level database functions, based on PDO.
 *
 * Vendor-specific drivers must be derived from this class.
 * Use the high-level Model database functions instead of this.
 *
 * ### Low-level example
 * ```php
 *     $c = Connection::connect('mysql:host=localhost;dbname=mvc', 'mvc', 'password');
 *     $stmt = $c->pdo->query('select * from mode order by id');
 *     if($stmt) $result = $stmt->fetchAll(PDO::FETCH_NUM);
 *     else echo 'Error: '.$c->lastError;
 * ```
 *
 * @property-write string $user
 * @property-write string $password
 *
 * @property-read string $lastError -- "ANSI-code; driver-code; driver-message"
 * @property-read string $schemaName
 * @property-read array $schemaMetadata -- metadata array indexed by table names
 * @property-read array[]|bool $foreignKeys {@see Connection::getForeignKeys}
 * @property-read string[] $routines
 * @property-read string[] $sequences
 * @property-read string[] $tables
 * @property-read string[] $triggers -- trigger names as schema.name
 * @property-read PDO $pdo -- the PDO connection (calling it connects immediately)
 * @property-read bool $isConnected -- is already connected to the database (the PDO connection exists)
 *
 * @package UMVC Simple Application Framework
 */
abstract class Connection extends Component
{
    /** @var string $dsn -- the DSN was used to create this connection */
    public string $dsn;
    /** @var string $name -- database name (redundant, but mandatory) */
    public string $name;
    /** @var string|null $migrationPath -- directory of migration files if not the default (`/migrations`) */
    public ?string $migrationPath = null;
    /** @var string|null $migrationTable -- name of the migration table if not the default (`migration`) */
    public ?string $migrationTable = null;
    /** @var array|null $params -- optional parameters for SQL migrations */
    public ?array $params = null;
    /**
     * @var bool $strictExpressions -- strict expression mode of the {@see Query} builder.
     * If true, plain strings are never treated as raw SQL (e.g. `'(...)'`, `"'literal'"`, function names with
     * non-identifier characters, raw VALUES string); raw SQL must be passed as an {@see Expression} object.
     * Default is false for backward compatibility. Enable it in the `db` component configuration.
     */
    public bool $strictExpressions = false;

    /** @var PDO|null $_pdo -- the original PDO connection. Empty if not yet connected. */
    protected ?PDO $_pdo = null; // Note: must be protected because descendant classes must use it in the reset() method.

    protected ?string $_user, $_password;

    /**
     * Must reset the connection to the standard state (e.g. Quote mode).
     * Must use `_pdo` property instead of `pdo`.
     *
     * @return bool
     * @throws Exception
     */
    abstract protected function reset(): bool;

    /**
     * Check if a table exists in the current database.
     *
     * @param $tableName
     * @return bool -- TRUE if table exists, FALSE if no table found.
     * @throws Exception
     */
    public function tableExists($tableName): bool
    {
        $tableName = $this->quoteIdentifier($tableName);
        // Try a select statement against the table
        // Run it in try-catch in case PDO is in ERRMODE_EXCEPTION.
        try {
            $result = $this->pdo->query("SELECT 1 FROM $tableName LIMIT 1");
        } catch (Exception) {
            // We got an exception (table not found)
            return false;
        }

        // The result is either boolean FALSE (no table found) or PDOStatement Object (table found)
        return $result !== false;
    }

    /**
     * Make table or fieldName safe from SQL injections (SQL-92 standard)
     * Works on a single identifier. To handle schema.table.field constructs, see {@see Query::quoteFieldName()}
     * Returns fieldName enclosed into double quotes, while inner double quotes are replaced by _
     * May be overridden in vendor-specific way.
     *
     * @param string $fieldName
     * @return string
     *
     * @throws Exception
     */
    public function quoteIdentifier(string $fieldName): string
    {
        if (!$fieldName) {
            throw new Exception('Empty field-name');
        }
        if ($fieldName[0] == '"' && str_ends_with($fieldName, '"')) {
            $fieldName = substr($fieldName, 1, -1);
        }
        return '"' . str_replace('"', '_', $fieldName) . '"';
    }

    /**
     * Make the value safe from SQL injections (MySQL-specific)
     *
     * @param float|int|string|null $value
     * @return float|int|string -- the value with necessary single quotes (except integers and NULL)
     */
    public function quoteValue(float|int|string|null $value): float|int|string
    {
        if (is_integer($value) || is_numeric($value)) {
            return $value;
        }
        if (is_null($value)) {
            return 'NULL';
        }
        return $this->pdo->quote($value);
    }

    /**
     * Make the value safe from SQL injections (MySQL-specific)
     *
     * @param array $values -- (associative) array
     * @return array -- the same values with necessary single quotes (except integers and NULL)
     */
    public function quoteValues(array $values): array
    {
        return array_map([$this, 'quoteValue'], $values);
    }

    /**
     * Replaces common operator names to vendor-specific version
     * The default implementation does not change the name
     */
    public function operatorName($op)
    {
        return $op;
    }

    /**
     * @return string -- "ANSI-code; driver-code; driver-message" or "00000; 0; " if no error.
     */
    public function getLastError(): string
    {
        return implode('; ', $this->pdo->errorInfo());
    }

    /**
     * Must determine if SQL server supports the 'NULLS LAST' option in 'ORDER' BY clause
     * @return boolean
     */
    abstract public function supportsOrderNullsLast(): bool;

    /**
     * Returns metadata of all tables indexed by table name
     *
     * @return array|false -- metadata array indexed by table names
     * @throws Exception
     */
    public function getSchemaMetadata(): false|array
    {
        $tables = $this->getTables();
        return array_combine($tables, array_map(function ($tableName) {
            return static::tableMetadata($tableName);
        }, $tables));
    }

    /**
     * Returns array of table names (without a schema prefix)
     *
     * @param string|null $schema
     *
     * @return string[]
     * @throws Exception
     */
    public function getTables(?string $schema = null): array
    {
        if (!$schema) {
            $schema = $this->getSchemaName();
        }
        /** @noinspection SqlResolve */
        $stmt = $this->pdo->query(
            $sql = 'SELECT table_name FROM information_schema.tables WHERE table_schema=' . $this->pdo->quote($schema)
        );
        if (!$stmt) {
            throw new Exception(implode(';', $this->pdo->errorInfo()) . $sql);
        }
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        return array_column($rows, 0);
    }

    /**
     * Must return the metadata of the table
     *
     * The metadata is an associative array with the following keys:
     * - num: a serial number
     * - type: SQL type name
     * - len: field length, -1 if not applicable
     * - not null: if the field is not nullable
     * - default: default value, null if not applicable
     * - key: 'PRI' if a primary key, 'UNI' if unique, empty string otherwise
     * - has default: column has default value
     * - default: default value, null if not applicable
     *
     * @param string $table
     * @return array|boolean -- returns false if the table does not exist
     * @throws Exception
     */
    abstract public function tableMetadata(string $table): bool|array;

    /**
     * Return dbname part of the DSN string or empty string if dbname part not found
     *
     * @return string
     * @throws Exception
     */
    public function getSchemaName(): string
    {
        /** @noinspection PhpUnhandledExceptionInspection */
        return AppHelper::substring_before(AppHelper::substring_after($this->dsn, 'dbname='), ';', true);
    }

    public function setUser($user): void
    {
        $this->_user = $user;
    }

    public function setPassword($password): void
    {
        $this->_password = $password;
    }

    /**
     * Creates a new connection using a vendor driver specified in the DSN
     *
     * Note: this method is not suitable for a configuration array, only to create new adhoc connections.
     *
     * @return Connection -- the new Connection created
     * @throws Exception -- if the driver is missing for DSN vendor, or vendor is not set in the DSN
     */
    public static function connect($dsn, $user, $password): Connection
    {
        if (!$dsn) {
            throw new Exception('DSN is not set');
        }
        $vendor = AppHelper::substring_before($dsn, ':');
        if (!$vendor) {
            throw new Exception('Invalid DSN: vendor is not set');
        }
        $driver = ucfirst(strtolower($vendor)) . 'Connection';
        if (!class_exists($driver)) {
            throw new Exception('No database driver for ' . $vendor);
        }

        return new $driver([
            'dsn' => $dsn,
            'user' => $user,
            'password' => $password
        ]);
    }

    /**
     * Returns foreign keys information of the table as
     * ```
     *    [
     *        'constraint_name' => [
     *            'column_name' => 'columnName',
     *            'foreign_schema' => 'schemaName',
     *            'foreign_table' => 'tableName'
     *            'foreign_column' => 'columnName'
     *        ],
     *        ...
     *  ]
     * ```
     * @param string|null $tableName -- may contain schema prefix
     * @param string|null $schema -- optional (table prefix overrides; default is current schema)
     *
     * @return array|bool
     */
    abstract public function getForeignKeys(?string $tableName = null, ?string $schema = null): bool|array;

    /**
     * Returns remote foreign keys referred to this table (reverse foreign key)
     * ```
     *    [
     *        'constraint_name' => [
     *            'remote_schema' => 'schemaName',
     *            'remote_table' => 'tableName'
     *            'remote_column' => 'columnName'
     *            'table_schema' => 'columnName',
     *            'table_name' => 'columnName',
     *            'column_name' => 'columnName',
     *          'constraint_name' => 'constraint_name',
     *        ],
     *        ...
     *  ]
     * ```
     * @param string|null $tableName -- may contain schema prefix
     * @param string|null $schema -- optional (table prefix overrides; default is current schema)
     *
     * @return array|bool
     */
    abstract public function getReferrerKeys(?string $tableName = null, ?string $schema = null): bool|array;

    /**
     * Drops a foreign key constraint of a table, return the result as a PDOStatement
     *
     * @param string $constraintName
     * @param string $tableName
     * @param string|null $schema -- optional (default is current schema)
     *
     * Not abstract for backward compatibility with the connection classes written before 3.3.0:
     * the drivers supporting it must override this method.
     *
     * @return bool|PDOStatement
     * @throws Exception -- if the connection class does not implement it
     */
    public function dropForeignKey(string $constraintName, string $tableName, ?string $schema = null): bool|PDOStatement
    {
        throw new Exception('dropForeignKey() is not implemented in ' . static::class);
    }

    /**
     * Drops a table, return the result as a PDOStatement
     *
     * @param string $tableName
     * @param string|null $schema
     *
     * @return bool|PDOStatement
     */
    abstract public function dropTable(string $tableName, ?string $schema = null): bool|PDOStatement;

    /**
     * @param string $viewName
     * @param string|null $schema
     *
     * @return bool|PDOStatement
     */
    abstract public function dropView(string $viewName, ?string $schema = null): bool|PDOStatement;

    /**
     * Returns sequence names
     *
     * @param string|null $schema
     *
     * @return string[]
     */
    abstract public function getSequences(?string $schema = null): array;

    /**
     * @param string $sequenceName
     * @param string|null $schema
     *
     * @return bool|PDOStatement
     */
    abstract public function dropSequence(string $sequenceName, ?string $schema = null): bool|PDOStatement;

    /**
     * Returns an array with function names followed by a parameter list and preceded with routine type from the give schema.
     *
     * @param string|null $schema -- default is "public"
     * @return string[]
     */
    abstract public function getRoutines(?string $schema = null): array;

    /**
     * @param string $routineName
     * @param string $routineType
     * @param string|null $schema
     *
     * @return PDOStatement|bool -- success
     */
    abstract public function dropRoutine(
        string $routineName,
        string $routineType = 'FUNCTION',
        ?string $schema = null
    ): bool|PDOStatement;

    /**
     * Returns array with trigger names
     *
     * @param string|null $schema
     * @return string[] -- trigger names as schema.name
     */
    abstract public function getTriggers(?string $schema = null): array;

    /**
     * Determines whether the error message is related to deleting a view or not
     * @param string $errorMessage
     * @return bool
     */
    public function isViewRelated(string $errorMessage): bool
    {
        $dropViewErrors = [
            'DROP VIEW to delete view', // SQLite
            'SQLSTATE[42S02]', // MySQL
        ];

        foreach ($dropViewErrors as $dropViewError) {
            if (str_contains($errorMessage, $dropViewError)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the current PDO connection. Will be created now if it is not yet connected.
     *
     * @return PDO|null -- A PDO object if connected
     * @throws Exception -- If connection failed
     */
    public function getPdo(): ?PDO
    {
        if (!$this->_pdo) {
            try {
                $this->_pdo = new PDO($this->dsn, $this->_user, $this->_password);
                $this->_pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $this->reset();
            } catch (Throwable $e) {
                throw new Exception("Connection failed to '$this->dsn' with user '$this->_user'", 0, $e);
            }
        }
        return $this->_pdo;
    }

    public function getIsConnected(): bool
    {
        return !!$this->_pdo;
    }

    /**
     * Executes a non-select SQL statement with optional parameters
     *
     * @param string $sql
     * @param array $params
     * @return bool
     * @throws Exception
     */
    abstract public function execute(string $sql, array $params = []): bool;

    /**
     * Returns php type for a connection-specific SQL type
     *
     * @param string $typename -- SQL type
     * @return string - php type or classname
     */
    abstract public function mapType(string $typename): string;
}
