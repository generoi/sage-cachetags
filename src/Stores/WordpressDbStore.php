<?php

namespace Genero\Sage\CacheTags\Stores;

use DateTimeInterface;
use Genero\Sage\CacheTags\Contracts\InspectableStore;
use Genero\Sage\CacheTags\Contracts\ListableStore;
use Genero\Sage\CacheTags\Contracts\PrunableStore;
use Genero\Sage\CacheTags\Contracts\Store;
use Genero\Sage\CacheTags\Util;

class WordpressDbStore implements InspectableStore, ListableStore, PrunableStore, Store
{
    /** Re-run a deadlocked / lock-timed-out write this many times before giving up. */
    const DEADLOCK_RETRIES = 2;

    /** Max tags per INSERT batch to keep InnoDB lock sets bounded. */
    const SAVE_CHUNK_SIZE = 200;

    /** Max tags per SELECT WHERE tag IN (...) batch. */
    const GET_CHUNK_SIZE = 200;

    /** Max URLs per DELETE WHERE url_hash/url IN (...) batch (avoids max_allowed_packet & wide locks). */
    const CLEAR_CHUNK_SIZE = 500;

    /**
     * Whether the current blog's table has the schema v5 `url_hash` column.
     *
     * @var array<int, bool>
     */
    protected array $hasUrlHash = [];

    /**
     * @param  string[]  $tags
     */
    public function save(array $tags, string $url): bool
    {
        if (empty($tags)) {
            return true;
        }

        // Don't let MySQL truncate it into a key that matches no page (including
        // pre-v5 tables still using varchar(191) before `--rebuild`).
        if (! Util::isStorableUrl($url) || (strlen($url) > Util::MAX_LENGTH && ! $this->hasUrlHash())) {
            return false;
        }

        // Concurrent renders upsert overlapping (tag, url) keys — every page
        // shares tags like site:1. Locking them in the same (index) order in
        // every statement stops two saves from each holding a key the other
        // waits on.
        sort($tags, SORT_STRING);

        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');

        foreach (array_chunk($tags, static::SAVE_CHUNK_SIZE) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '(%s, %s, %s)'));
            $values = [];
            foreach ($chunk as $tag) {
                $values[] = $tag;
                $values[] = $url;
                $values[] = $now;
            }

            // Upsert, refreshing created_at (UTC) so it tracks "last seen" — that's
            // what makes pruning by it safe without deleting still-live entries.
            // Refresh at most once a day so cache misses don't rewrite rows on
            // every render.
            $sql = $wpdb->prepare("
                INSERT INTO `{$wpdb->prefix}cache_tags` (`tag`, `url`, `created_at`)
                VALUES {$placeholders}
                ON DUPLICATE KEY UPDATE created_at = IF(
                    created_at < (%s - INTERVAL 1 DAY), %s, created_at
                )
            ", ...[...$values, $now, $now]);

            if (! $this->writeWithRetry($sql)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Execute a write query with retries on InnoDB deadlocks (1213) and lock
     * wait timeouts (1205).
     */
    protected function writeWithRetry(string $sql): bool
    {
        global $wpdb;

        $attempt = 0;
        do {
            $result = $this->query($sql);
            if ($result !== false) {
                return true;
            }

            $error = (string) $wpdb->last_error;
            $retryable = str_contains($error, 'Deadlock') || str_contains($error, 'Lock wait timeout');
            if (! $retryable || $attempt >= static::DEADLOCK_RETRIES) {
                return false;
            }

            $attempt++;
            $this->backoff($attempt);
        } while (true);
    }

    protected function backoff(int $attempt): void
    {
        usleep(random_int(5_000, 20_000) * $attempt);
    }

    /**
     * Run a write — isolated as a seam so the deadlock retry can be tested.
     *
     * @return int|bool
     */
    protected function query(string $sql)
    {
        global $wpdb;

        return $wpdb->query($sql);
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

        global $wpdb;
        $seen = [];

        foreach (array_chunk(array_values(array_unique($tags)), static::GET_CHUNK_SIZE) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));

            $urls = $wpdb->get_col($wpdb->prepare("
                SELECT DISTINCT url FROM `{$wpdb->prefix}cache_tags`
                WHERE tag IN ({$placeholders})
            ", ...$chunk));

            foreach ($urls ?: [] as $url) {
                $seen[$url] = true;
            }
        }

        return array_keys($seen);
    }

    /**
     * Forget the URLs that were just purged. A purge evicts whole pages from the
     * edge, so every tag mapping for those URLs is now stale; a re-render
     * re-stores the page's current tags. Deleting by URL (not by tag) keeps the
     * store a clean mirror of what's actually cached — $tags is unused here, it's
     * the edge that's purged by tag (FastlyCacheInvalidator).
     *
     * @param  string[]  $urls
     * @param  string[]  $tags
     */
    public function clear(array $urls, array $tags): bool
    {
        global $wpdb;

        if (empty($urls)) {
            return true;
        }

        $ok = true;
        $useHash = $this->hasUrlHash();
        foreach (array_chunk(array_values(array_unique($urls)), static::CLEAR_CHUNK_SIZE) as $chunk) {
            $urlPlaceholders = implode(',', array_fill(0, count($chunk), '%s'));

            if ($useHash) {
                $hashPlaceholders = implode(',', array_fill(0, count($chunk), 'UNHEX(%s)'));
                $hashes = array_map('md5', $chunk);
                $sql = $wpdb->prepare("
                    DELETE FROM `{$wpdb->prefix}cache_tags`
                    WHERE `url_hash` IN ({$hashPlaceholders}) AND `url` IN ({$urlPlaceholders})
                ", ...[...$hashes, ...$chunk]);
            } else {
                $sql = $wpdb->prepare("
                    DELETE FROM `{$wpdb->prefix}cache_tags`
                    WHERE `url` IN ({$urlPlaceholders})
                ", ...$chunk);
            }

            // A 0-row delete (already cleared) is success, not failure.
            if (! $this->writeWithRetry($sql)) {
                $ok = false;
            }
        }

        return $ok;
    }

    public function flush(): bool
    {
        global $wpdb;

        // TRUNCATE reports 0 affected rows on success, so test for an explicit
        // failure rather than truthiness.
        return $wpdb->query("
            TRUNCATE `{$wpdb->prefix}cache_tags`
        ") !== false;
    }

    /**
     * Garbage-collect rows last stored (created_at) before $olderThan, batched so
     * a large prune doesn't hold a long lock. Uses two-step PK selection so InnoDB
     * locks only the exact rows being deleted, bounded by $maxSeconds.
     *
     * @return int rows removed
     */
    public function prune(DateTimeInterface $olderThan, int $batch = 1000, float $maxSeconds = 20.0): int
    {
        global $wpdb;

        $cutoff = gmdate('Y-m-d H:i:s', $olderThan->getTimestamp());
        $batch = max(1, $batch);
        $removed = 0;
        $deadline = $maxSeconds > 0 ? microtime(true) + $maxSeconds : null;

        do {
            $ids = $wpdb->get_col($wpdb->prepare("
                SELECT id FROM `{$wpdb->prefix}cache_tags`
                WHERE created_at < %s
                ORDER BY created_at
                LIMIT %d
            ", $cutoff, $batch));

            if (! empty($ids)) {
                $idPlaceholders = implode(',', array_fill(0, count($ids), '%d'));
                $deleted = $wpdb->query($wpdb->prepare("
                    DELETE FROM `{$wpdb->prefix}cache_tags`
                    WHERE id IN ({$idPlaceholders})
                ", ...array_map('intval', $ids)));
            } elseif (str_contains((string) $wpdb->last_error, "Unknown column 'id'")) {
                // Legacy pre-v3 table without surrogate `id` PK.
                $deleted = $wpdb->query($wpdb->prepare("
                    DELETE FROM `{$wpdb->prefix}cache_tags`
                    WHERE created_at < %s
                    LIMIT %d
                ", $cutoff, $batch));
            } else {
                break;
            }

            if ($deleted === false) {
                break;
            }

            $removed += $deleted;

            if ($deadline !== null && microtime(true) >= $deadline) {
                break;
            }
        } while ($deleted === $batch);

        return $removed;
    }

    /**
     * @return string[]
     */
    public function urls(int $limit): array
    {
        global $wpdb;

        return $wpdb->get_col($wpdb->prepare("
            SELECT DISTINCT url FROM `{$wpdb->prefix}cache_tags` LIMIT %d
        ", max(1, $limit)));
    }

    /**
     * @return array{rows: int, tags: int, urls: int}
     */
    public function stats(): array
    {
        global $wpdb;
        $table = "{$wpdb->prefix}cache_tags";

        $urlColumn = $this->hasUrlHash() ? 'url_hash' : 'url';

        return [
            'rows' => (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`"),
            'tags' => (int) $wpdb->get_var("SELECT COUNT(DISTINCT tag) FROM `{$table}`"),
            'urls' => (int) $wpdb->get_var("SELECT COUNT(DISTINCT {$urlColumn}) FROM `{$table}`"),
        ];
    }

    /**
     * @return array<array{tag: string, urls: int}>
     */
    public function topTags(int $limit): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT tag, COUNT(*) AS urls
            FROM `{$wpdb->prefix}cache_tags`
            GROUP BY tag
            ORDER BY urls DESC
            LIMIT %d
        ", $limit), ARRAY_A);

        return array_map(fn ($row) => ['tag' => $row['tag'], 'urls' => (int) $row['urls']], $rows);
    }

    /**
     * @return string[]
     */
    public function tagsForUrl(string $url): array
    {
        global $wpdb;

        if ($this->hasUrlHash()) {
            return $wpdb->get_col($wpdb->prepare("
                SELECT tag FROM `{$wpdb->prefix}cache_tags`
                WHERE url_hash = UNHEX(%s) AND url = %s
            ", md5($url), $url));
        }

        return $wpdb->get_col($wpdb->prepare("
            SELECT tag FROM `{$wpdb->prefix}cache_tags` WHERE url = %s
        ", $url));
    }

    /**
     * Detect whether the site's table has been rebuilt to schema v5 (`url_hash`),
     * so pre-v5 tables keep working seamlessly until `wp cachetags database --rebuild`.
     */
    protected function hasUrlHash(): bool
    {
        $blogId = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 0;
        if (isset($this->hasUrlHash[$blogId])) {
            return $this->hasUrlHash[$blogId];
        }

        global $wpdb;
        $column = $wpdb->get_var("SHOW COLUMNS FROM `{$wpdb->prefix}cache_tags` LIKE 'url_hash'");

        return $this->hasUrlHash[$blogId] = ($column === 'url_hash');
    }
}
