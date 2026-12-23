<?php

use Genero\Sage\CacheTags\Actions\Core;
use Genero\Sage\CacheTags\Tests\RestTestCase;

/**
 * Front-end block tagging (Core::addBlockCacheTags / addNavMenuCacheTags).
 *
 * @covers \Genero\Sage\CacheTags\Actions\Core
 */
class TestBlockTags extends RestTestCase
{
    /** Tags accumulated while rendering block markup. */
    private function renderedTags(string $markup): array
    {
        $this->resetCacheTags();
        do_blocks($markup);

        return $this->cacheTags->get();
    }

    /** Skip on a WordPress without these blocks (the Terms Query is 6.9+). */
    private function requireBlocks(string ...$names): void
    {
        foreach ($names as $name) {
            if (! WP_Block_Type_Registry::get_instance()->is_registered($name)) {
                $this->markTestSkipped("{$name} isn't registered in this WordPress version.");
            }
        }
    }

    /** A Terms Query listing exactly $termIds, with $inner in its Term Template. */
    private function termsQuery(array $termIds, string $inner = '<!-- wp:term-name /-->', array $termQuery = []): string
    {
        $termQuery += [
            'perPage' => 10,
            'taxonomy' => 'category',
            'order' => 'asc',
            'orderBy' => 'name',
            'include' => $termIds,
            'hideEmpty' => false,
            'showNested' => false,
            'inherit' => false,
        ];

        return '<!-- wp:terms-query '.wp_json_encode(['termQuery' => $termQuery]).' --><div class="wp-block-terms-query"><!-- wp:term-template -->'.$inner.'<!-- /wp:term-template --></div><!-- /wp:terms-query -->';
    }

    /** A Query Loop of posts with these query attributes. */
    private function queryLoop(array $query): string
    {
        $query += ['perPage' => 4, 'postType' => 'post', 'inherit' => false];

        return '<!-- wp:query '.wp_json_encode(['queryId' => 1, 'query' => $query]).' --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->';
    }

    public function test_terms_query_tags_its_taxonomy_and_each_listed_term(): void
    {
        $this->requireBlocks('core/terms-query', 'core/term-template', 'core/term-name');
        [$first, $second] = self::factory()->category->create_many(2);

        $tags = $this->renderedTags($this->termsQuery([$first, $second]));

        $this->assertContains('taxonomy:category:any', $tags);
        $this->assertContains("term:{$first}", $tags);
        $this->assertContains("term:{$second}", $tags);
        // A term's name doesn't change with its posts.
        $this->assertNotContains("term:{$first}:full", $tags);
    }

    public function test_editing_a_listed_terms_meta_purges_the_terms_query(): void
    {
        $this->requireBlocks('core/terms-query', 'core/term-template', 'core/term-name');
        $termId = self::factory()->category->create();
        $rendered = $this->renderedTags($this->termsQuery([$termId]));

        $this->resetCacheTags();
        update_term_meta($termId, 'image', 5);

        $this->assertContains("term:{$termId}", array_intersect($rendered, $this->queuedPurgeTags()));
    }

    public function test_term_count_tags_the_terms_posts(): void
    {
        $this->requireBlocks('core/terms-query', 'core/term-template', 'core/term-count');
        $termId = self::factory()->category->create();

        $this->assertContains("term:{$termId}:full", $this->renderedTags($this->termsQuery([$termId], '<!-- wp:term-count /-->')));
    }

    public function test_inherited_terms_query_on_a_term_archive_tags_the_archives_taxonomy(): void
    {
        $this->requireBlocks('core/terms-query', 'core/term-template', 'core/term-name');
        $tagId = self::factory()->tag->create();
        self::factory()->post->create(['post_status' => 'publish', 'tags_input' => [$tagId]]);
        $this->go_to(get_tag_link($tagId));

        $tags = $this->renderedTags($this->termsQuery([], '<!-- wp:term-name /-->', ['inherit' => true]));

        $this->assertContains('taxonomy:post_tag:any', $tags);
        $this->assertContains("term:{$tagId}", $tags);
    }

    public function test_query_loop_filtered_by_a_term_tags_the_terms_posts(): void
    {
        $categoryId = self::factory()->category->create();

        $tags = $this->renderedTags($this->queryLoop(['taxQuery' => ['category' => [$categoryId]]]));

        $this->assertContains('archive:post', $tags);
        $this->assertContains("term:{$categoryId}:full", $tags);
    }

    public function test_a_post_joining_the_term_purges_the_filtered_query_loop(): void
    {
        $categoryId = self::factory()->category->create();
        $postId = self::factory()->post->create(['post_status' => 'publish']);
        $rendered = $this->renderedTags($this->queryLoop(['taxQuery' => ['category' => [$categoryId]]]));

        $this->resetCacheTags();
        wp_set_object_terms($postId, [$categoryId], 'category');

        $this->assertContains("term:{$categoryId}:full", array_intersect($rendered, $this->queuedPurgeTags()));
    }

    public function test_query_loop_tags_included_and_excluded_terms(): void
    {
        if (version_compare(get_bloginfo('version'), '7.0', '<')) {
            $this->markTestSkipped('The include/exclude taxQuery format is WordPress 7.0+.');
        }
        $categoryId = self::factory()->category->create();
        $tagId = self::factory()->tag->create();

        $tags = $this->renderedTags($this->queryLoop(['taxQuery' => [
            'include' => ['category' => [$categoryId]],
            'exclude' => ['post_tag' => [$tagId]],
        ]]));

        $this->assertContains("term:{$categoryId}:full", $tags);
        $this->assertContains("term:{$tagId}:full", $tags);
    }

    public function test_query_loop_tags_terms_another_filter_adds(): void
    {
        $categoryId = self::factory()->category->create();
        $tagId = self::factory()->tag->create(['slug' => 'cachetags-filtered']);
        $addTerms = function (array $query) use ($categoryId) {
            $query['category__in'] = [$categoryId];
            $query['tax_query'][] = ['relation' => 'OR', ['taxonomy' => 'post_tag', 'field' => 'slug', 'terms' => ['cachetags-filtered']]];

            return $query;
        };
        add_filter('query_loop_block_query_vars', $addTerms);

        $tags = $this->renderedTags($this->queryLoop([]));

        $this->assertContains("term:{$categoryId}:full", $tags);
        $this->assertContains("term:{$tagId}:full", $tags);
    }

    public function test_inherited_query_loop_on_a_term_archive_is_tagged_with_the_term_by_its_template(): void
    {
        $categoryId = self::factory()->category->create();
        self::factory()->post->create(['post_status' => 'publish', 'post_category' => [$categoryId]]);
        $this->go_to(get_category_link($categoryId));
        $this->resetCacheTags();

        (new Core($this->cacheTags))->addTemplateCacheTags();
        do_blocks($this->queryLoop(['inherit' => true]));

        $this->assertContains("term:{$categoryId}:full", $this->cacheTags->get());
    }

    public function test_archives_and_calendar_blocks_tag_the_post_archive(): void
    {
        $this->assertContains('archive:post', $this->renderedTags('<!-- wp:archives /-->'));
        $this->assertContains('archive:post', $this->renderedTags('<!-- wp:calendar /-->'));
    }

    public function test_avatar_block_tags_its_user(): void
    {
        $userId = self::factory()->user->create();

        $this->assertContains("user:{$userId}", $this->renderedTags('<!-- wp:avatar {"userId":'.$userId.'} /-->'));
    }

    public function test_site_identity_blocks_tag_their_options(): void
    {
        $this->assertContains('option:blogname', $this->renderedTags('<!-- wp:site-title /-->'));
        $this->assertContains('option:blogdescription', $this->renderedTags('<!-- wp:site-tagline /-->'));
        $this->assertContains('option:site_logo', $this->renderedTags('<!-- wp:site-logo /-->'));
    }

    public function test_comment_template_blocks_tag_the_comment_via_context(): void
    {
        $postId = self::factory()->post->create(['post_status' => 'publish']);
        $commentId = self::factory()->comment->create(['comment_post_ID' => $postId]);

        $this->resetCacheTags();
        $block = new WP_Block(['blockName' => 'core/comment-content'], ['commentId' => $commentId]);
        (new Core($this->cacheTags))->addBlockCacheTags('', ['blockName' => 'core/comment-content'], $block);

        $this->assertContains("comment:{$commentId}", $this->cacheTags->get());
    }

    public function test_classic_nav_menu_render_tags_the_menu(): void
    {
        $menuId = wp_create_nav_menu('Primary');
        register_nav_menu('primary', 'Primary');
        set_theme_mod('nav_menu_locations', ['primary' => $menuId]);
        wp_update_nav_menu_item($menuId, 0, [
            'menu-item-title' => 'Home',
            'menu-item-url' => home_url('/'),
            'menu-item-status' => 'publish',
        ]);

        $this->resetCacheTags();
        wp_nav_menu(['theme_location' => 'primary', 'echo' => false]);

        $this->assertContains("menu:{$menuId}", $this->cacheTags->get());
    }

    // Without a theme location, wp_nav_menu() renders the first menu that has
    // items for a `menu` it can't resolve; that menu must be tagged.
    public function test_classic_nav_menu_render_of_an_unknown_menu_tags_the_menu_core_falls_back_to(): void
    {
        // Sorts first by name, which is the order wp_get_nav_menus() returns.
        $menuId = wp_create_nav_menu('000 cachetags fallback');
        wp_update_nav_menu_item($menuId, 0, [
            'menu-item-title' => 'Fallback item',
            'menu-item-url' => home_url('/fallback/'),
            'menu-item-status' => 'publish',
        ]);
        $this->resetCacheTags();

        $html = wp_nav_menu(['menu' => 'no-such-menu', 'echo' => false, 'fallback_cb' => false]);

        $this->assertStringContainsString('Fallback item', (string) $html, 'core rendered this menu');
        $this->assertContains("menu:{$menuId}", $this->cacheTags->get());
    }

    // A location still pointing at a deleted menu renders the fallback_cb, not
    // a menu; tagging it must not throw (a 500 on every page).
    public function test_classic_nav_menu_render_of_a_location_with_a_deleted_menu_does_not_throw(): void
    {
        register_nav_menu('primary', 'Primary');
        set_theme_mod('nav_menu_locations', ['primary' => 999999]);
        $this->resetCacheTags();

        wp_nav_menu(['theme_location' => 'primary', 'echo' => false, 'fallback_cb' => false]);

        $this->assertSame([], array_values(array_filter($this->cacheTags->get(), fn ($tag) => str_starts_with($tag, 'menu:'))));
    }
}
