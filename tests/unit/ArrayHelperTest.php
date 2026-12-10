<?php

namespace app\vendor\educalliance\umvc\tests\unit;

use educalliance\umvc\ArrayHelper;

class ArrayHelperTest extends \Codeception\Test\Unit
{

    /**
     * Tests the orderByDependency method by comparing the method's output
     * to an expected value. If the expected value is an integer, an exception
     * is expected to be thrown.
     *
     * @param array $input The input data to order by dependency.
     * @param callable|null $getDependencies The function to retrieve the dependencies.
     * @param array|int $expected The expected result or exception condition.
     * @dataProvider provOrderByDependency
     */
    public function testOrderByDependency(array $input, ?callable $getDependencies, array|int $expected)
    {
        if (is_int($expected)) {
            $this->expectException(\Exception::class);
        }
        $order = \educalliance\umvc\ArrayHelper::orderByDependency($input, $getDependencies);
        $this->assertEquals($expected, $order);
    }

    public static function provOrderByDependency(): array
    {
        return [
            1 => [
                [
                    'A' => ['require' => 'B'],
                    'B' => ['require' => ['C', 'D']],
                    'C' => [],
                    'D' => ['require' => 'E'], // E must precede D
                    'E' => ['require' => 'C'], // C must precede E
                    'F' => ['require' => 'A'],
                ], null,
                ['C', 'E', 'D', 'B', 'A', 'F'],
            ],
            2 => [
                [
                    'X' => ['require' => 'Y'],
                    'Y' => ['require' => 'Z'],
                    'Z' => ['require' => 'X'], // Z -> X, X -> Y,  Y -> Z
                ], null,
                ArrayHelper::ERROR_CYCLIC,
            ],
            3 => [
                [
                    'P' => ['require' => 'Q'],
                    'Q' => ['require' => 'XXX'], // missing key
                ], null,
                ArrayHelper::ERROR_NONEXISTENT
            ],
            4 => [
                [
                    'A' => ['dependency' => 'B'],
                    'B' => ['dependency' => ['C', 'D']],
                    'C' => [],
                    'D' => ['dependency' => 'E'], // E must precede D
                    'E' => ['dependency' => 'C'], // C must precede E
                    'F' => ['dependency' => 'A'],
                ], fn($item) => $item['dependency'] ?? [],
                ['C', 'E', 'D', 'B', 'A', 'F'],
            ]
        ];
    }

    /**
     * @throws \Exception
     */
    public function testMap()
    {
        $items = [
            ['id' => 1, 'name' => 'Virtual', 'type' => ['code' => 'V']],
            ['id' => 2, 'name' => 'Blended', 'type' => ['code' => 'B']],
            ['id' => null, 'name' => 'Skipped (null index)'],
        ];
        $this->assertEquals([1 => 'Virtual', 2 => 'Blended'], ArrayHelper::map($items, 'id', 'name'));
        $this->assertEquals([1 => 'V', 2 => 'B'], ArrayHelper::map($items, 'id', 'type.code'));
        $this->assertEquals([1 => $items[0], 2 => $items[1]], ArrayHelper::map($items, 'id'));
        $this->assertEquals([0 => 'Virtual', 1 => 'Blended', 2 => 'Skipped (null index)'], ArrayHelper::map($items, null, 'name'));
        $this->assertEquals(['VIRTUAL' => 1, 'BLENDED' => 2, 'SKIPPED (NULL INDEX)' => null],
            ArrayHelper::map($items, fn($item) => strtoupper($item['name']), fn($item) => $item['id']));

        // Objects
        $objects = [(object)['id' => 3, 'name' => 'Physical'], (object)['id' => 4, 'name' => 'Hybrid']];
        $this->assertEquals([3 => 'Physical', 4 => 'Hybrid'], ArrayHelper::map($objects, 'id', 'name'));

        // Non-scalar index
        $this->expectException(\Exception::class);
        ArrayHelper::map([['id' => [1], 'name' => 'x']], 'id', 'name');
    }

    /**
     * @throws \Exception
     */
    public function testToArray()
    {
        $array = ['id' => 6, 'name' => 'Day', 'num_days' => 1];
        $this->assertEquals($array, ArrayHelper::toArray($array));
        $this->assertEquals($array, ArrayHelper::toArray((object)$array));
        $this->assertEquals(['x'], ArrayHelper::toArray('x'));
        // Recursive conversion
        $this->assertEquals(['a' => $array, 'b' => [$array]],
            ArrayHelper::toArray(['a' => (object)$array, 'b' => [(object)$array]]));
        // Selected properties of a class
        $this->assertEquals(['id' => 6, 'days' => 1],
            ArrayHelper::toArray((object)$array, [\stdClass::class => ['id', 'days' => 'num_days']]));

        // Model (all attributes)
        require_once dirname(__DIR__) . '/_data/testapp/models/User.php';
        $user = new \app\models\User(['id' => 7, 'uid' => 'test7@umvc-test.test', 'name' => 'Test7']);
        $this->assertEquals(['created_at' => null, 'id' => 7, 'name' => 'Test7', 'uid' => 'test7@umvc-test.test'],
            ArrayHelper::toArray($user));
    }
}
