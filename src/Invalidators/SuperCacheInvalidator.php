<?php

namespace Genero\Sage\CacheTags\Invalidators;

use Genero\Sage\CacheTags\Contracts\ClearsStoreFirst;

class SuperCacheInvalidator implements ClearsStoreFirst
{
    /**
     * @param  string[]  $urls
     * @param  string[]  $tags
     */
    public function clear(array $urls, array $tags): bool
    {
        // WP Super Cache never caches URLs with a query string, and
        // wpsc_delete_url_cache() returns false for them. There is nothing to
        // delete, so skip them instead of failing the whole purge.
        return array_reduce(
            $urls,
            fn ($result, $url) => str_contains($url, '?') || $this->clearUrl($url) ? $result : false,
            true
        );
    }

    public function flush(): bool
    {
        return \wpsc_delete_files(\get_supercache_dir());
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
