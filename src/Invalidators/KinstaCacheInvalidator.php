<?php

namespace Genero\Sage\CacheTags\Invalidators;

use Genero\Sage\CacheTags\Contracts\Invalidator;
use Genero\Sage\CacheTags\Util;

class KinstaCacheInvalidator implements Invalidator
{
    const IMMEDIATE_PATH = 'https://localhost/kinsta-clear-cache/v2/immediate';

    // Kinsta's throttled endpoint coalesces and rate-smooths purges server-side;
    // its MU-plugin routes high-cardinality URLs here rather than to immediate.
    const THROTTLED_PATH = 'https://localhost/kinsta-clear-cache/v2/throttled';

    const CLEAR_ALL_PATH = 'https://localhost/kinsta-clear-cache-all';

    const POST_MAX_BODY_SIZE = 51200;

    // Above this many chunks a purge is "bulk" and routes to the throttled
    // endpoint instead of immediate (and never to a full-site flush).
    const IMMEDIATE_MAX_REQUESTS = 3;

    /**
     * Params Kinsta's edge leaves out of its cache key and serves from the bare
     * URL's entry (probed on a live Kinsta site, like utm_*, fbclid and dclid,
     * which are ignored everywhere). A render with one seeds that entry, so it
     * is stored under the bare URL. Not ignored on other edges: SiteGround, WP
     * Rocket and Super Cache cache `?ref=` as its own key.
     */
    const IGNORED_URL_PARAMS = ['_ga', 'mc_cid', 'mc_eid', 'ref'];

    public function __construct()
    {
        \add_filter('cachetags/url-ignored-params', fn ($params) => [...(array) $params, ...self::IGNORED_URL_PARAMS]);
    }

    /**
     * @param  string[]  $urls
     * @param  string[]  $tags
     */
    public function clear(array $urls, array $tags): bool
    {
        if ($this->isAutopurgeDisabled()) {
            return false;
        }

        if ($urls === []) {
            return true;
        }

        $requests = Util::chunkRequest($this->purgeList($urls), self::POST_MAX_BODY_SIZE);

        // A small purge goes to the immediate endpoint so the edit is live at
        // once. A bulk purge goes to Kinsta's throttled endpoint, which coalesces
        // and rate-smooths server-side — far better than escalating to a full-site
        // flush, which is rate-limited (1 per 10s) and leaves every page cold for
        // minutes (an origin stampede on exactly the busy sites that hit it).
        $endpoint = count($requests) > self::IMMEDIATE_MAX_REQUESTS
            ? self::THROTTLED_PATH
            : self::IMMEDIATE_PATH;

        return array_reduce(
            $requests,
            fn (bool $result, string $chunk) => $this->post($endpoint, $chunk) ? $result : false,
            true
        );
    }

    /**
     * Build the Kinsta purge request: a map of `<type>|<key>` => scheme-less URL.
     *
     * @param  string[]  $urls
     * @return array<string, string>
     */
    public function purgeList(array $urls): array
    {
        $purgeRequest = [];
        foreach ($urls as $key => $url) {
            $purgeRequest[$this->purgeKey($key, $url)] = str_replace(['http://', 'https://'], '', $url);
        }

        return apply_filters('KinstaCache/purgeImmediate', $purgeRequest);
    }

    /**
     * Whether Kinsta's autopurge kill switch is active. A seam so tests can
     * exercise clear() in sites that define KINSTAMU_DISABLE_AUTOPURGE=true.
     */
    protected function isAutopurgeDisabled(): bool
    {
        return defined('KINSTAMU_DISABLE_AUTOPURGE') && KINSTAMU_DISABLE_AUTOPURGE === true;
    }

    /**
     * Purge-list key for a URL. `single|` purges the exact URL only.
     */
    protected function purgeKey(string|int $key, string $url): string
    {
        return "single|$key";
    }

    protected function post(string $endpoint, string $body): bool
    {
        $timeout = defined('KINSTAMU_CACHE_PURGE_TIMEOUT') ? (int) KINSTAMU_CACHE_PURGE_TIMEOUT : 5;
        $request = curl_init($endpoint);
        curl_setopt($request, CURLOPT_POST, true);
        curl_setopt($request, CURLOPT_POSTFIELDS, $body);
        curl_setopt($request, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($request, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($request, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($request, CURLOPT_CONNECTTIMEOUT, $timeout);
        curl_setopt($request, CURLOPT_TIMEOUT, $timeout);

        curl_exec($request);
        $errorCode = curl_errno($request);
        $errorMessage = curl_error($request);
        $responseCode = curl_getinfo($request, CURLINFO_HTTP_CODE);

        if ($errorCode !== 0 || $responseCode !== 200) {
            // The MU-plugin endpoint normally answers 200 on accept; a non-200 (or
            // a cURL error) is the only client-side signal of endpoint backpressure
            // or trouble, so surface it instead of failing silently. Downstream
            // edge (Cloudflare) throttling stays invisible — the purge is dispatched
            // asynchronously after this returns.
            $this->logPurgeFailure($endpoint, $responseCode, $errorCode, $errorMessage);

            return false;
        }

        return true;
    }

    /**
     * Log a failed purge POST. A seam so it can be asserted without scraping logs.
     */
    protected function logPurgeFailure(string $endpoint, int $status, int $errno, string $error): void
    {
        $detail = '';
        if ($errno !== 0) {
            $detail = " (cURL {$errno}: {$error})";
        } elseif ($error !== '') {
            $detail = " ({$error})";
        }

        error_log(sprintf(
            '[sage-cachetags] Kinsta purge to %s failed: HTTP %d%s',
            $endpoint,
            $status,
            $detail,
        ));
    }

    public function flush(): bool
    {
        $response = wp_remote_get(self::CLEAR_ALL_PATH, [
            'sslverify' => false,
            'timeout' => 5,
        ]);

        if (is_wp_error($response)) {
            $this->logPurgeFailure(self::CLEAR_ALL_PATH, 0, 0, $response->get_error_message());

            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            $this->logPurgeFailure(self::CLEAR_ALL_PATH, $code, 0, '');

            return false;
        }

        return true;
    }
}
