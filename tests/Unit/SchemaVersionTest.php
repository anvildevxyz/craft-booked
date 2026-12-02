<?php

namespace anvildev\booked\tests\Unit;

use anvildev\booked\tests\Support\TestCase;

/**
 * Schema Version Test
 *
 * Craft offers a plugin's pending migrations in the control panel only when
 * the plugin's `schemaVersion` is higher than the stored one
 * (`Plugins::isPluginUpdatePending()`). 1.10.0 added four migrations, including
 * the one that turns every reservation into an element, but kept
 * `schemaVersion` at 1.4.2. A site updated through the control panel never ran
 * them.
 *
 * This test pins the newest migration to the schema version that ships it.
 * When it fails, bump `Booked::$schemaVersion` and update both constants.
 */
class SchemaVersionTest extends TestCase
{
    private const NEWEST_MIGRATION = 'm261115_000001_add_question_upload_volume_setting';
    private const SCHEMA_VERSION = '1.5.0';

    public function testNewestMigrationIsPinned(): void
    {
        $migrations = array_map(
            fn(string $path): string => basename($path, '.php'),
            glob(dirname(__DIR__, 2) . '/src/migrations/m*.php') ?: [],
        );
        sort($migrations);

        $this->assertSame(
            self::NEWEST_MIGRATION,
            end($migrations),
            'A new migration exists. Bump Booked::$schemaVersion, then update NEWEST_MIGRATION and SCHEMA_VERSION in this test.',
        );
    }

    public function testSchemaVersionMatchesPin(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Booked.php');
        $this->assertMatchesRegularExpression('/public string \$schemaVersion = \'([^\']+)\';/', $source);
        preg_match('/public string \$schemaVersion = \'([^\']+)\';/', $source, $match);

        $this->assertSame(
            self::SCHEMA_VERSION,
            $match[1],
            'Booked::$schemaVersion changed. Update SCHEMA_VERSION in this test to match.',
        );
    }
}
