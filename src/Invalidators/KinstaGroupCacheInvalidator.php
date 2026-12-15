<?php

namespace Genero\Sage\CacheTags\Invalidators;

/**
 * Kinsta invalidator that purges by `group|` (prefix/wildcard) instead of
 * `single|` (exact URL).
 *
 * A group purge clears a URL together with everything beneath it, such as its
 * pagination (`/shop/page/2/`), in one request. Kinsta doesn't cache a
 * query-string URL (`/shop/?orderby`), and serves the params it leaves out of
 * its cache key (utm_*, …) from the bare path's entry, so the bare path is all
 * that needs storing; this invalidator disables query-string storage to keep the
 * store lean and avoid purging URLs Kinsta never cached.
 *
 * Use this on a standard Kinsta setup. Use the plain `KinstaCacheInvalidator`
 * (exact `single|` purges) if you've configured Kinsta to cache query-string
 * URLs and need each variant purged by its full URL.
 */
class KinstaGroupCacheInvalidator extends KinstaCacheInvalidator
{
    const FILTER_EXACT_URLS = 'cachetags/kinsta-exact-urls';

    /**
     * Normalized exact-match keys per blog id, resolved on a blog's first purge
     * (a switch_to_blog() loop purges several sites with one invalidator).
     *
     * @var array<int, array<string, true>>
     */
    protected array $exactUrls = [];

    public function __construct()
    {
        parent::__construct();
        \add_filter('cachetags/store-query-string', '__return_false');
    }

    protected function purgeKey(string|int $key, string $url): string
    {
        // `group|` is a string-prefix wildcard — it clears the URL and every URL
        // that starts with it. The site root ("/") would match the entire site,
        // and a language home ("/sv/") the entire language, so those purge
        // exactly. Trailing slashes keep "/shop/" from also matching "/shopping/".
        $path = parse_url($url, PHP_URL_PATH) ?: '/';
        $normalizedPath = rtrim($path, '/').'/';
        $restPrefix = '/'.trim((string) (function_exists('rest_get_url_prefix') ? rest_get_url_prefix() : 'wp-json'), '/').'/';

        return (
            rtrim($path, '/') === ''
            || str_contains($normalizedPath, $restPrefix)
            || $this->isExactUrl($url)
                ? 'single|'
                : 'group|'
        ).$key;
    }

    /**
     * URLs (or host-less paths) that a group purge would match far too much
     * beneath: the site home and, with Polylang, each language's home. Filter
     * with `cachetags/kinsta-exact-urls` to add a section front page whose
     * prefix covers a large part of the site.
     *
     * @return string[]
     */
    public function exactUrls(): array
    {
        $urls = [\home_url('/')];

        if (function_exists('pll_languages_list') && function_exists('pll_home_url')) {
            foreach (pll_languages_list() as $language) {
                $urls[] = pll_home_url($language);
            }
        }

        // If posts or WooCommerce products are nested under the posts/shop page
        // prefix (e.g. permalink structure `/blog/%postname%/` or product base
        // `/shop/`), a `group|` purge on that page would wipe every item beneath it.
        $postsPageId = (int) get_option('page_for_posts');
        if ($postsPageId > 0) {
            $permalinkStructure = trim((string) get_option('permalink_structure'), '/');
            foreach ($this->pageAndTranslations($postsPageId) as $pageId) {
                $postsUrl = get_permalink($pageId);
                $postsPath = $postsUrl ? $this->siteRelativePath((string) $postsUrl, $pageId) : '';
                if ($postsUrl && $postsPath !== '' && str_starts_with($permalinkStructure, $postsPath.'/')) {
                    $urls[] = $postsUrl;
                }
            }
        }

        if (function_exists('wc_get_page_id')) {
            $shopPageId = (int) wc_get_page_id('shop');
            if ($shopPageId > 0) {
                $wcPermalinks = (array) get_option('woocommerce_permalinks', []);
                $productBase = trim((string) ($wcPermalinks['product_base'] ?? ''), '/');
                foreach ($this->pageAndTranslations($shopPageId) as $pageId) {
                    $shopUrl = get_permalink($pageId);
                    $shopPath = $shopUrl ? $this->siteRelativePath((string) $shopUrl, $pageId) : '';
                    if ($shopUrl && $shopPath !== '' && ($productBase === $shopPath || str_starts_with($productBase, $shopPath.'/'))) {
                        $urls[] = $shopUrl;
                    }
                }
            }
        }

        return array_values(array_unique((array) \apply_filters(self::FILTER_EXACT_URLS, $urls)));
    }

    /**
     * @return int[]
     */
    protected function pageAndTranslations(int $pageId): array
    {
        if (function_exists('pll_get_post_translations')) {
            $translations = array_values(array_filter(array_map('intval', (array) pll_get_post_translations($pageId))));
            if ($translations !== []) {
                return $translations;
            }
        }

        return [$pageId];
    }

    /**
     * Strip the site's home path (and any Polylang language prefix for this page)
     * so subdirectory multisite and Polylang URLs match relative permalink bases.
     */
    protected function siteRelativePath(string $url, int $pageId): string
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $homePath = trim((string) parse_url((string) \home_url('/'), PHP_URL_PATH), '/');

        if ($homePath !== '' && str_starts_with($path.'/', $homePath.'/')) {
            $path = ltrim(substr($path, strlen($homePath)), '/');
        }

        if (function_exists('pll_get_post_language')) {
            $lang = pll_get_post_language($pageId);
            if (is_string($lang) && $lang !== '' && str_starts_with($path.'/', $lang.'/')) {
                $path = ltrim(substr($path, strlen($lang)), '/');
            }
        }

        return $path;
    }

    protected function isExactUrl(string $url): bool
    {
        $blogId = get_current_blog_id();
        if (! isset($this->exactUrls[$blogId])) {
            $this->exactUrls[$blogId] = [];
            foreach ($this->exactUrls() as $exact) {
                $this->exactUrls[$blogId][$this->exactKey($exact)] = true;
            }
        }

        return isset($this->exactUrls[$blogId][$this->exactKey($url)])
            || isset($this->exactUrls[$blogId][$this->exactKey((string) parse_url($url, PHP_URL_PATH))]);
    }

    /**
     * Compare host and path, ignoring scheme, query string and trailing slash.
     * A path without a host matches that path on any host.
     */
    protected function exactKey(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/').'/';

        return strtolower((string) $host).$path;
    }
}
