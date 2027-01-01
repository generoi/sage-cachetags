<?php

use Genero\Sage\CacheTags\Bootstrap;
use Genero\Sage\CacheTags\CacheTags;
use Genero\Sage\CacheTags\CacheTagsServiceProvider;
use Genero\Sage\CacheTags\Invalidators\DebugCacheInvalidator;
use Genero\Sage\CacheTags\Stores\TransientStore;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\ServiceProvider;

/**
 * The Acorn service provider wires CacheTags from config, mirroring the
 * standalone Bootstrap.
 *
 * @covers \Genero\Sage\CacheTags\CacheTagsServiceProvider
 */
class ServiceProviderTest extends WP_UnitTestCase
{
    private bool $savedSet = false;

    private ?CacheTags $saved = null;

    public function set_up(): void
    {
        parent::set_up();
        if (! class_exists(Container::class) || ! class_exists(Repository::class) || ! class_exists(ServiceProvider::class)) {
            $this->markTestSkipped('Acorn/Illuminate is not installed in this environment.');
        }
        $this->saved = $this->prop()->getValue();
        $this->savedSet = true;
        $this->prop()->setValue(null, null);
    }

    public function tear_down(): void
    {
        if ($this->savedSet) {
            $this->prop()->setValue(null, $this->saved);
            $this->savedSet = false;
        }
        parent::tear_down();
    }

    private function prop(): ReflectionProperty
    {
        $prop = new ReflectionProperty(CacheTags::class, 'instance');
        $prop->setAccessible(true);

        return $prop;
    }

    public function test_register_builds_cachetags_from_config(): void
    {
        $app = new Container;
        $app->instance('config', new Repository(['cachetags' => [
            'store' => TransientStore::class,
            'invalidator' => [DebugCacheInvalidator::class],
            'action' => [],
            'disable' => true,
        ]]));

        (new CacheTagsServiceProvider($app))->register();

        $cacheTags = $app->make(CacheTags::class);
        $this->assertInstanceOf(CacheTags::class, $cacheTags);
        $this->assertInstanceOf(TransientStore::class, $cacheTags->store);
        $this->assertCount(1, $cacheTags->invalidators);
    }

    public function test_register_reuses_existing_instance_without_registering_duplicate_shutdown_hook(): void
    {
        $standalone = (new Bootstrap)
            ->store(TransientStore::class)
            ->invalidators([DebugCacheInvalidator::class])
            ->actions([])
            ->autoDetectActions(false)
            ->baseTag(null)
            ->pruneOlderThan(null);
        $existing = $standalone->bootstrap();

        $beforeCount = $this->countShutdownPurgeCallbacks();

        $app = new Container;
        $app->instance('config', new Repository([]));

        (new CacheTagsServiceProvider($app))->register();

        try {
            $resolved = $app->make(CacheTags::class);
            $this->assertSame($existing, $resolved);
            $this->assertSame($beforeCount, $this->countShutdownPurgeCallbacks());
        } finally {
            remove_action('template_redirect', [$standalone, 'preventCachingUnstorableUrl']);
            remove_action('wp_footer', [$standalone, 'saveCacheTags']);
            remove_filter('rest_post_dispatch', [$standalone, 'saveCacheTagsRest'], 10);
            remove_action('shutdown', [$standalone, 'purgeCacheTags']);
            remove_action('admin_init', [$standalone, 'upgradeTable']);
        }
    }

    private function countShutdownPurgeCallbacks(): int
    {
        global $wp_filter;

        $count = 0;
        foreach ($wp_filter['shutdown']->callbacks ?? [] as $callbacks) {
            foreach ($callbacks as $callback) {
                $fn = $callback['function'] ?? null;
                if (is_array($fn) && ($fn[0] ?? null) instanceof Bootstrap && ($fn[1] ?? null) === 'purgeCacheTags') {
                    $count++;
                }
            }
        }

        return $count;
    }
}
