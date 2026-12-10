<?php
/** @noinspection PhpUnitAnnotationToAttributeInspection */

/** @noinspection PhpIllegalPsrClassPathInspection */

namespace unit;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use educalliance\umvc\AppHelper;

class AppHelperTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    protected function _before()
    {
    }

    protected function _after()
    {
    }

    // tests

    /**
     * @dataProvider provWaitFor
     * @group slow
     * @return void
     */
    public function testWaitFor($timeout, $interval, $length, $success, $attempts, $elapsed)
    {
        $start = time();
        $end = $start + $length;
        $a = 0;
        // Call the function periodically until it returns true. Result is false if timeout occurred.
        $result = AppHelper::waitFor(function () use ($end, &$a) {
            $a++;
            return time() >= $end;
        }, $timeout, $interval);
        $e = time() - $start;

        $this->assertEquals($success, $result);
        $this->assertEqualsWithDelta($attempts, $a, 1.0);
        $this->assertEqualsWithDelta($elapsed, $e, 1.0);
    }

    public function provWaitFor()
    {
        return [
            // $timeout, $interval, $length, $success, $attempts, $elapsed
            [10, 1, 3, true, 4, 3],
            [3, 2, 4, false, 2, 3],
            [3, 10, 4, false, 1, 3],
            [0, 0, 4, false, 1, 1],
        ];
    }

    /**
     * @dataProvider provPathIsAbsolute
     * @return void
     */
    public function testPathIsAbsolute($path, $expected)
    {
        $this->assertEquals($expected, AppHelper::pathIsAbsolute($path));
    }

    public static function provPathIsAbsolute(): array
    {
        return [
            ['.', false],
            ['', false],
            ['../', false],
            ['./any', false],
            ['alma', false],
            ['/', true],
            ['/alma', true],
            ['\\alma', true],
            ['C:\\alma', true],
            ['eee:\\alma', true],
            ['_:\\alma', true],
            ['D:alma', true],
            ['http://alma', true],
            ['mailto:info@umvc.test', true],
        ];
    }

    /**
     * @dataProvider provSubstringAfter
     * @throws Exception
     */
    public function testSubstringAfter($haystack, $needle, $full, $last, $expected)
    {
        $this->assertSame($expected, AppHelper::substring_after($haystack, $needle, $full, $last));
    }
    public static function provSubstringAfter(): array
    {
        return [
            ['x', 'a', false, false, ''],
            ['alpha', 'x', false, false, ''],
            ['alpha', 'x', true, false, 'alpha'],
            ['alpha', '', false, false, 'alpha'],
            ['beta', '', true, false, 'beta'],
            ['gamma', 'm', true, false, 'ma'],
            ['gamma', 'm', true, true, 'a'],
        ];
    }

    /**
     * @dataProvider provCamelize
     */
    public function testCamelize($id, $expected)
    {
        $this->assertEquals($expected, AppHelper::camelize($id));
    }

    public static function provCamelize(): array
    {
        return [
            [null, null],
            ['', ''],
            ['single', 'Single'],
            ['two_words', 'TwoWords'],
            ['hyphen-words', 'HyphenWords'],
            ['spaced words', 'SpacedWords'],
        ];
    }

    /**
     * @dataProvider provHumanize
     */
    public function testHumanize($expected, $id)
    {
        $this->assertEquals($expected, AppHelper::humanize($id));
    }

    public static function provHumanize(): array
    {
        return [
            [null, null],
            ['', ''],
            ['Single', 'Single'],
            ['Single', 'single'],
            ['Two Words', 'two_words'],
            ['Two Words', 'two-words'],
            ['Two Words', 'TwoWords'],
            ['Two Words', 'TwoWordsId'],
            ['Two Words', 'TwoWords_id'],
        ];
    }

    /**
     * @dataProvider provUnderscore
     */
    public function testUnderscore($expected, $id, $separator = '_')
    {
        $this->assertEquals($expected, AppHelper::underscore($id, $separator));
    }

    public static function provUnderscore(): array
    {
        return [
            [null, null],
            ['', ''],
            ['single', 'Single'],
            ['single', 'single'],
            ['two_words', 'two_words'],
            ['two_words', 'two-words'],
            ['two-words', 'two-words', '-'],
            ['two_words', 'TwoWords'],
            ['two-words-id', 'TwoWordsId', '-'],
            ['two_words_id', 'TwoWords_id'],
            ['with23_number1s_b2', 'With23Number1sB2'],
            ['ra_nd_om_ch_ar_ac_te.rs', 'ra"nd+om_ch(ar=ac/te.rs'],
        ];
    }

    /**
     * @dataProvider provToNameID
     * @param string|null $key
     * @param string $expected
     * @param string|null $expected2 -- alternative result (the transliteration depends on the iconv implementation)
     */
    public function testToNameID($key, $expected, $expected2 = null)
    {
        if ($expected2 !== null) {
            $this->assertContains(AppHelper::toNameID($key), [$expected, $expected2]);
        } else {
            $this->assertEquals($expected, AppHelper::toNameID($key));
        }
    }

    public static function provToNameID(): array
    {
        return [
            ['', ''],
            [null, ''],
            [' ', '_'],
            ['a', 'a'],
            ['0a', '_0a'],
            ['(?)z', '___z'],
            ['Péter', 'Peter', 'P_ter'],
            ['Jaroš', 'Jaros', 'Jaro_'],
        ];
    }
}
