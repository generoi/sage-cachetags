<?php

namespace Genero\Sage\CacheTags\Invalidators;

use Genero\Sage\CacheTags\Contracts\SoftInvalidator;
use Genero\Sage\CacheTags\DeferredQueue;
use Genero\Sage\CacheTags\Util;

/**
 * Invalidate instead of purge — Cloudflare's soft purge. Cached content is kept
 * and marked stale, so with stale-while-revalidate in the edge's cache headers
 * the next visitor gets it immediately while Cloudflare revalidates in the
 * background. Same selectors and rate limits as a purge.
 *
 * A purge that includes a hard-purge tag (by default `nonce`, see
 * Util::needsHardPurge()) is sent as a real purge, so no one is served the
 * stale page. A rate-limited hard purge deferred to cron is retried as a hard
 * purge via its own queue so stale sensitive/nonce pages are never served.
 *
 * Cloudflare ignores stale-while-revalidate when s-maxage is present, so send
 * the edge its own header without it, e.g.
 * `Cloudflare-CDN-Cache-Control: max-age=604800, stale-while-revalidate=2592000`.
 *
 * @see https://developers.cloudflare.com/cache/guides/invalidate-cache/
 */
class CloudflareSoftCacheInvalidator extends CloudflareCacheInvalidator implements SoftInvalidator
{
    const ENDPOINT = 'invalidate_cache';

    /** Set while a purge that must not serve stale is being sent. */
    protected bool $hard = false;

    public function __construct()
    {
        parent::__construct();
        add_action(static::deferredHard()->hook, [static::class, 'runDeferredHard']);
    }

    public static function deferredHard(): DeferredQueue
    {
        return new DeferredQueue('cloudflare_hard', self::DEFERRED_DELAY);
    }

    public static function runDeferred(): void
    {
        (new static)->retryDeferredSoft();
    }

    public static function runDeferredHard(): void
    {
        (new static)->retryDeferredHard();
    }

    /**
     * Drain deferred hard purges first so urgent invalidations (e.g. nonces,
     * password-protected posts) aren't starved behind soft purges if the
     * Cloudflare rate-limit bucket is tight.
     */
    public function retryDeferred(): bool
    {
        $hardOk = $this->retryDeferredHard();
        $softOk = parent::retryDeferred();

        return $hardOk && $softOk;
    }

    public function retryDeferredSoft(): bool
    {
        return parent::retryDeferred();
    }

    public function retryDeferredHard(): bool
    {
        $entries = static::deferredHard()->take();
        if ($entries === []) {
            return true;
        }

        $jobs = [];
        foreach ($entries as $zone => $tags) {
            $payloads = $tags === true ? [['purge_everything' => true]] : $this->tagPayloads($tags);
            foreach ($payloads as $payload) {
                $jobs[] = ['zone' => (string) $zone, 'payload' => $payload];
            }
        }

        $hard = $this->hard;
        $this->hard = true;

        try {
            return $this->dispatch($jobs);
        } finally {
            $this->hard = $hard;
        }
    }

    public function clear(array $urls, array $tags): bool
    {
        $hard = $this->hard;
        $this->hard = $hard || Util::needsHardPurge($tags);

        try {
            return parent::clear($urls, $tags);
        } finally {
            $this->hard = $hard;
        }
    }

    public function hardClear(array $urls, array $tags): bool
    {
        $hard = $this->hard;
        $this->hard = true;

        try {
            return parent::clear($urls, $tags);
        } finally {
            $this->hard = $hard;
        }
    }

    public function hardFlush(): bool
    {
        $this->hard = true;

        try {
            return $this->flush();
        } finally {
            $this->hard = false;
        }
    }

    protected function defer(array $jobs): void
    {
        if (! $this->hard) {
            parent::defer($jobs);

            return;
        }

        static::deferredHard()->push(DeferredQueue::merge(array_map(
            fn (array $job) => [$job['zone'] => isset($job['payload']['purge_everything']) ? true : $job['payload']['tags']],
            $jobs
        )));
    }

    protected function endpoint(): string
    {
        return $this->hard ? parent::ENDPOINT : static::ENDPOINT;
    }
}
