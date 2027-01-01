<?php

use Genero\Sage\CacheTags\Contracts\ClearsStoreFirst;
use Genero\Sage\CacheTags\Invalidators\SiteGroundCacheInvalidator;
use Genero\Sage\CacheTags\Invalidators\SuperCacheInvalidator;

// Recording stubs for the host-cache provider functions, which the invalidators
// call directly (the real plugins aren't present in the test environment).
if (! function_exists('sg_cachepress_purge_cache')) {
    function sg_cachepress_purge_cache($url = false)
    {
        $GLOBALS['__sg_calls'][] = $url;

        return true;
    }
}
if (! function_exists('wpsc_delete_url_cache')) {
    function wpsc_delete_url_cache($url)
    {
        $GLOBALS['__wpsc_url_calls'][] = $url;

        return true;
    }
}
if (! function_exists('wpsc_delete_files')) {
    function wpsc_delete_files($dir, $delete = true)
    {
        $GLOBALS['__wpsc_delete_files_calls'][] = [$dir, $delete];
        $GLOBALS['__wpsc_flush'] = true;

        return true;
    }
}
if (! function_exists('prune_super_cache')) {
    function prune_super_cache($directory, $force = false, $rename = false)
    {
        $GLOBALS['__wpsc_prune_calls'][] = [$directory, $force, $rename];
        $GLOBALS['__wpsc_flush'] = true;

        return $GLOBALS['__wpsc_prune_return'] ?? 0;
    }
}
if (! function_exists('wp_cache_clear_cache')) {
    function wp_cache_clear_cache($blog_id = 0)
    {
        $GLOBALS['__wpsc_clear_cache_calls'][] = $blog_id;
        $GLOBALS['__wpsc_flush'] = true;
    }
}
if (! function_exists('get_supercache_dir')) {
    function get_supercache_dir()
    {
        return $GLOBALS['__wpsc_supercache_dir'] ?? '/tmp/supercache';
    }
}

/**
 * @covers \Genero\Sage\CacheTags\Invalidators\SiteGroundCacheInvalidator
 * @covers \Genero\Sage\CacheTags\Invalidators\SuperCacheInvalidator
 */
class InvalidatorsTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $GLOBALS['__sg_calls'] = [];
        $GLOBALS['__wpsc_url_calls'] = [];
        $GLOBALS['__wpsc_delete_files_calls'] = [];
        $GLOBALS['__wpsc_prune_calls'] = [];
        $GLOBALS['__wpsc_clear_cache_calls'] = [];
        $GLOBALS['__wpsc_prune_return'] = 0;
        $GLOBALS['__wpsc_supercache_dir'] = '/tmp/supercache';
        $GLOBALS['__wpsc_flush'] = false;
        unset($GLOBALS['cache_rebuild_files'], $GLOBALS['wp_cache_no_cache_for_get']);
    }

    private function requireStubs(string ...$functions): void
    {
        foreach ($functions as $function) {
            if (! function_exists($function) || (new ReflectionFunction($function))->getFileName() !== __FILE__) {
                $this->markTestSkipped("Real {$function}() is loaded; stub-based test skipped.");
            }
        }
    }

    public function test_siteground_purges_each_url_under_the_threshold(): void
    {
        $this->requireStubs('sg_cachepress_purge_cache');

        (new SiteGroundCacheInvalidator)->clear(['/a/', '/b/'], ['post:1']);

        $this->assertSame(['/a/', '/b/'], $GLOBALS['__sg_calls']);
    }

    public function test_siteground_bulk_flushes_over_the_threshold(): void
    {
        $this->requireStubs('sg_cachepress_purge_cache');

        add_filter('cachetags/siteground-bulk-purge-threshold', fn () => 1);

        (new SiteGroundCacheInvalidator)->clear(['/a/', '/b/'], ['post:1']);

        // A single flush call (no url argument) rather than per-url purges.
        $this->assertSame([false], $GLOBALS['__sg_calls']);
    }

    public function test_supercache_purges_each_url_and_flushes(): void
    {
        $this->requireStubs('wpsc_delete_url_cache', 'wp_cache_clear_cache');

        $invalidator = new SuperCacheInvalidator;

        $this->assertTrue($invalidator->clear(['/a/', '/b/'], ['post:1']));
        $this->assertSame(['/a/', '/b/'], $GLOBALS['__wpsc_url_calls']);

        $this->assertTrue($invalidator->flush());
        $this->assertTrue($GLOBALS['__wpsc_flush']);
        $this->assertSame([is_multisite() ? get_current_blog_id() : 0], $GLOBALS['__wpsc_clear_cache_calls']);
    }

    public function test_supercache_gates_query_string_storage_on_wp_cache_no_cache_for_get(): void
    {
        new SuperCacheInvalidator;

        $GLOBALS['wp_cache_no_cache_for_get'] = 0;
        $this->assertTrue(apply_filters('cachetags/store-query-string', true), 'keeps query strings when WPSC caches GET params');

        $GLOBALS['wp_cache_no_cache_for_get'] = 1;
        $this->assertFalse(apply_filters('cachetags/store-query-string', true), 'drops query strings when WPSC skips GET params');
    }

    public function test_supercache_bulk_flushes_over_the_threshold(): void
    {
        $this->requireStubs('wpsc_delete_url_cache', 'wp_cache_clear_cache');

        add_filter('cachetags/supercache-bulk-purge-threshold', fn () => 2);

        $invalidator = new SuperCacheInvalidator;

        $this->assertTrue($invalidator->clear(['/a/', '/b/', '/c/'], ['page']));
        $this->assertSame([], $GLOBALS['__wpsc_url_calls']);
        $this->assertSame([is_multisite() ? get_current_blog_id() : 0], $GLOBALS['__wpsc_clear_cache_calls']);
    }

    public function test_supercache_ignores_query_string_urls_when_counting_toward_threshold(): void
    {
        $this->requireStubs('wpsc_delete_url_cache', 'wp_cache_clear_cache');

        add_filter('cachetags/supercache-bulk-purge-threshold', fn () => 2);

        $invalidator = new SuperCacheInvalidator;

        $this->assertTrue($invalidator->clear(['/a/', '/b/', '/?s=1', '/?s=2'], ['post:1']));
        $this->assertSame(['/a/', '/b/'], $GLOBALS['__wpsc_url_calls']);
        $this->assertSame([], $GLOBALS['__wpsc_clear_cache_calls']);
    }

    public function test_supercache_skips_query_string_urls(): void
    {
        $this->requireStubs('wpsc_delete_url_cache');

        // wpsc_delete_url_cache() returns false for these, which would fail the
        // purge and leave the rows in the store.
        $this->assertTrue((new SuperCacheInvalidator)->clear(['/a/', '/?s=x'], ['post:1']));
        $this->assertSame(['/a/'], $GLOBALS['__wpsc_url_calls']);
    }

    public function test_supercache_clears_store_before_invalidating(): void
    {
        $this->assertInstanceOf(ClearsStoreFirst::class, new SuperCacheInvalidator);
    }

    public function test_supercache_force_deletes_remaining_files_when_rebuild_files_is_off(): void
    {
        $this->requireStubs('wpsc_delete_url_cache', 'wpsc_delete_files', 'get_supercache_dir');

        $base = sys_get_temp_dir().'/wpsc-test-'.uniqid();
        $urlDir = $base.'/sv/recept/fresh-recipe/';
        mkdir($urlDir, 0777, true);
        $GLOBALS['__wpsc_supercache_dir'] = $base;
        $GLOBALS['cache_rebuild_files'] = 0;

        try {
            $url = rtrim((string) get_option('home'), '/').'/sv/recept/fresh-recipe/';
            $this->assertTrue((new SuperCacheInvalidator)->clear([$url], ['post:1']));

            $this->assertSame([$url], $GLOBALS['__wpsc_url_calls']);
            $this->assertSame([[$urlDir, true]], $GLOBALS['__wpsc_delete_files_calls']);
        } finally {
            @rmdir($urlDir);
            @rmdir($base.'/sv/recept');
            @rmdir($base.'/sv');
            @rmdir($base);
        }
    }

    public function test_supercache_does_not_force_delete_when_rebuild_files_is_enabled(): void
    {
        $this->requireStubs('wpsc_delete_url_cache', 'wpsc_delete_files', 'get_supercache_dir');

        $base = sys_get_temp_dir().'/wpsc-test-'.uniqid();
        $urlDir = $base.'/sv/recept/fresh-recipe/';
        mkdir($urlDir, 0777, true);
        $GLOBALS['__wpsc_supercache_dir'] = $base;
        $GLOBALS['cache_rebuild_files'] = 1;

        try {
            $url = rtrim((string) get_option('home'), '/').'/sv/recept/fresh-recipe/';
            $this->assertTrue((new SuperCacheInvalidator)->clear([$url], ['post:1']));

            $this->assertSame([$url], $GLOBALS['__wpsc_url_calls']);
            $this->assertSame([], $GLOBALS['__wpsc_delete_files_calls']);
        } finally {
            @rmdir($urlDir);
            @rmdir($base.'/sv/recept');
            @rmdir($base.'/sv');
            @rmdir($base);
        }
    }
}
