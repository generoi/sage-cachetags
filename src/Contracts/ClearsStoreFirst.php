<?php

namespace Genero\Sage\CacheTags\Contracts;

/**
 * Marker for invalidators that evict cached entries incrementally (e.g. local
 * file caches deleting URLs in a loop). Clearing the store before running them
 * prevents a concurrent render of an already-evicted URL from having its
 * freshly saved tags wiped out when the bulk purge finishes.
 */
interface ClearsStoreFirst extends Invalidator {}
