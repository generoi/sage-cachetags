<?php

namespace Genero\Sage\CacheTags;

use Genero\Sage\CacheTags\Actions\Core;
use Genero\Sage\CacheTags\Concerns\CreatesDatabaseTable;
use Genero\Sage\CacheTags\Contracts\Action;
use Genero\Sage\CacheTags\Contracts\Invalidator;
use Genero\Sage\CacheTags\Contracts\Store;
use Genero\Sage\CacheTags\Stores\WordpressDbStore;
use WP_REST_Request;
use WP_Site;

/**
 * Bootstrap CacheTags for standalone WordPress usage (without Acorn).
 */
class Bootstrap
{
    use CreatesDatabaseTable;

    /**
     * Query parameters that never change the cached representation and so are
     * excluded from the stored REST URL. Deliberately minimal: stripping a
     * param risks collapsing two distinct CDN entries into one store key (so a
     * purge would miss one), while keeping a param is always purge-safe. Only
     * these random per-request values are dropped — any cache entry keyed on
     * them is never reused, so collapsing them can't cause staleness, and
     * keeping them would just bloat the store with dead keys. Everything else
     * (incl. context, which changes the body) is cached separately.
     */
    const IGNORED_QUERY_PARAMS = ['_wpnonce', '_'];

    /**
     * Server parameters that DO change the response body, so they belong in the
     * cache key even though they aren't registered route arguments.
     */
    const RESPONSE_QUERY_PARAMS = ['_embed', '_fields', '_envelope', '_locale'];

    const FILTER_URL_IGNORED_PARAMS = 'cachetags/rest-url-ignored-params';

    protected bool $debug;

    protected ?CacheTags $cacheTags = null;

    public function __construct(
        ?bool $debug = null,
        protected string|array|null $httpHeader = 'Cache-Tag',
        protected bool $disable = false,
        protected string|Store $store = WordpressDbStore::class,
        protected array $invalidators = [],
        /** @var Action[] */
        protected array $actions = [Core::class],
        protected bool $autoDetectActions = true,
        protected ?string $baseTag = 'page',
        protected ?string $pruneOlderThan = '30d',
        /** @var string[] Path patterns the warmer skips (see Warmer) */
        protected array $warmSkip = [],
        protected bool $kinstaRemoveTermMenuClears = false,
    ) {
        $this->debug = $debug ?? (defined('WP_DEBUG') ? WP_DEBUG : false);
    }

    /**
     * Set the store implementation.
     */
    public function store(string|Store $store): static
    {
        $this->store = $store;

        return $this;
    }

    /**
     * Set invalidators.
     */
    public function invalidators(string|Invalidator|array $invalidators): static
    {
        $this->invalidators = [...(is_array($invalidators) ? $invalidators : [$invalidators])];

        return $this;
    }

    /**
     * Set actions.
     */
    public function actions(string|Action|array $actions): static
    {
        $this->actions = [...(is_array($actions) ? $actions : [$actions])];

        return $this;
    }

    /**
     * Set debug mode.
     */
    public function debug(bool $debug): static
    {
        $this->debug = $debug;

        return $this;
    }

    /**
     * Set the tag header name, or several to emit at once. Tags are
     * space-separated unless a separator is given per header, e.g.
     * ['Surrogate-Key' => ' ', 'Cache-Tag' => ','] while moving from Fastly to
     * Cloudflare.
     *
     * @param  string|array<int|string, string>|null  $header
     */
    public function httpHeader(string|array|null $header): static
    {
        $this->httpHeader = $header;

        return $this;
    }

    /**
     * Disable cache tags.
     */
    public function disable(bool $disable = true): static
    {
        $this->disable = $disable;

        return $this;
    }

    /**
     * Auto-enable integration actions (WooCommerce, Polylang, Gravity Forms) when
     * their plugin is active. On by default; opt out for full manual control.
     */
    public function autoDetectActions(bool $enable = true): static
    {
        $this->autoDetectActions = $enable;

        return $this;
    }

    /**
     * Set (or disable, with null) the base tag added to every cacheable page and
     * REST response — a single key to purge all WordPress-served pages at once
     * (static assets, which never carry it, stay cached). Default "page".
     */
    public function baseTag(?string $tag): static
    {
        $this->baseTag = $tag;

        return $this;
    }

    /**
     * Set (or disable, with null) the age past which store rows not re-rendered
     * are garbage-collected daily. Default "30d"; must exceed the edge cache TTL.
     */
    public function pruneOlderThan(?string $age): static
    {
        $this->pruneOlderThan = $age;

        return $this;
    }

    /**
     * Set the path patterns (regular expressions) the warmer leaves unwarmed,
     * e.g. ['#^/search/#']. URLs with a query string are always skipped.
     *
     * @param  string[]  $patterns
     */
    public function warmSkip(array $patterns): static
    {
        $this->warmSkip = $patterns;

        return $this;
    }

    /**
     * Remove kinsta-mu-plugins' whole-site clear on term and menu saves, which
     * the tag purges already cover (see Actions\KinstaTermMenuClears). Only
     * applies with a Kinsta invalidator. Off by default.
     */
    public function kinstaRemoveTermMenuClears(bool $enable = true): static
    {
        $this->kinstaRemoveTermMenuClears = $enable;

        return $this;
    }

    /**
     * Bootstrap CacheTags and return the instance.
     *
     * Idempotent once CacheTags has been initialized: a second bootstrap call
     * (e.g. Acorn auto-discovering CacheTagsServiceProvider after a mu-plugin
     * already bootstrapped CacheTags) returns the existing instance without
     * re-binding actions or registering duplicate WordPress hooks.
     */
    public function bootstrap(): CacheTags
    {
        if (($existing = CacheTags::getInstance()) !== null) {
            return $this->cacheTags = $existing;
        }

        Warmer::$skip = $this->warmSkip;
        $store = $this->resolve($this->store, Store::class);

        $this->cacheTags = CacheTags::make(
            store: $store,
            debug: $this->debug,
            httpHeader: $this->httpHeader,
            invalidators: array_map(
                fn ($invalidator) => $this->resolve($invalidator, Invalidator::class),
                array_filter($this->invalidators)
            ),
        );

        // Register WP-CLI commands if available
        $this->registerWpCliCommands();

        // Ensure the cache tags table is created for newly added multisite subsites.
        // The activation hook only provisions sites existing at activation time.
        if (is_multisite()) {
            add_action('wp_initialize_site', [$this, 'createTableForNewSite'], 100);
        }

        // Apply schema migrations for existing installs — activation hooks don't
        // re-run on plugin updates. Runs per-site in admin; `wp cachetags
        // database` covers headless/network upgrades.
        if (! $this->disable && $store instanceof WordpressDbStore) {
            add_action('admin_init', [$this, 'upgradeTable']);
        }

        // Bind actions and the save/purge hooks — unless disabled. Binding only
        // when enabled keeps a disabled install fully inert; the Nonce action in
        // particular would otherwise schedule its cron via a deferred init hook.
        if (! $this->disable) {
            $this->bindActions();

            add_action('template_redirect', [$this, 'preventCachingUnstorableUrl']);
            add_action('wp_footer', [$this, 'saveCacheTags']);
            add_filter('rest_post_dispatch', [$this, 'saveCacheTagsRest'], 10, 3);
            add_action('shutdown', [$this, 'purgeCacheTags']);

            // The Nonce / PruneStore actions own their crons and register them in
            // bind(); clean up an orphaned schedule when either is opted out.
            if (! $this->cacheTags->hasAction(Actions\Nonce::class)) {
                NonceCron::unschedule();
            }
            if (! $this->cacheTags->hasAction(Actions\PruneStore::class)) {
                PruneCron::unschedule();
            }
        } else {
            NonceCron::unschedule();
            PruneCron::unschedule();
        }

        return $this->cacheTags;
    }

    protected function registerWpCliCommands(): void
    {
        if (! defined('WP_CLI') || ! WP_CLI || ! class_exists('WP_CLI')) {
            return;
        }

        \WP_CLI::add_command('cachetags database', WpCli\DatabaseCommand::class);
        \WP_CLI::add_command('cachetags flush', WpCli\FlushCommand::class);
        \WP_CLI::add_command('cachetags clear', WpCli\ClearCommand::class);
        \WP_CLI::add_command('cachetags status', WpCli\StatusCommand::class);
        \WP_CLI::add_command('cachetags prune', WpCli\PruneCommand::class);
        \WP_CLI::add_command('cachetags warm', WpCli\WarmCommand::class);
    }

    protected function bindActions(): void
    {
        $actions = array_map(
            fn ($action) => match (true) {
                is_string($action) => new $action($this->cacheTags),
                $action instanceof Action => $action,
                default => throw new \InvalidArgumentException('Action must implement '.Action::class),
            },
            array_filter($this->actions)
        );

        // Always-on base tag (unless disabled with baseTag(null)) — bound with the
        // configured tag name, so a single purge clears all WP-served pages.
        if ($this->baseTag) {
            $actions[] = new Actions\BaseTag($this->cacheTags, $this->baseTag);
        }

        // Daily store garbage collection (unless disabled with prune-older-than:
        // null) — bound with the configured age.
        if ($this->pruneOlderThan !== null) {
            $actions[] = new Actions\PruneStore($this->cacheTags, $this->pruneOlderThan);
        }

        // Kinsta's term/menu full clears go only where a Kinsta invalidator
        // purges those saves by tag instead.
        if ($this->kinstaRemoveTermMenuClears && $this->usesKinsta()) {
            $actions[] = new Actions\KinstaTermMenuClears($this->cacheTags);
        }

        foreach ($actions as $action) {
            $this->cacheTags->bindAction($action);
        }

        // Integrations are regular plugins. Acorn, and so the theme's cachetags,
        // can boot from a must-use plugin before they load, so detect them once
        // every plugin has.
        if (did_action('plugins_loaded')) {
            $this->bindDetectedActions();
        } else {
            add_action('plugins_loaded', [$this, 'bindDetectedActions'], 0);
        }
    }

    protected function usesKinsta(): bool
    {
        foreach ($this->cacheTags->invalidators as $invalidator) {
            if ($invalidator instanceof Invalidators\KinstaCacheInvalidator) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bind the integration actions detected by withDetectedActions() that the
     * configuration doesn't already list.
     */
    public function bindDetectedActions(): void
    {
        $configured = array_filter($this->actions);

        foreach (array_slice($this->withDetectedActions($configured), count($configured)) as $action) {
            $this->cacheTags->bindAction(new $action($this->cacheTags));
        }
    }

    /**
     * Auto-enable integration actions whose plugin is active (WooCommerce,
     * Polylang, Gravity Forms), so their safety vetoes (cart/checkout/account,
     * prepopulated forms) and language-aware purging aren't silently missing when
     * an operator forgets to list them; and Feed and Sitemap, which act only on
     * those requests, so a page cache storing them can purge them. Toggle with
     * autoDetectActions(), or drop one with the `cachetags/detected-actions`
     * filter.
     *
     * @param  array<string|Action>  $actions
     * @return array<string|Action>
     */
    protected function withDetectedActions(array $actions): array
    {
        if (! $this->autoDetectActions) {
            return $actions;
        }

        $detected = array_filter((array) apply_filters('cachetags/detected-actions', [
            Actions\WooCommerce::class => class_exists('WooCommerce'),
            Actions\Polylang::class => defined('POLYLANG_VERSION'),
            Actions\Gravityform::class => class_exists('GFForms'),
            Actions\Feed::class => true,
            Actions\Sitemap::class => true,
        ]));

        foreach (array_keys($detected) as $action) {
            if (! $this->hasActionClass($actions, $action)) {
                $actions[] = $action;
            }
        }

        return $actions;
    }

    /**
     * @param  array<string|Action>  $actions
     */
    protected function hasActionClass(array $actions, string $class): bool
    {
        foreach ($actions as $action) {
            if ($action === $class || $action instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Create the cache tags table for a newly initialized multisite subsite.
     */
    public function createTableForNewSite(WP_Site $newSite): void
    {
        switch_to_blog((int) $newSite->blog_id);

        try {
            $this->createTable();
        } finally {
            restore_current_blog();
        }
    }

    public function saveCacheTags(): void
    {
        if (! Util::isCacheableRequest()) {
            // Make the non-cacheable verdict (preview, logged-in, forms, cart,
            // …) actionable: page caches (WP Super Cache, Batcache, the theme
            // cache-control providers) honour DONOTCACHEPAGE. Edge caches key on
            // Cache-Control sent earlier, so their bypass must come from the
            // theme/VCL consulting Util::isCacheableRequest().
            $this->preventPageCaching();

            return;
        }

        // WordPress sends no-store on a 404, so no URL-based purge has anything
        // to clear, and every path a scanner probes would otherwise leave rows.
        // The tag header stays, for a tag-based edge that holds 404s anyway.
        if (is_404()) {
            return;
        }

        // A search, filter or sort whose query string the stored URL would drop
        // (see Util::isUnstoredQueryVariant) gets no store row, so keep page
        // caches off it too — otherwise a page cache could store it without
        // tags. Its header stays.
        if (Util::isUnstoredQueryVariant()) {
            $this->preventPageCaching();

            return;
        }

        // If the store write failed (e.g. after deadlock retries), keep page
        // caches from storing a copy that has no rows and can never be purged.
        if (! $this->cacheTags->save(Util::currentUrl())) {
            $this->preventPageCaching();
        }
    }

    /**
     * A page whose URL is too long for the store can't be purged, so keep every
     * cache off it: DONOTCACHEPAGE for page caches, no-cache headers (sent
     * before output) for the edge.
     */
    public function preventCachingUnstorableUrl(): void
    {
        if (Util::isStorableUrl(Util::currentUrl())) {
            return;
        }

        $this->preventPageCaching();
        nocache_headers();
    }

    /**
     * Signal page caches not to store this response. Isolated as a seam so
     * tests can assert bypasses without PHP's immutable constant leaking across
     * test methods.
     */
    protected function preventPageCaching(): void
    {
        if (! defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
    }

    public function saveCacheTagsRest($response, $server, WP_REST_Request $request)
    {
        if (Util::isCacheableRestRequest($request) && Util::isCacheableRestResponse($response)) {
            $this->cacheTags->save($this->restUrl($request));
        }

        return $response;
    }

    /**
     * Build the canonical URL a REST response is cached under.
     *
     * Query parameters that change the representation (e.g. page, per_page,
     * filters) are preserved and sorted so paginated/filtered collection
     * variants get distinct, stable store keys that match what a CDN caches.
     *
     * Only parameters the matched route actually registers are kept, so
     * arbitrary client-supplied params can't fork the cache key and bloat the
     * store. Parameters internal to the REST machinery are dropped too.
     */
    protected function restUrl(WP_REST_Request $request): string
    {
        $url = strtok(rest_url($request->get_route()), '?');
        $params = $request->get_query_params();

        // Keep parameters declared by the matched route plus the server params
        // that change the response body, so arbitrary client params can't fork
        // the cache key while representation-affecting ones are preserved.
        $registered = $request->get_attributes()['args'] ?? [];
        if (! empty($registered)) {
            $params = array_intersect_key($params, $registered + array_flip(self::RESPONSE_QUERY_PARAMS));
        }

        $ignored = apply_filters(self::FILTER_URL_IGNORED_PARAMS, self::IGNORED_QUERY_PARAMS);
        $params = array_diff_key($params, array_flip($ignored));

        if (empty($params)) {
            return $url;
        }

        ksort($params);
        $full = $url.'?'.http_build_query($params);

        // Fall back to the bare route if the query string overflows the url
        // column (varchar 2048), matching Util::currentUrl — a silently truncated
        // URL would never match what the edge cached.
        return strlen($full) <= Util::MAX_URL_LENGTH ? $full : $url;
    }

    public function purgeCacheTags(): void
    {
        $this->cacheTags->purgeQueued();
    }

    /**
     * Resolve a class from string or return existing instance.
     *
     * @template T
     *
     * @param  string|T  $value
     * @param  class-string<T>  $contract
     * @return T
     */
    protected function resolve(string|object $value, string $contract): object
    {
        return match (true) {
            is_string($value) => new $value,
            $value instanceof $contract => $value,
            default => throw new \InvalidArgumentException("Value must implement {$contract}"),
        };
    }
}
