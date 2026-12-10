<?php
/** @noinspection PhpIllegalPsrClassPathInspection */

namespace unit;

use app\models\Course;
use app\models\User;
use Codeception\Test\Unit;
use DateTime;
use educalliance\umvc\App;
use educalliance\umvc\BaseModel;
use educalliance\umvc\FileCache;
use educalliance\umvc\Model;
use educalliance\umvc\models\Migration;
use educalliance\umvc\Query;
use Exception;
use PDO;
use ReflectionException;
use UnitTester;

require_once dirname(__DIR__) . '/_data/testapp/models/User.php';
require_once dirname(__DIR__) . '/_data/testapp/models/Course.php';

/**
 * Testing Model and BaseModel with the models of the test application (tables `user`, `course`, `migration`)
 */
class ModelTest extends Unit
{
    private const UID_PATTERN = 'modeltest%@umvc-test.test';

    protected UnitTester $tester;
    public App $app;
    private string $locale;

    /**
     * @throws Exception
     */
    protected function _before()
    {
        $this->app = App::$app;
        $this->locale = $this->app->locale;
        $this->app->locale = 'en-GB'; // Validation messages are compared in English
        $this->cleanup();
    }

    /**
     * @throws Exception
     */
    protected function _after()
    {
        $this->cleanup();
        $this->app->locale = $this->locale;
    }

    /**
     * Deletes the records created by the tests
     *
     * @throws Exception
     */
    private function cleanup(): void
    {
        $userIds = User::createQuery()->select('id')->where(['LIKE', 'uid', "'" . self::UID_PATTERN . "'"])->column;
        if ($userIds) {
            Course::deleteAll(['OR', ['teacher_id' => $userIds], ['created_by' => $userIds]]);
        }
        Course::deleteAll(['LIKE', 'title', "'ModelTest%'"]);
        User::deleteAll(['LIKE', 'uid', "'" . self::UID_PATTERN . "'"]);
    }

    /**
     * @throws Exception
     */
    private function createUser(string $name): User
    {
        $user = new User(['uid' => 'modeltest' . uniqid() . '@umvc-test.test', 'name' => $name]);
        $this->assertTrue($user->save(), $this->app->connection->lastError);
        return $user;
    }

    public function testShortName()
    {
        $this->assertEquals('User', User::shortName());
        $this->assertEquals('Course', Course::shortName());
    }

    public function testTableName()
    {
        $this->assertEquals('user', User::tableName()); // explicit
        $this->assertEquals('course', Course::tableName()); // default
        $this->assertEquals(['id'], Course::primaryKey());
        $this->assertEquals(['id'], Course::autoIncrement());
    }

    /**
     * @throws Exception
     */
    public function testAttributes()
    {
        $this->assertInstanceOf(FileCache::class, $this->app->cache);
        $this->assertEquals(['created_at', 'id', 'name', 'uid'], User::attributes());
        $this->assertEquals(
            ['created_at', 'created_by', 'deadline', 'id', 'teacher_id', 'title', 'updated_at', 'updated_by'],
            Course::attributes()
        );
        $this->assertTrue(Course::hasAttribute('title'));
        $this->assertFalse(Course::hasAttribute('teacher'));
        $this->assertEquals('varchar', strtolower(Course::tableMetaData()['title']['type'] ?? ''));
    }

    /**
     * @throws ReflectionException
     * @throws Exception
     */
    public function testSave()
    {
        $testName = 'test_x';
        $time = time();

        // Prepare (delete old)
        Migration::deleteAll(['name' => $testName]);

        $model = new Migration(['name' => $testName, 'applied' => $time]);
        $this->assertTrue($model->isNew);

        // INSERT
        $this->assertTrue($model->save(), $model->lastQuery->sql);
        $this->assertFalse($model->isNew);
        $this->assertEquals("INSERT INTO `migration` (`name`, `applied`) VALUES (:_p1, :_p2)", $model->lastQuery->sql);
        $this->assertEquals(['_p1' => $testName, '_p2' => $time], $model->lastQuery->params);

        // SELECT
        $query = Migration::createQuery();
        $this->assertEquals([Migration::class], $query->from);

        /** @var Migration $model */
        $model = Migration::getOne(['name' => $testName]);
        $this->assertNotNull($model);
        $this->assertEquals($testName, $model->name);
        $this->assertEquals($time, $model->applied);
        $this->assertEquals(
            'SELECT `applied`, `name` FROM `migration` WHERE `name` = :_p1 LIMIT 1',
            $model->lastQuery->sql
        );

        // UPDATE
        $model->applied = $time + 1;
        $this->assertEquals(['applied' => $time + 1], $model->getDirtyAttributes());
        $this->assertTrue($model->save());
        $this->assertEquals('UPDATE `migration` SET `applied` = :_m1 WHERE `name` = :_p1', $model->lastQuery->sql);

        // SELECT
        $model = Migration::getOne(['name' => $testName]);
        $this->assertEquals($testName, $model->name);
        $this->assertEquals($time + 1, $model->applied);

        // DELETE
        $this->assertSame(true, $model->delete());
        $this->assertEquals('DELETE FROM `migration` WHERE `name` = :_p1', $model->lastQuery->sql);

        // SELECT
        // - low-level check
        $sql = 'SELECT `applied`, `name` FROM `migration` WHERE `name` = :u1 LIMIT 1';
        $stmt = $this->app->connection->pdo->prepare($sql, [PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL]);
        $this->assertTrue($stmt->bindParam('u1', $testName));
        $stmt->execute();
        $this->assertFalse($stmt->fetch(PDO::FETCH_ASSOC));

        $query1 = Migration::createQuery()->connect($this->app->connection)->where(['name' => $testName])->limit(1);
        $this->assertEquals('SELECT `applied`, `name` FROM `migration` WHERE `name` = :_p1 LIMIT 1', $query1->sql);
        $this->assertNull($query1->getOne(), $query1->sql);

        $this->assertNull(Migration::getOne(['name' => $testName]));
    }

    /**
     * @throws Exception
     */
    public function testAutoIncrementAndGetAll()
    {
        $user1 = $this->createUser('ModelTest B');
        $user2 = $this->createUser('ModelTest A');
        $this->assertGreaterThan(0, $user1->id);
        $this->assertGreaterThan($user1->id, $user2->id);

        $users = User::getAll(['id' => [$user1->id, $user2->id]], 'name');
        $this->assertCount(2, $users);
        $this->assertContainsOnlyInstancesOf(User::class, $users);
        $this->assertEquals(['ModelTest A', 'ModelTest B'], array_map(fn($user) => $user->name, $users));

        $this->assertEquals($user1->uid, User::getOne($user1->id)->uid);
        $this->assertEquals($user1->uid, User::getOne(['uid' => $user1->uid])->uid);

        // A null condition results null, even if the table is not empty
        $this->assertNull(User::getOne());
        $this->assertNull(User::getOne(null));
        // A null foreign key refers to no record
        $course = new Course(['title' => 'ModelTest no teacher']);
        $this->assertNull($course->teacher);
        // The first record without a condition
        $this->assertInstanceOf(User::class, User::createQuery()->one);
    }

    /**
     * @throws Exception
     */
    public function testGetIdsAndTexts()
    {
        $user1 = $this->createUser('ModelTest 1');
        $user2 = $this->createUser('ModelTest 2');
        $idsAndTexts = User::getIdsAndTexts();
        $this->assertEquals('ModelTest 1', $idsAndTexts[$user1->id]);
        $this->assertEquals('ModelTest 2', $idsAndTexts[$user2->id]);
        $this->assertEquals($user2->uid, User::getIdsAndTexts('uid')[$user2->id]);
    }

    /**
     * @throws Exception
     */
    public function testValidate()
    {
        // Mandatory
        $course = new Course(['deadline' => '2021-12-25']);
        $this->assertFalse($course->validate());
        $this->assertEquals(['title' => ['is mandatory']], $course->errors);
        $this->assertTrue($course->hasError());

        // Validation of the given attributes only
        $this->assertTrue($course->validate(['deadline']));
        $this->assertInstanceOf(DateTime::class, $course->deadline);

        // Non-existing reference
        $course = new Course(['title' => 'ModelTest invalid', 'teacher_id' => 999999999]);
        $this->assertFalse($course->validate());
        $this->assertEquals(['teacher_id' => ['refers to a non-existing record']], $course->errors);

        // Pattern
        $user = new User(['uid' => 'not an eppn', 'name' => 'ModelTest']);
        $this->assertFalse($user->validate());
        $this->assertArrayHasKey('uid', $user->errors);

        // Unique
        $existing = $this->createUser('ModelTest existing');
        $user = new User(['uid' => $existing->uid, 'name' => 'ModelTest duplicate']);
        $this->assertFalse($user->validate());
        $this->assertArrayHasKey('uid', $user->errors);
        // The existing record itself is valid
        $this->assertTrue(User::getOne($existing->id)->validate());

        // Valid
        $course = new Course(['title' => 'ModelTest valid', 'teacher_id' => $existing->id]);
        $this->assertTrue($course->validate(), json_encode($course->errors));
        $this->assertFalse($course->hasError());
    }

    /**
     * Multiple-field uniqueness given as a global rule
     *
     * @throws Exception
     */
    public function testValidateUniqueMultipleFields()
    {
        $teacher = $this->createUser('ModelTest teacher');
        $other = $this->createUser('ModelTest other teacher');
        $course = new UniqueCourse(['title' => 'ModelTest unique', 'teacher_id' => $teacher->id]);
        $this->assertTrue($course->validate(), json_encode($course->errors));
        $this->assertTrue($course->save(), $this->app->connection->lastError);

        // The same combination is invalid, the error is added to all fields
        $duplicate = new UniqueCourse(['title' => 'ModelTest unique', 'teacher_id' => $teacher->id]);
        $this->assertFalse($duplicate->validate());
        $this->assertEquals([
            'title' => ['Course Title, Teacher must be unique'],
            'teacher_id' => ['Course Title, Teacher must be unique'],
        ], $duplicate->errors);

        // A different combination is valid
        $this->assertTrue((new UniqueCourse(['title' => 'ModelTest unique', 'teacher_id' => $other->id]))->validate());
        // A null value skips the check
        $this->assertTrue((new UniqueCourse(['title' => 'ModelTest unique', 'teacher_id' => null]))->validate());
        // The saved record itself is valid
        $this->assertTrue(UniqueCourse::getOne($course->id)->validate());
    }

    /**
     * @throws ReflectionException
     * @throws Exception
     */
    public function testReferencedValue()
    {
        $teacher = $this->createUser('ModelTest Teacher');
        $values = ['title' => 'ModelTest Course', 'teacher_id' => $teacher->id];
        $course = new Course($values);
        $this->assertTrue($course->isNew);
        $this->assertEquals($values, $course->getDirtyAttributes());
        $this->assertTrue($course->save(), $this->app->connection->lastError);

        // Population of the primary key field
        $this->assertGreaterThan(0, $course->id);
        $this->assertEquals([], $course->getDirtyAttributes());

        $course = Course::getOne($course->id);
        $this->assertEquals($teacher->id, $course->teacher->id);
        $this->assertEquals('ModelTest Teacher', $course->teacher->name);
        $this->assertEquals('ModelTest Teacher', $course->{'teacher.name'});
        $this->assertTrue(isset($course->{'teacher.name'}));

        // Reference set to null on delete (foreign key action)
        $this->assertTrue($teacher->delete());
        $course = Course::getOne($course->id);
        $this->assertNull($course->teacher_id);
        $this->assertNull($course->teacher);
        $this->assertNull($course->{'teacher.name'});
    }

    /**
     * Saving a model must invalidate the cached values of the model
     *
     * @throws ReflectionException
     * @throws Exception
     */
    public function testCachedValues()
    {
        $id = $this->createUser('ModelTest Cached')->id;

        // read back via cache
        $user = User::getOne($id);
        // change value
        $user->name = 'ModelTest Cached Changed';
        // Save should delete the related values from the cache
        $this->assertTrue($user->save(), $this->app->connection->lastError);

        // reread via cache. The modified value should show up
        $this->assertEquals('ModelTest Cached Changed', User::getOne($id)->name);
    }

    /**
     * @throws Exception
     */
    public function testUpdateAllDeleteAll()
    {
        $user1 = $this->createUser('ModelTest U1');
        $user2 = $this->createUser('ModelTest U2');
        $this->assertTrue(User::updateAll(['name' => 'ModelTest Updated'], ['id' => [$user1->id, $user2->id]]));
        $this->assertEquals(
            ['ModelTest Updated', 'ModelTest Updated'],
            User::createQuery()->select('name')->where(['id' => [$user1->id, $user2->id]])->column
        );
        $this->assertTrue(User::deleteAll(['id' => [$user1->id, $user2->id]]));
        $this->assertNull(User::getOne($user1->id));
    }

    /**
     * @dataProvider provValidateDate
     * @throws Exception
     */
    public function testValidateDate($value, $expected)
    {
        $testModel = new TestModel(['deadline' => $value]);
        $this->assertTrue($testModel->validate(['deadline']),
            isset($testModel->errors['deadline']) ? $testModel->errors['deadline'][0] : '');
        $this->assertEquals($expected, $testModel->deadline->format('Y-m-d'));
    }

    public static function provValidateDate(): array
    {
        return [
            ['2021-12-25', '2021-12-25'], // ISO
            ['12/25/2021', '2021-12-25'], // English
            ['2021. 12. 25.', '2021-12-25'], // Czech and Hungarian
            ['2021.12.25.', '2021-12-25'], // Czech and Hungarian short
            ['2021.12.25', '2021-12-25'], // Czech and Hungarian shorter
            ['25.12.2021', '2021-12-25'], // German
            // French, Italian dates are misinterpreted due to conflict with english (US) format
            ['25/12/2021', '2023-01-12'],
        ];
    }

    /**
     * @throws Exception
     */
    public function testValidateInvalidDate()
    {
        $testModel = new TestModel(['deadline' => 'not a date']);
        $this->assertFalse($testModel->validate());
        $this->assertEquals(['deadline' => ['is invalid date']], $testModel->errors);
    }

    /**
     * @dataProvider provOrderDef
     * @throws Exception
     */
    public function testOrderDef($expected, $formValue, $orderDefinitions, $exception = null)
    {
        if ($exception) {
            $this->expectException($exception);
        }
        $this->assertEquals($expected, Model::orderDef($formValue, $orderDefinitions));
    }

    public static function provOrderDef(): array
    {
        return [
            [[], [], []],
            [
                [['field3', Query::ORDER_ASC]],
                ['field1' => null, 'field2' => '', 'field3' => 'ASC;1'],
                ['field1', 'field2', 'field3',]
            ],
            [
                [['field3', Query::ORDER_ASC], ['field4', Query::ORDER_DESC]],
                ['field1' => null, 'field2' => '', 'field3' => 'ASC;1', 'field4' => 'DESC;2'],
                ['field1', 'field2', 'field3', 'field4']
            ],
            [
                [['field4', Query::ORDER_DESC], ['field3', Query::ORDER_ASC]],
                ['field1' => null, 'field2' => '', 'field3' => 'ASC;2', 'field4' => 'DESC;1'],
                ['field1', 'field2', 'field3', 'field4']
            ],
            // Using a non-enabled field
            [
                [['field3', Query::ORDER_ASC]],
                ['field1' => null, 'field2' => '', 'field3' => 'ASC;2', 'field4' => 'DESC;1'],
                ['field1', 'field2', 'field3'],
                Exception::class
            ],
        ];
    }

    /**
     * @dataProvider provAttributeLabel
     * @throws Exception
     */
    public function testAttributeLabel($expected, $attribute)
    {
        $this->assertEquals($expected, Course::attributeLabel($attribute));
    }

    public static function provAttributeLabel(): array
    {
        return [
            ['', ''],
            ['', null],
            ['Course Title', 'title'], // Explicitly defined label
            ['Deadline', 'deadline'], // Auto-label
            ['Unknown Field', 'unknown-field'], // Non-existing field passes too
            ['Teacher', 'teacher_id'], // _id suffix omitted
            ['Teacher', 'teacher.name'], // compound field (first part)
            ['Created By', 'created_by'],
        ];
    }
}

/**
 * Course model with a multiple-field unique rule
 */
class UniqueCourse extends Course
{
    public static function tableName(): string
    {
        return 'course';
    }

    public static function rules(): array
    {
        return array_merge(parent::rules(), [
            ['unique', ['title', 'teacher_id']],
        ]);
    }

    public static function attributeLabels(): array
    {
        return array_merge(parent::attributeLabels(), ['teacher_id' => 'Teacher']);
    }
}

class TestModel extends BaseModel
{
    public string|DateTime|null $deadline = null;

    public static function rules(): array
    {
        return [
            'deadline' => ['date'],
        ];
    }
}
