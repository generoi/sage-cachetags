<?php

namespace Genero\Sage\CacheTags\Invalidators;

use Genero\Sage\CacheTags\Contracts\ClearsStoreFirst;

/**
 * @see https://docs.wp-rocket.me/article/1801-how-to-programmatically-clear-the-cache-and-optimizations
 */
class WpRocketCacheInvalidator implements ClearsStoreFirst
{
    /**
     * @param  string[]  $urls
     * @param  string[]  $tags
     */
    public function clear(array $urls, array $tags): bool
    {
        if (! function_exists('rocket_clean_files')) {
            return false;
        }

        if (empty($urls)) {
            return true;
        }

        // rocket_clean_files() recursively deletes subdirectories, so passing
        // the home URL (or a Polylang language home) would wipe the whole site
        // or language cache. Route those to rocket_clean_home() when available.
        $homes = [rtrim((string) home_url('/'), '/') => ''];
        if (function_exists('pll_languages_list') && function_exists('pll_home_url')) {
            foreach (pll_languages_list() as $language) {
                $homes[rtrim((string) pll_home_url($language), '/')] = (string) $language;
            }
        }

        $cleanHomeLangs = [];
        $files = [];
        foreach ($urls as $url) {
            $normalized = rtrim($url, '/');
            if (isset($homes[$normalized]) && function_exists('rocket_clean_home')) {
                $cleanHomeLangs[$homes[$normalized]] = true;

                continue;
            }

            $files[] = $url;
        }

        foreach (array_keys($cleanHomeLangs) as $lang) {
            rocket_clean_home($lang);
        }

        if ($files !== []) {
            rocket_clean_files($files);
        }

        return true;
    }

    public function flush(): bool
    {
        if (! function_exists('rocket_clean_domain')) {
            return false;
        }

        rocket_clean_domain();

        return true;
    }
}
