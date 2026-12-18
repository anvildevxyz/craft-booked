<?php

namespace anvildev\booked\migrations;

use anvildev\booked\traits\RunsWithoutTransaction;
use craft\db\Migration;
use craft\db\Query;

/**
 * Store which scope a blackout date has (#202).
 *
 * A blackout's scope rows cascade when the scoped location, employee or
 * resource is deleted permanently. Without these flags an empty scope reads
 * as "everything", so the blackout then closed the whole business.
 */
class m261208_000000_add_blackout_scope_flags extends Migration
{
    use RunsWithoutTransaction;

    private const SCOPES = [
        'locationScoped' => ['{{%booked_blackout_dates_locations}}', 'locationId'],
        'employeeScoped' => ['{{%booked_blackout_dates_employees}}', 'employeeId'],
        'resourceScoped' => ['{{%booked_blackout_dates_resources}}', 'resourceId'],
    ];

    public function safeUp(): bool
    {
        $table = '{{%booked_blackout_dates}}';
        foreach (self::SCOPES as $column => [$scopeTable]) {
            if (!$this->db->columnExists($table, $column)) {
                $this->addColumn($table, $column, $this->boolean()->notNull()->defaultValue(false)->after('isActive'));
            }

            // A scope that is already lost cannot be found again; the existing rows can.
            $ids = (new Query())->select(['blackoutDateId'])->distinct()->from($scopeTable)->column();
            foreach (array_chunk($ids, 500) as $chunk) {
                $this->update($table, [$column => true], ['id' => $chunk], [], false);
            }
        }

        // A blackout that lost its scope before this fix is global now and
        // cannot be told from one saved as global. List them for a check.
        $unscoped = (new Query())
            ->select(['id'])
            ->from($table)
            ->where(['isActive' => true, 'locationScoped' => false, 'employeeScoped' => false, 'resourceScoped' => false])
            ->column();
        if ($unscoped) {
            $message = 'Active blackout dates with no location, employee or resource (they close everything): '
                . implode(', ', $unscoped) . '. Check that they are meant to be global (#202).';
            echo '    > ' . $message . "\n";
            \Craft::warning($message, __METHOD__);
        }

        return true;
    }

    public function safeDown(): bool
    {
        foreach (array_keys(self::SCOPES) as $column) {
            if ($this->db->columnExists('{{%booked_blackout_dates}}', $column)) {
                $this->dropColumn('{{%booked_blackout_dates}}', $column);
            }
        }

        return true;
    }
}
