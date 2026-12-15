<?php

namespace Genero\Sage\CacheTags\Invalidators;

use Genero\Sage\CacheTags\Contracts\ClearsStoreFirst;

class SuperCacheInvalidator implements ClearsStoreFirst
{
    /**
     * Above this many URLs, flush the supercache directory recursively in one
     * pass instead of deleting each URL one-by-one (which risks hitting
     * `max_execution_time` mid-loop after `ClearsStoreFirst` has already
     * emptied `wp_cache_tags`). Override with
     * `cachetags/supercache-bulk-purge-threshold` (0 disables bulk flushing).
     */
    const DEFAULT_BULK_PURGE_THRESHOLD = 500;

    public function __construct()
    {
        // When WP Super Cache is configured not to cache GET-param URLs
        // ($wp_cache_no_cache_for_get = 1) or only writes supercache files
        // (WPSC_SUPERCACHE_ONLY), store bare paths to keep the store lean.
        if (function_exists('add_filter')) {
            \add_filter('cachetags/store-query-string', [$this, 'filterStoreQueryString']);
        }
    }

    public function filterStoreQueryString(bool $store): bool
    {
        if (! $store) {
            return false;
        }

        return empty($GLOBALS['wp_cache_no_cache_for_get']) && ! defined('WPSC_SUPERCACHE_ONLY');
    }

    /**
     * @param  string[]  $urls
     * @param  string[]  $tags
     */
    public function clear(array $urls, array $tags): bool
    {
        $cacheableUrls = array_values(array_filter($urls, fn (string $url): bool => ! str_contains($url, '?')));
        if ($cacheableUrls === []) {
            return true;
        }

        $threshold = function_exists('apply_filters')
            ? (int) \apply_filters('cachetags/supercache-bulk-purge-threshold', self::DEFAULT_BULK_PURGE_THRESHOLD)
            : self::DEFAULT_BULK_PURGE_THRESHOLD;

        if ($threshold > 0 && count($cacheableUrls) > $threshold) {
            return $this->flush();
        }

        // wpsc_delete_url_cache() only removes supercache directories and
        // unconditionally returns false for URLs containing `?` (legacy
        // wp-cache-* files cannot be purged individually by URL), so skip them
        // instead of failing the whole purge.
        return array_reduce(
            $cacheableUrls,
            fn ($result, $url) => $this->clearUrl($url) ? $result : false,
            true
        );
    }

    public function flush(): bool
    {
        // Prefer wp_cache_clear_cache() so both supercache/ directories and
        // legacy wp-cache-* files (feeds, GET-param pages when
        // $wp_cache_no_cache_for_get is off) are cleared recursively.
        if (function_exists('wp_cache_clear_cache')) {
            $blogId = function_exists('is_multisite') && is_multisite() && function_exists('get_current_blog_id')
                ? (int) get_current_blog_id()
                : 0;
            \wp_cache_clear_cache($blogId);

            return true;
        }

        $dir = \get_supercache_dir();
        if (! is_string($dir) || $dir === '') {
            return false;
        }

        // wpsc_delete_files() only deletes direct files in $dir and never
        // recurses into subpage directories. prune_super_cache($dir, true)
        // recursively removes every cached subpage for the current blog.
        if (function_exists('prune_super_cache')) {
            $result = \prune_super_cache($dir, true);

            return $result !== false || ! is_dir($dir);
        }

        return (bool) \wpsc_delete_files($dir);
    }

    protected function clearUrl(string $url): bool
    {
        $deleted = (bool) \wpsc_delete_url_cache($url);

        // When $cache_rebuild_files is off, wpsc_delete_url_cache() delegates
        // to wpsc_rebuild_files() -> wp_cache_rebuild_or_delete(), whose else
        // branch silently skips any file <= 10 seconds old (time() - mtime <= 10)
        // while still returning true. Because we already cleared the URL from
        // wp_cache_tags (ClearsStoreFirst), that leaves a fresh cache file
        // orphaned on disk with no tags. Unlink any remaining files in the
        // URL's cache directory directly via wpsc_delete_files($dir, true).
        if (
            $deleted
            && empty($GLOBALS['cache_rebuild_files'])
            && function_exists('wpsc_delete_files')
            && function_exists('get_supercache_dir')
        ) {
            $dir = $this->urlCacheDir($url);
            if ($dir !== '' && is_dir($dir)) {
                \wpsc_delete_files($dir, true);
            }
        }

        return $deleted;
    }

    protected function urlCacheDir(string $url): string
    {
        if (function_exists('wpsc_supercache_dir_for_url')) {
            return (string) \wpsc_supercache_dir_for_url($url);
        }

        $home = function_exists('get_option') ? (string) \get_option('home') : '';
        $path = $home !== '' && str_starts_with($url, $home)
            ? substr($url, strlen($home))
            : (string) (parse_url($url, PHP_URL_PATH) ?: '');

        if ($path === '') {
            return '';
        }

        if (function_exists('wpsc_normalize_uri_case')) {
            $path = (string) \wpsc_normalize_uri_case($path);
        }

        return rtrim((string) \get_supercache_dir(), '/').'/'.ltrim($path, '/');
    }
}
