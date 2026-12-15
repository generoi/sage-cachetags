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
        // the home URL (or a Polylang language home like /sv/) would wipe the
        // entire site or language cache. Handle home URLs with
        // rocket_clean_home() when available.
        $homes = $this->homeUrls();
        $cleanHomeLangs = [];
        $files = [];

        foreach ($urls as $url) {
            $matchedLang = $this->matchHomeLanguage($url, $homes);

            if ($matchedLang !== null && function_exists('rocket_clean_home')) {
                $cleanHomeLangs[$matchedLang] = true;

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

    /**
     * Map of normalized `host/path` => WP Rocket `$lang` argument (`''` for root home).
     *
     * @return array<string, string>
     */
    protected function homeUrls(): array
    {
        $homes = [];

        if (function_exists('pll_languages_list') && function_exists('pll_home_url')) {
            foreach (pll_languages_list() as $language) {
                $homes[$this->urlKey((string) pll_home_url($language))] = (string) $language;
            }
        }

        $rootKey = $this->urlKey((string) home_url('/'));
        $homes[$rootKey] ??= '';

        return $homes;
    }

    /**
     * @param  array<string, string>  $homes
     */
    protected function matchHomeLanguage(string $url, array $homes): ?string
    {
        $key = $this->urlKey($url);
        if (isset($homes[$key])) {
            return $homes[$key];
        }

        // Relative URL without host (e.g. '/'): match against home_url()'s host.
        if (parse_url($url, PHP_URL_HOST) === null) {
            $host = strtolower((string) parse_url((string) home_url('/'), PHP_URL_HOST));
            $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
            $withHost = $host.$path;
            if (isset($homes[$withHost])) {
                return $homes[$withHost];
            }
        }

        return null;
    }

    protected function urlKey(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');

        return $host.$path;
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
