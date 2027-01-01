<?php

use Genero\Sage\CacheTags\Contracts\ClearsStoreFirst;
use Genero\Sage\CacheTags\Invalidators\DebugCacheInvalidator;
use Genero\Sage\CacheTags\Invalidators\WpRocketCacheInvalidator;

if (! function_exists('rocket_clean_files')) {
    function rocket_clean_files($urls)
    {
        $GLOBALS['__rocket_files'] = $urls;

        return true;
    }
}
if (! function_exists('rocket_clean_domain')) {
    function rocket_clean_domain()
    {
        $GLOBALS['__rocket_domain'] = true;
    }
}
if (! function_exists('rocket_clean_home')) {
    function rocket_clean_home($lang = '')
    {
        $GLOBALS['__rocket_home'] = true;
        $GLOBALS['__rocket_home_langs'][] = $lang;
    }
}

/**
 * @covers \Genero\Sage\CacheTags\Invalidators\WpRocketCacheInvalidator
 * @covers \Genero\Sage\CacheTags\Invalidators\DebugCacheInvalidator
 */
class MoreInvalidatorsTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $GLOBALS['__rocket_files'] = null;
        $GLOBALS['__rocket_domain'] = false;
        $GLOBALS['__rocket_home'] = false;
        $GLOBALS['__rocket_home_langs'] = [];
    }

    private function requireStubs(string ...$functions): void
    {
        foreach ($functions as $function) {
            if (! function_exists($function) || (new ReflectionFunction($function))->getFileName() !== __FILE__) {
                $this->markTestSkipped("Real {$function}() is loaded; stub-based test skipped.");
            }
        }
    }

    public function test_wprocket_cleans_the_given_urls(): void
    {
        $this->requireStubs('rocket_clean_files');

        $this->assertTrue((new WpRocketCacheInvalidator)->clear(['/a/', '/b/'], ['post:1']));
        $this->assertSame(['/a/', '/b/'], $GLOBALS['__rocket_files']);
    }

    public function test_wprocket_skips_the_call_for_no_urls(): void
    {
        $this->requireStubs('rocket_clean_files');

        $this->assertTrue((new WpRocketCacheInvalidator)->clear([], ['post:1']));
        $this->assertNull($GLOBALS['__rocket_files']);
    }

    public function test_wprocket_flush_cleans_the_domain(): void
    {
        $this->requireStubs('rocket_clean_domain');

        $this->assertTrue((new WpRocketCacheInvalidator)->flush());
        $this->assertTrue($GLOBALS['__rocket_domain']);
        $this->assertInstanceOf(ClearsStoreFirst::class, new WpRocketCacheInvalidator);
    }

    public function test_wprocket_cleans_home_url_with_rocket_clean_home(): void
    {
        $this->requireStubs('rocket_clean_files', 'rocket_clean_home');

        $this->assertTrue((new WpRocketCacheInvalidator)->clear([home_url('/'), home_url('/about/')], ['post:1']));
        $this->assertTrue($GLOBALS['__rocket_home']);
        $this->assertSame([home_url('/about/')], $GLOBALS['__rocket_files']);
    }

    public function test_debug_invalidator_always_succeeds(): void
    {
        $this->assertTrue((new DebugCacheInvalidator)->clear(['/a/'], ['post:1']));
        $this->assertTrue((new DebugCacheInvalidator)->flush());
    }
}
