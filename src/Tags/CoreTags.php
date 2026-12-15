<?php

namespace Genero\Sage\CacheTags\Tags;

use Exception;
use Genero\Sage\CacheTags\Tag;
use Genero\Sage\CacheTags\Util;
use WP_Comment;
use WP_Post;
use WP_Post_Type;
use WP_Query;
use WP_Role;
use WP_Taxonomy;
use WP_Term;
use WP_User;

class CoreTags
{
    /**
     * Build tags of $type for one or many entities given as an id, an object, or
     * an array of either. Returns [] for null/unrecognised input.
     *
     * @param  int|object|array<int|object>|null  $items
     * @param  class-string  $className
     * @param  callable(object):int  $idOf
     * @return Tag[]
     */
    protected static function entityTags($items, string $type, string $className, callable $idOf): array
    {
        if (is_numeric($items) || $items instanceof $className) {
            $items = [$items];
        }

        if (! is_array($items)) {
            return [];
        }

        return array_map(
            fn ($item) => Tag::of($type, $item instanceof $className ? $idOf($item) : (int) $item),
            $items
        );
    }

    /**
     * Return cache tags for one or multiple posts.
     *
     * @param  int|WP_Post|array<int|WP_Post>|null  $posts
     * @return Tag[]
     */
    public static function posts($posts = null): array
    {
        return self::entityTags(
            $posts,
            type: 'post',
            className: WP_Post::class,
            idOf: fn (WP_Post $post) => $post->ID,
        );
    }

    /**
     * Return cache tags for one or multiple terms.
     *
     * @param  int|WP_Term|array<int|WP_Term>|null  $terms
     * @return Tag[]
     */
    public static function terms($terms = null): array
    {
        return self::entityTags(
            $terms,
            type: 'term',
            className: WP_Term::class,
            idOf: fn (WP_Term $term) => $term->term_id,
        );
    }

    /**
     * Return cache tags for one or multiple term pages.
     *
     * @param  int|WP_Term|array<int|WP_Term>|null  $terms
     * @return Tag[]
     */
    public static function termPages($terms = null): array
    {
        return array_map(fn (Tag $tag) => $tag->full(), self::terms($terms));
    }

    /**
     * Return cache tags for one or multiple users.
     *
     * @param  int|WP_User|array<int|WP_User>|null  $users
     * @return Tag[]
     */
    public static function users($users = null): array
    {
        return self::entityTags(
            $users,
            type: 'user',
            className: WP_User::class,
            idOf: fn (WP_User $user) => $user->ID,
        );
    }

    /**
     * Return cache tags for one or multiple comments.
     *
     * @param  int|WP_Comment|array<int|WP_Comment>|null  $comments
     * @return Tag[]
     */
    public static function comments($comments = null): array
    {
        return self::entityTags(
            $comments,
            type: 'comment',
            className: WP_Comment::class,
            idOf: fn (WP_Comment $comment) => $comment->comment_ID,
        );
    }

    /**
     * Return cache tags for a navigation location and the menu in it:
     * `menu-location:{location}` (cleared when the location is assigned another
     * menu, or one for the first time) and the menu's `menu:{id}`.
     *
     * @return Tag[]
     */
    public static function navigation(?string $location = null): array
    {
        if ($location === null || $location === '') {
            return [];
        }

        $locations = get_nav_menu_locations();
        $menu = $locations[$location] ?? null;

        return [
            self::menuLocation($location),
            ...($menu ? self::menu($menu) : []),
        ];
    }

    /**
     * The tag of a navigation location. Polylang's per-language locations
     * (`primary___fi`) share their base location's tag.
     */
    public static function menuLocation(string $location): Tag
    {
        return Tag::of('menu-location', explode('___', $location, 2)[0]);
    }

    /**
     * Return cache tags for a menu, or none for a menu that doesn't exist.
     *
     * @return Tag[]
     */
    public static function menu($menu = null): array
    {
        if ($menu === null || $menu === '') {
            return [];
        }

        // wp_get_nav_menu_object resolves an id, slug, name, or menu object — all
        // the forms wp_nav_menu()'s `menu` arg accepts. One that doesn't resolve
        // (a location still pointing at a deleted menu, a typo'd slug) renders
        // nothing in wp_nav_menu() or Navi, so it has no tags either. This runs
        // on every render, where throwing would turn a missing menu into a 500
        // on every page.
        $object = wp_get_nav_menu_object($menu);
        if (! $object instanceof WP_Term) {
            return [];
        }

        return [Tag::menu($object->term_id)];
    }

    /**
     * Return cache tags for a block template or template part by its id
     * (`{theme}//{slug}`): `template:…` / `template-part:…`. Keyed by theme and
     * slug, not post id, so the theme file, its first customisation and a reset
     * back to the file all share one tag.
     *
     * @return Tag[]
     */
    public static function blockTemplate(string $id, string $templateType = 'wp_template_part'): array
    {
        if (! str_contains($id, '//')) {
            return [];
        }

        return [Tag::of($templateType === 'wp_template' ? 'template' : 'template-part', $id)];
    }

    /**
     * The theme a template (part) post overrides for: its `wp_theme` term when
     * that is an installed theme, else the active theme. WooCommerce saved
     * older customisations of its own templates under `woocommerce` or
     * `woocommerce/woocommerce`, which render for the active theme (and are
     * keyed by it, see Core).
     */
    public static function blockTemplateTheme(WP_Post $post): string
    {
        $themes = wp_get_post_terms($post->ID, 'wp_theme', ['fields' => 'names']);
        $theme = is_array($themes) && $themes ? (string) reset($themes) : '';

        return $theme !== '' && wp_get_theme($theme)->exists() ? $theme : get_stylesheet();
    }

    /**
     * The slug a template (part) post renders under. Trashing renames the post
     * to `{slug}__trashed` before its status transition, keeping the slug in
     * `_wp_desired_post_slug`.
     */
    public static function blockTemplateSlug(WP_Post $post): string
    {
        if ($post->post_status !== 'trash') {
            return $post->post_name;
        }

        return (string) (get_post_meta($post->ID, '_wp_desired_post_slug', true) ?: preg_replace('/__trashed$/', '', $post->post_name));
    }

    /**
     * Return cache tags for the current queried object.
     *
     * @param  WP_Post|WP_Term|WP_Post_Type|null  $object
     * @return Tag[]
     */
    public static function queriedObject($object = null): array
    {
        if (is_null($object)) {
            $object = \get_queried_object();
        }

        if ($object instanceof WP_Post) {
            return self::posts($object);
        }
        if ($object instanceof WP_Term) {
            return [
                ...self::terms($object),
                ...self::termPages($object),
            ];
        }
        if ($object instanceof WP_Post_Type) {
            return self::archive($object->name);
        }

        throw new Exception('CoreTags::queriedObject received an unexpected object: '.get_debug_type($object));
    }

    /**
     * Return cache tags for a WP_Query.
     *
     * @return Tag[]
     */
    public static function query(WP_Query $query): array
    {
        $tags = array_map(
            fn ($post) => self::posts($post->ID),
            $query->get_posts()
        );

        return Util::flatten($tags);
    }

    /**
     * Build "prefix:name(:suffix)" tags for one or many items given as the
     * literal 'any' (expanded via $all), a name string, a WP object with a
     * ->name, or an array of those. Returns [] for unrecognised input.
     *
     * @param  string|object|array<string|object>  $items
     * @param  callable():string[]  $all  resolver for the 'any' keyword
     * @return Tag[]
     */
    protected static function nameTags($items, string $type, callable $all, ?string $qualifier = null): array
    {
        if ($items === 'any') {
            $items = $all();
        }

        if (is_string($items) || is_object($items)) {
            $items = [$items];
        }

        if (! is_array($items)) {
            return [];
        }

        return array_map(function ($item) use ($type, $qualifier) {
            $tag = Tag::of($type, is_object($item) ? $item->name : $item);

            return $qualifier !== null ? $tag->qualify($qualifier) : $tag;
        }, $items);
    }

    /**
     * Return cache tags for one or many post type archives.
     *
     * @param  string|WP_Post_Type|array<string|WP_Post_Type>  $postTypes
     * @return Tag[]
     */
    public static function archive($postTypes): array
    {
        return self::nameTags(
            $postTypes,
            type: 'archive',
            all: [self::class, 'getCacheablePostTypes'],
        );
    }

    /**
     * Return cache tags for one or many taxonomy pages.
     *
     * @param  string|WP_Taxonomy|array<string|WP_Taxonomy>  $taxonomies
     * @return Tag[]
     */
    public static function taxonomy($taxonomies): array
    {
        return self::nameTags(
            $taxonomies,
            type: 'taxonomy',
            all: [self::class, 'getCacheableTaxonomies'],
        );
    }

    /**
     * Return cache tags for changes to any term in taxonomies.
     *
     * @param  string|WP_Taxonomy|array<string|WP_Taxonomy>  $taxonomies
     * @return Tag[]
     */
    public static function anyTerm($taxonomies): array
    {
        return self::nameTags(
            $taxonomies,
            type: 'taxonomy',
            all: [self::class, 'getCacheableTaxonomies'],
            qualifier: 'any',
        );
    }

    /**
     * Return cache tags for changes to any post in post types.
     *
     * Unlike archive(), which tracks listing membership (publish/unpublish),
     * this is cleared on any change to any post of the type, and is used as the
     * coarse fallback when a response would otherwise emit too many post tags.
     *
     * @param  string|WP_Post_Type|array<string|WP_Post_Type>  $postTypes
     * @return Tag[]
     */
    public static function anyArchive($postTypes): array
    {
        return self::nameTags(
            $postTypes,
            type: 'archive',
            all: [self::class, 'getCacheablePostTypes'],
            qualifier: 'any',
        );
    }

    /**
     * Return cache tags for changes to any user in roles.
     *
     * @param  string|WP_Role|array<string|WP_Role>  $roles
     * @return Tag[]
     */
    public static function anyUser($roles): array
    {
        return self::nameTags(
            $roles,
            type: 'role',
            all: [self::class, 'getCacheableUserRoles'],
        );
    }

    /**
     * Non-underscored post meta keys written by plugins/counters on background
     * or per-order updates that should not purge the post's cache by default.
     * Override via the `cachetags/postmeta` filter.
     */
    const IGNORED_POST_META = [
        'total_sales',
        'post_views_count',
        'views',
        'pvc_views',
        'entry_views',
        'rank_math_internal_links_processed',
        'rank_math_analytic_object_id',
        'rank_math_seo_score',
        'rank_math_contentai_score',
    ];

    /**
     * Non-underscored term meta key prefixes written by recounts/counters
     * (e.g. WooCommerce `_wc_term_recount` writing `product_count_*`).
     */
    const IGNORED_TERM_META_PREFIXES = [
        'product_count_',
    ];

    public static function isCacheablePostMeta(string $metaKey, int $postId): bool
    {
        $value = $metaKey !== ''
            && ! str_starts_with($metaKey, '_')
            && ! in_array($metaKey, self::IGNORED_POST_META, true);

        return (bool) apply_filters('cachetags/postmeta', $value, $metaKey, $postId);
    }

    public static function isCacheableTermMeta(string $metaKey, int $termId): bool
    {
        $value = $metaKey !== '' && ! str_starts_with($metaKey, '_');

        if ($value) {
            foreach (self::IGNORED_TERM_META_PREFIXES as $prefix) {
                if (str_starts_with($metaKey, $prefix)) {
                    $value = false;
                    break;
                }
            }
        }

        return (bool) apply_filters('cachetags/termmeta', $value, $metaKey, $termId);
    }

    /**
     * @param  int|WP_Post|WP_Post_Type|string  $postType
     */
    public static function isCacheablePostType($postType): bool
    {
        if ($postType instanceof WP_Post_Type) {
            $postType = $postType->name;
        } elseif (is_numeric($postType)) {
            $postType = get_post_type($postType);
        } elseif ($postType instanceof WP_Post) {
            $postType = $postType->post_type;
        }

        return in_array($postType, self::getCacheablePostTypes());
    }

    /**
     * @param  int|WP_Term|WP_Taxonomy|string  $taxonomy
     */
    public static function isCacheableTaxonomy($taxonomy): bool
    {
        if ($taxonomy instanceof WP_Taxonomy) {
            $taxonomy = $taxonomy->name;
        } elseif (is_numeric($taxonomy)) {
            $taxonomy = get_term($taxonomy)->taxonomy;
        } elseif ($taxonomy instanceof WP_Term) {
            $taxonomy = $taxonomy->taxonomy;
        }

        return in_array($taxonomy, self::getCacheableTaxonomies());
    }

    /**
     * Return all cacheable post types.
     *
     * @return string[]
     */
    public static function getCacheablePostTypes(): array
    {
        // Resolved once and re-resolved only when the set of registered post
        // types changes, so per-row callers (AutoTag) don't repeat the work.
        static $cache = null;
        static $signature = null;
        $current = array_keys($GLOBALS['wp_post_types'] ?? []);

        if ($cache === null || $signature !== $current) {
            $signature = $current;
            // Public types are rendered on the front end; non-builtin types
            // exposed to REST are content served headlessly (e.g. public=false
            // CPTs). Core's internal REST types (wp_block, …) are _builtin and
            // stay excluded. Sites tune the set via the filter.
            $cache = \apply_filters(
                'cachetags/post_types',
                \get_post_types(['public' => true]) + \get_post_types(['_builtin' => false, 'show_in_rest' => true])
            );
        }

        return $cache;
    }

    /**
     * Return all cacheable taxonomies.
     *
     * @return string[]
     */
    public static function getCacheableTaxonomies(): array
    {
        // Re-resolved only when the set of registered taxonomies changes (see
        // getCacheablePostTypes).
        static $cache = null;
        static $signature = null;
        $current = array_keys($GLOBALS['wp_taxonomies'] ?? []);

        if ($cache === null || $signature !== $current) {
            $signature = $current;
            $cache = \apply_filters(
                'cachetags/taxonomies',
                \get_taxonomies(['public' => true]) + \get_taxonomies(['_builtin' => false, 'show_in_rest' => true])
            );
        }

        return $cache;
    }

    /**
     * Return all cacheable user roles.
     *
     * @return string[]
     */
    public static function getCacheableUserRoles(): array
    {
        // Role slugs, not display names — tags must be header-safe tokens, and
        // user mutations elsewhere clear role tags by slug.
        return array_keys(\wp_roles()->get_names());
    }

    /**
     * Return cache tags for one or multiple site options.
     *
     * @param  string|string[]  $options
     * @return Tag[]
     */
    public static function option($options): array
    {
        return array_map(
            fn ($option) => Tag::option($option),
            is_array($options) ? $options : [$options]
        );
    }

    /**
     * Site options that map to an `option:` tag emitted by a block (site-title,
     * site-tagline, site-logo) and so should purge those pages when changed.
     *
     * Options not bound to a specific block are better handled with a full
     * flush than by tagging every page that might depend on them.
     *
     * @return string[]
     */
    public static function getCacheableOptions(): array
    {
        return \apply_filters('cachetags/options', [
            'blogname',
            'blogdescription',
            'site_logo',
        ]);
    }
}
