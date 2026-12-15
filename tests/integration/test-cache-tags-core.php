<?php

use Genero\Sage\CacheTags\CacheTags;
use Genero\Sage\CacheTags\Contracts\Action;
use Genero\Sage\CacheTags\Contracts\ClearsStoreFirst;
use Genero\Sage\CacheTags\Contracts\Invalidator;
use Genero\Sage\CacheTags\Contracts\SoftInvalidator;
use Genero\Sage\CacheTags\Contracts\Store;
use Genero\Sage\CacheTags\Invalidators\WarmInvalidator;

class RecordingStore implements Store
{
    public array $saved = [];

    public array $cleared = [];

    public bool $flushed = false;

    public bool $saveResult = true;

    public bool $clearResult = true;

    public bool $flushResult = true;

    public array $urlsFor = [];

    public function save(array $tags, string $url): bool
    {
        $this->saved[] = [$url, $tags];

        return $this->saveResult;
    }

    public function get(array $tags): array
    {
        return $this->urlsFor;
    }

    public function clear(array $urls, array $tags): bool
    {
        $this->cleared[] = [$urls, $tags];

        return $this->clearResult;
    }

    public function flush(): bool
    {
        $this->flushed = true;

        return $this->flushResult;
    }
}

class RecordingInvalidator implements Invalidator
{
    public array $clearedWith = [];

    public bool $flushed = false;

    public bool $clearResult = true;

    public bool $flushResult = true;

    public function clear(array $urls, array $tags): bool
    {
        $this->clearedWith[] = [$urls, $tags];

        return $this->clearResult;
    }

    public function flush(): bool
    {
        $this->flushed = true;

        return $this->flushResult;
    }
}

class RecordingAction implements Action
{
    public bool $bound = false;

    public function bind(): void
    {
        $this->bound = true;
    }
}

/**
 * The orchestration in CacheTags: save gating, and the invalidator-then-store
 * ordering for purge/flush (store is only touched when invalidators succeed).
 *
 * @covers \Genero\Sage\CacheTags\CacheTags
 */
class TestCacheTagsCore extends WP_UnitTestCase
{
    private $savedInstance;

    private bool $swapped = false;

    public function tear_down(): void
    {
        if ($this->swapped) {
            $this->instanceProp()->setValue(null, $this->savedInstance);
            $this->swapped = false;
        }
        parent::tear_down();
    }

    private function instanceProp(): ReflectionProperty
    {
        $prop = new ReflectionProperty(CacheTags::class, 'instance');
        $prop->setAccessible(true);

        return $prop;
    }

    private function make(Store $store, array $invalidators): CacheTags
    {
        $prop = $this->instanceProp();
        $this->savedInstance = $prop->getValue();
        $this->swapped = true;
        $prop->setValue(null, null);

        return CacheTags::make($store, false, 'Cache-Tag', $invalidators);
    }

    public function test_purge_queued_runs_invalidators_then_clears_the_store(): void
    {
        $store = new RecordingStore;
        $store->urlsFor = ['https://example.com/a/'];
        $invalidator = new RecordingInvalidator;
        $cacheTags = $this->make($store, [$invalidator]);

        $cacheTags->clear(['post:1']);

        $this->assertTrue($cacheTags->purgeQueued());
        $this->assertSame([[['https://example.com/a/'], ['post:1']]], $invalidator->clearedWith);
        $this->assertNotEmpty($store->cleared, 'store cleared after success');
    }

    public function test_purge_queued_does_not_clear_the_store_when_an_invalidator_fails(): void
    {
        $store = new RecordingStore;
        $store->urlsFor = ['https://example.com/a/'];
        $invalidator = new RecordingInvalidator;
        $invalidator->clearResult = false;
        $cacheTags = $this->make($store, [$invalidator]);

        $cacheTags->clear(['post:1']);

        $this->assertFalse($cacheTags->purgeQueued());
        $this->assertEmpty($store->cleared, 'store left intact when a purge fails');
    }

    public function test_a_required_hard_purge_goes_hard_through_soft_invalidators_once(): void
    {
        $soft = new class extends RecordingInvalidator implements SoftInvalidator
        {
            public array $hardClearedWith = [];

            public function hardClear(array $urls, array $tags): bool
            {
                $this->hardClearedWith[] = $tags;

                return true;
            }

            public function hardFlush(): bool
            {
                return true;
            }
        };
        $plain = new RecordingInvalidator;
        $cacheTags = $this->make(new RecordingStore, [$soft, $plain]);

        $cacheTags->requireHardPurge();
        $cacheTags->clear(['post:1']);
        $cacheTags->purgeQueued();

        $this->assertSame([['post:1']], $soft->hardClearedWith);
        $this->assertSame([], $soft->clearedWith);
        $this->assertCount(1, $plain->clearedWith, 'a hard-only invalidator clears as always');

        $cacheTags->clear(['post:2']);
        $cacheTags->purgeQueued();
        $this->assertSame([[[], ['post:2']]], $soft->clearedWith, 'the next purge is soft and contains only newly queued tags');

        // A second purgeQueued() with nothing new queued is a no-op (does not re-purge).
        $this->assertTrue($cacheTags->purgeQueued());
        $this->assertCount(1, $soft->clearedWith);
    }

    public function test_add_and_clear_dedupe_queued_tags_at_insert_time(): void
    {
        $cacheTags = $this->make(new RecordingStore, []);

        $cacheTags->add('post:1', 'post:1', ['post:1', 'post:2']);
        $cacheTags->clear('post:5', 'post:5', ['post:5', 'post:6']);

        $cacheRef = new ReflectionProperty($cacheTags, 'cacheTags');
        $purgeRef = new ReflectionProperty($cacheTags, 'purgeTags');

        $this->assertCount(2, $cacheRef->getValue($cacheTags));
        $this->assertCount(2, $purgeRef->getValue($cacheTags));
    }

    public function test_a_failed_purge_fires_purge_failed(): void
    {
        $invalidator = new RecordingInvalidator;
        $invalidator->clearResult = false;
        $cacheTags = $this->make(new RecordingStore, [$invalidator]);
        $messages = [];
        add_action('cachetags/purge-failed', function (string $message) use (&$messages) {
            $messages[] = $message;
        });

        $cacheTags->clear(['post:1']);
        $cacheTags->purgeQueued();

        $this->assertCount(1, $messages);
        $this->assertStringContainsString('post:1', $messages[0]);
    }

    public function test_purge_queued_is_a_noop_without_queued_tags(): void
    {
        $store = new RecordingStore;
        $invalidator = new RecordingInvalidator;
        $cacheTags = $this->make($store, [$invalidator]);

        $this->assertTrue($cacheTags->purgeQueued());
        $this->assertEmpty($invalidator->clearedWith, 'nothing queued → nothing purged');
    }

    public function test_purge_queued_runs_tag_invalidators_even_without_stored_urls(): void
    {
        // Fastly purges by Surrogate-Key and ignores URLs, so it must still run
        // when the store has no URL rows for the tag (store flushed, query-string
        // storage disabled, a deferred clear already removed the row).
        $store = new RecordingStore;
        $store->urlsFor = [];
        $invalidator = new RecordingInvalidator;
        $cacheTags = $this->make($store, [$invalidator]);

        $cacheTags->clear(['post:1']);

        $this->assertTrue($cacheTags->purgeQueued());
        $this->assertSame([[[], ['post:1']]], $invalidator->clearedWith, 'invalidator ran with the tag set');
    }

    public function test_flush_runs_invalidators_then_the_store(): void
    {
        $store = new RecordingStore;
        $invalidator = new RecordingInvalidator;
        $cacheTags = $this->make($store, [$invalidator]);

        $this->assertTrue($cacheTags->flush());
        $this->assertTrue($invalidator->flushed);
        $this->assertTrue($store->flushed);
    }

    public function test_flush_does_not_flush_the_store_when_an_invalidator_fails(): void
    {
        $store = new RecordingStore;
        $invalidator = new RecordingInvalidator;
        $invalidator->flushResult = false;
        $cacheTags = $this->make($store, [$invalidator]);

        $this->assertFalse($cacheTags->flush());
        $this->assertFalse($store->flushed, 'store not flushed when a flush fails');
    }

    public function test_save_stores_tags_for_a_front_end_url_but_skips_admin(): void
    {
        $store = new RecordingStore;
        $cacheTags = $this->make($store, []);

        $cacheTags->add(['post:1']);
        $this->assertTrue($cacheTags->save('https://example.com/page/'));
        $this->assertSame('https://example.com/page/', $store->saved[0][0] ?? null);

        $store->saved = [];
        $this->assertFalse($cacheTags->save(admin_url('edit.php')));
        $this->assertEmpty($store->saved, 'admin urls are not stored');

        $store->saveResult = false;
        $this->assertFalse($cacheTags->save('https://example.com/failed/'), 'store failure is returned to the caller');
    }

    public function test_clears_store_first_invalidator_clears_before_invalidating_so_concurrent_saves_survive(): void
    {
        $events = [];
        $store = new class($events) extends RecordingStore
        {
            public function __construct(private array &$events) {}

            public function clear(array $urls, array $tags): bool
            {
                $this->events[] = 'store:clear';

                return parent::clear($urls, $tags);
            }

            public function save(array $tags, string $url): bool
            {
                $this->events[] = 'store:save';

                return parent::save($tags, $url);
            }
        };
        $store->urlsFor = ['https://example.com/a/'];

        $invalidator = new class($events, $store) extends RecordingInvalidator implements ClearsStoreFirst
        {
            public function __construct(private array &$events, private RecordingStore $store) {}

            public function clear(array $urls, array $tags): bool
            {
                $this->events[] = 'invalidator:clear';
                // Simulate a concurrent visitor re-rendering /a/ mid-purge.
                $this->store->save(['post:1'], 'https://example.com/a/');

                return parent::clear($urls, $tags);
            }
        };

        $cacheTags = $this->make($store, [$invalidator]);
        $cacheTags->clear(['post:1']);

        $this->assertTrue($cacheTags->purgeQueued());
        $this->assertSame(['store:clear', 'invalidator:clear', 'store:save'], $events, 'store cleared before invalidation so the concurrent save is not wiped');
        $this->assertCount(1, $store->cleared, 'store is not cleared a second time after invalidation');
    }

    public function test_clears_store_first_still_runs_invalidators_when_store_clear_fails(): void
    {
        $store = new RecordingStore;
        $store->urlsFor = ['https://example.com/a/'];
        $store->clearResult = false;
        $invalidator = new class extends RecordingInvalidator implements ClearsStoreFirst {};
        $cacheTags = $this->make($store, [$invalidator]);

        $cacheTags->clear(['post:1']);

        $this->assertFalse($cacheTags->purgeQueued());
        $this->assertCount(1, $invalidator->clearedWith, 'stale cache files are still evicted even if store clear fails');
    }

    public function test_clears_store_first_paired_with_remote_invalidator_keeps_invalidator_first_ordering(): void
    {
        $store = new RecordingStore;
        $store->urlsFor = ['https://example.com/a/'];
        $local = new class extends RecordingInvalidator implements ClearsStoreFirst {};
        $remote = new RecordingInvalidator;
        $remote->clearResult = false;
        $cacheTags = $this->make($store, [$local, $remote]);

        $cacheTags->clear(['post:1']);

        $this->assertFalse($cacheTags->purgeQueued());
        $this->assertEmpty($store->cleared, 'store stays intact when a remote invalidator fails');
    }

    public function test_clears_store_first_paired_with_warmer_clears_first_on_purge_but_not_flush(): void
    {
        $events = [];
        $store = new class($events) extends RecordingStore
        {
            public function __construct(private array &$events) {}

            public function clear(array $urls, array $tags): bool
            {
                $this->events[] = 'store:clear';

                return parent::clear($urls, $tags);
            }

            public function flush(): bool
            {
                $this->events[] = 'store:flush';

                return parent::flush();
            }
        };
        $store->urlsFor = ['https://example.com/a/'];

        $local = new class($events) extends RecordingInvalidator implements ClearsStoreFirst
        {
            public function __construct(private array &$events) {}

            public function clear(array $urls, array $tags): bool
            {
                $this->events[] = 'local:clear';

                return parent::clear($urls, $tags);
            }

            public function flush(): bool
            {
                $this->events[] = 'local:flush';

                return parent::flush();
            }
        };

        $cacheTags = $this->make($store, [$local, new WarmInvalidator]);
        $cacheTags->clear(['post:1']);
        $this->assertTrue($cacheTags->purgeQueued());
        $this->assertSame(['store:clear', 'local:clear'], $events);

        $events = [];
        $this->assertTrue($cacheTags->flush());
        $this->assertSame(['local:flush', 'store:flush'], $events, 'flush keeps store intact until WarmInvalidator can read it');
    }

    public function test_clears_store_first_flushes_store_before_invalidator(): void
    {
        $events = [];
        $store = new class($events) extends RecordingStore
        {
            public function __construct(private array &$events) {}

            public function flush(): bool
            {
                $this->events[] = 'store:flush';

                return parent::flush();
            }
        };
        $local = new class($events) extends RecordingInvalidator implements ClearsStoreFirst
        {
            public function __construct(private array &$events) {}

            public function flush(): bool
            {
                $this->events[] = 'local:flush';

                return parent::flush();
            }
        };

        $cacheTags = $this->make($store, [$local]);

        $this->assertTrue($cacheTags->flush());
        $this->assertSame(['store:flush', 'local:flush'], $events);
    }

    // Regression for the herrfors alert-banner bug: unpublishing several posts
    // in one language in sequence. The first purge clears the banner page's
    // stored row for archive:{type}:{lang}; the next purge then finds no URL,
    // but the tag-based (Fastly) invalidator MUST still purge by Surrogate-Key —
    // otherwise that one language's banner stays permanently stuck.
    public function test_repeated_purges_of_a_tag_keep_reaching_the_tag_invalidator(): void
    {
        $store = new RecordingStore;
        $store->urlsFor = ['https://example.com/'];
        $invalidator = new RecordingInvalidator;
        $cacheTags = $this->make($store, [$invalidator]);

        // First unpublish: the banner URL is found, purged, and its row removed.
        $cacheTags->clear(['archive:alert:fi']);
        $this->assertTrue($cacheTags->purgeQueued());

        // Second unpublish in the same language: the store no longer has the URL.
        $store->urlsFor = [];
        $invalidator->clearedWith = [];
        $cacheTags->clear(['archive:alert:fi']);
        $this->assertTrue($cacheTags->purgeQueued());

        $this->assertSame(
            [[[], ['archive:alert:fi']]],
            $invalidator->clearedWith,
            'Fastly still purges by tag when the store has no URL for it'
        );
    }

    public function test_bind_action_tracks_it_for_has_action(): void
    {
        $cacheTags = $this->make(new RecordingStore, []);
        $action = new RecordingAction;

        $cacheTags->bindAction($action);

        $this->assertTrue($action->bound, 'bind() was called');
        $this->assertTrue($cacheTags->hasAction($action));
        $this->assertTrue($cacheTags->hasAction(RecordingAction::class));
        $this->assertFalse($cacheTags->hasAction('No\\Such\\Action'));
    }
}
