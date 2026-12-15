<?php

use Genero\Sage\CacheTags\Concerns\CreatesDatabaseTable;

/**
 * Schema creation and the upgrade/migration path for existing installs.
 *
 * @covers \Genero\Sage\CacheTags\Concerns\CreatesDatabaseTable
 */
class TestDatabase extends WP_UnitTestCase
{
    public function test_table_has_url_hash_index_and_wide_url_column(): void
    {
        global $wpdb;

        $indexes = $wpdb->get_results("SHOW INDEX FROM {$wpdb->prefix}cache_tags WHERE Key_name = 'url_hash'");
        $this->assertNotEmpty($indexes, 'url_hash index exists for compact binary purge-by-url lookups');

        $urlCol = $wpdb->get_row("SHOW COLUMNS FROM {$wpdb->prefix}cache_tags LIKE 'url'");
        $this->assertSame('varchar(2048)', strtolower((string) ($urlCol->Type ?? '')));

        $hashCol = $wpdb->get_row("SHOW COLUMNS FROM {$wpdb->prefix}cache_tags LIKE 'url_hash'");
        $this->assertSame('binary(16)', strtolower((string) ($hashCol->Type ?? '')));
    }

    public function test_table_has_surrogate_primary_key(): void
    {
        global $wpdb;

        $primary = $wpdb->get_results("SHOW INDEX FROM {$wpdb->prefix}cache_tags WHERE Key_name = 'PRIMARY'");
        $this->assertSame('id', $primary[0]->Column_name ?? null, 'id is the clustered primary key');

        $unique = $wpdb->get_results("SHOW INDEX FROM {$wpdb->prefix}cache_tags WHERE Key_name = 'tag_url_hash'");
        $this->assertNotEmpty($unique, '(tag, url_hash) is kept unique');

        $createdAt = $wpdb->get_results("SHOW INDEX FROM {$wpdb->prefix}cache_tags WHERE Key_name = 'created_at'");
        $this->assertNotEmpty($createdAt, 'created_at index exists for prune() queries');
    }

    // createTable provisions a missing table and is a safe no-op on an existing
    // one. (rebuildTable's drop+recreate is exercised by the bootstrap, which
    // builds the table the surrogate-key assertion above checks — real DROPs
    // inside a test break the harness's transaction isolation.)
    public function test_upgrade_is_idempotent_on_an_existing_table(): void
    {
        global $wpdb;
        $table = "{$wpdb->prefix}cache_tags";

        $this->migrator()->upgradeTable();

        $this->assertSame($table, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)), 'existing table left in place');
    }

    public function test_upgrade_skips_show_tables_once_db_version_is_current(): void
    {
        $migrator = new class
        {
            use CreatesDatabaseTable {
                tableExists as private traitTableExists;
            }

            public int $existsChecks = 0;

            protected function tableExists(): bool
            {
                $this->existsChecks++;

                return $this->traitTableExists();
            }
        };

        delete_option($migrator::DB_VERSION_OPTION);

        $migrator->upgradeTable();
        $this->assertSame(1, $migrator->existsChecks, 'checks once when option is absent and records current version');

        $migrator->upgradeTable();
        $this->assertSame(1, $migrator->existsChecks, 'subsequent admin_init calls short-circuit without SHOW TABLES');
    }

    /**
     * @group multisite
     */
    public function test_creates_the_table_for_a_new_multisite_subsite(): void
    {
        if (! is_multisite()) {
            $this->markTestSkipped('Requires multisite (run via the multisite CI job).');
        }

        global $wpdb;
        $blogId = self::factory()->blog->create();

        switch_to_blog($blogId);
        $table = "{$wpdb->prefix}cache_tags";
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        restore_current_blog();

        $this->assertSame($table, $exists, 'wp_initialize_site provisions the new site table');
    }

    private function migrator(): object
    {
        return new class
        {
            use CreatesDatabaseTable;
        };
    }
}
