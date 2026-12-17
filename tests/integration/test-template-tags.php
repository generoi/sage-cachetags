<?php

use Genero\Sage\CacheTags\Actions\Core;
use Genero\Sage\CacheTags\Tests\RestTestCase;

/**
 * Front-end template tagging (Core::addTemplateCacheTags).
 *
 * @covers \Genero\Sage\CacheTags\Actions\Core
 */
class TestTemplateTags extends RestTestCase
{
    /** Tags added for the template that would render the given URL. */
    private function templateTags(string $url): array
    {
        $this->resetCacheTags();
        $this->go_to($url);
        (new Core($this->cacheTags))->addTemplateCacheTags();

        return $this->cacheTags->get();
    }

    public function test_search_results_are_tagged_as_a_post_archive(): void
    {
        $this->assertContains('archive:post', $this->templateTags(home_url('/?s=hello')));
    }

    /**
     * `/no-such-page/?s=x` sets is_404(), is_page(), and is_search() with no
     * queried object. WordPress's template-loader checks is_404() before
     * is_search(), so it renders the 404 template with no tags rather than
     * fataling on the missing page.
     */
    public function test_search_on_a_missing_page_is_treated_as_404(): void
    {
        $this->assertSame([], $this->templateTags(home_url('/?pagename=no-such-page&s=x')));
    }

    public function test_search_on_a_missing_term_is_tagged_as_search(): void
    {
        $this->assertSame(['archive:post'], $this->templateTags(home_url('/?category_name=no-such-term&s=x')));
    }

    public function test_missing_term_404_does_not_throw(): void
    {
        $this->assertSame([], $this->templateTags(home_url('/?category_name=no-such-term')));
    }

    public function test_taxonomy_query_with_null_queried_object_does_not_throw(): void
    {
        $this->resetCacheTags();
        $this->go_to(home_url('/?category_name=no-such-term'));

        global $wp_query;
        $wp_query->is_404 = false;
        $wp_query->is_category = true;
        $wp_query->queried_object = null;
        $wp_query->queried_object_id = 0;

        (new Core($this->cacheTags))->addTemplateCacheTags();

        $this->assertSame([], $this->cacheTags->get());
    }

    public function test_singular_query_with_null_queried_object_does_not_throw(): void
    {
        $this->resetCacheTags();
        $this->go_to(home_url('/'));

        global $wp_query;
        $wp_query->is_404 = false;
        $wp_query->is_single = true;
        $wp_query->queried_object = null;
        $wp_query->queried_object_id = 0;

        (new Core($this->cacheTags))->addTemplateCacheTags();

        $this->assertSame([], $this->cacheTags->get());
    }

    public function test_date_archive_is_tagged(): void
    {
        self::factory()->post->create(['post_status' => 'publish', 'post_date' => '2020-01-15 12:00:00']);

        $this->assertContains('archive:post', $this->templateTags(home_url('/?year=2020&monthnum=1')));
    }

    public function test_attachment_page_is_tagged(): void
    {
        $postId = self::factory()->post->create(['post_status' => 'publish']);
        $attachmentId = self::factory()->attachment->create_object('image.jpg', $postId, [
            'post_mime_type' => 'image/jpeg',
        ]);

        $this->assertContains(
            "post:{$attachmentId}",
            $this->templateTags(home_url('/?attachment_id='.$attachmentId))
        );
    }
}
