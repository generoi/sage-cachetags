<?php

use Genero\Sage\CacheTags\Actions\BaseTag;
use Genero\Sage\CacheTags\Actions\Core;
use Genero\Sage\CacheTags\Actions\Feed;
use Genero\Sage\CacheTags\Actions\Gravityform;
use Genero\Sage\CacheTags\Actions\Nonce;
use Genero\Sage\CacheTags\Actions\Polylang;
use Genero\Sage\CacheTags\Actions\PruneStore;
use Genero\Sage\CacheTags\Actions\Sitemap;
use Genero\Sage\CacheTags\Actions\WooCommerce;
use Genero\Sage\CacheTags\Bootstrap;
use Genero\Sage\CacheTags\CacheTags;
use Genero\Sage\CacheTags\Contracts\Store;
use Genero\Sage\CacheTags\Invalidators\DebugCacheInvalidator;
use Genero\Sage\CacheTags\NonceCron;
use Genero\Sage\CacheTags\PruneCron;
use Genero\Sage\CacheTags\Stores\TransientStore;
use Genero\Sage\CacheTags\Util;

/**
 * @covers \Genero\Sage\CacheTags\Bootstrap
 */
class BootstrapTest extends WP_UnitTestCase
{
    private ?CacheTags $saved;

    public function set_up(): void
    {
        parent::set_up();
        // Reset the singleton so bootstrap() builds a fresh instance, and keep
        // the real one to restore afterwards.
        $this->saved = $this->instanceProp()->getValue();
        $this->instanceProp()->setValue(null, null);
    }

    public function tear_down(): void
    {
        $this->instanceProp()->setValue(null, $this->saved);
        parent::tear_down();
    }

    private function instanceProp(): ReflectionProperty
    {
        $prop = new ReflectionProperty(CacheTags::class, 'instance');
        $prop->setAccessible(true);

        return $prop;
    }

    public function test_a_rendered_page_is_stored(): void
    {
        $bootstrap = (new Bootstrap)->store(TransientStore::class)->actions([])->disable();
        $cacheTags = $bootstrap->bootstrap();
        $this->go_to(home_url('/'));
        $cacheTags->add('stored-page');

        $bootstrap->saveCacheTags();

        $this->assertNotEmpty($cacheTags->store->get(['stored-page']));
    }

    public function test_a_404_is_not_stored(): void
    {
        $bootstrap = (new Bootstrap)->store(TransientStore::class)->actions([])->disable();
        $cacheTags = $bootstrap->bootstrap();
        $this->go_to(home_url('/'));
        $GLOBALS['wp_query']->set_404();
        $cacheTags->add('stored-404');

        $bootstrap->saveCacheTags();

        $this->assertEmpty($cacheTags->store->get(['stored-404']));
    }

    // With query-string storage off, /?s=x would otherwise be stored as /, and
    // the front page would collect (and be purged by) every search's tags.
    public function test_a_query_string_render_is_not_stored_under_the_bare_url(): void
    {
        add_filter('cachetags/store-query-string', '__return_false');
        $bootstrap = (new Bootstrap)->store(TransientStore::class)->actions([])->disable();
        $cacheTags = $bootstrap->bootstrap();
        $this->go_to(home_url('/?s=shoes'));
        $cacheTags->add('stored-search');

        $bootstrap->saveCacheTags();

        $this->assertEmpty($cacheTags->store->get(['stored-search']));
    }

    public function test_a_tracking_param_render_is_stored_under_the_bare_url(): void
    {
        add_filter('cachetags/store-query-string', '__return_false');
        $bootstrap = (new Bootstrap)->store(TransientStore::class)->actions([])->disable();
        $cacheTags = $bootstrap->bootstrap();
        $this->go_to(home_url('/?utm_source=newsletter'));
        $cacheTags->add('stored-campaign');

        $bootstrap->saveCacheTags();

        $this->assertSame([home_url('/')], $cacheTags->store->get(['stored-campaign']));
    }

    // An unlisted tracking param renders the bare URL's page, and the edge may
    // serve it from that entry, so it fails toward storing (as in 3.2).
    public function test_an_unknown_param_render_is_stored_under_the_bare_url(): void
    {
        add_filter('cachetags/store-query-string', '__return_false');
        $bootstrap = (new Bootstrap)->store(TransientStore::class)->actions([])->disable();
        $cacheTags = $bootstrap->bootstrap();
        $this->go_to(home_url('/?_hsenc=abc&mtm_campaign=x'));
        $cacheTags->add('stored-unknown');

        $bootstrap->saveCacheTags();

        $this->assertSame([home_url('/')], $cacheTags->store->get(['stored-unknown']));
    }

    public function test_resolves_store_and_invalidators_from_class_names(): void
    {
        $cacheTags = (new Bootstrap)
            ->store(TransientStore::class)
            ->invalidators([DebugCacheInvalidator::class])
            ->actions([])
            ->disable()
            ->bootstrap();

        $this->assertInstanceOf(TransientStore::class, $cacheTags->store);
        $this->assertCount(1, $cacheTags->invalidators);
        $this->assertInstanceOf(DebugCacheInvalidator::class, $cacheTags->invalidators[0]);
    }

    public function test_accepts_already_instantiated_dependencies(): void
    {
        $store = new TransientStore;

        $cacheTags = (new Bootstrap)
            ->store($store)
            ->invalidators([new DebugCacheInvalidator])
            ->actions([])
            ->disable()
            ->bootstrap();

        $this->assertSame($store, $cacheTags->store);
    }

    public function test_rejects_a_dependency_not_implementing_its_contract(): void
    {
        $bootstrap = new Bootstrap;
        $resolve = new ReflectionMethod($bootstrap, 'resolve');
        $resolve->setAccessible(true);

        $this->expectException(InvalidArgumentException::class);
        $resolve->invoke($bootstrap, new stdClass, Store::class);
    }

    public function test_registers_the_save_and_purge_hooks_when_enabled(): void
    {
        $bootstrap = new Bootstrap;
        $bootstrap->store(TransientStore::class)->actions([])->bootstrap();

        $this->assertNotFalse(has_action('wp_footer', [$bootstrap, 'saveCacheTags']));
        $this->assertNotFalse(has_filter('rest_post_dispatch', [$bootstrap, 'saveCacheTagsRest']));
        $this->assertNotFalse(has_action('shutdown', [$bootstrap, 'purgeCacheTags']));
    }

    public function test_nonce_action_schedules_the_cron(): void
    {
        NonceCron::unschedule();
        $cacheTags = (new Bootstrap)->store(TransientStore::class)->actions([])->disable()->bootstrap();

        // The action owns the cron — binding it schedules the purge.
        (new Nonce($cacheTags))->bind();

        $this->assertNotFalse(wp_next_scheduled(NonceCron::HOOK));
        NonceCron::unschedule();
    }

    public function test_prune_store_action_is_bound_by_default_and_schedules_the_cron(): void
    {
        PruneCron::unschedule();

        // Default prune-older-than ('30d') binds PruneStore, which schedules GC.
        $cacheTags = (new Bootstrap)->store(TransientStore::class)->actions([])->autoDetectActions(false)->bootstrap();

        $this->assertTrue($cacheTags->hasAction(PruneStore::class), 'GC on by default');
        $this->assertNotFalse(wp_next_scheduled(PruneCron::HOOK));
        PruneCron::unschedule();
    }

    public function test_prune_can_be_disabled_and_unschedules_the_cron(): void
    {
        PruneCron::register('30d'); // pretend a schedule already exists
        $this->assertNotFalse(wp_next_scheduled(PruneCron::HOOK));

        $cacheTags = (new Bootstrap)
            ->store(TransientStore::class)->actions([])->autoDetectActions(false)
            ->pruneOlderThan(null)
            ->bootstrap();

        $this->assertFalse($cacheTags->hasAction(PruneStore::class), 'opted out');
        $this->assertFalse(wp_next_scheduled(PruneCron::HOOK), 'orphaned cron cleaned up');
    }

    public function test_save_cache_tags_stores_a_cacheable_front_end_url(): void
    {
        $store = new TransientStore;
        $bootstrap = new Bootstrap;
        $bootstrap->store($store)->actions([])->bootstrap();
        CacheTags::getInstance()->add(['post:4242']);

        $bootstrap->saveCacheTags();

        $this->assertNotEmpty($store->get(['post:4242']), 'the url was stored under its tag');
    }

    public function test_save_cache_tags_signals_do_not_cache_when_not_cacheable(): void
    {
        $bootstrap = new Bootstrap;
        $bootstrap->store(TransientStore::class)->actions([])->bootstrap();
        add_filter('cachetags/cacheable', '__return_false');

        $bootstrap->saveCacheTags();

        remove_filter('cachetags/cacheable', '__return_false');
        $this->assertTrue(defined('DONOTCACHEPAGE'), 'page caches get an actionable bypass signal');
    }

    public function test_save_cache_tags_signals_do_not_cache_for_unstored_query_variants(): void
    {
        add_filter('cachetags/store-query-string', '__return_false');
        $bootstrap = new class extends Bootstrap
        {
            public bool $prevented = false;

            protected function preventPageCaching(): void
            {
                $this->prevented = true;
            }
        };
        $cacheTags = $bootstrap->store(TransientStore::class)->actions([])->disable()->bootstrap();
        $this->go_to(home_url('/?s=shoes'));
        $cacheTags->add('stored-search');

        $bootstrap->saveCacheTags();

        $this->assertTrue($bootstrap->prevented, 'unstored query variants must not be cached by a page cache');
        $this->assertEmpty($cacheTags->store->get(['stored-search']));
    }

    public function test_save_cache_tags_signals_do_not_cache_when_store_save_fails(): void
    {
        $failingStore = new class extends TransientStore
        {
            public function save(array $tags, string $url): bool
            {
                return false;
            }
        };
        $bootstrap = new class extends Bootstrap
        {
            public bool $prevented = false;

            protected function preventPageCaching(): void
            {
                $this->prevented = true;
            }
        };
        $cacheTags = $bootstrap->store($failingStore)->actions([])->disable()->bootstrap();
        $this->go_to(home_url('/'));
        $cacheTags->add('failed-save');

        $bootstrap->saveCacheTags();

        $this->assertTrue($bootstrap->prevented, 'a page whose tags failed to save must not be cached');
    }

    public function test_save_cache_tags_does_not_prevent_caching_when_save_succeeds(): void
    {
        $bootstrap = new class extends Bootstrap
        {
            public bool $prevented = false;

            protected function preventPageCaching(): void
            {
                $this->prevented = true;
            }
        };
        $cacheTags = $bootstrap->store(TransientStore::class)->actions([])->disable()->bootstrap();
        $this->go_to(home_url('/'));
        $cacheTags->add('saved-ok');

        $bootstrap->saveCacheTags();

        $this->assertFalse($bootstrap->prevented, 'a normally saved page stays cacheable');
    }

    public function test_rest_url_keeps_registered_and_response_params_and_drops_the_rest(): void
    {
        $bootstrap = new Bootstrap;
        $bootstrap->store(TransientStore::class)->actions([])->disable()->bootstrap();
        $restUrl = new ReflectionMethod($bootstrap, 'restUrl');
        $restUrl->setAccessible(true);

        $request = new WP_REST_Request('GET', '/wp/v2/posts');
        $request->set_query_params(['per_page' => '5', 'page' => '2', 'foo' => 'bar', '_fields' => 'id', '_wpnonce' => 'abc']);
        $request->set_attributes(['args' => ['page' => [], 'per_page' => []]]);

        $url = $restUrl->invoke($bootstrap, $request);

        $this->assertStringContainsString('page=2', $url);
        $this->assertStringContainsString('per_page=5', $url);
        $this->assertStringContainsString('_fields=id', $url, 'response-shaping params are kept');
        $this->assertStringNotContainsString('foo', $url, 'unregistered params are dropped');
        $this->assertStringNotContainsString('_wpnonce', $url, 'ignored params are dropped');
        // ksort: page sorts before per_page.
        $this->assertLessThan(strpos($url, 'per_page'), strpos($url, 'page=2'));
    }

    public function test_rest_url_without_params_has_no_query_string(): void
    {
        $bootstrap = new Bootstrap;
        $bootstrap->store(TransientStore::class)->actions([])->disable()->bootstrap();
        $restUrl = new ReflectionMethod($bootstrap, 'restUrl');
        $restUrl->setAccessible(true);

        $url = $restUrl->invoke($bootstrap, new WP_REST_Request('GET', '/wp/v2/posts'));

        $this->assertStringNotContainsString('?', $url);
    }

    // A query string that would overflow the url column (varchar 191) must fall
    // back to the bare route, not get silently truncated (which would never
    // match what the edge cached).
    public function test_rest_url_falls_back_to_the_route_when_over_the_length_limit(): void
    {
        $bootstrap = new Bootstrap;
        $bootstrap->store(TransientStore::class)->actions([])->disable()->bootstrap();
        $restUrl = new ReflectionMethod($bootstrap, 'restUrl');
        $restUrl->setAccessible(true);

        $request = new WP_REST_Request('GET', '/wp/v2/posts');
        $request->set_query_params(['search' => str_repeat('x', Util::MAX_URL_LENGTH + 1)]);
        $request->set_attributes(['args' => ['search' => []]]);

        $url = $restUrl->invoke($bootstrap, $request);

        $this->assertStringNotContainsString('search=', $url, 'overflowing query string dropped');
        $this->assertStringNotContainsString('?', $url, 'falls back to the bare route');
    }

    public function test_fluent_setters_propagate_to_the_instance(): void
    {
        $cacheTags = (new Bootstrap)
            ->debug(true)
            ->httpHeader('Surrogate-Key')
            ->actions([])
            ->store(TransientStore::class)
            ->disable()
            ->bootstrap();

        $this->assertTrue($cacheTags->debug);
        $this->assertSame('Surrogate-Key', $cacheTags->httpHeader);
    }

    public function test_http_header_accepts_several_headers_with_separators(): void
    {
        $cacheTags = (new Bootstrap)
            ->httpHeader(['Surrogate-Key' => ' ', 'Cache-Tag' => ','])
            ->actions([])
            ->store(TransientStore::class)
            ->disable()
            ->bootstrap();

        $this->assertSame(['Surrogate-Key' => ' ', 'Cache-Tag' => ','], $cacheTags->httpHeader);
    }

    public function test_base_tag_action_is_bound_by_default_and_disabled_with_null(): void
    {
        $withBase = (new Bootstrap)->store(TransientStore::class)->actions([])->autoDetectActions(false)->bootstrap();
        $this->assertTrue($withBase->hasAction(BaseTag::class), 'base tag bound by default');

        $this->instanceProp()->setValue(null, null);

        $without = (new Bootstrap)->store(TransientStore::class)->actions([])->autoDetectActions(false)->baseTag(null)->bootstrap();
        $this->assertFalse($without->hasAction(BaseTag::class), 'baseTag(null) binds nothing');
    }

    public function test_disabled_bootstrap_binds_nothing_and_leaves_no_nonce_cron(): void
    {
        NonceCron::unschedule();

        // Disabled must be fully inert — including not scheduling the Nonce cron,
        // whose deferred init hook would otherwise survive the synchronous cleanup.
        $cacheTags = (new Bootstrap)
            ->store(TransientStore::class)
            ->actions([Core::class, Nonce::class])
            ->disable()
            ->bootstrap();

        $this->assertFalse($cacheTags->hasAction(Nonce::class), 'no actions bound when disabled');
        $this->assertFalse(wp_next_scheduled(NonceCron::HOOK), 'and no cron scheduled');
    }

    public function test_base_tag_action_tags_every_page(): void
    {
        $cacheTags = (new Bootstrap)->store(TransientStore::class)->actions([])->disable()->bootstrap();

        $action = new BaseTag($cacheTags, 'page');
        $action->bind();
        $this->assertNotFalse(has_action('template_redirect', [$action, 'addBaseTag']));
        $this->assertNotFalse(has_action('rest_api_init', [$action, 'addBaseTag']));

        $action->addBaseTag();
        $this->assertContains('page', $cacheTags->get());
    }

    // Integration plugins active in the current env are auto-appended when
    // detection is on (the safety footgun fix); inactive ones stay absent.
    public function test_auto_enables_active_integration_plugins(): void
    {
        $bootstrap = (new Bootstrap)->autoDetectActions(true);
        $withDetected = new ReflectionMethod(Bootstrap::class, 'withDetectedActions');
        $withDetected->setAccessible(true);
        $result = $withDetected->invoke($bootstrap, [Core::class]);

        foreach ([
            WooCommerce::class => class_exists('WooCommerce'),
            Polylang::class => defined('POLYLANG_VERSION'),
            Gravityform::class => class_exists('GFForms'),
        ] as $action => $active) {
            if ($active) {
                $this->assertContains($action, $result);
            } else {
                $this->assertNotContains($action, $result);
            }
        }
    }

    public function test_nonce_cron_is_unscheduled_when_the_action_is_removed(): void
    {
        // Pretend a stale schedule exists, then bootstrap without the Nonce action
        // (opt-out) — Bootstrap cleans up the orphaned cron.
        NonceCron::register();
        $this->assertNotFalse(wp_next_scheduled(NonceCron::HOOK));

        (new Bootstrap)->store(TransientStore::class)->actions([])->autoDetectActions(false)->bootstrap();

        $this->assertFalse(wp_next_scheduled(NonceCron::HOOK));
    }

    public function test_auto_detect_actions_can_be_disabled(): void
    {
        $bootstrap = (new Bootstrap)->autoDetectActions(false);
        $withDetected = new ReflectionMethod(Bootstrap::class, 'withDetectedActions');
        $withDetected->setAccessible(true);

        $this->assertSame([Core::class], $withDetected->invoke($bootstrap, [Core::class]));
    }

    public function test_feed_and_sitemap_are_always_detected(): void
    {
        $withDetected = new ReflectionMethod(Bootstrap::class, 'withDetectedActions');
        $withDetected->setAccessible(true);

        $result = $withDetected->invoke(new Bootstrap, [Core::class]);

        $this->assertContains(Feed::class, $result);
        $this->assertContains(Sitemap::class, $result);
    }

    public function test_a_detected_action_can_be_dropped_by_filter(): void
    {
        $drop = function (array $detected) {
            unset($detected[Sitemap::class]);

            return $detected;
        };
        add_filter('cachetags/detected-actions', $drop);
        $withDetected = new ReflectionMethod(Bootstrap::class, 'withDetectedActions');
        $withDetected->setAccessible(true);

        try {
            $result = $withDetected->invoke(new Bootstrap, [Core::class]);
        } finally {
            remove_filter('cachetags/detected-actions', $drop);
        }

        $this->assertNotContains(Sitemap::class, $result);
        $this->assertContains(Feed::class, $result);
    }

    public function test_a_detected_action_is_not_duplicated_when_already_listed(): void
    {
        $bootstrap = (new Bootstrap)->autoDetectActions(true);
        $withDetected = new ReflectionMethod(Bootstrap::class, 'withDetectedActions');
        $withDetected->setAccessible(true);
        $result = $withDetected->invoke($bootstrap, [Feed::class, WooCommerce::class]);

        $this->assertSame(1, count(array_filter($result, fn ($action) => $action === Feed::class)));
        $this->assertSame(1, count(array_filter($result, fn ($action) => $action === WooCommerce::class)));
    }

    // Acorn can boot (and bootstrap cachetags) from a must-use plugin, before
    // WooCommerce/Polylang load; detection then waits for plugins_loaded.
    public function test_detection_waits_for_plugins_loaded_when_bootstrapped_early(): void
    {
        global $wp_actions;
        $fired = $wp_actions['plugins_loaded'] ?? null;
        unset($wp_actions['plugins_loaded']);

        $bootstrap = (new Bootstrap)->store(TransientStore::class)->actions([Core::class]);

        try {
            $cacheTags = $bootstrap->bootstrap();

            $this->assertFalse($cacheTags->hasAction(Feed::class), 'not bound before plugins load');
            $this->assertFalse($cacheTags->hasAction(Sitemap::class), 'not bound before plugins load');
            $this->assertFalse($cacheTags->hasAction(WooCommerce::class), 'not bound before plugins load');
            $this->assertFalse($cacheTags->hasAction(Polylang::class), 'not bound before plugins load');
            $this->assertSame(0, has_action('plugins_loaded', [$bootstrap, 'bindDetectedActions']));

            $bootstrap->bindDetectedActions();

            $this->assertTrue($cacheTags->hasAction(Feed::class));
            $this->assertTrue($cacheTags->hasAction(Sitemap::class));
            $this->assertSame(class_exists('WooCommerce'), $cacheTags->hasAction(WooCommerce::class));
            $this->assertSame(defined('POLYLANG_VERSION'), $cacheTags->hasAction(Polylang::class));
            $this->assertSame(class_exists('GFForms'), $cacheTags->hasAction(Gravityform::class));
        } finally {
            remove_action('plugins_loaded', [$bootstrap, 'bindDetectedActions'], 0);
            if ($fired !== null) {
                $wp_actions['plugins_loaded'] = $fired;
            }
        }
    }

    public function test_detected_actions_bind_at_bootstrap_once_plugins_are_loaded(): void
    {
        $cacheTags = (new Bootstrap)->store(TransientStore::class)->actions([Core::class])->bootstrap();

        $this->assertTrue($cacheTags->hasAction(Feed::class));
        $this->assertTrue($cacheTags->hasAction(Sitemap::class));
        $this->assertSame(class_exists('WooCommerce'), $cacheTags->hasAction(WooCommerce::class));
        $this->assertSame(defined('POLYLANG_VERSION'), $cacheTags->hasAction(Polylang::class));
        $this->assertSame(class_exists('GFForms'), $cacheTags->hasAction(Gravityform::class));
    }

    public function test_second_bootstrap_is_a_noop_and_does_not_duplicate_hooks(): void
    {
        $first = (new Bootstrap)
            ->store(TransientStore::class)
            ->actions([Core::class])
            ->autoDetectActions(false)
            ->baseTag(null)
            ->pruneOlderThan(null);
        $firstInstance = $first->bootstrap();

        $second = (new Bootstrap)
            ->store(TransientStore::class)
            ->actions([Core::class])
            ->autoDetectActions(false)
            ->baseTag('page')
            ->pruneOlderThan('30d');
        $secondInstance = $second->bootstrap();

        try {
            $this->assertSame($firstInstance, $secondInstance);
            $this->assertNotFalse(has_action('shutdown', [$first, 'purgeCacheTags']));
            $this->assertFalse(has_action('shutdown', [$second, 'purgeCacheTags']));
            $this->assertFalse(has_action('wp_footer', [$second, 'saveCacheTags']));
            $this->assertFalse(has_filter('rest_post_dispatch', [$second, 'saveCacheTagsRest']));
            $this->assertFalse($firstInstance->hasAction(BaseTag::class));
            $this->assertFalse($firstInstance->hasAction(PruneStore::class));
        } finally {
            remove_action('template_redirect', [$first, 'preventCachingUnstorableUrl']);
            remove_action('wp_footer', [$first, 'saveCacheTags']);
            remove_filter('rest_post_dispatch', [$first, 'saveCacheTagsRest'], 10);
            remove_action('shutdown', [$first, 'purgeCacheTags']);
            remove_action('admin_init', [$first, 'upgradeTable']);
        }
    }
}
