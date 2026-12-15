<?php

namespace Genero\Sage\CacheTags\Stores;

use Genero\Sage\CacheTags\Contracts\Store;

class TransientStore implements Store
{
    /**
     * @param  string[]  $tags
     */
    public function save(array $tags, string $url): bool
    {
        if (empty($tags)) {
            return true;
        }

        $transient = $this->getCache();
        $changed = false;

        foreach ($tags as $tag) {
            if (! isset($transient[$tag])) {
                $transient[$tag] = [];
            }
            if (! in_array($url, $transient[$tag], true)) {
                $transient[$tag][] = $url;
                $changed = true;
            }
        }

        return $changed ? $this->saveCache($transient) : true;
    }

    /**
     * @param  string[]  $tags
     * @return string[]
     */
    public function get(array $tags): array
    {
        if (empty($tags)) {
            return [];
        }

        $matched = array_intersect_key($this->getCache(), array_flip($tags));
        $seen = [];
        foreach ($matched as $tagUrls) {
            foreach ($tagUrls as $url) {
                $seen[$url] = true;
            }
        }

        return array_keys($seen);
    }

    /**
     * @param  string[]  $urls
     * @param  string[]  $tags
     */
    public function clear(array $urls, array $tags): bool
    {
        if (empty($urls)) {
            return true;
        }

        $current = $this->getCache();
        if (empty($current)) {
            return true;
        }

        $urlLookup = array_flip($urls);
        $transient = [];
        $changed = false;

        foreach ($current as $tag => $tagUrls) {
            $remaining = [];
            foreach ($tagUrls as $url) {
                if (isset($urlLookup[$url])) {
                    $changed = true;
                } else {
                    $remaining[] = $url;
                }
            }
            if ($remaining !== []) {
                $transient[$tag] = $remaining;
            }
        }

        return $changed ? $this->saveCache($transient) : true;
    }

    public function flush(): bool
    {
        // delete_option returns false when the option is already absent — an
        // empty store is success, not failure.
        delete_option('sage_cache_tags');

        return true;
    }

    /**
     * @return array<string, string[]>
     */
    protected function getCache(): array
    {
        return (array) get_option('sage_cache_tags', []);
    }

    /**
     * @param  array<string, string[]>  $value
     */
    protected function saveCache(array $value): bool
    {
        // Never autoload the cache-tags store into alloptions on every WP request.
        return update_option('sage_cache_tags', $value, false);
    }
}
