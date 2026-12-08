<?php

namespace anvildev\booked\migrations;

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
