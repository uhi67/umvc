<?php
/** @noinspection PhpUnused */
/** @noinspection PhpIllegalPsrClassPathInspection */

namespace educalliance\umvc;

use DateTime;
use Exception;
use PDO;
use PDOStatement;
use Psr\Log\LogLevel;
use ReflectionException;
use Throwable;

/**
 * Query builder
 *
 * The Query class represents an SQL query of any type and builds the SQL statement when executed.
 * Query is strongly connected to the Model class and needs all the models to be defined to build proper SQL statements.
 *
 *
 * @property string|Model|null $modelClass -- The model class to be returned as a SELECT result, or model to INSERT into or DELETE from
 * @property string $type -- the query type, default is SELECT. Other values: INSERT, UPDATE
 * @property Connection $connection
 * @property array $fields - select part of SELECT, or field list of INSERT. Array of literal field-names or other expressions
 * @property bool $distinct -- {@see Query::getDistinct(), Query::setDistinct()}
 * @property string|array $from -- Model class or model list for the FROM clause
 * @property array $joins  -- list of JOINS as [alias=>[model, join-type, condition, ...], ...] condition is a `mainField=>foreignField` associative pair, or any numeric-indexed other expression
 * @property array $where -- expression of WHERE conditions in SELECT, DELETE or UPDATE
 * @property array|string|Expression|null $orders {@see Query::getOrders, Query::setOrders()}
 * @property array $groups
 * @property int|null $limit
 * @property int|null $offset
 * @property array $values
 * @property array $params     -- the named parameters assigned by the user in {$name} form as [name=>value, ...], after build contains the auto-bound parameters as well
 * @property-read string $sql -- the SQL command built containing ? in place of all user parameters
 * @property-read int $affected -- number of rows affected by executing the last SQL statement
 *
 * // Despite these are not typical properties, these get*() methods without arguments also can be accessed as properties
 * @property-read int $count;
 * @property-read Model[]|array[] $all;
 * @property-read Model|array|null $one -- {@see Query::getOne()}
 * @property-read Model|array|null $next -- {@see Query::getNext()}
 * @property-read array $column;-- {@see Query::getColumn()}
 * @property-read mixed $scalar -- {@see Query::getScalar()}
 *
 * Note: reading these fetcher properties may throw an Exception
 *
 * @package UMVC Simple Application Framework
 */
class Query extends Component
{
    const ORDER_ASC = 0;
    const ORDER_DESC = 1;
    const NULLS_FIRST = 0;
    const NULLS_LAST = 1;

    /**
     * @var array $_operators
     * Definitions of operators, in precedence order in form [operator name => operands, ...].
     * Special values:
     *  - 3: $1 op $2 AND $3
     *  - 4 means no limit, implode with pattern
     *  - 5: operator is after single operand
     *  - 6: 2 operands, second is an expression-list
     *  - 7: separate builder (might be vendor-specific)
     */
    protected static array $_operators = [
        'null' => 0,
        'true' => 0,
        'false' => 0,
        '~' => 1,    // bitwise not
        '^' => 2,
        '*' => 4,
        '/' => 2,
        '%' => 2,
        '+' => 4,
        '-' => 2,
        '<<' => 2,
        '>>' => 2,
        '&' => 4,
        '|' => 4,
        '=' => 2,
        '!=' => 2,
        '<' => 2,
        '>' => 2,
        '>=' => 2,
        '<=' => 2,
        'is null' => 5,
        'is not null' => 5,
        'is true' => 5,
        'like' => 2,
        'ilike' => 2,
        'rlike' => 2, // ~* in pg
        'regex' => 2, // ~ in pg
        'not rlike' => 2, // !~* in pg
        'not regex' => 2, // !~ in pg
        'in' => 6,
        'not in' => 6,
        'exists' => 1,
        'between' => 3,
        'not' => 1,
        'and' => 4,
        'or' => 4,
        '||' => 4,  // for string concatenation use concat()
        'interval' => 1,
        'current_timestamp' => 0,
        'case' => 7,
    ];

    /** @var string|Model|null $_modelClass -- The model class to be returned as a SELECT result, or model to INSERT into or DELETE from */
    private string|Model|null $_modelClass = null;
    /** @var string|null $_indexField -- The result array must be indexed by the named field */
    private ?string $_indexField = null;
    /** @var string $_type -- the query type, default is SELECT. Other values: INSERT, UPDATE */
    private string $_type = 'SELECT';
    /** @var Connection|null $_connection -- the actual database connection, if not given, App's default is used */
    private ?Connection $_connection = null;
    /** @var PDOStatement|null -- the last statement created by get*() */
    private ?PDOStatement $stmt = null;
    /** @var array|null $_fields - select part of SELECT, or field list of INSERT, if not given, * or the indices of the passed values are used. Ignored on UPDATE or DELETE. Array of literal field-names or other expressions */
    private array|null $_fields = null;
    /** @var string|array|null|Model $_from - model list (optionally indexed with aliases) of FROM part of SELECT or UPDATE or a single model name. A Query with an alias also can be used as a FROM part. */
    private string|array|Model|null $_from = null;
    /** @var array $_joins -- -- list of JOINS as [alias=>[model, join-type, conditions], ...] condition is a `mainField=>foreignField` associative pair, or any numeric-indexed other expression */
    private array $_joins = [];
    /** @var array|mixed $_where - expression of WHERE conditions in SELECT, DELETE or UPDATE */
    private mixed $_where = null;
    /** @var array|string|null $_orders - expression list of ORDERS clause in SELECT. Does not use automatic alias of the main table! */
    private array|string|Expression|null $_orders = null;
    /** @var array $_groups - expression list of ORDERS clause in SELECT. Does not use automatic alias of the main table! */
    private array $_groups = [];
    /** @var int|null $_limit - LIMIT part of SELECT */
    private ?int $_limit = null;
    /** @var int|null $_offset - OFFSET part of SELECT */
    private ?int $_offset = null;
    /**
     * @var array|Query|null $_values -- value list of VALUES part of insert or fieldName=>value pairs of UPDATE.
     *
     * - UPDATE: fieldName=>expression syntax is used. Use ':' named parameter or explicit literals for literal values.
     * - INSERT:
     *      - in '_fields' is null, for single-row insert the same syntax as UPDATE allowed.
     *      - if '_fields' contains field names, values are 2-dimensional array of literal values or a sub-Query. No expressions or parameters are allowed.
     */
    private array|Query|null $_values = null;
    /** @var array $_params -- The params the user specified, writable-only through params property */
    private array $_params = [];
    private ?string $_sql = null;
    /** @var array $_innerParams -- All parameters to be bound to the prepared statement -- read-only through params property */
    private array $_innerParams = [];

    // The following values are stored values of the get*() fetcher functions of the current query until the query changes
    /** @var int|null $_count */
    private int|null $_count = null;
    /** @var Model|array|null $_one -- The last result of one cached */
    private Model|array|null $_one = null;
    /** @var array|null $_all */
    private ?array $_all = null;
    /** @var scalar $_scalar */
    private string|int|bool|float|null $_scalar;
    /** @var array|null $_column */
    private ?array $_column = null;
    public bool $_distinct = false;

    /**
     * Generates a field-list based on a model list
     *
     * @param array $models -- Model classes or subQueries
     * @return array -- field names from all models, with alias prefixes.
     * @throws Exception
     */
    private function allModelFields(array $models): array
    {
        $forceAlias = count($models) > 1;
        $fields = array();
        foreach ($models as $key => $modelName) {
            if ($modelName instanceof Query) {
                // all fields from sub-query
                $fields = array_merge($fields, array($key . '.*'));
            } else {
                if (is_integer($key) && $forceAlias) {
                    $a1 = $modelName::tableName();
                } else {
                    $a1 = $key;
                }
                $fields1 = $this->modelFields($modelName);
                if ($a1) {
                    $fields1 = array_map(function ($f) use ($a1) {
                        return $a1 . '.' . $f;
                    }, $fields1);
                }
                $fields = array_merge($fields, $fields1);
            }
        }
        return $fields;
    }

    /**
     * Make a (complex) fieldName safe from SQL injections
     *
     * @param string $fieldName -- quoted or unquoted field name with an optional table (-alias) prefix
     * @return string quoted field name with an optional quoted prefix
     * @throws Exception -- if the name contains the delimiter
     */
    public function quoteFieldName(string $fieldName): string
    {
        if (str_contains($fieldName, '.')) {
            $db = $this;
            return implode('.', array_map(function ($n) use ($db) {
                return $db->quoteSingleName($n);
            }, explode('.', $fieldName)));
        }
        return $this->quoteSingleName($fieldName);
    }

    /**
     * Returns true if the connection of the query is in strict expression mode (see {@see Connection::$strictExpressions})
     */
    public function isStrict(): bool
    {
        return $this->connection?->strictExpressions ?? false;
    }

    /**
     * Throws an exception if a raw SQL string is used in strict expression mode
     *
     * @throws Exception
     */
    protected function assertRawAllowed(string $sql): void
    {
        if ($this->isStrict()) {
            throw new Exception(
                'Raw SQL string is not allowed in strict expression mode, use an Expression object: ' . mb_substr($sql, 0, 40)
            );
        }
    }

    /**
     * Returns a properly quoted literal value as an Expression, usable in all expression modes.
     * Numeric strings are quoted the same way as {@see buildExpression()} does.
     *
     * @param float|int|string|null $value
     * @return Expression
     */
    public function quotedLiteral(float|int|string|null $value): Expression
    {
        $quoted = $this->connection->quoteValue($value);
        if (is_string($quoted) && is_numeric($quoted)) {
            $quoted = "'" . $quoted . "'";
        }
        return new Expression((string)$quoted);
    }

    /**
     * Converts value to a valid literal value for SQL binding
     * Does not affect internal quotes!
     *
     * Use only in binding, not in SQL building.
     * In manually built SQL commands on literal values {@see Connection::quoteValue()} must be used.
     *
     * @param $value
     * @return float|int|string|null -- value without quotes
     */
    public static function literal($value): float|int|string|null
    {
        if (is_integer($value) || is_numeric($value)) {
            return $value;
        }
        if (is_null($value)) {
            return null;
        }
        if ($value instanceof DateTime) {
            return $value->format('Y-m-d H:i:s');
        }
        return $value;
    }

    /**
     * Sets the SELECT part of the query.
     * Overwrites the previous list!
     *
     * Expresionlist may contain:
     * - simple fieldname
     * - alias=>fieldname
     * - alias=>expression (expression may be without alias, but not recommended)
     * - alias=>subQuery
     *
     * Example:
     *  ->select(['id, 'name'=>'fullname', 'sum'=>['count()', '*'], ...])
     *
     * @param array|string|null $expressionList -- Array of literal field-names or other expressions
     * @return $this
     */
    public function select(array|string|null $expressionList = null): static
    {
        $this->_fields = is_string($expressionList) ? [$expressionList] : $expressionList;
        $this->type = 'SELECT';
        $this->_sql = null;
        $this->invalidateResults();
        return $this;
    }

    /**
     * Adds fields to the SELECT part of the query.
     *
     * (If no fields were defined earlier, all fields of all current models are used)
     *
     * @param array|null $expressionList -- Array of literal field-names or other expressions. A single field-name is allowed, but a single expression must be wrapped in an array.
     * @return $this
     * @throws Exception
     */
    public function addSelect(?array $expressionList = null): static
    {
        if ($expressionList) {
            if (!$this->_fields) {
                $this->_fields = $this->allModelFields($this->_from);
            }
            $this->_fields = $this->_fields ? array_merge(
                $this->_fields,
                $expressionList
            ) : $expressionList;
            $this->type = 'SELECT';
            $this->_sql = null;
            $this->invalidateResults();
        }
        return $this;
    }

    public function distinct(bool $distinct = true): static
    {
        $this->distinct = $distinct;
        return $this;
    }

    /**
     * Sets the FROM part of the query.
     * Overwrites the previous conditions!
     *
     * $tableNameList can be a model list (optionally indexed with aliases) of FROM part of SELECT or UPDATE or a single model name.
     * A Query with a mandatory alias also can be used as a FROM part.
     *
     * @param array|string $tableNameList
     * @return $this
     */
    public function from(array|string $tableNameList): static
    {
        $this->from = $tableNameList;
        $this->_sql = null;
        $this->invalidateResults();
        return $this;
    }

    /**
     * Adds one or more JOIN clauses to the query. Chainable.
     * Alias is optional. By default, the table name is used.
     *
     * For repeating table names, you must supply unique aliases, unless the generated SQL will not be valid.
     *
     * @param array $joinList -- [alias=>[foreignModel, joinType, condition, ...], ...]
     * @return static
     */
    public function join(array $joinList): static
    {
        if (empty($joinList)) {
            return $this;
        }
        if (isset($joinList[0]) && !is_array($joinList[0])) {
            $joinList = [$joinList];
        }
        $this->_joins = array_merge($this->_joins, $joinList);
        $this->_sql = null;
        $this->invalidateResults();
        return $this;
    }

    /**
     * Sets the WHERE part of the query with an expression.
     * Overwrites the previous conditions!
     *
     * Expression can be:
     *
     *  - a single scalar literal for single pk
     *  - array of fieldName=>literalValue pairs (evaluated to a parametrized query)
     *  - any other expression array, see {@see Query::buildExpression()}
     *
     * @param mixed $expression
     * @param array $params
     * @return static
     */
    public function where(mixed $expression, array $params = []): static
    {
        $this->where = $expression;
        if (!empty($params)) {
            $this->bind($params);
        }
        $this->_sql = null;
        return $this;
    }

    /**
     * Adds a new condition to the WHERE part of the query
     * Concatenated with AND to the previous conditions!
     *
     *  - array of fieldName=>literalValue pairs (evaluated to a parametrized query)
     *  - any other expression array, see {@see Query::buildExpression()}
     *  - Unlike the where(), single literal string here considered as an expression, i.e. a field name (possibly boolean type)
     *
     * @param mixed $expression
     * @param array $params
     * @return static
     */
    public function andWhere(mixed $expression, array $params = []): static
    {
        if (empty($this->where)) {
            $this->_where = ['AND', $expression];
        } elseif (is_array($this->where) && isset($this->where[0]) && $this->where[0] == 'AND') {
            $this->_where[] = $expression;
        } else {
            $this->_where = ['AND', $this->where, $expression];
        }

        $this->invalidateResults();
        $this->_sql = null;

        if (!empty($params)) {
            $this->bind($params);
        }
        $this->_sql = null;
        return $this;
    }

    /**
     * Sets the ORDER BY part of the SELECT query. Chainable.
     *
     * **orderExpressionList** array elements may be:
     *  - order definition array as [fieldName, order direction, nulls],
     *  - simple string beginning with '(' will be used literally,
     *  - all other simple string is a field name
     *  - order direction: ORDER_ASC (default), ORDER_DESC
     *  - nulls: NULLS_FIRST (default), NULLS_LAST (not supported by mySQL)
     *  - fieldName may be any expressions see {@see Query::buildExpression()}
     *
     * @param array|string $orderExpressionList -- numeric indexed array of strings or [fieldName, order direction, nulls]
     * @return $this
     */
    public function orderBy(array|string|Expression $orderExpressionList = []): static
    {
        $this->orders = $orderExpressionList;
        $this->_sql = null;
        return $this;
    }

    /**
     * Sets the LIMIT part of the SELECT query. Chainable.
     *
     * @param $value
     * @return $this
     */
    public function limit($value): static
    {
        $this->limit = $value;
        return $this;
    }

    /**
     * Sets the OFFSET part of the SELECT query. Chainable.
     *
     * @param $value
     * @return $this
     */
    public function offset($value): static
    {
        $this->offset = $value;
        return $this;
    }

    /**
     * Sets the field used for indexing the result records received by a getAll() call. Chainable.
     * May be set to null, in this case the result will not be indexed (default behaviour).
     * The index column must exist in the result set (must be selected).
     *
     * @param string|null $indexField
     * @return $this
     */
    public function indexedBy(?string $indexField): static
    {
        $this->_indexField = $indexField;
        $this->invalidateResults();
        return $this;
    }

    /**
     * Sets the GROUP BY part of a SELECT query, chainable.
     *
     * @param $groupBy
     * @return $this
     */
    public function groupBy($groupBy): static
    {
        $this->_groups = $groupBy;
        $this->_sql = null;
        return $this;
    }

    /**
     * Sets the SET part of an UPDATE Query in chained mode. Changes the query type to UPDATE
     * Example: Model::createQuery()->set(['name'=>'Foo'])->where(['id'=>$bar]);
     *
     * @param $values
     * @return $this
     */
    public function set($values): static
    {
        $this->invalidateResults();
        $this->_type = 'UPDATE';
        $this->_values = $values;
        $this->_sql = null;
        return $this;
    }

    /**
     * Adds named parameters to the query. Don't use it for numeric-indexed parameters.
     * Provide an associative array of parameters, to be substituted in patterns like `:name`.
     * The new valueList will be merged with the existing, but the same names will be overwritten.
     * For completely replace params values, see {@see setParams}.
     *
     * Chainable.
     *
     * @param array $valueList -- [$name=>$value, ...]
     * @return $this
     */
    public function bind(array $valueList): static
    {
        if (!$this->_params) {
            $this->_params = [];
        }
        $this->params = array_merge($this->_params, $valueList);
        return $this;
    }

    // Getters and setters
    //---------------------

    public function setModelClass($modelClass): static
    {
        $this->_modelClass = $modelClass;
        $this->invalidateResults();
        $this->_sql = null;
        return $this;
    }

    public function getModelClass(): Model|string|null
    {
        return $this->_modelClass;
    }

    public function getIndexField(): ?string
    {
        return $this->_indexField;
    }

    public function setType($type): static
    {
        $this->_type = $type;
        $this->invalidateResults();
        $this->_sql = null;
        return $this;
    }

    public function getType(): string
    {
        return $this->_type ?: 'SELECT';
    }

    public function setFields($value): static
    {
        $this->_fields = $value;
        $this->invalidateResults();
        $this->_sql = null;
        return $this;
    }

    public function getFields(): ?array
    {
        return $this->_fields;
    }

    public function setDistinct($value): static
    {
        $this->_distinct = $value;
        $this->invalidateResults();
        $this->_sql = null;
        return $this;
    }

    public function getDistinct(): bool
    {
        return $this->_distinct;
    }

    public function setFrom($value): static
    {
        $this->_from = $value;
        $this->invalidateResults();
        $this->_sql = null;
        return $this;
    }

    public function getFrom(): array|Model|string|null
    {
        return $this->_from;
    }

    public function setJoins($joinList): static
    {
        $this->_joins = $joinList;
        $this->invalidateResults();
        $this->_sql = null;
        return $this;
    }

    public function getJoins(): array
    {
        return $this->_joins;
    }

    public function setWhere($value): static
    {
        $this->_where = $value;
        $this->invalidateResults();
        $this->_sql = null;
        return $this;
    }

    public function getWhere()
    {
        return $this->_where;
    }

    public function setGroups($groups): static
    {
        $this->invalidateResults();
        $this->_groups = $groups;
        $this->_sql = null;
        return $this;
    }

    public function getGroups(): array
    {
        return $this->_groups;
    }

    public function setOrders(array|string|Expression|null $orders): static
    {
        $this->invalidateResults();
        $this->_orders = $orders;
        $this->_sql = null;
        return $this;
    }

    public function getOrders(): array|string|Expression|null
    {
        return $this->_orders;
    }

    public function setLimit($value): static
    {
        if ($this->_limit !== $value) {
            $this->invalidateResults();
        }
        $this->_limit = $value;
        $this->_sql = null;
        return $this;
    }

    public function getLimit(): ?int
    {
        return $this->_limit;
    }

    public function setOffset($value): static
    {
        if ($this->_offset !== $value) {
            $this->invalidateResults();
        }
        $this->_offset = $value;
        $this->_sql = null;
        return $this;
    }

    public function getOffset(): ?int
    {
        return $this->_offset;
    }

    public function setValues($values): static
    {
        $this->invalidateResults();
        $this->_values = $values;
        $this->_sql = null;
        return $this;
    }

    public function getValues(): Query|array
    {
        return $this->_values;
    }

    /**
     * Sets or updates the user-parameters of a Query.
     *
     * @param array|null $values
     * @return static
     */
    public function setParams(?array $values = []): static
    {
        if ($values === null) {
            $values = [];
        }
        $this->invalidateResults();
        // Normalize indices: Numeric-indexed user parameters must be 0-based
        $keys = array_keys($values);
        $i = 0;
        foreach ($keys as &$index) {
            if (is_int($index)) {
                $index = $i++;
            }
        }
        $values = array_combine($keys, array_values($values));

        $this->_params = $values;
        foreach ($this->_params as $name => $value) {
            $this->_innerParams[$name] = $value;
        }
        return $this;
    }

    /**
     * @throws Exception
     */
    public function getParams(): array
    {
        if (!$this->_sql) {
            $this->_sql = $this->build();
        }
        return $this->_innerParams;
    }

    /**
     * @throws Exception
     */
    public function getSql(): string
    {
        if (!$this->_sql) {
            $this->_sql = $this->build();
        }
        return $this->_sql;
    }

    /**
     * Set the query to return arrays. Chainable.
     *
     * @return $this
     */
    public function asArray(): static
    {
        if ($this->modelClass) {
            $this->invalidateResults();
        }
        $this->modelClass = null;
        return $this;
    }

    /**
     * Set the query to return Models
     *
     * @param string|Model $modelClass
     * @return $this
     * @throws Exception -- if modelClass is not a Model
     */
    public function asModel(Model|string $modelClass): static
    {
        if (!is_a($modelClass, Model::class, true)) {
            throw new Exception('modelClass must be a Model');
        }
        if ($this->modelClass !== $modelClass) {
            $this->invalidateResults();
        }
        $this->modelClass = $modelClass;
        if (!$this->from) {
            $this->from = [$modelClass];
        }
        return $this;
    }

    /**
     * Returns all records as an array of Models or arrays depending on a result model set.
     *
     * @return Model[]|array[]|null -- array of Model instances or null on failure
     * @throws Exception
     */
    public function getAll(): ?array
    {
        try {
            if ($this->sql && $this->_all !== null) {
                return $this->_all;
            }
            $start = microtime(true);
            $this->stmt = $this->prepareStatement();
            $this->stmt->execute();
            $result = $this->stmt->fetchAll(PDO::FETCH_ASSOC);
            if (ENV_DEV) {
                App::log(LogLevel::DEBUG, sprintf('Elapsed=%.3f SQL = %s', microtime(true) - $start, $this->sql));
            }
        } catch (Exception $e) {
            App::log(LogLevel::ERROR, $e->getMessage() . ' while executing SQL: ' . $this->sql);
            if (ENV_DEV) {
                throw new Exception($e->getMessage() . ' while executing SQL: ' . $this->sql, 500, $e);
            } else {
                throw $e;
            }
        }

        // Populate model
        if ($this->modelClass) {
            foreach ($result as &$value) {
                $value = new $this->modelClass($oldValues = $value);
                /** @var Model $value */
                $value->setOldAttributes($oldValues);
                $value->afterLoad();
            }
        }

        if ($this->_indexField) {
            $result = array_combine(array_map(function ($row) {
                return ArrayHelper::getValue($row, $this->_indexField);
            }, $result), $result);
        }
        return $this->_all = $result;
    }

    /**
     * Returns the first record from a Query result
     *
     * If you want to query only the first and no more later, use limit(1) explicitly.
     * Subsequent getNext() calls can be used if no limit(1) was restricted.
     *
     * @return null|array|Model
     * @throws Exception -- when `prepare`, `bind`, `execute` or `fetch` failed
     */
    public function getOne(): array|Model|null
    {
        if ($this->sql && $this->_one !== null) {
            return $this->_one;
        }
        $start = microtime(true);
        if (!($this->stmt = $this->prepareStatement([PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL]))) {
            throw new Exception($this->lastError(true));
        }
        if (!$this->stmt->execute()) {
            throw new Exception($this->lastError(true));
        }
        $result = $this->stmt->fetch(PDO::FETCH_ASSOC);
        $error = $this->lastError(true);
        if ($result === false && !str_starts_with($error, '00000')) {
            throw new Exception($error);
        }
        if (!$result) {
            return $this->_one = null;
        } // Note: Null value is not stored effectively...
        if (ENV_DEV) {
            App::log(LogLevel::DEBUG, sprintf('Elapsed=%.3f SQL = %s', microtime(true) - $start, $this->sql));
        }

        // Populate model
        if ($this->modelClass) {
            /** @var Model $model */
            $model = new $this->modelClass($result);
            $model->setOldAttributes($result);
            $model->afterLoad();
            $model->lastQuery = $this;
            $result = $model;
        }

        // Return it as an array
        return $this->_one = $result;
    }

    /**
     * Returns the next record from an already executed Query result
     * Can be used after getOne(), otherwise it returns null
     *
     * @return null|array|Model
     * @throws Exception
     */
    public function getNext(): array|Model|null
    {
        if (!$this->stmt) {
            return null;
        }
        $result = $this->stmt->fetch(PDO::FETCH_ASSOC);

        // Populate model
        if ($this->modelClass) {
            if ($result === false || $result === null) {
                $model = null;
            } else {
                $model = new $this->modelClass($result);
                $model->setOldAttributes($result);
            }
            return $model;
        }

        // Return it as an array
        return $result;
    }

    /**
     * Returns an array of the values from the given column of all records
     *
     * @param int|string $column -- column may be indexed by both integers and column names
     * @return array
     * @throws Exception
     */
    public function getColumn(int|string $column = 0): array
    {
        if ($column === 0 && $this->sql && $this->_column !== null) {
            return $this->_column;
        }
        $start = microtime(true);
        $this->stmt = $this->prepareStatement([PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL]);
        $this->stmt->execute();
        $result = [];
        $index = $this->_indexField ?: false;
        while ($row = $this->stmt->fetch()) {
            if ($index && !isset($row[$index])) {
                throw new Exception("Invalid index column $index");
            }
            if (!$row[$index]) {
                throw new Exception(
                    "Empty index: " . json_encode(['column' => $column, 'row' => $row, 'index' => $index])
                );
            }
            if ($index) {
                $result[$row[$index]] = $row[$column];
            } else {
                $result[] = $row[$column];
            }
        }
        if (ENV_DEV) {
            App::log(LogLevel::DEBUG, sprintf('Elapsed=%.3f SQL = %s', microtime(true) - $start, $this->sql));
        }

        if ($column === 0) {
            $this->_column = $result;
        }
        return $result;
    }

    /**
     * Returns the value of the first (or given) column of the first record
     *
     * @param int|string $column -- column may be indexed by both integers and column names
     * @return mixed
     * @throws Exception
     */
    public function getScalar(int|string $column = 0): mixed
    {
        if ($column === 0 && $this->sql && $this->_scalar !== null) {
            return $this->_scalar;
        }
        $this->stmt = null;
        try {
            $this->stmt = $this->prepareStatement();
            if (!$this->stmt->execute()) {
                throw new Exception('Error executing SQL: ' . implode('; ', $this->stmt->errorInfo()));
            }
            // Empty result is not an error
            if (($row = $this->stmt->fetch()) === false) {
                $errorInfo = $this->stmt->errorInfo();
                if ($errorInfo[0] != '00000') {
                    throw new Exception('Error fetching SQL: ' . implode('; ', $errorInfo));
                }
                $row = null;
            }
        } catch (Throwable $e) {
            $phase = $this->stmt ? 'executing' : 'preparing';
            $details = ENV_DEV ? '; ' . $phase . ' "' . $this->sql . '" with parameters [' . implode(
                    ',',
                    array_keys($this->params)
                ) . ']' : '';
            throw new Exception('PDO Error ' . $e->getMessage() . $details);
        }
        $result = $row === null ? null : $row[$column];
        if ($column === 0) {
            $this->_scalar = $result;
        }
        return $result;
    }

    /**
     * Returns the number of the rows in the dataset of the query.
     * The full version creates an outer query: `SELECT count(*) FROM <original query>`
     *
     * @return int
     * @throws Exception
     * @param bool $full -- if true, all fields of the query are preserved; otherwise only the count(*) is returned (default).
     */
    public function getCount(bool $full = false): int
    {
        if ($this->sql && $this->_count !== null) {
            return $this->_count;
        }
        if ($full) {
            $query = new Query([
                'connection' => $this->connection,
                'modelClass' => $this->modelClass,
                'type' => 'SELECT',
                'from' => ['x' => $this],
            ]);
            $query->setParams($this->params);
        } else {
            $query = clone $this;
            $query->orders = null;
        }
        $query->select([new Expression('(count(*))')]);
        return $this->_count = $query->scalar;
    }

    /**
     * Converts the Query to an option array (for cloning purposes)
     * @return array
     */
    public function toArray(): array
    {
        return [
            'connection' => $this->_connection,
            'modelClass' => $this->_modelClass,
            'type' => $this->_type,
            'fields' => $this->_fields,
            'from' => $this->_from,
            'joins' => $this->_joins,
            'where' => $this->_where,
            'groupBy' => $this->_groups,
            'orders' => $this->_orders,
            'offset' => $this->_offset,
            'limit' => $this->_limit,
            'values' => $this->_values,
            'indexField' => $this->_indexField,
            'params' => $this->_params,
            'sql' => $this->_sql,
        ];
    }

    /**
     * Execute a non-select query
     *
     * @return bool -- success
     * @throws Exception
     */
    public function execute(): bool
    {
        if ($this->type == 'SELECT') {
            throw new Exception('Use get*() methods for SELECT queries');
        }
        $this->stmt = $this->prepareStatement();
        try {
            return $this->stmt->execute();
        } catch (Exception $e) {
            throw new Exception(
                'Error executing ' . $this->sql . ' with params (' . implode(
                    ', ',
                    $this->params
                ) . '): ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * Returns the number of rows affected by executing the last SQL statement
     *
     * @return int
     */
    public function getAffected(): int
    {
        return $this->stmt->rowCount();
    }

    /**
     * Returns the actual db connection object
     *
     * @return Connection|null
     * @throws Exception
     */
    public function getConnection(): ?Connection
    {
        if (!$this->_connection) {
            $this->_connection = App::$app->getConnection(true);
        }
        return $this->_connection;
    }

    /**
     * Returns the actual db connection object
     *
     * @param Connection|null $connection
     * @return static
     */
    public function setConnection(?Connection $connection): static
    {
        if ($this->_connection !== $connection) {
            $this->invalidateResults();
        }
        $this->_connection = $connection;
        return $this;
    }

    /**
     * Set the connection for the Query. Chainable.
     *
     * @param Connection $connection
     * @return static
     */
    public function connect(Connection $connection): static
    {
        return $this->setConnection($connection);
    }

    /**
     * Sets the model class and/or field list of the INSERT query.
     * (Sets the type to INSERT). Chainable.
     *
     * Usage cases:
     *
     * ->into(modelClass)
     * ->into(modelClass, fields)
     * ->into(fields) -- can be used only if modelClass is already specified
     *
     * @param string|array $modelClass -- The model to insert into (or fields if modelClass is already defined and called only with one parameter)
     * @param array|null $fieldList -- Array of literal field-names or other expressions
     * @return $this
     * @throws Exception -- if modelClass is not valid
     */
    public function into(string|array $modelClass, ?array $fieldList = null): static
    {
        $this->type = 'INSERT';
        if ($this->modelClass && is_array($modelClass) && $fieldList === null) {
            $this->_fields = $modelClass;
        } else {
            if (is_array($modelClass)) {
                throw new Exception('fieldList can be specified alone only if modelClass is already stored');
            }
            if (!is_a($modelClass, Model::class, true)) {
                throw new Exception('Invalid modelClass');
            }
            $this->modelClass = $modelClass;
            if ($fieldList) {
                $this->_fields = $fieldList;
            }
        }
        $this->_sql = null;
        return $this;
    }

    /**
     * Creates an UPDATE Query object
     *
     * @param array|string|Model|null $modelClass -- name of the main Model/table or options array
     * @param array|string|null $fields -- field-names to select, default is all fields of the model.
     * @param array|null $condition
     * @param array|null $params
     * @param Connection|null $connection
     *
     * Alternative call method: The first parameter is an associative options array with the above options
     *
     * @return Query -- the query object
     * @throws Exception
     */
    public static function createSelect(
        array|Model|string|null $modelClass = null,
        array|string|null $fields = null,
        ?array $condition = null,
        ?array $params = null,
        ?Connection $connection = null
    ): Query {
        if (is_array($modelClass) && func_num_args() == 1) {
            $options = $modelClass;
            $query = new Query($options);
            $query->type = 'SELECT';
        } else {
            if ($connection && !$connection instanceof Connection) {
                throw new Exception('Invalid connection parameter');
            }
            $query = new Query([
                'type' => 'SELECT',
                'modelClass' => $modelClass,
                'fields' => (array)$fields,
                'where' => $condition,
                'params' => $params,
                'connection' => $connection,
            ]);
        }
        return $query;
    }

    /**
     * Creates an INSERT Query object
     *
     * @param array|string|Model $modelName -- model name or options array for all the other parameters
     * @param array|null $fields --
     *   - if null, model attributes are used (or values' keys if associative)
     *   - if $values is null, $field must contain fieldName=>value pairs. For expression values use associative $values
     * @param array|null $values -- array of row value arrays
     *   - if '$fields' includes values, they must be NULL; otherwise NULL is not allowed.
     *   - if values is a numeric-indexed 2-dim array, the literal values will be inserted into multiple rows. No expressions are allowed.
     *   - if values is an associative array, it is considered as fieldName=>expression. $fields must be null. Use for a single row only.
     *   - if values is a Query, a sub-query will be used.
     * @param Connection|null $connection -- default is app's connection
     *
     * Alternative call method: The first parameter is an associative options array with the above options
     *
     * Alternative build:
     *
     * createInsert(modelName)->into(fieldNames)->values(values-or-query)
     *
     * @return Query -- the query object
     * @throws Exception
     */
    public static function createInsert(
        Model|array|string $modelName,
        ?array $fields = null,
        ?array $values = null,
        ?Connection $connection = null
    ): Query {
        if (is_array($modelName) && func_num_args() == 1) {
            $options = $modelName;
            $query = new Query(array_merge(array('type' => 'insert'), $options));
        } else {
            if ($connection && !$connection instanceof Connection) {
                throw new Exception('Invalid connection parameter');
            }
            $query = new Query(array(
                'type' => 'insert',
                'modelClass' => $modelName,
                'fields' => $fields,
                'values' => $values,
                'connection' => $connection,
            ));
        }
        return $query;
    }


    /**
     * Creates an UPDATE Query object
     *
     * @param array|string $modelClass -- name of the main Model/table or options array
     * @param array|null $values -- fieldName=>expression pairs (for explicit literal values, use $db->literal() on values or use parametrized ?-s)
     * @param array|null $condition
     * @param array|null $params
     * @param Connection|null $connection
     *
     * Alternative call method: The first parameter is an associative options array with the above options
     *
     * @return Query -- the query object
     * @throws Exception
     */
    public static function createUpdate(
        array|string $modelClass,
        ?array $values = null,
        ?array $condition = null,
        ?array $params = null,
        ?Connection $connection = null
    ): Query {
        if (is_array($modelClass) && func_num_args() == 1) {
            $options = $modelClass;
            $query = new Query($options);
            $query->type = 'UPDATE';
        } else {
            if ($connection && !$connection instanceof Connection) {
                throw new Exception('Invalid connection parameter');
            }
            $query = new Query([
                'type' => 'UPDATE',
                'modelClass' => $modelClass,
                'values' => $values,
                'where' => $condition,
                'params' => $params,
                'connection' => $connection,
            ]);
        }
        return $query;
    }

    /**
     * Creates a Query object and builds a DELETE  sql
     *
     * @param array|string|Model $modelClass -- main table model class or options array
     * @param array|null $condition -- expression
     * @param array|null $params
     * @param Connection|null $connection
     *
     * Alternative call method: first parameter is an associative options array with Query options
     *
     * @return Query -- the query object
     * @throws Exception
     */
    public static function createDelete(
        array|string|Model $modelClass,
        ?array $condition = null,
        ?array $params = null,
        ?Connection $connection = null
    ): Query {
        if (is_array($modelClass) && func_num_args() == 1) {
            $options = $modelClass;
        } else {
            $options = array(
                'modelClass' => $modelClass,
                'where' => $condition,
                'params' => $params,
                'connection' => $connection,
            );
        }
        if (isset($options['connection']) && !$options['connection'] instanceof Connection) {
            throw new Exception('Invalid connection parameter');
        }
        return new Query(array_merge(['type' => 'DELETE'], $options));
    }

    /**
     * Build an SQL query and prepare with bindings
     *
     * @param array $options -- PDO prepare options
     * @return PDOStatement|false -- false if bind or prepare failed
     */
    public function prepareStatement(array $options = []): false|PDOStatement
    {
        $stmt = $this->connection->pdo->prepare(
            $this->sql,
            $options
        ); // this actually builds up the SQL statement and computes the inner parameters
        if ($stmt === false) {
            return false;
        }
        if ($this->_innerParams) {
            foreach ($this->_innerParams as $name => &$value) {
                if (!$stmt->bindParam(is_int($name) ? $name + 1 : $name, $value)) {
                    return false;
                }
            }
        }
        return $stmt;
    }

    /**
     * Build an SQL query and collect implicit parameters
     *
     * @throws Exception
     */
    public
    function build()
    {
        $this->resetParams();
        if (!is_callable($builder = [$this, 'build' . ucfirst(strtolower($this->type))])) {
            throw new Exception('Invalid query type `' . $this->type . '`');
        }
        return $this->_sql = $builder();
    }

    /**
     * Called before building to reset inner-params to the original user params.
     * For testing purposes this feature must be public.
     * Don't call it directly.
     *
     * @return void
     */
    public function resetParams(): void
    {
        $this->_innerParams = $this->_params;
    }

    /**
     * Invalidates all computed result properties of the Query.
     * Called when the Query has been changed its SQL string or binding
     *
     * @return static
     */
    public function invalidateResults(): static
    {
        $this->_count = null;
        $this->_one = null;
        $this->_all = null;
        $this->_scalar = null;
        $this->_column = null;
        return $this;
    }

    /**
     * Returns table-name for a model name.
     * Returns itself if the model name is not a Model classname, assuming a literal tableName
     *
     * @param string $modelName -- model classname
     * @return mixed
     * @throws Exception -- if the class has no tableName() method or throws an exception
     */
    public function modelTableName(string $modelName): mixed
    {
        if (class_exists($modelName) && is_a($modelName, Model::class, true)) {
            if (!is_callable($callable = array($modelName, 'tableName'))) {
                throw new Exception("Invalid model class: $modelName");
            }
            return call_user_func($callable);
        }
        return $modelName;
    }

    /**
     * Return field names from the named model without an alias
     *
     * @param string|Model $modelName
     *
     * @return array (numeric indexed)
     * @throws Exception
     */
    public function modelFields(string|Model $modelName): array
    {
        if (!is_callable(array($modelName, 'databaseAttributes'))) {
            throw new Exception("Invalid model classname '$modelName'");
        }
        return call_user_func(array($modelName, 'databaseAttributes'), $this);
    }

    /**
     * If a query has joins or more than one 'from' table, adds alias keys to all from table to force using alias
     * in subsequent field-name generation. The auto-generated alias is based on the short Class name.
     *
     * Also returns the alias name of the main model table if it exists, or null.
     *
     * @param array|null $aliases -- (output only) returns the generated alis names
     * @return string|null -- alias name of the main model table or null
     */
    public function normalizeAlias(?array &$aliases = null): ?string
    {
        // Collect existing aliases
        $aliases = [];
        if (is_array($this->_from)) {
            foreach ($this->_from as $i => $model) {
                if (!is_int($i)) {
                    $aliases[] = $i;
                }
            }
        }
        foreach ($this->_joins as $i => $def) {
            if (!is_int($i)) {
                $aliases[] = $i;
            }
        }

        // Generate aliases for FROM tables
        if (!empty($this->joins) || is_array($this->_from) && count($this->_from) > 1) {
            if (is_string($this->_from)) {
                $aliases[] = $alias = ($this->_from)::tableName();
                $this->_from = array($alias => $this->_from);
            } else {
                if (is_array($this->_from)) {
                    /**
                     * @var int $i
                     * @var string|Model $model
                     */
                    foreach ($this->_from as $i => $model) {
                        if (is_int($i)) {
                            $aliases[] = $alias = $this->findUniqueAlias($model::tableName(), $aliases);
                            $this->_from[$alias] = $model;
                            unset($this->_from[$i]);
                        }
                    }
                }
            }
        }

        // Generate aliases for JOIN tables
        foreach ($this->_joins as $i => $joinDef) {
            if (is_int($i)) {
                $aliases[] = $alias = $this->findUniqueAlias($joinDef[0]::tableName(), $aliases);
                $this->_joins[$alias] = $joinDef;
                unset($this->_joins[$i]);
            }
        }

// Return the alias of the main model
        $alias = is_array($this->from) ? array_search($this->modelClass, $this->from) : null;
        if ($alias === false || is_int($alias)) {
            $alias = null;
        }
        return $alias;
    }

    public function findUniqueAlias(string $baseName, array $aliases): string
    {
        $alias = $baseName;
        $i = 1;
        while (in_array($alias, $aliases)) {
            $alias = $baseName . ($i++);
        }
        return $alias;
    }

    /**
     * Builds a SELECT query
     *
     * @throws Exception
     */
    public function buildSelect(): string
    {
        $alias = $this->normalizeAlias();
        $from = $this->from;
        if (!$from && $this->modelClass) {
            $from = is_string($this->modelClass) ? [$this->modelClass] : $this->modelClass;
        }
        if (!$from && $this->_where) {
            throw new Exception('FROM or modelClass is mandatory when WHERE part is present');
        }
        return 'SELECT ' .
            ($this->_distinct ? 'DISTINCT ' : '') .
            trim($this->buildFieldNames($from, $this->fields, $number)) .
            $this->buildFrom($from) .
            $this->buildJoins($this->modelClass, $alias, $this->joins) .
            $this->buildWhere($alias) .
            $this->buildGroupBy($this->_groups, $alias) .
            // TODO: implement HAVING -- later
            // TODO: implement UNION, INTERSECT, EXCEPT -- later
            $this->buildOrders($this->orders, $alias) . // Auto alias isn't applied in order to use alias fields.
            ($this->limit ? ' LIMIT ' . (int)$this->limit : '') .
            ($this->offset ? ' OFFSET ' . (int)$this->offset : '');
    }

    /**
     * Builds the FROM part
     *
     * @param Model[] $from
     * @return string
     * @throws Exception
     */
    public function buildFrom(array $from): string
    {
        return $from ? (' FROM ' . $this->buildTableNames($from)) : '';
    }

    /**
     * Returns a comma-separated aliased list of safe table names by rules of the connection database.
     * Processes .-notations.
     *
     * @param array|string $models -- array of model names or alias=>model elements or single model name
     *
     * @return string
     * @throws Exception -- if any of the models is not a valid Model or sub-Query
     */
    public function buildTableNames(array|string $models): string
    {
        if (!is_array($models)) {
            return $this->buildTableName($models);
        }
        return implode(', ', array_map(function ($model, $alias) {
            if (is_integer($alias)) {
                $alias = '';
            }
            return $this->buildTableName($model, $alias);
        }, $models, array_keys($models)));
    }

    /**
     * Returns a safe single table name by rules of the connection database.
     * Processes .-notations.
     * Also accepts a sub-query, in this case the sub-query itself will be built enclosed in parentheses.
     *
     * @param string|Query $model -- main table model name or a sub-query
     * @param string $alias -- optional alias for table name
     *
     * @return string
     * @throws Exception -- if the name contains the delimiter or the $model classname is not a valid Model
     */
    public function buildTableName(Query|string $model, string $alias = ''): string
    {
        if ($model instanceof Query) {
            $model->connection = $this->connection;
            return '(' . $model->sql . ')' . ($alias ? (' ' . static::quoteFieldName($alias)) : '');
        }
        /** @var string $model */
        Assertions::assertString($model);

        $name = $this->modelTableName($model);
        return static::quoteFieldName($name) . (($alias && ($alias != $name)) ? (' ' . static::quoteFieldName(
                    $alias
                )) : '');
    }

    /**
     * Builds an SQL fragment used in SELECT, DELETE and UPDATE as a WHERE part.
     * If the condition expression is empty, the WHERE clause will not present.
     * Expression may be:
     *
     *  - array of (field=>value)
     *  - any other expression array, see {@see Query::buildExpression()}
     *  - a single scalar literal for single pk
     *
     * @param null $alias
     *
     * @return string
     * @throws Exception
     * @see Query::buildExpression
     */
    public function buildWhere($alias = null): string
    {
        $condition = $this->_where;
        if (is_null($condition) || is_array($condition) && count($condition) == 0) {
            return '';
        }
        if ($condition === true) {
            return '';
        }
        if ($condition === false) {
            return ' WHERE false';
        }
        if ($condition instanceof Expression) {
            return ' WHERE ' . $condition->sql;
        }
        if (!is_array($condition)) {
            $pk = call_user_func(array($this->modelClass, 'primaryKey')); // returns an array of field names
            if (count($pk) > 1) {
                throw new Exception('Scalar condition can be used only for single primary key');
            }
            if (is_array($pk)) {
                $pk = $pk[0];
            }
            $condition = array($pk => $this->literal($condition));
        }
        return ' WHERE ' . $this->buildExpression($condition, $alias);
    }

    /**
     * @param array $groupBy
     * @param string|null $alias
     *
     * @return string
     * @throws Exception -- if the expression in the definition is invalid
     */
    public function buildGroupBy(array $groupBy, ?string $alias = null): string
    {
        if ($groupBy === []) {
            return '';
        }
        $db = $this;
        return ' GROUP BY ' . implode(', ', array_map(function ($f) use ($alias, $db) {
                return $db->buildExpression($f, $alias);
            }, $groupBy));
    }

    /**
     * Replaces all associative entries to expression format in an expression list
     * (Converts fieldList to expressionList, field values treated as expressions)
     * E.g. array('apple', 'p'=>'peach') --> array('apple', array('=', 'p', 'peach'))
     *
     * @param array $list
     *
     * @return array
     */
    public function preprocessAssociative(array $list): array
    {
        foreach ($list as $index => $value) {
            if (!is_integer($index)) {
                unset($list[$index]);
                $list[] = array('=', $index, $value);
            }
        }
        return $list;
    }

    /**
     * Builds an SQL fragment used as an expression, for example, in the WHERE part or ON part of a JOIN.
     * The expression must not be empty.
     * Expression may be:
     *
     *  - string beginning with `(` will be returned literally. No identifier quoting or model check will be applied.
     *  - string beginning with a single quote or E' will be treated as string literal. Closing quote will be omitted, and internal double single quotes are allowed
     *  - integer or float: a numeric literal
     *  - '?' is a numeric-indexed parameter. Don't use, always use ':' named parameters.
     *  - string beginning with a ':' is a string-indexed parameter
     *  - any other string: a field name. Unqualified field name will be qualified with alias if alias is given.
     *  - array(OP, ...): operator with operands (expressions), only numeric indices {@see $_operators}
     *  - array(FN(), ...): function call (function existence not checked) (arguments as expressions)
     *  - array(fieldName=>value, ...) ==> array('AND', array('=', fieldName, value), ...)
     *  - any other array: same as ['AND', ...]. Note: an empty array will be TRUE (implicit AND-ed zero elements)
     *
     * All subexpressions will be evaluated recursively.
     *
     * An {@see Expression} object is always inserted as raw SQL.
     * In strict expression mode ({@see Connection::$strictExpressions}) strings beginning with `(`, `'` or `E'`
     * and function names containing non-identifier characters are rejected: raw SQL must be an {@see Expression}.
     *
     * @param mixed $expression
     * @param string|null $alias -- optional alias for the main model
     * @param integer|null $precedence -- whether it's necessary to use parenthesis with operator below this level.: 0=always, null=never
     *
     * @return float|int|string
     * @throws Exception on invalid expression, unknown operator, invalid number of operands, extra whitespaces in field names
     */
    public function buildExpression(mixed $expression, ?string $alias = null, ?int $precedence = null): float|int|string
    {
        if (is_null($expression)) {
            return 'NULL';
        }
        if ($expression instanceof Expression) {
            return $expression->sql;
        }
        if (is_null($precedence)) {
            $precedence = 999;
        }
        if (is_bool($expression)) {
            return $expression ? 'TRUE' : 'FALSE';
        }
        if (is_integer($expression) || is_float($expression)) {
            return $expression;
        }
        if (is_string($expression)) {
            if (is_numeric($expression)) {
                return "'$expression'";
            }
            if ($expression == '') {
                return "''";
            }
            $expression = trim($expression);
            $c = substr($expression, 0, 1);
            if ($c == '(') {
                $this->assertRawAllowed($expression);
                if (str_ends_with($expression, ')')) {
                    return $expression;
                }
                throw new Exception('Invalid expression: missing `)`');
            }
            if ($c == "'" || $c == "E" && substr($expression, 1, 1) == "'") {
                $this->assertRawAllowed($expression);
                if (str_ends_with($expression, "'")) {
                    return $expression;
                }
                throw new Exception('Invalid expression: missing `\'`');
            }

            // Parameter placeholders
            if ($expression == '?') {
                return $expression;
            }
            if (preg_match('~^:\w+$~', $expression)) {
                return $expression;
            }

            $output = null;

            // Field names: (field, field alias, "field", table.field, "table"."field", "table"."field" "alias")
            if (strpos($expression, ' ')) {
                $ee = preg_split('/\s+/', $expression);
                if (strtoupper($ee[1]) == 'AS' && count($ee) == 3) {
                    $output = $ee[2];
                    $expression = $ee[0];
                } else {
                    if (count($ee) == 2) {
                        $output = $ee[1];
                        $expression = $ee[0];
                    } else {
                        throw new Exception(
                            sprintf('Invalid expression: too many whitespaces in field name `%s` ', $expression)
                        );
                    }
                }
            }
            return $this->buildFieldName($expression, $alias, $output);
        }
        if (is_array($expression)) {
            if (isset($expression[0])) {
                if (is_array($expression[0])) {
                    $op = 'AND';
                } else {
                    $op = array_shift($expression);
                }
                if ($op instanceof Expression) {
                    return $op->sql;
                }
                if (str_starts_with($op, '[') || str_starts_with($op, '\'')) {
                    throw new Exception('Invalid operator: ' . $op);
                }
                if (str_starts_with($op, '(')) {
                    $this->assertRawAllowed($op);
                    if (str_ends_with($op, ')')) {
                        return $op;
                    }
                    throw new Exception('Invalid expression: missing `)`');
                }
                $expression = $this->preprocessAssociative($expression);
                if (($ops = static::isOperator($op)) !== false) {
                    $pr = static::operatorPrecedence($op);
                    $opr = $this->connection->operatorName(strtoupper($op));
                    if (!$opr) {
                        throw new Exception("Operator `$op` is not supported");
                    }

                    if ($ops < 4 && count($expression) != $ops) {
                        throw new Exception("Operator `$opr` requires $ops operand");
                    }
                    switch ($ops) {
                        case 0:
                            return $opr;
                        case 1:
                            return $opr . ' ' . $this->buildExpression($expression[0], $alias, $pr);
                        case 2:
                        case 4:
                            // now $expression is an operand list.
                            if ($opr == '||' && empty($expression)) {
                                return "''";
                            }
                            if ($opr == '*' && empty($expression)) {
                                return 1;
                            }
                            if ($opr == '+' && empty($expression)) {
                                return 0;
                            }
                            if ($opr == '&' && empty($expression)) {
                                return -1;
                            }
                            if ($opr == '|' && empty($expression)) {
                                return 0;
                            }
                            try {
                                $db = $this;
                                $subExpressions = @array_map(function ($x) use ($alias, $pr, $db) {
                                    return $db->buildExpression($x, $alias, $pr);
                                }, $expression);
                                if ($opr == 'AND') {
                                    $subExpressions = array_filter($subExpressions, function ($se) {
                                        return $se != 'TRUE';
                                    });
                                }
                                if ($opr == 'AND' && empty($subExpressions)) {
                                    return 'TRUE';
                                }
                                if ($opr == 'AND' && in_array('FALSE', $subExpressions)) {
                                    return 'FALSE';
                                }
                                if ($opr == 'OR') {
                                    $subExpressions = array_filter($subExpressions, function ($se) {
                                        return $se != 'FALSE';
                                    });
                                }
                                if ($opr == 'OR' && empty($subExpressions)) {
                                    return 'FALSE';
                                }
                                if ($opr == 'OR' && in_array('TRUE', $subExpressions)) {
                                    return 'TRUE';
                                }
                                $r = implode(' ' . $opr . ' ', $subExpressions);
                                break;
                            } catch (Exception $e) {
                                throw new Exception(
                                    "Invalid internal expression at operator `$opr`: " . json_encode($expression), 0, $e
                                );
                            }
                        case 3:
                            $r = $this->buildExpression($expression[0], $alias, $pr) .
                                ' ' . $opr . ' ' . $this->buildExpression($expression[1], $alias, $pr) .
                                ' AND ' . $this->buildExpression($expression[2], $alias, $pr);
                            break;
                        case 5:
                            if (count($expression) != 1) {
                                throw new Exception("Operator `$opr` requires exactly one operand");
                            }
                            return $this->buildExpression($expression[0], $alias, $pr) . ' ' . $opr;
                        case 6:
                            if (count($expression) != 2) {
                                throw new Exception("Operator `$opr` requires exactly two operands.");
                            }
                            if ($opr == 'IN' && empty($expression[1])) {
                                return 'FALSE';
                            }
                            $r = $this->buildExpression($expression[0], $alias, $pr) .
                                ' ' . $opr . ' (' . $this->buildExpressionList($expression[1], $alias) .
                                ')';
                            break;
                        case 7:
                            return $this->buildOperator($opr, $expression, $alias);
                        default:
                            throw new Exception("Invalid operator definition ($opr=$ops)", 0);
                    }

                    // Determine () on precedence order
                    if (count($expression) > 1 && $pr > $precedence) {
                        $r = '(' . $r . ')';
                    }
                    return $r;
                }
                // Function call
                if (str_ends_with($op, '()')) {
                    if ($this->isStrict() && !preg_match('~^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?\(\)$~', $op)) {
                        throw new Exception('Invalid function name in strict expression mode: ' . mb_substr($op, 0, 40));
                    }
                    $db = $this;
                    return substr($op, 0, -1) . implode(', ', array_map(function ($x) use ($alias, $db) {
                            return $db->buildExpression($x, $alias);
                        }, $expression)) . ')';
                } else {
                    throw new Exception("Unknown operator `$op`: " . json_encode($expression), 0);
                }
            }
            if (empty($expression)) {
                return 'TRUE';
            }
            // fieldName=>expression condition list (always literal values, no subexpressions)
            if (ArrayHelper::isAssociative($expression)) {
                $op = 'AND';
                $ex = array_merge([$op], array_map(function ($value, $index) {
                    if ($value === null || $value === []) {
                        return ['is null', $index];
                    }
                    if (is_array($value)) {
                        $value = array_map(function ($item) {
                            $paramName = ArrayHelper::genUniqueIndex($this->_innerParams, '_p');
                            $this->_innerParams[$paramName] = static::literal($item);
                            return ':' . $paramName;
                        }, $value);
                        return ['in', $index, $value];
                    }
                    if ($value instanceof Query) {
                        return ['in', $index, $value];
                    }
                    $paramName = ArrayHelper::genUniqueIndex($this->_innerParams, '_p');
                    $this->_innerParams[$paramName] = static::literal($value);
                    return ['=', $index, ':' . $paramName];
                }, array_values($expression), array_keys($expression)));
                return $this->buildExpression($ex, $alias, $precedence);
            }
        }
        if ($expression instanceof Query) {
            $expression->connection = $this->connection;
            $expression->params = $this->_innerParams;
            $result = '(' . $expression->sql . ')';
            $this->_innerParams = $expression->params;
            return $result;
        }
        if (is_object($expression)) {
            return $this->connection->quoteValue($this->literal($expression));
        }
        throw new Exception('Invalid expression ' . json_encode($expression));
    }

    /**
     * Returns the number of operands of the operator if $op is an operator, or false if not.
     *
     * @param $op
     *
     * @return integer|false
     */
    public static function isOperator($op): false|int
    {
        if (!is_string($op)) {
            return false;
        }
        return ArrayHelper::getValue(static::$_operators, strtolower($op), false);
    }

    /**
     * Returns precedence of the operator if $op is an operator, or false if not.
     *
     * @param $op
     *
     * @return integer|false
     */
    public static function operatorPrecedence($op): false|int
    {
        if (!is_string($op)) {
            return false;
        }
        return array_search(strtolower($op), array_keys(static::$_operators));
    }

    /**
     * Returns vendor-dependent expression part
     *
     * Define or override opBuild() methods in vendor drivers for each op.
     *
     * @param string $op -- the operator
     * @param array $expression -- list of operands
     * @param string|null $alias
     *
     * @return string -- the expression built
     * @throws Exception
     */
    public function buildOperator(string $op, array $expression, ?string $alias = null): string
    {
        $functionName = strtolower($op) . 'Build';
        if (!is_callable(array($this, $functionName))) {
            throw new Exception("Expression build function `$functionName` is missing");
        }
        return call_user_func(array($this, $functionName), $expression, $alias);
    }

    /**
     * Builds an SQL fragment used in SELECT as the JOIN part.
     * Scalar string will be returned literally, without any identifier quoting.
     *
     * Conditions are the remaining parts of a $join array.
     * Condition may be a `mainField=>foreignField` associative pair, or any numeric-indexed other expression
     *
     * @param array|string|null $model -- main table's model-name (single table only)
     * @param string|null $mainAlias -- main table's alias
     * @param array $joins -- list of joined models as [alias=>[model, join-type, condition, ...], ...]
     *
     * @return string
     * @throws Exception -- if any of the join types is invalid, or the condition is missing or invalid
     * @see Self::buildJoin() for join item details
     */
    public function buildJoins(array|string|null $model, string|null $mainAlias, array $joins): string
    {
        if (empty($joins)) {
            return '';
        }
        $result = '';

        foreach ($joins as $key => $join) {
            if (is_array($join)) {
                /** @var string|Model $foreignModel */
                $foreignModel = array_shift($join);

                $alias = is_integer($key) ? null : $key;
                $type = '';
                if (isset($join[0]) && is_string($join[0]) && in_array(
                        $joinType = strtoupper($join[0]),
                        array('LEFT', 'RIGHT', 'INNER', 'LEFT OUTER', 'RIGHT OUTER', 'FULL', 'FULL OUTER')
                    )
                ) {
                    $type = $joinType;
                    array_shift($join);
                }
                $conditions = $join;
            } else {
                throw new Exception('Invalid join data');
            }
            $result .= ($result ? ' ' : '') . $this->buildJoin(
                    $model,
                    $mainAlias,
                    $foreignModel,
                    $alias,
                    $type,
                    $conditions
                );
        }
        return ($result ? ' ' : '') . $result;
    }

    /**
     * Builds a single JOIN part as an SQL fragment.
     *
     * @param string|Model $model -- main model to join to (has no alias)
     * @param string|null $mainAlias -- optional alias for the main model
     * @param array|Model|string $foreignModel -- name of the foreign model
     * @param string $alias -- alias of joined table - mandatory
     * @param string $type -- 'left' or 'inner' or empty, etc.
     * @param array $conditions -- 'ON' conditions [mainField=>foreignField, ...] or other expressions (mandatory for some JOIN types, must be empty for others.)
     * you may use any other expression using array($expression)
     *
     * @return string
     * @throws Exception -- if the join type is invalid, or the condition is missing or invalid
     * @see Self::buildJoins()
     */
    public function buildJoin(
        Model|string $model,
        string|null $mainAlias,
        array|Model|string $foreignModel,
        string $alias,
        string $type,
        array $conditions
    ): string {
        if (!is_a($foreignModel, Model::class, true)) {
            throw new Exception("Model class `$foreignModel` is missing");
        }
        $foreignTableName = $foreignModel::tableName();

        // type: CROSS | [NATURAL] { [INNER] | { LEFT | RIGHT | FULL } [OUTER] }
        $type = strtoupper(trim($type));
        $types = explode(' ', $type);
        $hasOn = count($types) == 0 || ($types[0] != 'CROSS' && $types[0] != 'NATURAL');
        $valid = preg_match('/^(CROSS|((NATURAL)?\s?(INNER|((LEFT|RIGHT|FULL)( OUTER)?))?))$/', $type);
        if (!$valid) {
            throw new Exception("Invalid join type $type");
        }

        if ($hasOn) {
            $foreignAlias = $alias ?: $foreignTableName;
            if (empty($conditions)) {
                throw new Exception("Missing condition for $type JOIN");
            }
            // Processing conditions: array('creator'=>'id'), --> array('AND', 'creator'=>'alias.id')  --> 'model.creator = alias.id'

            if (ArrayHelper::isAssociative($conditions)) {
                $expression = array('AND');
                foreach ($conditions as $mainField => $foreignField) {
                    Assertions::assertString($foreignField);
                    $field = !str_contains($foreignField, '.') ? $foreignAlias . '.' . $foreignField : $foreignField;
                    $expression[] = array('=', $mainField, $field);
                }
            } else {
                $expression = $conditions;
            }

            if (!$mainAlias) {
                $mainAlias = $model::tableName();
            }
            return sprintf(
                '%s JOIN %s ON %s',
                $type,
                $this->quoteSingleName(
                    $foreignTableName
                ) . ($alias && $alias != $foreignTableName ? ' ' . $this->quoteSingleName($alias) : ''),
                $this->buildExpression($expression, $mainAlias)
            );
        } else {
            if (!empty($conditions)) {
                throw new Exception("Needless condition for $type JOIN");
            }
            return sprintf(
                '%s JOIN %s',
                $type,
                $this->quoteSingleName($foreignTableName) . ($alias ? ' ' . $this->quoteSingleName($alias) : '')
            );
        }
    }

    /**
     * Builds a `,`-separated expression list (without a surrounding parenthesis)
     * or a sub-query
     *
     * @param array|Query $list -- array of expressions or a sub-query
     * @param string|null $alias
     *
     * @return string
     * @throws Exception
     */
    public function buildExpressionList(Query|array $list, ?string $alias = null): string
    {
        if ($list instanceof Query) {
            $list->connection = $this->connection;
            $list->params = $this->_innerParams;
            $result = $list->sql;
            $this->_innerParams = $list->params;
            return $result;
        }
        if (!is_array($list)) {
            throw new Exception('Invalid expression list, got ' . gettype($list));
        }
        $db = $this;
        return implode(', ', array_map(function ($expression) use ($alias, $db) {
            return $db->buildExpression($expression, $alias);
        }, $list));
    }

    /**
     * Builds a ','-separated list of table names
     *
     * @throws Exception
     */
    public function buildTables($tables): string
    {
        if (is_string($tables)) {
            return static::quoteFieldName($tables);
        }
        return implode(', ', (array)$this->from);
    }

    /**
     * Builds an SQL fragment used as the ORDER BY part
     * Returns empty string on empty orders.
     *
     * @param array|string|null $orders -- array of order definitions as in {@see buildOrderList()}
     * @param string|null $alias -- optional alias for the model, used for field names in {@see buildFieldNameValue()}
     *
     * @return string -- an 'ORDER BY ...' clause or empty string
     * @throws Exception  -- if the '$orders' parameter or any of the orders is invalid
     */
    public function buildOrders(array|string|Expression|null $orders, ?string $alias = null): string
    {
        if (is_null($orders)) {
            return '';
        }
        if (is_string($orders) || $orders instanceof Expression) {
            $orders = array($orders);
        }
        if (!is_array($orders)) {
            throw new Exception('Orders mut be an array');
        }
        if (!count($orders)) {
            return '';
        }
        return ' ORDER BY ' . $this->buildOrderList($orders, $alias);
    }

    /**
     * Builds an order list without the 'ORDER BY' keyword.
     *
     * @param array|string $orders -- numeric indexed array of strings or array(fieldName, order direction, nulls)
     *  - simple string beginning with '(' will be used literally,
     *  - all other simple string is a field name
     *  - order direction: ORDER_ASC (default), ORDER_DESC
     *  - nulls: NULLS_FIRST (default), NULLS_LAST
     *  - array expressions in the second form are evaluated
     * @param string|null $alias -- optional alias for the model, used for field names in {@see buildFieldNameValue()}
     *
     * @return string -- the SQL fragment to be placed after the 'ORDER BY' or empty if no elements in orders.
     * @throws Exception -- if the $orders parameter or any of the orders is invalid
     */
    public function buildOrderList(array|string|Expression $orders, ?string $alias = null): string
    {
        if ($orders instanceof Expression) {
            return $orders->sql;
        }
        if (is_string($orders)) {
            if (str_starts_with($orders, '(')) {
                $this->assertRawAllowed($orders);
                return $orders;
            }
            $orders = [$orders];
        }
        if (!is_array($orders)) {
            throw new Exception('Orders mut be an array');
        }
        if (!count($orders)) {
            return '';
        }
        // NULLs work directly on postgresql only, mysql must generate slave item ISNULL() if LAST is requested
        $db = $this;
        try {
            return implode(', ', array_map(function ($o) use ($alias, $db) {
                return $db->buildOrder($o, $alias);
            }, $orders));
        } catch (Exception $e) {
            if (ENV_DEV) {
                App::$app->log(
                    'debug',
                    sprintf(
                        'Invalid order list: %s; %s in file %s at line %d',
                        json_encode($orders),
                        $e->getMessage(),
                        $e->getFile(),
                        $e->getLine()
                    )
                );
            }
            throw new Exception('Invalid order list', $e->getCode(), $e);
        }
    }

    /**
     * Builds an order item for ORDER BY part
     *
     * @param array|string|Expression $o -- (literal) or fieldName or array(fieldName, order direction, nulls)
     *  - an Expression object will be used literally
     *  - simple string beginning with '(' will be used literally (not allowed in strict expression mode),
     *  - all other simple string is a field name, optionally followed by ASC|DESC and/or NULLS FIRST|LAST.
     *    A comma-separated list of such items is also accepted.
     *  - order direction: ORDER_ASC (default), ORDER_DESC
     *  - nulls: NULLS_FIRST (default), NULLS_LAST
     * @param string|null $alias -- optional alias for the model, used for field names
     *
     * @return string -- an item for ORDER BY, without separator comma
     * @throws Exception -- if the order is empty, a closing parenthesis is missing or failed to build (invalid)
     */
    public function buildOrder(array|string|Expression $o, ?string $alias = null): string
    {
        if ($o instanceof Expression) {
            return $o->sql;
        }
        if (empty($o)) {
            throw new Exception('Empty order item.');
        }
        if (is_string($o)) {
            $o = trim($o);
            if (str_starts_with($o, '(')) {
                $this->assertRawAllowed($o);
                if (!str_ends_with($o, ')')) {
                    throw new Exception("Missing closing parenthesis in order item '$o'");
                }
                return substr($o, 1, -1);
            }
            // Comma-separated list of order items
            if (str_contains($o, ',')) {
                return implode(', ', array_map(function ($item) use ($alias) {
                    return $this->buildOrder($item, $alias);
                }, explode(',', $o)));
            }
            // Field name with optional direction and nulls modifiers. Nothing else is allowed after the field name.
            if (preg_match('/\s/', $o)) {
                $words = preg_split('/\s+/', $o, 2);
                if (!preg_match('/^(?:(ASC|DESC)(?:\s+NULLS\s+(FIRST|LAST))?|NULLS\s+(FIRST|LAST))$/i', $words[1], $mm)) {
                    throw new Exception('Invalid order modifier: ' . mb_substr($words[1], 0, 40));
                }
                $direction = strtoupper($mm[1] ?? '');
                $nulls = strtoupper(($mm[2] ?? '') ?: ($mm[3] ?? ''));
                $modifier = trim($direction . ($nulls ? ' NULLS ' . $nulls : ''));
                return $this->buildFieldName($words[0], $alias) . ' ' . $modifier;
            }
            return $this->buildFieldName($o, $alias);
        }
        if (is_array($o)) {
            if (!isset($o[0])) {
                throw new Exception('Invalid order definition');
            }
            $fieldName = $o[0];
            $order = ArrayHelper::getValue($o, 1, self::ORDER_ASC);
            $nulls = ArrayHelper::getValue($o, 2, self::NULLS_FIRST);
            $preorder = $nulls == self::NULLS_LAST && !$this->connection->supportsOrderNullsLast() ?
                ('ISNULL(' . $this->buildFieldName($fieldName, $alias) . '), ') :
                '';
            try {
                return $preorder . $this->buildFieldName($fieldName, $alias) .
                    ($order == self::ORDER_DESC || strtoupper($order) == 'DESC' ? ' DESC' : '') .
                    (($this->connection->supportsOrderNullsLast() && ($nulls == self::NULLS_LAST || strtoupper(
                                $order
                            ) == 'NULLS LAST')) ? ' NULLS LAST' : '');
            } catch (Exception $e) {
                throw new Exception('Invalid order expression: ' . json_encode($fieldName), 0, $e);
            }
        }
        throw new Exception('Invalid order item.');
    }

    /**
     * Builds an UPDATE query based on query data
     *
     * UPDATE modelName SET fields/values WHERE condition
     * Currently does not support `UPDATE ... FROM` construction.
     *
     * @return string
     * @throws Exception
     * @throws Exception
     */
    public function buildUpdate(): string
    {
        $alias = $this->normalizeAlias();
        $tablePart = $this->buildTableName(
            $this->modelClass
        );      // MySQL supports multiple table name here, not implemented (later)
        $updatePart = $this->buildUpdateSet($this->_values);
        $fromPart = $this->from ? $this->buildFrom($this->from) : ''; // MySQL does not support this syntax
        $wherePart = $this->buildWhere($alias);
        return 'UPDATE ' . $tablePart . ' SET ' . $updatePart . $fromPart . $wherePart;
    }

    /**
     * Builds an SQL fragment for 'set' part of an update
     *
     * @param array $values -- fieldName=>expression pairs
     * @return string -- without 'SET'
     * @throws Exception
     */
    public function buildUpdateSet(array $values): string
    {
        $db = $this;
        return implode(', ', array_map(function ($fieldName, $exp) use ($db) {
            return
                $db->buildFieldName($fieldName) .
                ' = ' .
                $db->buildExpression($exp);
        }, array_keys($values), array_values($values)));
    }

    /**
     * Builds a DELETE query based on query data
     *
     * DELETE FROM modelName WHERE condition
     *
     * @return string
     * @throws Exception
     */
    public function buildDelete(): string
    {
        return /** @lang */ 'DELETE FROM ' .
            $this->buildTableName($this->modelClass) .
            $this->buildWhere();
    }

    /**
     * Builds an INSERT query
     *
     * INSERT INTO modelName (_fields) _values
     *
     * Rules for fields, values, expressions and literals:
     *
     *   - if **\_fields** is null, and **\_values** is a numeric-indexed array, model attributes are used;
     *   - if **\_fields** is null, and **\_values** is an associative array of fieldName=>expression pairs, a single-row INSERT will be built;
     *   - if **\_fields** is a numeric-indexed array of field names, **\_values** contains a numeric-indexed 2-dim array of literal values of multiple rows.
     *   - if **\_fields** is an associative array containing fieldName=>value pairs, **\_values** must be null. No expressions are allowed. Parametrized query will be built.
     *   - if **\_values** is a Query, a sub-query will be built for the VALUES part. Field names are in **\_fields** or default attributes are used.
     *   - if **\_values** is a string, it is used as an SQL fragment for the VALUES part. Use with care! Field names are in **\_fields** or default attributes are used.
     *
     * @return string
     * @throws Exception
     */
    public function buildInsert(): string
    {
        $fields = $this->_fields;
        $values = $this->_values;

        if (!$fields && is_array($values) && ArrayHelper::isAssociative($values)) {
            // Single row INSERT using expressions
            $fieldsPart = $this->buildFieldNames($this->modelClass, array_keys($values), $number);
            $valuesPart = 'VALUES (' . $this->buildExpressionList(array_values($values)) . ')';
        } elseif (!$values) {
            // Single row INSERT using literal values -- generates an explicit parametrized query
            if (!$fields) {
                throw new Exception('Must specify either `fields` or `values` for INSERT');
            }
            if (!ArrayHelper::isAssociative($fields)) {
                throw new Exception('`values` must contain the values or `fields` must be an associative array');
            }
            $fieldsPart = $this->buildFieldNames($this->modelClass, array_keys($fields), $number);
            $values = array_map(function ($value) {
                $paramName = ArrayHelper::genUniqueIndex($this->_innerParams, '_p');
                $this->_innerParams[$paramName] = $value;
                return ':' . $paramName;
            }, array_values($fields));
            $valuesPart = 'VALUES (' . implode(', ', $values) . ')';
        } else {
            // Multi-row INSERT using literal values or sub-Query. Not a parametrized query.
            if (!($values instanceof Query) && ArrayHelper::isAssociative($values)) {
                throw new Exception(
                    '`values` must be a 2-dim numeric-indexed array of literal values of rows or a sub-Query'
                );
            }
            $fieldsPart = $this->buildFieldNames($this->modelClass, $fields, $number);
            $valuesPart = $this->buildValues($values, $number);
        }

        $tablePart = $this->buildTableName($this->modelClass);

        return 'INSERT INTO ' . $tablePart . ' (' . $fieldsPart . ') ' . $valuesPart;
    }

    /**
     * Builds the VALUES part of an INSERT statement. No expressions are allowed.
     *
     * If too many values are supplied: ignores the extra values.
     * If insufficient values are supplied: NULL values are inserted
     *
     * @param array|string|Query|null $values -- array of row value arrays
     *   if values is an array, the literal values of multiple rows will be inserted.
     *   if values is a Query, a sub-query will be used.
     *   if values is a string, use it literally (as an SQL fragment) --- use it with care!
     * @param integer|null $number -- the number of fields to be inserted, default unspecified.
     * If given, an insufficient number of values will be filled out with NULLS. Not used if values is a string or sub-Query.
     * Mandatory in multi-row inserts (number of fields from fields part or number of generated default attributes)
     *
     * @return string -- the 'VALUES' part (including VALUES keyword if necessary)
     * @throws Exception -- if a row is not an array, has too many values, or $values is an invalid type.
     */
    public function buildValues(Query|array|string|null $values, ?int $number = null): string
    {
        if (is_string($values)) {
            $this->assertRawAllowed($values);
            return $values;
        }
        if (is_array($values)) {
            $result = 'VALUES ';
            foreach ($values as $index => $valueList) {
                $result .= '(';
                if ($valueList === null) {
                    throw new Exception("#$index: Null values row.");
                }
                if (!is_array($valueList)) {
                    throw new Exception("#$index: Invalid values row. Values must contain arrays, got " . gettype($valueList) . ".");
                }
                $n0 = count($valueList);
                $n = $number ?: $n0; // The actual number of values to be inserted
                if ($n0 > $n) {
                    throw new Exception("Too many values in the list #$index. $n0>$n: " . json_encode($valueList));
                }
                for ($i = 0; $i < $n; $i++) {
                    $result .= ($i >= $n0) ? 'NULL' : $this->connection->quoteValue($valueList[$i]);
                    if ($i < $n - 1) {
                        $result .= ', ';
                    }
                }
                $result .= ')';
                if ($index < count($values) - 1) {
                    $result .= ",\n";
                }
            }
            return $result;
        }
        if ($values instanceof Query) {
            $values->connection = $this->connection;
            return $values->sql;
        }
        $type = gettype($values);
        throw new Exception("Invalid datatype ($type) for values part.");
    }

    /**
     * Builds an SQL fragment of field names used in SELECT or INSERT or GROUP BY part.
     *
     * @param array|string|null $models -- main table name or array(alias=>tableName)
     *        If an alias is given, it will be applied as a prefix of the corresponding fields
     *        if no alias, single table's fields will not use prefix, otherwise table names will be used as prefix
     *        valid to use without any model, specify null
     * @param array|null $fields -- array of field names (or single field name as a string). If null, model attributes are used
     *        with or without table prefixes,
     *        or alias => fieldName
     *        or alias => (expression)
     * @param int|null $number -- returns the number of fields to be inserted
     *
     * @return string
     * @throws Exception
     */
    public function buildFieldNames(array|string|null $models, ?array $fields, int|null &$number): string
    {
        $forceAlias = false;
        if ($models === null) {
            $models = [];
        }
        if (!is_array($models)) {
            $models = array($models);
        }
        if (count($models) > 1) {
            $forceAlias = true;
        }
        if (ArrayHelper::isAssociative($models, false)) {
            $forceAlias = true;
        }

        $mk = array_keys($models);
        /** @var string $alias -- alias of the first (main) table will be used as a prefix for all unqualified fields when more than one table is present. */
        $alias = $mk ? $mk[0] : null;
        if (is_integer($alias)) {
            $alias = $this->modelTableName($models[$alias]);
        }

        // If no fields are specified, all fields of all tables (or sub-queries) are generated with aliases
        if (is_null($fields)) {
            $fields = $this->allModelFields($models);
        } else {
            if (!is_array($fields)) {
                $fields = array($fields);
            }
            if ($forceAlias) {
                $fields = array_map(function ($f) use ($alias) {
                    if (!is_string($f)) {
                        return $f;
                    }
                    if (str_starts_with($f, "'")) {
                        return $f;
                    }
                    if (str_starts_with($f, '(')) {
                        return $f;
                    }
                    if (strpos($f, '.')) {
                        return $f;
                    }
                    return $alias . '.' . $f;
                }, $fields);
            }
        }

        if (!is_array($fields)) {
            $fields = array($fields);
        }
        $number = count($fields);
        $prefix = $forceAlias ? $alias : null;
        $aliases = array_keys($fields);
        return implode(', ', array_map(function ($f, $a, $i) use ($prefix, $fields) {
            $db = $this;
            $output = is_integer($a) ? '' : $a;
            // Auto output alias-prefixed field-name if similar field-name exists before it's index
            if (!$output && is_scalar($f) && strpos($f, '.')) {
                $field_name = AppHelper::substring_after($f, '.', true);
                // Search for the position of the occurrence of the field_name, where no alias is present
                $pos = ArrayHelper::array_find_key($fields, function ($item, $alias) use ($f, $field_name) {
                    if (!is_numeric($alias)) {
                        return false;
                    }
                    return $item !== $f && $field_name == AppHelper::substring_after($item, '.', true);
                });
                if (is_numeric($pos) && $pos < $i) {
                    $output = str_replace('.', '_', $f);
                }
            }
            try {
                return $db->buildFieldName($f, $prefix, $output);
            } catch (Exception $e) {
                $definition = is_string($f) ? $f : (is_array($f) ? json_encode($f) : get_debug_type($f));
                throw new Exception("Invalid field name definition '$definition'", 0, $e);
            }
        }, $fields, $aliases, array_keys($aliases)));
    }

    /**
     * Returns a safe field name by rules of the connection database with optional alias
     * Processes .-notations
     * Does not check the model
     *
     * Possible names: fieldName, tableAlias.fieldName, "fieldName", "tableAlias"."fieldName"
     *
     * @param array|string|Query $name -- quoted or unquoted field name with an optional table (-alias) prefix; or another expression or a subQuery with a single field
     * @param string|null $prefix -- optional table alias connected with '.'. If fieldName already has a prefix, alias will be ignored.
     * @param string|null $output -- optional output alias connected with 'AS'
     *
     * @return string
     * @throws Exception
     */
    public function buildFieldName(Query|array|string|Expression $name, ?string $prefix = null, ?string $output = null): string
    {
        return $this->buildFieldNameValue($name, $prefix) . ($output ? ' AS ' . $this->quoteSingleName($output) : '');
    }

    /**
     * Returns a safe field name by rules of the connection database without an alias
     *
     * @param array|string|Query|int $name field name quoted or unquoted with an optional table part; or another expression
     * @param string|null $prefix -- optional table alias connected with '.'. If the field name already has a prefix, alias will be ignored.
     *
     * @return float|int|array|string
     * @throws Exception
     */
    public function buildFieldNameValue(array|string|Query|int|Expression $name, ?string $prefix = null): float|int|array|string
    {
        if (is_array($name)) {
            return $this->buildExpression($name, $prefix);
        }
        if ($name instanceof Query) {
            $field = '(' . $name->buildSelect() . ')';
            $this->_params = array_merge($this->_params, $name->params);
            return $field;
        }
        if ($name instanceof Expression) {
            return $name->sql;
        }
        if (is_object($name)) {
            throw new Exception('invalid field definition');
        }
        if (is_int($name)) {
            return $name;
        }
        if ($name == '?' || preg_match('/^:\w+$/', $name)) {
            return $name;
        }
        if (str_starts_with($name, "'") && str_ends_with($name, "'")) {
            $this->assertRawAllowed($name);
            return $name;
        }
        if (str_starts_with($name, '(') && str_ends_with($name, ')')) {
            $this->assertRawAllowed($name);
            return $name;
        }
        if (!str_contains($name, '.') && $prefix) {
            $name = $prefix . '.' . $name;
        }
        return $this->quoteFieldName($name);
    }

    /**
     * Quotes table- or fieldName (vendor-specific)
     * If the name is already quoted, returns the name.
     *
     * @param string $name
     *
     * @return string the quoted name
     * @throws Exception -- if the name contains the delimiter
     */
    public function quoteSingleName(string $name): string
    {
        $name = trim($name);
        if ($name == '*') {
            return $name;
        }
        $delimiter = $this->connection->quoteIdentifier('_'); // delimiter[0] and delimiter[2] are used.
        $delimited = strlen($name) > 2 && substr($name, 0, 1) == $delimiter[0] && substr($name, -1) == $delimiter[2];
        $bareName = $delimited ? substr($name, 1, -1) : $name;
        if (str_contains($bareName, $delimiter[0]) || str_contains($bareName, $delimiter[2])) {
            throw new Exception("Invalid field name ($name)");
        }
        if ($delimited) {
            return $name;
        }
        return $this->connection->quoteIdentifier($name);
    }

    /**
     * Returns the last error occurred in the last executed statement, if any.
     * The error message is a ';'-separated PDO errorInfo structure.
     * The ANSI-code '00000' in the first tag indicates success.
     *
     * @param bool $fromPdo -- read error from connected PDO, ignore last stmt
     * @return string|null -- "ANSI-code; driver-code; driver-message" or null if no statement available.
     */
    public function lastError(bool $fromPdo = false): ?string
    {
        if ($fromPdo) {
            return implode('; ', $this->connection->pdo->errorInfo());
        }
        return $this->stmt ? implode('; ', $this->stmt->errorInfo()) : null;
    }

    /**
     * Adds a LIKE-type filtering rule to the query if value is not empty
     *
     * @param int|string|null $value
     * @param string $field
     * @return static
     */
    public function filterLike(int|string|null $value, string $field): static
    {
        if ($value !== '' && $value !== null) {
            $patternName = AppHelper::toNameID($field, '_', '');
            $patternExpression = ['concat()', new Expression("'%'"), ['lower()', ':' . $patternName], new Expression("'%'")];
            $this->andWhere(['LIKE', ['lower()', $field], $patternExpression], [$patternName => $value]);
        }
        return $this;
    }

    /**
     * Adds an equal-type filtering rule to the query if the value is not empty
     *
     * @param int|string|null $value
     * @param string $field
     * @return static
     */
    public function filterIs(int|string|null $value, string $field): static
    {
        if ($value !== '' && $value !== null) {
            $this->andWhere([$field => $value]);
        }
        return $this;
    }

    /**
     * Adds an "In-the-referred-table" type filtering rule to the query, if value is not empty
     * The searched foreign field can only be an SQL field. To use virtual field, see {@see filterInReferredModel}
     *
     * @param string|null $value -- the value to find in the "name" field of the referred Model
     * @param string $field -- the field referring to the foreign model
     * @param string|Model $foreignClass -- the referred Model
     * @param string $foreignValueField -- the "name" field to search in the foreign table
     * @param string|null $foreignIdField -- default is the primary key: works only with a single primary key
     * @return static
     * @throws Exception
     */
    public function filterInReferred(
        ?string $value,
        string $field,
        Model|string $foreignClass,
        string $foreignValueField,
        ?string $foreignIdField = null
    ): static {
        if ($value !== '' && $value !== null) {
            if (!$foreignIdField) {
                $foreignIdField = $foreignClass::primaryKey();
            }
            $patternName = AppHelper::toNameID($field, '_', '');
            $patternExpression = ['concat()', new Expression("'%'"), ['lower()', ':' . $patternName], new Expression("'%'")];
            $candidatesQuery = $foreignClass::createQuery()
                ->where(['LIKE', ['lower()', $foreignValueField], $patternExpression],
                    [$patternName => $this->literal($value)])
                ->select($foreignIdField);
            $this->andWhere(['IN', $field, array_map(fn($v) => $this->quotedLiteral($v), $candidatesQuery->column)]);
        }
        return $this;
    }

    /**
     * Adds an "In-the-referred-table" type filtering rule to the query if the value is not empty.
     * Works with virtual fields but loads the entire referred table, so use it only with small datasets.
     * The comparison method is "value is substring of the value of $foreignValueField" in a case-insensitive manner and UTF8-safe.
     * The searched foreign field can be a virtual field, unlike in {@see filterInReferred}
     *
     * @param string|null $value -- the value to find in the "name" ($foreignValueField) field of the referred Model
     * @param string $field -- the field referring to the foreign model
     * @param string|Model $foreignClass -- the referred Model
     * @param string $foreignValueField -- the "name" field to search in the foreign model (can also be a virtual field)
     * @param string|null $foreignIdField -- default is the primary key: works only with a single primary key
     * @return static
     * @throws ReflectionException
     * @throws Exception
     */
    public function filterInReferredModels(
        ?string $value,
        string $field,
        string|Model $foreignClass,
        string $foreignValueField,
        ?string $foreignIdField = null
    ): static {
        if ($value !== '' && $value !== null) {
            if (!$foreignIdField) {
                $foreignIdField = $foreignClass::primaryKey()[0];
            }
            $referenceValues = [];
            foreach ($foreignClass::getAll() as $referredModel) {
                if (mb_strpos(mb_strtolower($referredModel->$foreignValueField), mb_strtolower($value)) !== false) {
                    $referenceValues[] = $referredModel->$foreignIdField;
                }
            }
            return $this->andWhere(['IN', $field, array_map(fn($v) => $this->quotedLiteral($v), $referenceValues)]);
        }
        return $this;
    }

    /**
     * Adds a new filter condition for a date field based on value format if the value is not empty.
     *
     * Available value formats:
     * - `< date` -- must be before the given date
     * - `> date` -- must be after the given date
     * - `date < date`
     * - `date - date`
     * - `date -- date` -- must be between the two dates
     * - `date pattern` -- matches as subpattern on the date values
     *
     * where datetime must be in ISO format
     *
     * @param string|null $value
     * @param string|Query|array $field
     * @return $this
     * @throws Exception
     */
    public function filterDateRange(?string $value, string|Query|array $field): static
    {
        if ($value) {
            $this->andWhere($this->dateRangeCondition($field, $value));
        }
        return $this;
    }

    /**
     * Returns a new condition for a date field based on value format.
     *
     * Available value formats:
     * - `< date`
     * - `> date`
     * - `date < date`
     * - `date - date`
     * - `date -- date`
     * - `date pattern`
     *
     * where datetime must be in ISO format
     *
     * @param string|Query|array $field -- name of the field or subexpression to create condition on
     * @param string $value -- the datetime value to compare
     *
     * @return array
     * @throws Exception
     */
    public function dateRangeCondition(string|Query|array $field, string $value): array
    {
        $dp = '\d{4}-\d{2}-\d{2}';
        $value = trim($value);
        $shortcuts = [
            // Year only
            '~^<\s*(\d{4})$~' => '< $1-01-01',
            '~^(<=|-\s+|--)\s*(\d{4})$~' => '$1 $2-12-31',
            '~^>\s*(\d{4})$~' => '> $1-12-31',
            '~^>=\s*(\d{4})$~' => '>= $1-01-01',
            '~^(\d{4})(\s*--|\s+-)$~' => '$1-01-01 $2',
            '~^(\d{4})(\s*--|\s+-)\s*(\d{4})$~' => '$1-01-01 $2 $3-12-31',
            // Year and month
            '~^<\s*(\d{4}-\d{2})$~' => '< $1-01',
            '~^(<=|-\s+|--)\s*(\d{4}-\d{2})$~' => '$1 $2-31',
            '~^>\s*(\d{4}-\d{2})$~' => '> $1-31',
            '~^>=\s*(\d{4}-\d{2})$~' => '>= $1-01',
            '~^(\d{4}-\d{2})(\s*--|\s+-)$~' => '$1-01 $2',
            '~^(\d{4}-\d{2})(\s*--|\s+-)\s*(\d{4}-\d{2})$~' => '$1-01 $2 $3-31',
            // Month length correction
            '~-02-31~' => '-02-28',
            '~-04-31~' => '-04-30',
            '~-06-31~' => '-06-30',
            '~-09-31~' => '-09-30',
            '~-11-31~' => '-11-30',
        ];
        // Replaces matching shortcut date expressions with the corresponding complete date expression
        foreach ($shortcuts as $shortcut => $replacement) {
            $value = preg_replace($shortcut, $replacement, $value);
        }
        // "<, <=, >= date" formats.
        if (preg_match('~^(<=?|>=)\s*(' . $dp . ')$~', $value, $mm)) {
            $d = trim($mm[2]);
            if ($d) {
                return [$mm[1], $field, $this->quotedLiteral($d)];
            }
        } // "> date" formats
        elseif (preg_match('~^>\s*(' . $dp . ')$~', $value, $mm) || preg_match(
                '~^(' . $dp . ')(\s*<|\s+-|\s*--)$~',
                $value,
                $mm
            )) {
            $d = trim($mm[1]);
            if ($d) {
                return ['>', $field, $this->quotedLiteral($d)];
            }
        } // "date -- date" formats
        elseif (preg_match('~^(' . $dp . ')(\s*<\s*|\s+-\s+|\s*--\s*)(' . $dp . ')$~', $value, $mm)) {
            $d1 = trim($mm[1]);
            $d2 = trim($mm[3]);
            if ($d1 && $d2) {
                return [
                    'and',
                    ['>', $field, $this->quotedLiteral($d1)],
                    ['<', $field, $this->quotedLiteral($d2)]
                ];
            }
        }

        // Default: pattern ~ formatted date
        return ['rlike', $field, $this->quotedLiteral($value)];
    }

    /**
     * Adds a filtering condition for a specific column and allow the user to choose a filter operator.
     *
     * It adds an additional WHERE condition for the given field and determines the comparison operator
     * based on the first few characters of the given value.
     * The condition is added in the same way as in [[andFilterWhere]] so [[isEmpty()|empty values]] are ignored.
     * The new condition and the existing one will be joined using the `AND` operator.
     *
     * The comparison operator is intelligently determined based on the first few characters in the given value.
     * In particular, it recognizes the following operators if they appear as the leading characters in the given value:
     *
     * - `<`: the column must be less than the given value.
     * - `>`: the column must be greater than the given value.
     * - `<=`: the column must be less than or equal to the given value.
     * - `>=`: the column must be greater than or equal to the given value.
     * - `<>`: the column must not be the same as the given value.
     * - `=`: the column must be equal to the given value.
     * - `# - #`: the column must be between the given values (including).
     * - `# < #`: the column must be between the given values (excluding).
     * - If none of the above operators is detected, `=` will be used.
     *
     * @param string $value the column value optionally prepended with the comparison operator.
     * @param string|Query|array $field the column name or subexpression
     * @return static The query object itself
     */
    public function filterCompare(string $value, string|Query|array $field): static
    {
        if ($value === '') {
            return $this;
        }
        if (preg_match('~^\s*(\d+)\s*--?\s*(\d+)\s*$~', $value, $matches)) {
            return $this->andWhere(
                [
                    'between',
                    $field,
                    $this->quotedLiteral($matches[1]),
                    $this->quotedLiteral($matches[2])
                ]
            );
        }
        if (preg_match('~^\s*(\d+)\s*<\s*(\d+)\s*$~', $value, $matches)) {
            return $this->andWhere(['>', $field, $this->quotedLiteral($matches[1])])->andWhere(
                ['<', $field, $this->quotedLiteral($matches[2])]
            );
        }
        if (preg_match('/^(<>|>=|>|<=|<|=)/', $value, $matches)) {
            $operator = $matches[1];
            $value = substr($value, strlen($operator));
        } else {
            $operator = '=';
        }
        return $this->andWhere([$operator, $field, $this->quotedLiteral($value)]);
    }
}
