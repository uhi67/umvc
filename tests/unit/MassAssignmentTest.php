<?php
/** @noinspection PhpIllegalPsrClassPathInspection */

use Codeception\Test\Unit;
use educalliance\umvc\App;
use educalliance\umvc\BaseModel;

class MassAssignmentTestModel extends BaseModel
{
    public ?int $id = null;
    public ?string $name = null;
    public ?string $email = null;
    public ?string $role = null;
    public ?string $note = null;

    public static function rules(): array
    {
        return [
            'name' => ['mandatory'],
            'email' => ['email'],
            'note' => null, // overridden (removed) rule
            ['unique', ['name', 'email']], // global rule
        ];
    }
}

class MassAssignmentTestSafeModel extends MassAssignmentTestModel
{
    protected function isSafeLoad(): bool
    {
        return true;
    }
}

/**
 * Mass assignment protection of BaseModel::loadFrom() (security review #7)
 */
class MassAssignmentTest extends Unit
{
    protected UnitTester $tester;
    private bool $safeLoad;

    private const INPUT = [
        'id' => 13,
        'name' => 'John',
        'email' => 'john@example.com',
        'role' => 'admin',
        'note' => 'x',
        'unknown' => 'y',
    ];

    protected function _before()
    {
        $this->safeLoad = App::$app->safeLoad;
    }

    protected function _after()
    {
        App::$app->safeLoad = $this->safeLoad;
    }

    public function testSafeAttributes()
    {
        $this->assertEquals(['name', 'email'], MassAssignmentTestModel::safeAttributes());
        $model = new MassAssignmentTestModel();
        $this->assertTrue($model->isSafe('name'));
        $this->assertFalse($model->isSafe('role'));
        $this->assertFalse($model->isSafe('note'));
        $this->assertFalse($model->isSafe(0));
    }

    public function testLegacyMode()
    {
        App::$app->safeLoad = false;
        $model = new MassAssignmentTestModel();
        $this->assertTrue($model->loadFrom(self::INPUT, ''));
        $this->assertEquals(13, $model->id);
        $this->assertEquals('admin', $model->role);
        $this->assertEquals('x', $model->note);
        $this->assertEquals('John', $model->name);
    }

    public function testSafeMode()
    {
        App::$app->safeLoad = true;
        $model = new MassAssignmentTestModel(['role' => 'user']);
        $this->assertTrue($model->loadFrom(['model' => self::INPUT], 'model'));
        $this->assertEquals('John', $model->name);
        $this->assertEquals('john@example.com', $model->email);
        $this->assertNull($model->id);
        $this->assertEquals('user', $model->role);
        $this->assertNull($model->note);
    }

    public function testExplicitList()
    {
        // Explicit list overrides both modes
        foreach ([false, true] as $mode) {
            App::$app->safeLoad = $mode;
            $model = new MassAssignmentTestModel();
            $this->assertTrue($model->loadFrom(self::INPUT, '', ['name', 'note', 'unknown']));
            $this->assertEquals('John', $model->name);
            $this->assertEquals('x', $model->note);
            $this->assertNull($model->email);
            $this->assertNull($model->id);
        }
    }

    public function testModelLevelSafeLoad()
    {
        App::$app->safeLoad = false;
        $model = new MassAssignmentTestSafeModel();
        $this->assertTrue($model->loadFrom(self::INPUT, ''));
        $this->assertEquals('John', $model->name);
        $this->assertNull($model->role);
        $this->assertNull($model->id);
    }

    public function testSetAttributes()
    {
        // setAttributes() is not affected by the safe load mode
        App::$app->safeLoad = true;
        $model = new MassAssignmentTestModel();
        $model->setAttributes(self::INPUT);
        $this->assertEquals(13, $model->id);
        $this->assertEquals('admin', $model->role);

        $model = new MassAssignmentTestModel();
        $model->setAttributes(self::INPUT, ['name', 'unknown']);
        $this->assertEquals('John', $model->name);
        $this->assertNull($model->id);
    }

    public function testNotLoaded()
    {
        App::$app->safeLoad = true;
        $model = new MassAssignmentTestModel();
        $this->assertFalse($model->loadFrom([], ''));
        $this->assertFalse($model->loadFrom(['other' => ['name' => 'John']], 'model'));
        $this->assertNull($model->name);
    }
}
