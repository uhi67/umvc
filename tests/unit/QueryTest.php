<?php
/** @noinspection PhpIllegalPsrClassPathInspection */
/** @noinspection SqlResolve */

namespace unit;

use app\models\Course;
use app\models\User;
use Codeception\Test\Unit;
use DateTime;
use educalliance\umvc\App;
use educalliance\umvc\Model;
use educalliance\umvc\models\Migration;
use educalliance\umvc\Query;
use Exception;
use Throwable;
use UnitTester;

require_once dirname(__DIR__) . '/_data/testapp/models/User.php';
require_once dirname(__DIR__) . '/_data/testapp/models/Course.php';

/**
 * Testing the SQL builder and the fetch methods of Query with the models of the test application
 * (tables `user`, `course`, `migration`)
 */
class QueryTest extends Unit
{
    private const UID_PATTERN = 'querytest%@umvc-test.test';

    protected UnitTester $tester;

    public Query $query;
    private static ?Query $_query = null;

    /**
     * @throws Exception
     */
    protected function _before()
    {
        if (!self::$_query) {
            self::$_query = Course::createQuery(); // Query must have a modelClass to build joins
            // prebuild to access innerParams after partial builds (otherwise access will rebuild and delete)
            self::$_query->build();
        }
        $this->query = self::$_query;
    }

    public function testQuoteValue()
    {
        $connection = $this->query->connection;
        $this->assertSame("'alma'", $connection->quoteValue('alma'));
        $this->assertSame("'it\\'s'", $connection->quoteValue("it's"));
        $this->assertSame("''", $connection->quoteValue(''));
        $this->assertSame("NULL", strtoupper($connection->quoteValue(null)));
    }

    /**
     * @dataProvider provQuoteSingleName
     * @throws Exception
     */
    public function testQuoteSingleName($expected, $fieldName, $exception = false)
    {
        if ($exception) {
            $this->expectException(Exception::class);
        }
        $this->assertEquals($expected, $this->query->quoteSingleName($fieldName));
    }

    public static function provQuoteSingleName(): array
    {
        return [
            ['`table`', 'table'],
            ['`table`', '`table`'],             // Detects existing surrounding delimiters
            ['`table`', 'table`', true],        // Inner delimiter throws an exception
            ['`schema.table`', 'schema.table'], // Note: not detects .-structures
        ];
    }

    /**
     * @dataProvider provQuoteIdentifier
     * @throws Exception
     */
    public function testQuoteIdentifier($expected, $fieldName)
    {
        $this->assertEquals($expected, $this->query->quoteFieldName($fieldName));
    }

    public static function provQuoteIdentifier(): array
    {
        return [
            ['`table`', '`table`'],
            ['`schema`.`table`', 'schema.table'],
            ['`schema`.`table`', '`schema`.`table`'],
            ['`schema`.`table`.`field`', 'schema.table.field'],
            ['`schema`.`table`.`field`', '`schema`.`table`.`field`'],
        ];
    }

    /**
     * @dataProvider provBuildExpression
     * @param string $expected -- expected SQL result or exception message
     * @param mixed $expression -- the expression string or array
     * @param string|null $exceptionClass -- the expected exception or null if no exception is expected
     * @param array|null $params -- the expected generated parameters
     * @throws Exception
     */
    public function testBuildExpression($expected, $expression, $exceptionClass = null, $params = null)
    {
        $this->query->resetParams();
        if ($exceptionClass === null) {
            $this->assertEquals($expected, $this->query->buildExpression($expression));
            if ($params) {
                $this->assertEquals($params, $this->query->params);
            }
        } else {
            try {
                $this->query->buildExpression($expression);
                $this->fail('Exception expected');
            } catch (Throwable $e) {
                $this->assertEquals($expected, $e->getMessage());
                $this->assertInstanceOf($exceptionClass, $e);
            }
        }
    }

    public static function provBuildExpression(): array
    {
        return [ // $expected, $expression, $exceptionClass, $params
            ["''", ''], // Empty string
            ['1', 1],
            ["'1'", '1'], // Numeric string passed as a string (not a field name)
            ["'2022-02-22 20:22:02'", new DateTime('2022-02-22 20:22:02')],
            ['(a=1)', '(a=1)'],
            ['`fieldName`', '`fieldName`'], // Already quoted fieldName
            ['`a=1`', 'a=1'], // Un-parenthesized and unquoted strings are considered as field names
            ["`a` = 'b'", ['=', '`a`', "'b'"]],
            ["(a) = (b+1)", ['=', '(a)', '(b+1)']],
            ['`a` = `b`', ['=', 'a', 'b']],
            10 => ['(a=2) AND `b` = :_p1', ['AND', '(a=2)', ['b' => 'string']], null, ['_p1' => 'string']],
            [
                '(a=2) AND (`b` = :_p1 OR `c` = :_p2 AND `d` = :_p3)',
                ['AND', '(a=2)', ['OR', ['b' => 2], ['c' => 3, 'd' => 4]]],
                null,
                ['_p1' => 2, '_p2' => 3, '_p3' => 4]
            ],
            ['`a` = :_p1 AND `b` = :_p2', ['a' => 12, 'b' => 'c'], null, ['_p1' => 12, '_p2' => 'c']],
            ['`a` = :_p1 AND `b` IS NULL', ['a' => 13, 'b' => null], null, ['_p1' => 13]],
            14 => ['TRUE', [['OR', ['TRUE'], ['a' => 23]]]],
            ['TRUE', [['OR', true, false]]],
            ['FALSE', [['OR', ['FALSE'], ['FALSE']]]],
            ['FALSE', ['OR']],
            ['`a` IN (1, 2, 3) AND `a` = 49', [['IN', 'a', [1, 2, 3]], ['=', 'a', 49]]],
            ['FALSE', ['IN', 'a', []]],
            ['FALSE', [['IN', 'a', []], ['=', 'a', 49]]],
            ['TRUE', [[]]],
            ['TRUE', ['AND']],
            ['TRUE', ['AND', ['TRUE']]],
            ['TRUE', ['AND', ['TRUE'], ['TRUE']]],
            ['Operator `=` requires 2 operand', ['='], Exception::class],
            ["1 + 2 + 'a' + `b`.`c`", ['+', 1, 2, "'a'", '`b`.`c`']],
            ["1 + 2 + 'a' + `b`", ['+', 1, 2, "'a'", 'b']],
            ['`a` IS NOT NULL', ['IS NOT NULL', '`a`']],
            ['Operator `IS NOT NULL` requires exactly one operand', ['IS NOT NULL', '`a`', 2], Exception::class],
        ];
    }

    /**
     * @dataProvider provBuildExpressionList
     * @throws Exception
     */
    public function testBuildExpressionList($expected, $expressionList, $alias)
    {
        $this->assertEquals($expected, $this->query->buildExpressionList($expressionList, $alias));
    }

    public static function provBuildExpressionList(): array
    {
        return [
            // $expected, $expressionList, $alias
            ["2, 3", [2, 3], null],
            ['`b`.`alma`, `a`.`alma`', ['alma', 'a.alma'], 'b'],
        ];
    }

    /**
     * @dataProvider provBuildFieldName
     * @throws Exception
     */
    public function testBuildFieldName($name, $prefix, $output, $expected)
    {
        $this->assertEquals($expected, $this->query->buildFieldName($name, $prefix, $output));
    }

    public static function provBuildFieldName(): array
    {
        return [
            ['field', null, null, '`field`'],
            ['table.field', null, null, '`table`.`field`'],
            ['field', 'table', null, '`table`.`field`'],
            ['field', 'table', 'f', '`table`.`field` AS `f`'],
            ["'literal'", null, 'b', "'literal' AS `b`"],
            ["'literal'", 'table1', 'b', "'literal' AS `b`"],
            ["(expression)", 'a', null, "(expression)"],
            [':param1', null, null, ':param1'],
            ['?', null, 'e', '? AS `e`'],
            [['host()', 'range'], 'ip', 'f', 'host(`ip`.`range`) AS `f`'],
        ];
    }

    /**
     * @throws Exception
     */
    public function testBuildFieldNameFromQuery()
    {
        $name = User::createQuery()->select([['count()', 'id']]);
        $this->assertEquals(
            '(SELECT count(`id`) FROM `user`) AS `output`',
            $this->query->buildFieldName($name, 'prefix', 'output')
        );
    }

    /**
     * @dataProvider provBuildFieldNames
     * @throws Exception
     */
    public function testBuildFieldNames($models, $fields, $expected_number, $expected_sql)
    {
        $result = $this->query->buildFieldNames($models, $fields, $number);
        $this->assertEquals($expected_number, $number);
        $this->assertEquals($expected_sql, $result);
    }

    public static function provBuildFieldNames(): array
    {
        return [
            // Simple field name of a single table
            [[Course::class], ['title'], 1, '`title`'],

            // Field names of multiple tables with aliases
            [
                [Course::class, 't' => User::class],
                ['title', 'teacher_name' => 't.name'],
                2,
                '`course`.`title`, `t`.`name` AS `teacher_name`'
            ],
            [
                ['c' => Course::class, 't' => User::class],
                ['title', 'teacher_name' => 't.name'],
                2,
                '`c`.`title`, `t`.`name` AS `teacher_name`'
            ],

            // Literal value with alias as field
            [[Course::class], ['title', 'type' => '(\'type1\')'], 2, '`title`, (\'type1\') AS `type`'],

            // Expression as field with alias
            [
                [Course::class],
                [
                    'deadline' => ['coalesce()', 'deadline', 'r.deadline'],
                    'id1' => ['-', 'id', 1],
                    'param' => '?',
                ],
                3,
                'coalesce(`deadline`, `r`.`deadline`) AS `deadline`, `id` - 1 AS `id1`, ? AS `param`'
            ],

            // Automatic output alias if fieldName is not unique
            [
                [User::class],
                ['name', 'user2.name'],
                2,
                '`name`, `user2`.`name` AS `user2_name`'
            ],
        ];
    }

    /**
     * An invalid field definition is reported with the definition
     */
    public function testBuildFieldNamesInvalid()
    {
        try {
            $this->query->buildFieldNames([Course::class], ['title', ['NO_SUCH_OPERATOR']], $number);
            $this->fail('Exception expected');
        } catch (Exception $e) {
            $this->assertEquals('Invalid field name definition \'["NO_SUCH_OPERATOR"]\'', $e->getMessage());
        }
    }

    /**
     * @dataProvider provBuildValues
     * @throws Exception
     */
    public function testBuildValues($expected, $values, $number)
    {
        if (isset($values[0]) && $values[0] == 'Query') {
            /** @var Model $modelClass */
            $modelClass = $values[1];
            $values = $modelClass::createQuery($values[2]);
        }
        $this->assertEquals($expected, $this->query->buildValues($values, $number));
    }

    public static function provBuildValues(): array
    {
        return [ // $expected, $values, $number
            // 2-dim array with auto-padding
            ["VALUES (12, 23)", [[12, 23]], null],
            ["VALUES ('alma', 'körte')", [['alma', 'körte']], 2],
            ["VALUES ('alma', NULL)", [['alma']], 2],
            ["VALUES ('alma', NULL),\n('banán', 'eper')", [['alma'], ['banán', 'eper']], 2],
            // plain string
            ['select id, null from datatype', 'select id, null from datatype', null],
            // sub-query
            ['SELECT `applied`, `name` FROM `migration`', ['Query', Migration::class, []], null],
        ];
    }

    /**
     * @dataProvider provBuildJoins
     * @throws Exception
     */
    public function testBuildJoins($expected, $definition, $params = null)
    {
        $this->query->resetParams(); // Reset remainders of previous partial build
        $this->query->joins = $definition;
        $alias = $this->query->normalizeAlias(); // standard part of building process before JOINS
        $this->assertEquals($expected, $this->query->buildJoins($this->query->modelClass, $alias, $this->query->joins));
        if ($params) {
            $this->assertEquals($params, $this->query->params);
        }
    }

    public static function provBuildJoins(): array
    {
        return [
            ['', []],
            // Literal condition without alias
            [
                ' LEFT JOIN `user` ON (user.id=course.teacher_id)',
                [[User::class, 'LEFT', '(user.id=course.teacher_id)']]
            ],
            // Using alias
            [
                ' LEFT JOIN `user` `t` ON (t.id=course.teacher_id)',
                ['t' => [User::class, 'LEFT', '(t.id=course.teacher_id)']]
            ],
            // In JOIN definition the top-level associative part always mean fieldNames only
            [
                ' LEFT JOIN `user` `t` ON `t`.`id` = `course`.`teacher_id`',
                ['t' => [User::class, 'LEFT', 't.id' => 'course.teacher_id']]
            ],
            // Note: the prefixes are automatic, from table first, foreign table next
            [
                ' LEFT JOIN `user` `t` ON `course`.`teacher_id` = `t`.`id`',
                ['t' => [User::class, 'LEFT', 'teacher_id' => 'id']]
            ],
            // In other expressions, the associative part always mean fieldName=>value pairs, here 'course.teacher_id' becomes a string value
            [
                ' LEFT JOIN `user` `t` ON `t`.`id` = :_p1',
                ['t' => [User::class, 'LEFT', ['t.id' => 'course.teacher_id']]],
                ['_p1' => 'course.teacher_id']
            ],
            // In inner expressions, the default table alias is the main FROM table.
            [
                ' LEFT JOIN `user` `t` ON `course`.`id` = :_p1',
                ['t' => [User::class, 'LEFT', ['id' => 23]]],
                ['_p1' => 23]
            ],
            // #7 Auto-alias in condition, multiple JOINS
            [
                ' LEFT JOIN `user` ON `course`.`teacher_id` = `user`.`id` INNER JOIN `migration` ON `user`.`name` = `migration`.`name`',
                [[User::class, 'LEFT', 'teacher_id' => 'id'], [Migration::class, 'INNER', 'user.name' => 'name']]
            ],
            // #8 Incremental auto-alias for multiple similar JOINS
            [
                ' LEFT JOIN `user` ON `course`.`teacher_id` = `user`.`id` ' .
                'LEFT JOIN `user` `user1` ON `course`.`created_by` = `user1`.`id` ' .
                'LEFT JOIN `user` `user2` ON `course`.`updated_by` = `user2`.`id`',
                [
                    [User::class, 'LEFT', 'teacher_id' => 'id'],
                    [User::class, 'LEFT', 'created_by' => 'id'],
                    [User::class, 'LEFT', 'updated_by' => 'id'],
                ]
            ],
        ];
    }

    /**
     * @dataProvider provBuildInsert
     * @throws Exception
     */
    public function testBuildInsert($expected, $fields, $values, $expectedParams = null)
    {
        if (isset($values[0]) && $values[0] == 'Query') {
            /** @var Model $modelClass */
            $modelClass = $values[1];
            $values = $modelClass::createQuery($values[2]);
        }

        $this->query->type = 'INSERT';
        $this->query->fields = $fields;
        $this->query->values = $values;
        $expected = preg_replace('/\s+/', ' ', $expected);
        $this->assertEquals($expected, preg_replace('/\s+/', ' ', $this->query->buildInsert()));
        if ($expectedParams) {
            $this->assertEquals($expectedParams, $this->query->params);
        }
    }

    public static function provBuildInsert(): array
    {
        return [ // $expected, $fields, $values, $expectedParams
            [
                // Case 0: literal values, single row -> parametrized query
                'INSERT INTO `course` (`title`, `teacher_id`, `deadline`) VALUES (:_p1, :_p2, :_p3)',
                ['title' => 'Title', 'teacher_id' => 23, 'deadline' => '2022-02-22'],
                null,
                ['_p1' => 'Title', '_p2' => 23, '_p3' => '2022-02-22'],
            ],
            [
                // Case 1: expression values, single row
                'INSERT INTO `course` (`title`, `teacher_id`, `deadline`) VALUES (\'Title\', 23, \'2022-02-22\')',
                null,
                ['title' => "'Title'", 'teacher_id' => 23, 'deadline' => "'2022-02-22'"],
            ],
            [
                // Case 2: literal values, multiple rows
                'INSERT INTO `course` (`title`, `teacher_id`, `deadline`) VALUES
                    (\'Title1\', 23, \'2022-02-22\'),
                    (\'Title2\', 45, \'1967-12-31\')',
                ['title', 'teacher_id', 'deadline'],
                [['Title1', 23, '2022-02-22'], ['Title2', 45, '1967-12-31']],
            ],
            [
                // Case 3: sub-query
                'INSERT INTO `course` (`title`, `teacher_id`, `created_at`)
                    SELECT `title`, `teacher_id`, CURRENT_TIMESTAMP FROM `course` WHERE `created_at` < 11223344',
                ['title', 'teacher_id', 'created_at'],
                [
                    'Query',
                    Course::class,
                    [
                        'fields' => ['title', 'teacher_id', ['CURRENT_TIMESTAMP']],
                        'where' => ['<', 'created_at', 11223344]
                    ]
                ],
                [],
            ],
        ];
    }

    /**
     * @dataProvider provBuildUpdate
     * @throws Exception
     */
    public function testBuildUpdate($expectedSql, $expectedParams, $values, $condition, $params)
    {
        $this->query->type = 'UPDATE';
        $this->query->from = null;
        $this->query->modelClass = Migration::class;
        $this->query->values = $values;
        $this->query->where = $condition;
        $this->query->params = $params;
        $this->assertEquals($expectedSql, $this->query->sql, print_r($this->query->getParams(), true));
        $this->assertEquals($expectedParams, $this->query->params);
    }

    public static function provBuildUpdate(): array
    {
        return [
            [
                'UPDATE `migration` SET `applied` = :v1 WHERE `name` = :_p1',
                ['v1' => 11223344, '_p1' => 'text_x'],
                ['applied' => ':v1'],
                ['name' => 'text_x'], // Auto-generated parameter
                ['v1' => 11223344], // User parameter
            ],
        ];
    }

    /**
     * @dataProvider provBuild
     * @param string $expected
     * @param Model|string $modelClass
     * @throws Exception
     */
    public function testBuild($expected, $modelClass, $fields, $joins, $condition)
    {
        $query = $modelClass::createQuery(['fields' => $fields, 'joins' => $joins, 'where' => $condition]);
        $this->assertEquals($modelClass, $query->modelClass);
        $this->assertEquals([$modelClass], $query->from);
        $this->assertEquals($expected, $query->sql);
    }

    public static function provBuild(): array
    {
        return [
            // $expected, $modelClass, $fields, $joins, $condition
            [
                'SELECT `course`.`id`, `creator`.`name` AS `creator_name`, concat(`course`.`title`, \' \', `course`.`deadline`) AS `name`, `t`.`name` AS `teacher` ' .
                'FROM `course` ' .
                'LEFT JOIN `user` `creator` ON `course`.`created_by` = `creator`.`id` ' .
                'LEFT JOIN `user` `t` ON `course`.`teacher_id` = `t`.`id` ' .
                'WHERE `course`.`deadline` IS NULL',
                Course::class,
                [
                    'id',
                    'creator_name' => 'creator.name',
                    'name' => ['concat()', 'title', "' '", 'deadline'],
                    'teacher' => 't.name'
                ],
                [
                    'creator' => [User::class, 'LEFT', 'created_by' => 'id'],
                    't' => [User::class, 'LEFT', 'teacher_id' => 'id']
                ],
                ['and', ['is null', 'deadline']],
            ],
            [
                'SELECT `title` FROM `course` WHERE `teacher_id`',
                Course::class,
                ['title'],
                [],
                ['AND', 'teacher_id']
            ],
            [
                'SELECT `course`.* FROM `course` LEFT JOIN `user` ON `course`.`teacher_id` = `user`.`id` ' .
                "WHERE lower(`user`.`name`) LIKE concat('%', lower(:teacher_name), '%')",
                Course::class,
                ['*'],
                [[User::class, 'LEFT', 'teacher_id' => 'id']],
                [
                    'LIKE',
                    ['lower()', 'user.name'],
                    ['concat()', "'%'", ['lower()', ':teacher_name'], "'%'"]
                ],
            ],
        ];
    }

    /**
     * @throws Exception
     */
    public function testBuildFromSubQuery()
    {
        $expected = 'SELECT `id`, (SELECT count(*) FROM `course` WHERE `teacher_id` = `user`.`id`) AS `courses` FROM `user` WHERE `name` = :_p1';
        $subQuery = Course::createQuery()->select([['count()', '*']])->where(['=', 'teacher_id', 'user.id']);
        $query = User::createQuery(['fields' => ['id', 'courses' => $subQuery], 'joins' => [], 'where' => ['name' => 'x']]);
        $this->assertEquals(User::class, $query->modelClass);
        $this->assertEquals([User::class], $query->from);
        $this->assertEquals($expected, $query->sql);
    }

    /**
     * @throws Exception
     */
    public function testClone()
    {
        $query = Migration::createQuery();
        $this->assertEquals(
            $config = [
                'connection' => $query->connection,
                'modelClass' => Migration::class,
                'type' => 'SELECT',
                'fields' => null,
                'from' => [Migration::class],
                'joins' => [],
                'where' => null,
                'groupBy' => [],
                'orders' => null,
                'offset' => null,
                'limit' => null,
                'values' => null,
                'indexField' => null,
                'params' => [],
                'sql' => null,
            ],
            $query->toArray()
        );
        $query1 = clone $query;
        $this->assertEquals($config, $query1->toArray());
    }

    /**
     * Fetch methods on real data
     *
     * @throws Exception
     */
    public function testFetch()
    {
        $teacher = null;
        User::deleteAll(['LIKE', 'uid', "'" . self::UID_PATTERN . "'"]);
        try {
            foreach (['C', 'A', 'B'] as $name) {
                $user = new User(['uid' => 'querytest' . $name . '@umvc-test.test', 'name' => 'QueryTest ' . $name]);
                $this->assertTrue($user->save(), App::$app->connection->lastError);
                $teacher ??= $user;
            }
            $condition = ['LIKE', 'uid', "'" . self::UID_PATTERN . "'"];

            $query = User::createQuery()->select('name')->where($condition);
            $this->assertEquals(3, $query->count);
            $this->assertEquals('QueryTest A', $query->orderBy('name')->scalar);
            // The query is rebuilt after change
            $this->assertEquals('QueryTest C', $query->orderBy([['name', Query::ORDER_DESC]])->scalar);
            $this->assertEquals(['QueryTest C', 'QueryTest B', 'QueryTest A'], $query->column);
            $this->assertEquals(['QueryTest B'], $query->offset(1)->limit(1)->column);

            // Models and arrays
            $users = User::createQuery()->where($condition)->orderBy('name')->all;
            $this->assertContainsOnlyInstancesOf(User::class, $users);
            $this->assertEquals('QueryTest A', $users[0]->name);
            $row = User::createQuery()->select(['uid', 'name'])->where($condition)->orderBy('name')->asArray()->one;
            $this->assertEquals(['uid' => 'querytestA@umvc-test.test', 'name' => 'QueryTest A'], $row);

            // Index field
            $users = User::createQuery()->where($condition)->indexedBy('uid')->all;
            $this->assertEqualsCanonicalizing(
                ['querytestA@umvc-test.test', 'querytestB@umvc-test.test', 'querytestC@umvc-test.test'],
                array_keys($users)
            );

            // Auto alias in ORDER BY if ambiguous
            $course = new Course(['title' => 'QueryTest course', 'teacher_id' => $teacher->id]);
            $this->assertTrue($course->save(), App::$app->connection->lastError);
            $query = Course::createQuery()->select('id')->join([User::class, 'LEFT', 'teacher_id' => 'id'])
                ->where(['user.id' => $teacher->id]);
            $query->orderBy('id');
            $this->assertEquals(1, $query->count);
            $this->assertEquals(
                'SELECT `course`.`id` FROM `course` LEFT JOIN `user` ON `course`.`teacher_id` = `user`.`id` WHERE `user`.`id` = :_p1 ORDER BY `course`.`id`',
                $query->sql
            );
            $this->assertEquals($course->id, $query->scalar);
        } finally {
            Course::deleteAll(['title' => 'QueryTest course']);
            User::deleteAll(['LIKE', 'uid', "'" . self::UID_PATTERN . "'"]);
        }
    }

    /**
     * @throws Exception
     */
    public function testCreateSelect()
    {
        $query = Query::createSelect(
            Course::class,
            ['id', 'title'],
            ['LIKE', 'title', ':pattern'],
            ['pattern' => '%Med%']
        );
        $this->assertEquals('SELECT `id`, `title` FROM `course` WHERE `title` LIKE :pattern', $query->sql);

        $query = Query::createSelect(Course::class, ['title'])
            ->join([User::class, 'LEFT', 'created_by' => 'id'])
            ->where(['LIKE', 'title', ':pattern'])
            ->orderBy([['title', Query::ORDER_DESC], [['coalesce()', 'deadline', "'2000-01-01'"], Query::ORDER_ASC]])
            ->bind(['pattern' => '%Med%']);
        $this->assertEquals(
            'SELECT `title` FROM `course` LEFT JOIN `user` ON `course`.`created_by` = `user`.`id` WHERE `title` LIKE :pattern ORDER BY `title` DESC, coalesce(`deadline`, \'2000-01-01\')',
            $query->sql
        );
    }

    /**
     * Testing conflict between generated parameter names of inner and outer select
     * @throws Exception
     */
    public function testInnerSelect()
    {
        $userQuery = User::createQuery()->select('id')->where(['name' => 'Teacher']);
        $query = Course::createQuery()->select('id')->where(['teacher_id' => $userQuery])->andWhere(['id' => 1]);
        $expected = 'SELECT `id` FROM `course` WHERE `teacher_id` IN ' .
            '(SELECT `id` FROM `user` WHERE `name` = :_p1) AND `id` = :_p2';
        $this->assertEquals($expected, $query->sql);
        $this->assertEquals(['_p1' => 'Teacher', '_p2' => 1], $query->params);
    }
}
