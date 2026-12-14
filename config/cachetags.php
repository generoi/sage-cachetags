<?php

use Genero\Sage\CacheTags\Actions\Core;
use Genero\Sage\CacheTags\Actions\DebugComment;
use Genero\Sage\CacheTags\Actions\Nonce;
use Genero\Sage\CacheTags\Invalidators\SuperCacheInvalidator;
use Genero\Sage\CacheTags\Stores\WordpressDbStore;

return [
    'disable' => false,
    'debug' => defined('WP_DEBUG') ? WP_DEBUG : false,
    // Tag header(s), space-separated by default. Map a header to its separator
    // to change it, e.g. ['Surrogate-Key' => ' ', 'Cache-Tag' => ','] for
    // Fastly + Cloudflare (Cloudflare needs commas).
    'http-header' => 'Cache-Tag',
    'store' => WordpressDbStore::class,
    'invalidator' => [
        SuperCacheInvalidator::class,

        // Queue purged pages to be re-requested by `wp cachetags warm` from the
        // server's crontab, so the cache holds them again before a visitor or
        // a crawler has to wait for the render. List it after the invalidator
        // that purges.
        // \Genero\Sage\CacheTags\Invalidators\WarmInvalidator::class,
    ],

    // Path patterns the warmer leaves unwarmed, e.g. a search page's path or
    // deep pagination. URLs with a query string (search, facets) are always
    // skipped, and so are REST, admin and login URLs.
    'warm-skip' => [
        // '#^/search/#',
        // '#/page/\d{2,}/#',
    ],

    // The WooCommerce, Polylang and Gravity Forms actions are auto-enabled when
    // their plugin is active — cart/checkout/account stay uncached, language-aware
    // purging, and prepopulated-form handling. Feed and Sitemap are always
    // enabled, so feeds and sitemaps a page cache stores get purged; drop one
    // with the `cachetags/detected-actions` filter. Set false to manage 'action'
    // entirely yourself.
    'auto-detect-actions' => true,

    // A tag on every cacheable page + REST response, so one purge
    // (`wp cachetags clear page`) clears all WordPress-served pages while static
    // assets stay cached. Set to null to disable, or rename it. (Wired by the
    // BaseTag action automatically from this value — it isn't listed in 'action'.)
    'base-tag' => 'page',

    // Daily store garbage collection: prune cache_tags rows whose URL hasn't been
    // rendered within this age (12h / 30d / 4w), so query-string / bot / campaign
    // variants don't accumulate forever. A row's age is "last seen", so live pages
    // are never pruned. MUST exceed your edge cache's max TTL — pruning a URL still
    // cached at the edge leaves an object you can't purge by tag. null to disable.
    'prune-older-than' => '30d',

    // With a Kinsta invalidator: stop kinsta-mu-plugins clearing the whole site
    // (page cache, CDN, object cache) on every term edit, term deletion and
    // menu save, which the tag purges already cover. `wp cachetags status`
    // warns if Kinsta's hooks weren't where expected.
    'kinsta-remove-term-menu-clears' => false,

    'action' => [
        Core::class,
        DebugComment::class,

        // Purge pages tagged 'nonce' twice daily so a cached page never serves an
        // expired nonce. Light cron; remove this to opt out.
        Nonce::class,

        // Emit the cache-tag HTTP header (above) for surrogate-key CDNs like
        // Fastly. Not needed for URL/store-based purging (e.g. WP Super Cache).
        // \Genero\Sage\CacheTags\Actions\HttpHeader::class,

        // WooCommerce / Polylang / Gravity Forms are added automatically when
        // active (see auto-detect-actions above); list them here to force them on.

        // Tag REST API read responses for headless/decoupled setups. Keep Core
        // enabled alongside it so block-derived tags are collected too.
        // \Genero\Sage\CacheTags\Actions\RestApi::class,

        // Zero-config: tag every post/term fetched via WP_Query / get_the_terms
        // instead of wiring tags per template or block. Complements Core.
        // \Genero\Sage\CacheTags\Actions\AutoTag::class,

        // Serve cached pages to logged-in customers/subscribers (admin bar
        // hidden, identical catalog content). Only enable when the theme renders
        // no per-user markup server-side and the edge stops bypassing their
        // login cookie. Cart/checkout/account still bypass.
        // \Genero\Sage\CacheTags\Actions\CacheCustomers::class,

        // Clear the base tag when site-wide WordPress settings change
        // (Customizer, core options, widgets, ACF options pages, theme switches
        // and plugin toggles). Useful on never-expire page caches (e.g. WP Super
        // Cache with $cache_max_time = 0) where nothing else clears on settings
        // saves; on Kinsta, kinsta-mu-plugins already handles most of these.
        // \Genero\Sage\CacheTags\Actions\SiteSettings::class,
    ],
];
