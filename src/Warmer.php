<?php

namespace Genero\Sage\CacheTags;

/**
 * Re-requests purged pages from the server itself, so the page cache holds
 * them again before a visitor or a crawler has to wait for the render.
 *
 * Purges queue their URLs (WarmInvalidator); `wp cachetags warm`, run from the
 * server's crontab, requests them one at a time with a pause between. A run
 * stops early when the site answers 429 or 503: whatever is in front of PHP
 * (a rate limiter, the host) says it's busy, and warming must never compete
 * with real traffic. Only plain pages are warmed: no query strings (search,
 * facets, campaign links), no REST, admin or login URLs, and nothing matching
 * the config's `warm-skip` path patterns or the cachetags/warm/skip filter.
 *
 * The queue is an option, best effort: two purges landing at once can lose
 * a URL, which is then simply cached by its next visitor as before.
 */
class Warmer
{
    const OPTION = 'cachetags_warm_queue';

    const LOCK_OPTION = 'cachetags_warm_lock';

    /** Stop a run after this many consecutive transport/gateway failures across URLs. */
    const MAX_CONSECUTIVE_OUTAGE_ERRORS = 3;

    /** At most this many URLs wait; the oldest drop first. */
    const MAX_QUEUE = 20000;

    /** Seconds a queued URL waits, so its purge has reached the cache first. */
    const SETTLE = 30;

    /** Return true to leave a URL unwarmed: ($skip, $url). */
    const FILTER_SKIP = 'cachetags/warm/skip';

    /** The headers each warming request sends. */
    const FILTER_HEADERS = 'cachetags/warm/request-headers';

    /**
     * Regular expressions matched against a URL's path, from config `warm-skip`.
     *
     * @var string[]
     */
    public static array $skip = [];

    /**
     * Queue URLs to warm; one already queued keeps its place.
     *
     * @param  string[]  $urls
     */
    public static function queue(array $urls, ?int $now = null): void
    {
        $now ??= time();
        $queue = self::load();
        $added = false;
        foreach ($urls as $url) {
            if (! isset($queue[$url]) && ! self::skips($url)) {
                $queue[$url] = $now;
                $added = true;
            }
        }
        if (! $added) {
            return;
        }
        if (count($queue) > self::MAX_QUEUE) {
            $queue = array_slice($queue, -self::MAX_QUEUE, null, true);
        }
        update_option(self::OPTION, $queue, false);
    }

    /**
     * Warm queued URLs for up to $seconds, pausing $pause seconds between.
     *
     * @return array{warmed: int, failed: int, left: int, stopped: ?string}
     */
    public static function run(int $seconds = 50, float $pause = 0.2, ?int $now = null): array
    {
        $now ??= time();
        $lockToken = self::acquireLock($now, max(60, $seconds + 60));

        if ($lockToken === null) {
            return ['warmed' => 0, 'failed' => 0, 'left' => self::count(), 'stopped' => 'another warmer run is in progress'];
        }

        try {
            $deadline = microtime(true) + $seconds;
            $queue = self::load();
            $done = [];
            $warmed = $failed = $consecutiveErrors = 0;
            $stopped = null;

            foreach ($queue as $url => $queuedAt) {
                if (microtime(true) >= $deadline) {
                    break;
                }
                if ($queuedAt > $now - self::SETTLE) {
                    continue;
                }
                if (self::skips($url)) {
                    $done[$url] = $queuedAt;

                    continue;
                }

                $code = self::request($url);
                if ($code === 429 || $code === 503) {
                    $stopped = "the site answered {$code}";

                    break;
                }

                // Mark a 1-off timeout/502/504 URL done so a single broken page
                // can never wedge the queue forever; still abort the run if
                // several consecutive URLs fail, indicating a site-wide outage.
                $done[$url] = $queuedAt;
                if ($code >= 200 && $code < 300) {
                    $warmed++;
                    $consecutiveErrors = 0;
                } else {
                    $failed++;
                    if ($code === 0 || $code === 502 || $code === 504) {
                        $consecutiveErrors++;
                        if ($consecutiveErrors >= self::MAX_CONSECUTIVE_OUTAGE_ERRORS) {
                            $stopped = $code === 0
                                ? 'consecutive requests failed'
                                : "the site answered {$code} repeatedly";

                            break;
                        }
                    } else {
                        $consecutiveErrors = 0;
                    }
                }

                if ($pause > 0) {
                    usleep((int) ($pause * 1_000_000));
                }
            }

            if ($done !== []) {
                // Purges may have queued more meanwhile: remove only what this run did,
                // and not a URL queued again after it was taken.
                $latest = self::load();
                foreach ($done as $url => $queuedAt) {
                    if (($latest[$url] ?? null) === $queuedAt) {
                        unset($latest[$url]);
                    }
                }
                update_option(self::OPTION, $latest, false);
                $left = count($latest);
            } else {
                $left = count(self::load());
            }

            return ['warmed' => $warmed, 'failed' => $failed, 'left' => $left, 'stopped' => $stopped];
        } finally {
            self::releaseLock($lockToken);
        }
    }

    /** Whether a URL is left unwarmed. */
    public static function skips(string $url): bool
    {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $skip = wp_parse_url($url, PHP_URL_QUERY) !== null
            || str_contains($path, '/wp-json/')
            || str_contains($path, '/wp-admin/')
            || str_ends_with($path, '/wp-login.php');
        foreach (self::$skip as $pattern) {
            if (! $skip && @preg_match($pattern, $path) === 1) {
                $skip = true;
            }
        }

        return (bool) apply_filters(self::FILTER_SKIP, $skip, $url);
    }

    /** How many URLs are queued. */
    public static function count(): int
    {
        return count(self::load());
    }

    /**
     * @return array<string, int> URL => when it was queued
     */
    protected static function load(): array
    {
        // Bypass L1 object cache (including notoptions) so a long-running
        // warmer sees URLs queued concurrently by web requests before writing
        // back the trimmed queue.
        self::flushOptionCache(self::OPTION);
        $queue = get_option(self::OPTION, []);

        return is_array($queue) ? $queue : [];
    }

    protected static function flushOptionCache(string $option): void
    {
        wp_cache_delete($option, 'options');
        $notoptions = wp_cache_get('notoptions', 'options');
        if (is_array($notoptions) && isset($notoptions[$option])) {
            unset($notoptions[$option]);
            wp_cache_set('notoptions', $notoptions, 'options');
        }
    }

    protected static function acquireLock(int $now, int $ttl): ?string
    {
        global $wpdb;

        $token = ($now + $ttl).':'.wp_generate_uuid4();
        self::flushOptionCache(self::LOCK_OPTION);

        if (add_option(self::LOCK_OPTION, $token, '', false)) {
            return $token;
        }

        self::flushOptionCache(self::LOCK_OPTION);
        $existing = (string) get_option(self::LOCK_OPTION, '');
        $existingExpiry = (int) explode(':', $existing, 2)[0];
        if ($existingExpiry > $now) {
            return null;
        }

        // Atomic compare-and-swap takeover of an expired lock so two racing
        // workers cannot both steal it (or delete a fresh lock just written).
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
            $token,
            self::LOCK_OPTION,
            $existing
        ));

        self::flushOptionCache(self::LOCK_OPTION);

        return $updated === 1 ? $token : null;
    }

    protected static function releaseLock(string $token): void
    {
        global $wpdb;

        // Only release if we still own the lock (an overrun worker must not
        // delete a successor's lock).
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
            self::LOCK_OPTION,
            $token
        ));
        self::flushOptionCache(self::LOCK_OPTION);
    }

    /** The status code of a GET as an anonymous visitor's, 0 on failure. */
    protected static function request(string $url): int
    {
        $response = wp_remote_get($url, [
            'timeout' => 30,
            'redirection' => 0,
            'decompress' => false,
            'cookies' => [],
            'headers' => (array) apply_filters(self::FILTER_HEADERS, [
                'Accept-Encoding' => 'gzip, br',
                'User-Agent' => 'Mozilla/5.0 (compatible; sage-cachetags warmer)',
            ], $url),
        ]);

        return is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    }
}
