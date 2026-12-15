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
        // the home URL would wipe the entire site cache. Handle the home URL
        // with rocket_clean_home() when available.
        $homeHost = strtolower((string) parse_url(home_url('/'), PHP_URL_HOST));
        $homePath = rtrim((string) parse_url(home_url('/'), PHP_URL_PATH), '/');
        $cleanHome = false;
        $files = [];

        foreach ($urls as $url) {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
            $isHome = ($host === '' || $host === $homeHost) && $path === $homePath;

            if ($isHome && function_exists('rocket_clean_home')) {
                $cleanHome = true;

                continue;
            }

            $files[] = $url;
        }

        if ($cleanHome) {
            rocket_clean_home();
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
