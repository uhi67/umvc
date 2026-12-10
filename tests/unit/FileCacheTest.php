<?php
/** @noinspection PhpIllegalPsrClassPathInspection */

namespace unit;

use Codeception\Test\Unit;
use educalliance\umvc\FileCache;
use Exception;
use UnitTester;

class FileCacheTest extends Unit
{
    protected UnitTester $tester;

    public FileCache $cache;

    /**
     * @throws Exception
     */
    protected function _before()
    {
        $this->cache = new FileCache([
            'path' => dirname(__DIR__) . '/_output/cache',
        ]);
    }

    /**
     * @group slow
     */
    public function testCache()
    {
        // Empty cache for sure
        $this->cache->clear();
        $this->tester->assertDirectoryIsEmpty($this->cache->path, true);

        // Non-existing entry
        $this->assertNull($this->cache->get('kalap'));

        // Non-existing entry with a default value
        $this->assertEquals(47, $this->cache->get('kalap', 47));

        // Set a value with a short timeout
        $this->assertEquals(23, $this->cache->set('kalap', 23, 1));

        // Retrieve existing value
        $this->assertEquals(23, $this->cache->get('kalap'));

        // Cleanup (no items affected)
        $this->assertEquals(0, $this->cache->cleanup());

        // Use cache
        $generated = false;
        $this->assertEquals(56, $this->cache->cache('key56', function () use (&$generated) {
            $generated = true;
            return 56;
        }));
        $this->assertTrue($generated);

        // Reuse cache
        $generated = false;
        $this->assertEquals(56, $this->cache->cache('key56', function () use (&$generated) {
            $generated = true;
            return 56;
        }));
        $this->assertFalse($generated);

        // Wait to expire the test value
        sleep(2);

        // Retrieve expired value
        $this->assertNull($this->cache->get('kalap'));

        // Delete it from the cache by pattern
        $this->assertEquals(1, $this->cache->delete('key'));

        // Reuse cache after delete
        $generated = false;
        $this->assertEquals(57, $this->cache->cache('key56', function () use (&$generated) {
            $generated = true;
            return 57;
        }));
        $this->assertTrue($generated);

        // Delete it from the cache by regEx pattern
        $this->assertEquals(1, $this->cache->delete('~key\d+~'));

        // Reuse before final clear
        $generated = false;
        $this->assertEquals(57, $this->cache->cache('key56', function () use (&$generated) {
            $generated = true;
            return 57;
        }));
        $this->assertTrue($generated);

        // Empty cache
        $this->assertEquals(1, $this->cache->clear());
        $this->tester->assertDirectoryIsEmpty($this->cache->path, true);
    }
}
