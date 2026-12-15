<?php

namespace Genero\Sage\CacheTags;

use Genero\Sage\CacheTags\Contracts\Action;
use Genero\Sage\CacheTags\Contracts\ClearsStoreFirst;
use Genero\Sage\CacheTags\Contracts\Invalidator;
use Genero\Sage\CacheTags\Contracts\PrunableStore;
use Genero\Sage\CacheTags\Contracts\SoftInvalidator;
use Genero\Sage\CacheTags\Contracts\Store;
use Genero\Sage\CacheTags\Invalidators\DebugCacheInvalidator;
use Genero\Sage\CacheTags\Invalidators\WarmInvalidator;
use WP_Term;

class CacheTags
{
    const FILTER_TAGS = 'cachetags/filter-tags';

    /**
     * Default ceiling for the combined tag header in bytes. Matches Fastly's
     * Surrogate-Key total limit (16 KB); reaching it makes Fastly drop the
     * offending key and every key after it, so we collapse before then.
     * Cloudflare's Cache-Tag has the same 16 KB cap, and its comma separator is
     * one byte like the space, so one budget fits both headers.
     */
    const FILTER_MAX_HEADER_BYTES = 'cachetags/max-header-bytes';

    protected static ?CacheTags $instance = null;

    /**
     * @var Tag[]
     */
    protected array $cacheTags = [];

    /**
     * @var array<string, true>
     */
    protected array $seenCacheTags = [];

    /**
     * @var Tag[]
     */
    protected array $purgeTags = [];

    /**
     * @var array<string, true>
     */
    protected array $seenPurgeTags = [];

    /** Send the queued purge hard even through soft invalidators. @see requireHardPurge() */
    protected bool $hardPurge = false;

    /**
     * Memoized result of get() — the normalize + filter + bound pipeline is run
     * once per request, not on each of the save() and header consumers. Reset
     * whenever tags change.
     *
     * @var string[]|null
     */
    protected ?array $boundedTags = null;

    /**
     * @var Action[]
     */
    protected array $actions = [];

    protected function __construct(
        public readonly Store $store,
        public readonly bool $debug = false,
        /** @var string|array<int|string, string>|null Header name(s), optionally mapped to a separator */
        public readonly string|array|null $httpHeader = 'Cache-Tag',
        /** @var Invalidator[] */
        public readonly array $invalidators = [],
    ) {}

    public static function getInstance(): ?CacheTags
    {
        return self::$instance;
    }

    /**
     * Create or get the singleton instance.
     */
    public static function make(
        Store $store,
        bool $debug = false,
        string|array|null $httpHeader = 'Cache-Tag',
        /** @var Invalidator[] */
        array $invalidators = [],
    ): CacheTags {
        if (self::$instance === null) {
            self::$instance = new self($store, $debug, $httpHeader, $invalidators);
        }

        return self::$instance;
    }

    /**
     * Add cache tags to this page load.
     *
     * Accepts Tag objects and/or plain strings (a site's custom tags, anything
     * built elsewhere) as individual arguments or arrays, nested freely — strings
     * are parsed to Tags so the rest of the pipeline works with structure:
     *
     *     $cacheTags->add(Tag::post(5));
     *     $cacheTags->add('post:5', 'term:9');
     *     $cacheTags->add([...CoreTags::posts($ids), 'my:custom:tag']);
     *
     * @param  string|Tag|array<string|Tag|array>  ...$tags
     */
    public function add(string|Tag|array ...$tags): void
    {
        if ($tags === []) {
            return;
        }

        if ($this->cacheTags === []) {
            $this->seenCacheTags = [];
        }

        $added = false;
        foreach (Tag::fromMany($tags) as $tag) {
            $key = (string) $tag;
            if (! isset($this->seenCacheTags[$key])) {
                $this->seenCacheTags[$key] = true;
                $this->cacheTags[] = $tag;
                $added = true;
            }
        }

        if ($added) {
            $this->boundedTags = null;
        }
    }

    /**
     * Return the cache tags for this page load, as strings ready for the header
     * and store.
     *
     * @return string[]
     */
    public function get(): array
    {
        if ($this->boundedTags !== null) {
            return $this->boundedTags;
        }

        return $this->boundedTags = Tag::toStrings($this->bound($this->resolveTags($this->cacheTags)));
    }

    /**
     * Apply the FILTER_TAGS transforms — the Site prefix and Polylang language
     * variants — to the accumulated Tags, drop any whose serialized form isn't a
     * header-safe token, and dedupe. Tags stay structured throughout; only the
     * header/store/invalidator edges serialize them.
     *
     * @param  Tag[]  $tags
     * @return Tag[]
     */
    protected function resolveTags(array $tags): array
    {
        // fromMany tolerates a filter that returns strings or nested arrays.
        $tags = Tag::fromMany(apply_filters(self::FILTER_TAGS, $tags));

        return $this->dedupe(array_values(array_filter(
            $tags,
            fn ($tag) => Util::isValidTag((string) $tag)
        )));
    }

    /**
     * Keep the emitted tag set within the cache provider's header budget.
     *
     * When the combined header would exceed the limit, the high-cardinality
     * per-object tags (a post or term per listed item) are collapsed to their
     * coarse "any" form, which is purged on any change to that post type or
     * taxonomy. The result over-purges rather than silently dropping tags
     * (which a provider would do on overflow, leaving stale content).
     *
     * @param  Tag[]  $tags
     * @return Tag[]
     */
    protected function bound(array $tags): array
    {
        $limit = (int) apply_filters(self::FILTER_MAX_HEADER_BYTES, 16384);

        if ($limit <= 0 || $this->headerLength($tags) <= $limit) {
            return $tags;
        }

        $postIds = [];
        $termIds = [];
        foreach ($tags as $tag) {
            if ($tag->type === 'post' && is_int($tag->id)) {
                $postIds[] = $tag->id;
            } elseif ($tag->type === 'term' && is_int($tag->id)) {
                $termIds[] = $tag->id;
            }
        }

        // Batch-prime post/term caches before collapse() so get_post_type() and
        // get_term() don't execute N+1 queries at wp_footer on overflow pages.
        if ($postIds !== [] && function_exists('_prime_post_caches')) {
            _prime_post_caches(array_values(array_unique($postIds)), false, false);
        }
        if ($termIds !== [] && function_exists('_prime_term_caches')) {
            _prime_term_caches(array_values(array_unique($termIds)), false);
        }

        $kept = [];
        $coarse = [];

        foreach ($tags as $tag) {
            $collapsed = $this->collapse($tag);

            if ($collapsed === null) {
                $kept[] = $tag;
            } else {
                $coarse[] = $collapsed;
            }
        }

        // Coarse collapse tags first so they survive the final trim — they keep
        // the page purgeable on any change to that post type / taxonomy.
        $bounded = $this->dedupe([...$coarse, ...$kept]);

        // Tags that can't be collapsed (user:, comment:, option:, …) can still
        // exceed the budget. Rather than let the provider silently drop the
        // overflow (and every key after it), trim deterministically to fit.
        if ($this->headerLength($bounded) > $limit) {
            $bounded = $this->fitToBudget($bounded, $limit);
        }

        return $bounded;
    }

    /**
     * Collapse a high-cardinality post/term tag to its coarse "any" form, or
     * return null when it can't be collapsed (so the caller keeps it as-is).
     *
     * Works on the structured Tag and carries its scopes onto the coarse tag, so
     * there's no string parsing or prefix juggling here.
     */
    protected function collapse(Tag $tag): ?Tag
    {
        $coarse = null;

        if ($tag->type === 'post' && is_int($tag->id)) {
            $type = get_post_type($tag->id);
            $coarse = $type ? Tag::archive($type)->any() : null;
        } elseif ($tag->type === 'term' && is_int($tag->id)) {
            $term = get_term($tag->id);
            $coarse = $term instanceof WP_Term ? Tag::taxonomy($term->taxonomy)->any() : null;
        }

        if ($coarse === null) {
            return null;
        }

        foreach ($tag->scopes as [$dimension, $value]) {
            $coarse = $coarse->scope($dimension, $value);
        }

        return $coarse;
    }

    /**
     * Byte length of the space-joined header for a set of tags.
     *
     * @param  Tag[]  $tags
     */
    protected function headerLength(array $tags): int
    {
        return strlen(implode(' ', Tag::toStrings($tags)));
    }

    /**
     * Remove duplicate tags (compared by their string form), preserving order.
     *
     * @param  Tag[]  $tags
     * @return Tag[]
     */
    protected function dedupe(array $tags): array
    {
        $seen = [];
        $unique = [];

        foreach ($tags as $tag) {
            $string = (string) $tag;
            if (! isset($seen[$string])) {
                $seen[$string] = true;
                $unique[] = $tag;
            }
        }

        return $unique;
    }

    /**
     * Trim a tag list so the space-joined header stays within $limit bytes,
     * preserving order (callers place the must-keep coarse tags first).
     *
     * @param  Tag[]  $tags
     * @return Tag[]
     */
    protected function fitToBudget(array $tags, int $limit): array
    {
        $fitted = [];
        $length = 0;

        foreach ($tags as $tag) {
            $length += ($fitted ? 1 : 0) + strlen((string) $tag); // +1 for the separator
            if ($length > $limit) {
                break;
            }
            $fitted[] = $tag;
        }

        return $fitted;
    }

    /**
     * Save current accumulated tags for current page url.
     *
     * Return type is intentionally untyped (documented via PHPDoc) so 3.x
     * subclasses declaring `: void` stay compatible.
     *
     * @return bool
     */
    public function save(string $url)
    {
        if (is_admin()) {
            return false;
        }

        // Avoid cluttering if there's admin-like urls
        $adminUrl = admin_url();
        if ($adminUrl && str_starts_with($url, $adminUrl)) {
            return false;
        }

        return $this->store->save($this->get(), $url);
    }

    /**
     * Queue tags to be cleared from cache. Accepts strings and/or Tag objects as
     * individual arguments or arrays, nested freely (see add()).
     *
     * @param  string|Tag|array<string|Tag|array>  ...$tags
     */
    public function clear(string|Tag|array ...$tags): void
    {
        if ($tags === []) {
            return;
        }

        if ($this->purgeTags === []) {
            $this->seenPurgeTags = [];
        }

        foreach (Tag::fromMany($tags) as $tag) {
            $key = (string) $tag;
            if (! isset($this->seenPurgeTags[$key])) {
                $this->seenPurgeTags[$key] = true;
                $this->purgeTags[] = $tag;
            }
        }
    }

    /**
     * Send this request's queued purge hard, also through soft invalidators: for
     * content that must stop being served at once (Core calls it when a post is
     * unpublished or given a password).
     */
    public function requireHardPurge(): void
    {
        $this->hardPurge = true;
    }

    public function purgeQueued(): bool
    {
        $queued = $this->purgeTags;
        $this->purgeTags = [];
        $this->seenPurgeTags = [];

        $hard = $this->hardPurge;
        $this->hardPurge = false;

        $tags = Tag::toStrings($this->resolveTags($queued));

        if (empty($tags)) {
            return true;
        }

        $urls = $this->store->get($tags);

        // Note: we do NOT bail when $urls is empty. Tag-based invalidators
        // (Fastly purges by Surrogate-Key) must still run — the edge can hold an
        // object whose URL the store no longer has (store flushed, query-string
        // storage disabled, a deferred clear ran). URL-based invalidators given
        // an empty URL list simply no-op.

        $clearStoreFirst = $this->shouldClearStoreFirst();
        $storeCleared = true;

        if ($clearStoreFirst) {
            // Local file-cache invalidators delete URLs in a loop; clearing the
            // store first ensures a concurrent render of an already-deleted URL
            // keeps its freshly inserted rows instead of having them wiped when
            // the bulk purge finishes.
            $storeCleared = $this->store->clear($urls, $tags);
        }

        // Run all invalidators but keep track if something failed.
        $result = array_reduce(
            $this->invalidators,
            fn ($result, $invalidator) => ($hard && $invalidator instanceof SoftInvalidator ? $invalidator->hardClear($urls, $tags) : $invalidator->clear($urls, $tags)) ? $result : false,
            true
        );

        if ($clearStoreFirst) {
            $result = $result && $storeCleared;
        } elseif ($result) {
            // Clear tag caches only if the invalidators succeeded.
            $result = $this->store->clear($urls, $tags);
        }

        // Surface a failure that would otherwise be swallowed (stale at the edge).
        if (! $result) {
            $this->logFailure(sprintf('purge failed for %d tag(s): %s', count($tags), implode(' ', array_slice($tags, 0, 20))));
        }

        return $result;
    }

    /**
     * Flush all caches. With $hard, soft invalidators purge instead of marking
     * content stale, so nothing old is served while it revalidates.
     */
    public function flush(bool $hard = false): bool
    {
        $clearStoreFirst = $this->shouldClearStoreFirst(forFlush: true);
        $storeFlushed = true;

        if ($clearStoreFirst) {
            $storeFlushed = $this->store->flush();
        }

        // Run all invalidators but keep track if something failed.
        $result = array_reduce(
            $this->invalidators,
            fn ($result, $invalidator) => ($hard && $invalidator instanceof SoftInvalidator ? $invalidator->hardFlush() : $invalidator->flush()) ? $result : false,
            true
        );

        if ($clearStoreFirst) {
            $result = $result && $storeFlushed;
        } elseif ($result) {
            // Flush the tag caches only if invalidators succeeded.
            $result = $this->store->flush();
        }

        if (! $result) {
            $this->logFailure('flush failed');
        }

        return $result;
    }

    /**
     * Whether the store should be cleared before invalidators run. True when at
     * least one invalidator opts into ClearsStoreFirst and no other invalidator
     * needs the store kept intact (e.g. a remote invalidator that may fail, or
     * WarmInvalidator during flush() which reads store->urls()).
     */
    protected function shouldClearStoreFirst(bool $forFlush = false): bool
    {
        $hasClearFirst = false;

        foreach ($this->invalidators as $invalidator) {
            if ($invalidator instanceof ClearsStoreFirst) {
                $hasClearFirst = true;

                continue;
            }

            if ($invalidator instanceof DebugCacheInvalidator) {
                continue;
            }

            if (! $forFlush && $invalidator instanceof WarmInvalidator) {
                continue;
            }

            return false;
        }

        return $hasClearFirst;
    }

    /**
     * Garbage-collect store entries last seen before $olderThan. Returns the rows
     * removed, or null when the active store doesn't support pruning.
     */
    public function prune(\DateTimeInterface $olderThan, int $batch = 1000): ?int
    {
        return $this->store instanceof PrunableStore
            ? $this->store->prune($olderThan, $batch)
            : null;
    }

    protected function logFailure(string $message): void
    {
        // For a site's own alerting: the logger below may write to a file no
        // one watches.
        do_action('cachetags/purge-failed', $message);

        $message = "[cachetags] {$message}";

        // Prefer a framework logger (Acorn/Laravel) so failures land in the
        // site's normal log pipeline; surface to the operator under WP-CLI;
        // otherwise fall back to the PHP error log.
        if (function_exists('logger')) {
            logger()->error($message);
        } elseif (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
            \WP_CLI::warning($message);
        } else {
            error_log($message);
        }
    }

    /**
     * Bind and track an action instance.
     */
    public function bindAction(Action $action): void
    {
        $action->bind();
        $this->actions[] = $action;
    }

    /**
     * Check if an action is registered (by class name or instance).
     */
    public function hasAction(string|Action $action): bool
    {
        $actionClass = is_string($action) ? $action : get_class($action);

        foreach ($this->actions as $registeredAction) {
            if (get_class($registeredAction) === $actionClass) {
                return true;
            }
        }

        return false;
    }

    /**
     * The bound action of a class, if any.
     *
     * @template T of Action
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    public function action(string $class): ?Action
    {
        foreach ($this->actions as $registeredAction) {
            if (get_class($registeredAction) === $class) {
                return $registeredAction;
            }
        }

        return null;
    }
}
