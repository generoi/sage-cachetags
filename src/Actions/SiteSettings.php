<?php

namespace Genero\Sage\CacheTags\Actions;

use Genero\Sage\CacheTags\CacheTags;
use Genero\Sage\CacheTags\Contracts\Action;

/**
 * Clear the base tag when site-wide WordPress settings change (Customizer, core
 * options, widgets, ACF options pages, theme switches and plugin toggles).
 *
 * Opt-in: on Kinsta, kinsta-mu-plugins already clears the whole site for most
 * of these saves; on self-hosted page caches that never expire on their own
 * (e.g. WP Super Cache with `$cache_max_time = 0`), nothing does unless wired.
 *
 * Deliberately ignores arbitrary `update_option` writes (transients, cron,
 * plugin heartbeats) and avoids `update_option_theme_mods_*` (which also fires
 * on `nav_menu_locations` that Core and Polylang clear granularly).
 */
class SiteSettings implements Action
{
    /**
     * Built-in WordPress options whose change can affect rendered pages across
     * the site. Extend or trim via the `cachetags/site-settings-options` filter.
     */
    const DEFAULT_OPTIONS = [
        'blogname',
        'blogdescription',
        'site_icon',
        'date_format',
        'time_format',
        'WPLANG',
        'show_on_front',
        'page_on_front',
        'page_for_posts',
        'posts_per_page',
        'permalink_structure',
        'category_base',
        'tag_base',
        'sidebars_widgets',
    ];

    const FILTER_OPTIONS = 'cachetags/site-settings-options';

    public function __construct(
        protected CacheTags $cacheTags,
        protected ?string $tag = null,
    ) {}

    public function bind(): void
    {
        \add_action('customize_save_after', [$this, 'clearBaseTag']);
        \add_action('updated_option', [$this, 'onOptionChange']);
        \add_action('added_option', [$this, 'onOptionChange']);
        \add_action('acf/options_page/save', [$this, 'clearBaseTag']);
        \add_action('acf/save_post', [$this, 'onAcfSavePost'], 20);
        \add_action('switch_theme', [$this, 'clearBaseTag']);
        \add_action('activated_plugin', [$this, 'clearBaseTag']);
        \add_action('deactivated_plugin', [$this, 'clearBaseTag']);
    }

    public function onOptionChange(string $option): void
    {
        if (\str_starts_with($option, 'widget_')) {
            $this->clearBaseTag();

            return;
        }

        $options = (array) \apply_filters(self::FILTER_OPTIONS, self::DEFAULT_OPTIONS);
        if (\in_array($option, $options, true)) {
            $this->clearBaseTag();
        }
    }

    /**
     * Fallback for ACF options pages saved through `acf/save_post` (ACF < 6.1.7
     * or language-suffixed Polylang options keys like `options_fi`).
     *
     * @param  int|string  $postId
     */
    public function onAcfSavePost($postId): void
    {
        $key = (string) $postId;
        if ($key === 'options' || \str_starts_with($key, 'options_')) {
            $this->clearBaseTag();
        }
    }

    public function clearBaseTag(): void
    {
        $tag = $this->baseTag();
        if ($tag !== null && $tag !== '') {
            $this->cacheTags->clear($tag);
        }
    }

    protected function baseTag(): ?string
    {
        if ($this->tag !== null) {
            return $this->tag;
        }

        return $this->cacheTags->action(BaseTag::class)?->tag();
    }
}
