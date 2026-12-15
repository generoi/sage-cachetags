<?php

namespace Genero\Sage\CacheTags;

use WP_REST_Request;

class Util
{
    /**
     * Whether a purge includes a tag whose pages must never be served stale, so
     * a soft invalidator purges it hard instead. By default only the nonce tag:
     * a soft purge keeps serving the old page until someone revalidates it, and
     * on a quiet page that can be days after its nonce expired.
     *
     * Scopes are ignored, so `nonce` also matches `site:5:nonce`.
     *
     * @see cachetags/hard-purge-tags filter: add a site's own tags, or return []
     *      to soft-purge everything.
     *
     * @param  array<string|Tag>  $tags
     */
    public static function needsHardPurge(array $tags): bool
    {
        $hard = array_map(
            fn ($tag) => (string) Tag::from($tag)->unscoped(),
            (array) apply_filters('cachetags/hard-purge-tags', [Tag::nonce()])
        );

        foreach ($tags as $tag) {
            if (in_array((string) Tag::from($tag)->unscoped(), $hard, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a REST response may be publicly cached, and so safe to tag,
     * store and emit a Cache-Tag header for.
     *
     * Only anonymous, read-only, non-edit responses qualify. Authenticated or
     * password-unlocked responses can contain personalized/protected data that
     * must never end up in a shared cache.
     */
    public static function isCacheableRestRequest(WP_REST_Request $request): bool
    {
        if (! in_array($request->get_method(), ['GET', 'HEAD'], true)) {
            return false;
        }

        if (is_user_logged_in()) {
            return false;
        }

        if ($request['context'] === 'edit') {
            return false;
        }

        if (self::hasPostPasswordCookie()) {
            return false;
        }

        return empty($request['password']);
    }

    /**
     * Only successful (2xx) REST responses may be cached. Tagging/storing/header
     * emission for a 400/404/500 would let the edge cache an error response and
     * serve it to everyone until an unrelated purge.
     */
    public static function isCacheableRestResponse($response): bool
    {
        if (! $response instanceof \WP_REST_Response) {
            return false;
        }

        $status = $response->get_status();

        return $status >= 200 && $status < 300;
    }

    /**
     * Whether the current front-end request may be stored in a shared cache.
     */
    public static function isCacheableRequest(): bool
    {
        // Previews render unsaved content; the admin bar bakes per-user chrome
        // into the HTML; a post-password cookie unlocks password-protected
        // content for this visitor only. Never cache any of these — not
        // overridable.
        if (is_preview() || is_admin_bar_showing() || self::hasPostPasswordCookie()) {
            return false;
        }

        // A URL too long for the store gets no row, so no purge could reach a
        // cached copy. Never cache it — not overridable.
        if (! self::isStorableUrl(self::currentUrl())) {
            return false;
        }

        // Logged-in requests are non-cacheable by default. An opt-in such as
        // CacheCustomers re-enables specific users by filtering at an earlier
        // priority (<10); the response vetoes (cart, forms) run at the default
        // priority and so always have the final say.
        return (bool) apply_filters('cachetags/cacheable', ! is_user_logged_in());
    }

    /**
     * Whether the request carries WordPress's post-password cookie
     * (`wp-postpass_<COOKIEHASH>`), which unlocks password-protected content
     * for this visitor only.
     *
     * Matches the exact cookie name WordPress core's `post_password_required()`
     * reads whenever `COOKIEHASH` is defined (preventing sibling sites sharing
     * a parent cookie domain or bogus `wp-postpass_*` headers from defeating
     * caching), falling back to a hex-hash prefix check only if `COOKIEHASH` is
     * not defined.
     */
    protected static function hasPostPasswordCookie(): bool
    {
        if (defined('COOKIEHASH') && COOKIEHASH !== '') {
            $value = $_COOKIE['wp-postpass_'.COOKIEHASH] ?? null;

            return is_string($value) && trim($value) !== '';
        }

        foreach ($_COOKIE as $name => $value) {
            if (is_string($name) && preg_match('/^wp-postpass_[0-9a-f]+$/i', $name) && is_string($value) && trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Flatten nested arrays recursively, preserving non-array leaves (strings or
     * Tag objects) as-is.
     *
     * @param  array<mixed>  $array
     * @return list<mixed>
     */
    public static function flatten(array $array): array
    {
        $result = [];
        self::flattenInto($array, $result);

        return $result;
    }

    /**
     * @param  array<mixed>  $array
     * @param  list<mixed>  $result
     */
    protected static function flattenInto(array $array, array &$result): void
    {
        foreach ($array as $item) {
            if (is_array($item)) {
                self::flattenInto($item, $result);
            } else {
                $result[] = $item;
            }
        }
    }

    /**
     * Normalize cache tags: flatten, drop invalid values, remove duplicates,
     * and re-index.
     *
     * @param  array<string|array<string>>  $tags
     * @return string[]
     */
    public static function normalizeTags(array $tags): array
    {
        $tags = self::flatten($tags);
        $tags = array_filter($tags, [self::class, 'isValidTag']);
        $tags = array_unique($tags);

        return array_values($tags);
    }

    /**
     * Max length of a stored tag or URL — the `varchar(191)` store columns.
     */
    const MAX_LENGTH = 191;

    /**
     * Whether a URL fits the store's url column. Longer URLs are never stored
     * (MySQL would reject or silently truncate them into a key that matches no
     * page), so a page under one must not be cached.
     */
    public static function isStorableUrl(string $url): bool
    {
        return strlen($url) <= self::MAX_LENGTH;
    }

    /**
     * Parse a human age like "30d", "12h" or "4w" (hours/days/weeks) into the
     * cutoff datetime that many units ago. Null if the format isn't recognised.
     */
    public static function cutoffFromAge(string $age): ?\DateTimeImmutable
    {
        if (! preg_match('/^\s*(\d+)\s*([hdw])\s*$/i', $age, $match)) {
            return null;
        }

        $units = ['h' => 'hours', 'd' => 'days', 'w' => 'weeks'];

        return new \DateTimeImmutable("-{$match[1]} {$units[strtolower($match[2])]}");
    }

    /**
     * Whether a value is a usable cache tag: a non-empty, single header token
     * (no whitespace or control characters) that fits the store column.
     *
     * A tag with whitespace would split the space-delimited Surrogate-Key
     * header, one with a comma the comma-delimited Cache-Tag header, and an
     * over-long tag both overflows the store and, on Fastly, gets dropped
     * along with every following key. Such tags are discarded.
     */
    public static function isValidTag(mixed $tag): bool
    {
        if (! is_string($tag) || $tag === '') {
            return false;
        }

        if (strlen($tag) > self::MAX_LENGTH) {
            return false;
        }

        // A single header-safe token in both separators: printable ASCII (what
        // Cloudflare's Cache-Tag allows), no space and no comma.
        return (bool) preg_match('/^[\x21-\x2B\x2D-\x7E]+$/', $tag);
    }

    /**
     * Tracking/volatile params dropped from the stored URL when the query
     * string is included, so it doesn't bloat the store. This is a generic
     * starting default — to actually *match* a URL-keyed edge it must equal
     * that edge's own strip list, which is site-specific (our Fastly VCLs strip
     * anywhere from 5 to 16 params: beamex strips only utm_ and gclid, herrfors
     * also strips campaign_id, tduid, gad_source, wbraid, dclid, _gl, …). Align
     * it per site via cachetags/url-ignored-params; comprehensive normalization
     * belongs at the edge.
     */
    const IGNORED_URL_PARAMS = [
        // Campaign / click trackers (Google, Microsoft, Meta, TikTok, Pinterest, X,
        // LinkedIn, Reddit, Snapchat, Yandex, Klaviyo, HubSpot, Matomo, Piwik, Mailchimp).
        // Entries longer than 1 char ending in `_` match as a prefix.
        'utm_', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id',
        'gclid', 'gad_source', 'gad_campaignid', 'gbraid', 'wbraid', 'gclsrc', 'dclid', 'srsltid',
        'fbclid', 'msclkid', 'ttclid', 'epik', 'twclid', 'li_fat_id', 'rdt_cid', 'sclid', 'yclid',
        'igshid', 'igsh', '_gl', '_kx', '_hsenc', 'hsa_', 'mtm_', 'pk_', 'mc_cid', 'mc_eid',
        // Volatile WordPress / jQuery per-request params.
        '_wpnonce', '_',
    ];

    public static function currentUrl(): string
    {
        global $wp;

        $path = (string) ($wp->request ?? '');
        $url = home_url($path);

        // Preserve extensioned endpoints (e.g. wp-sitemap.xml, robots.txt, feed.json)
        // without adding a trailing slash that doesn't match the cached request URI.
        if ($path === '' || ! preg_match('/\.[a-z0-9]{1,5}$/i', $path)) {
            $url = trailingslashit($url);
        }

        // Store the actual requested URL — the variant a URL-keyed page cache
        // would key on — so a purge matches what was cached. Moot for Fastly
        // (purges by Surrogate-Key, ignores the URL); on Kinsta the query-string
        // variants bypass the cache, so the extra rows just accumulate. A
        // query-bypass site with heavy bot/param traffic can opt out to keep the
        // store lean and avoid no-op purge calls for never-cached URLs.
        if (empty($_GET) || ! apply_filters('cachetags/store-query-string', true)) {
            return $url;
        }

        $ignored = (array) apply_filters('cachetags/url-ignored-params', self::IGNORED_URL_PARAMS);
        $params = self::filterIgnoredParams($_GET, $ignored);

        if (empty($params)) {
            return $url;
        }

        ksort($params);
        $params = map_deep(wp_unslash($params), 'sanitize_text_field');
        $full = $url.'?'.http_build_query($params);

        // The url column is varchar(191); fall back to the path if the query
        // string overflows it, which also bounds pathological junk-param keys.
        return strlen($full) <= self::MAX_LENGTH ? $full : $url;
    }

    /**
     * Strip exact and prefix-matched (`foo_`) ignored query parameters.
     * A bare `_` is matched literally (jQuery cache buster), not as a prefix.
     *
     * @param  array<string, mixed>  $params
     * @param  string[]  $ignored
     * @return array<string, mixed>
     */
    protected static function filterIgnoredParams(array $params, array $ignored): array
    {
        $exact = [];
        $prefixes = [];

        foreach ($ignored as $entry) {
            $entry = (string) $entry;
            if (strlen($entry) > 1 && str_ends_with($entry, '_')) {
                $prefixes[] = $entry;
            } else {
                $exact[$entry] = true;
            }
        }

        $filtered = [];
        foreach ($params as $key => $value) {
            $keyStr = (string) $key;
            if (isset($exact[$keyStr])) {
                continue;
            }
            $matched = false;
            foreach ($prefixes as $prefix) {
                if (str_starts_with($keyStr, $prefix)) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    /**
     * Query params (beyond WordPress's public query vars) known to change what a
     * page renders, so a request with one isn't the bare URL's page. An entry
     * ending in `_` matches as a prefix. Filter: `cachetags/render-params`.
     */
    const RENDER_PARAMS = [
        'orderby', 'order', 'paged',
        // WooCommerce layered nav and price/rating filters, block pagination.
        'filter_', 'query_type_', 'min_price', 'max_price', 'rating_filter', 'product-page',
        // FacetWP.
        'fwp_',
    ];

    /**
     * Whether the current render, with query-string storage off
     * (`cachetags/store-query-string`), must not be stored under the bare URL.
     *
     * Storage off drops the query string, so a render is stored as the bare
     * URL. That is wrong for one that renders differently from it — a search
     * (`/?s=x` would give the front page every result's tags and purge it on
     * every one of them), a public query var, a listing filter or sort — and
     * the edge storage is turned off for doesn't cache those anyway (Kinsta
     * bypasses them). So they aren't stored.
     *
     * Any other param fails toward storing: an unlisted tracking param
     * (`_kx`, `mtm_*`, `pk_*`, `_hsenc`, `ttclid`, `igshid`, `yclid`, …) renders
     * the bare URL's page, and the edge may serve it from the bare URL's entry,
     * so not storing it could leave that entry unpurgeable.
     */
    public static function isUnstoredQueryVariant(): bool
    {
        if (empty($_GET) || apply_filters('cachetags/store-query-string', true)) {
            return false;
        }

        if (is_search()) {
            return true;
        }

        $ignored = (array) apply_filters('cachetags/url-ignored-params', self::IGNORED_URL_PARAMS);
        $params = array_keys(self::filterIgnoredParams($_GET, $ignored));
        $publicQueryVars = $GLOBALS['wp']->public_query_vars ?? [];
        $renderParams = (array) apply_filters('cachetags/render-params', self::RENDER_PARAMS);

        foreach ($params as $param) {
            $param = (string) $param;
            if (in_array($param, $publicQueryVars, true) || preg_match('/^query-\d+-page$/', $param)) {
                return true;
            }
            foreach ($renderParams as $renderParam) {
                if ($param === $renderParam || (str_ends_with($renderParam, '_') && str_starts_with($param, $renderParam))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Get environment variable, using any env() function in scope if available, otherwise getenv().
     */
    public static function env(string $key): ?string
    {
        // Prefer a framework env() (e.g. Acorn/Illuminate, which respects .env)
        // and fall back to getenv(). Both can return non-strings for unset/cast
        // values (Illuminate null/bool/int, getenv false); normalize those to
        // null so an unset key is consistently null.
        $value = function_exists('env') && is_callable('env') ? env($key) : getenv($key);

        return is_string($value) ? $value : null;
    }

    /**
     * Chunk a query string into parts that don't exceed a maximum size.
     *
     * @param  array<string, string|int|float|bool|array|null>  $request
     * @return string[]
     */
    public static function chunkRequest(array $request, int $maxSize): array
    {
        $chunks = [];
        $parts = explode('&', http_build_query($request));
        $inProgressChunk = '';

        foreach ($parts as $part) {
            // The in progress chunk _if_ the part would be added
            $chunk = $inProgressChunk ? $inProgressChunk.'&'.$part : $part;
            // If it exceeds the limit, begin a new chunk
            if (strlen($chunk) > $maxSize) {
                if ($inProgressChunk !== '') {
                    $chunks[] = $inProgressChunk;
                }
                $chunk = $part;
            }
            $inProgressChunk = $chunk;
        }

        if ($inProgressChunk) {
            $chunks[] = $inProgressChunk;
        }

        return $chunks;
    }
}
