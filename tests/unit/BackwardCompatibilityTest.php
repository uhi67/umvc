<?php
/** @noinspection PhpIllegalPsrClassPathInspection */

namespace unit;

use app\models\Course;
use Codeception\Test\Unit;
use educalliance\umvc\App;
use educalliance\umvc\Connection;
use educalliance\umvc\Controller;
use educalliance\umvc\Grid;
use educalliance\umvc\MysqlConnection;
use Exception;
use ReflectionMethod;
use UnitTester;

require_once dirname(__DIR__) . '/_data/testapp/models/User.php';
require_once dirname(__DIR__) . '/_data/testapp/models/Course.php';

/**
 * The public API of the earlier minor versions must remain usable within the major version.
 */
class BackwardCompatibilityTest extends Unit
{
    protected UnitTester $tester;

    /**
     * Grid::paginationLinks() was renamed to paginationButtons() -- the old name must work (deprecated).
     *
     * @throws Exception
     */
    public function testGridPaginationLinks(): void
    {
        $controller = new Controller(['app' => App::$app]);
        $grid = new Grid(['controller' => $controller, 'modelClass' => Course::class, 'columns' => [['field' => 'id'], ['field' => 'title']]]);

        $expected = $grid->paginationButtons(7, 20, '/course', 2);
        $this->assertStringContainsString('pagination', $expected);
        $this->assertEquals($expected, $grid->paginationLinks(7, 20, '/course', 2));
        $this->assertEquals('', $grid->paginationLinks(1, 1));
    }

    /**
     * Connection::dropForeignKey() is new in 3.3.0: it must not be abstract, so the connection classes
     * of the applications written for earlier versions remain valid.
     */
    public function testDropForeignKeyIsNotAbstract(): void
    {
        $this->assertFalse((new ReflectionMethod(Connection::class, 'dropForeignKey'))->isAbstract());
        $this->assertEquals(
            MysqlConnection::class,
            (new ReflectionMethod(MysqlConnection::class, 'dropForeignKey'))->getDeclaringClass()->getName()
        );
    }
}
