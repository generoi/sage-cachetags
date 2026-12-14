<?php

use Genero\Sage\CacheTags\Actions\BaseTag;
use Genero\Sage\CacheTags\Actions\SiteSettings;
use Genero\Sage\CacheTags\Tests\RestTestCase;

/**
 * @covers \Genero\Sage\CacheTags\Actions\SiteSettings
 */
class TestSiteSettings extends RestTestCase
{
    private array $originalActions = [];

    public function set_up(): void
    {
        parent::set_up();

        // Snapshot actions so BaseTag/SiteSettings don't leak into other test
        // classes, and re-bind hooks on every test (WP_UnitTestCase restores
        // $wp_filter in tear_down).
        $ref = new ReflectionProperty($this->cacheTags, 'actions');
        $ref->setAccessible(true);
        $this->originalActions = $ref->getValue($this->cacheTags);

        $this->cacheTags->bindAction(new BaseTag($this->cacheTags, 'page'));
        $this->cacheTags->bindAction(new SiteSettings($this->cacheTags));

        $this->resetCacheTags();
    }

    public function tear_down(): void
    {
        $ref = new ReflectionProperty($this->cacheTags, 'actions');
        $ref->setAccessible(true);
        $ref->setValue($this->cacheTags, $this->originalActions);

        parent::tear_down();
    }

    public function test_customizer_save_clears_base_tag(): void
    {
        do_action('customize_save_after');

        $this->assertContains('page', $this->queuedPurgeTags());
    }

    public function test_core_site_options_and_widgets_clear_base_tag(): void
    {
        foreach (['blogname', 'blogdescription', 'date_format', 'permalink_structure', 'sidebars_widgets', 'widget_text'] as $option) {
            $this->resetCacheTags();
            do_action('updated_option', $option, 'old', 'new');
            $this->assertContains('page', $this->queuedPurgeTags(), "updated_option {$option}");
        }

        $this->resetCacheTags();
        do_action('added_option', 'widget_custom_html', ['title' => 'Hello']);
        $this->assertContains('page', $this->queuedPurgeTags(), 'added_option widget_*');
    }

    public function test_filtered_custom_option_clears_base_tag(): void
    {
        $filter = static fn (array $options) => [...$options, 'my_custom_site_option'];
        add_filter(SiteSettings::FILTER_OPTIONS, $filter);

        try {
            $this->resetCacheTags();
            do_action('added_option', 'my_custom_site_option', 'v1');
            $this->assertContains('page', $this->queuedPurgeTags(), 'added custom option');

            $this->resetCacheTags();
            do_action('updated_option', 'my_custom_site_option', 'v1', 'v2');
            $this->assertContains('page', $this->queuedPurgeTags(), 'updated custom option');
        } finally {
            remove_filter(SiteSettings::FILTER_OPTIONS, $filter);
        }
    }

    public function test_background_options_and_theme_mods_do_not_clear_base_tag(): void
    {
        foreach (['cron', '_transient_timeout_foo', 'unrelated_plugin_state', 'theme_mods_'.get_stylesheet()] as $option) {
            $this->resetCacheTags();
            do_action('updated_option', $option, 'old', 'new');
            $this->assertNotContains('page', $this->queuedPurgeTags(), "option {$option} must not clear base tag");
        }
    }

    public function test_acf_options_pages_clear_base_tag_but_regular_posts_do_not(): void
    {
        do_action('acf/save_post', 42);
        $this->assertNotContains('page', $this->queuedPurgeTags(), 'numeric post id');

        $this->resetCacheTags();
        do_action('acf/options_page/save', 'options', 'theme-general-settings');
        $this->assertContains('page', $this->queuedPurgeTags(), 'acf/options_page/save');

        $this->resetCacheTags();
        do_action('acf/save_post', 'options');
        $this->assertContains('page', $this->queuedPurgeTags(), 'acf/save_post options');

        $this->resetCacheTags();
        do_action('acf/save_post', 'options_fi');
        $this->assertContains('page', $this->queuedPurgeTags(), 'acf/save_post options_fi');
    }

    public function test_theme_and_plugin_toggles_clear_base_tag(): void
    {
        foreach (['switch_theme', 'activated_plugin', 'deactivated_plugin'] as $hook) {
            $this->resetCacheTags();
            do_action($hook, 'test');
            $this->assertContains('page', $this->queuedPurgeTags(), $hook);
        }
    }

    public function test_explicit_tag_override_and_missing_base_tag_noop(): void
    {
        $custom = new SiteSettings($this->cacheTags, 'custom-page');
        $this->resetCacheTags();
        $custom->clearBaseTag();
        $this->assertContains('custom-page', $this->queuedPurgeTags());

        // When no BaseTag action is bound and no explicit tag is given, no-op.
        $actionsRef = new ReflectionProperty($this->cacheTags, 'actions');
        $actionsRef->setAccessible(true);
        $actionsRef->setValue($this->cacheTags, []);

        $this->resetCacheTags();
        (new SiteSettings($this->cacheTags))->clearBaseTag();
        $this->assertSame([], $this->queuedPurgeTags());
    }
}
