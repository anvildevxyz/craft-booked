<?php

namespace anvildev\booked\migrations;

use anvildev\booked\traits\RunsWithoutTransaction;
use craft\db\Migration;

/**
 * Service resource requirements and resource opening hours (#147, #161).
 */
class m261203_000000_add_resource_requirements extends Migration
{
    use RunsWithoutTransaction;

    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%booked_service_resources}}')) {
            $this->createTable('{{%booked_service_resources}}', [
                'id' => $this->primaryKey(),
                'serviceId' => $this->integer()->notNull(),
                'resourceId' => $this->integer()->notNull(),
                'quantity' => $this->integer()->notNull()->defaultValue(1),
                'perSeat' => $this->boolean()->notNull()->defaultValue(false),
                'sortOrder' => $this->smallInteger()->notNull()->defaultValue(0),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, '{{%booked_service_resources}}', ['serviceId', 'resourceId'], true);
            $this->createIndex(null, '{{%booked_service_resources}}', 'resourceId');
            $this->addForeignKey(null, '{{%booked_service_resources}}', 'serviceId', '{{%elements}}', 'id', 'CASCADE', 'CASCADE');
            $this->addForeignKey(null, '{{%booked_service_resources}}', 'resourceId', '{{%elements}}', 'id', 'CASCADE', 'CASCADE');
        }

        if (!$this->db->tableExists('{{%booked_resource_schedule_assignments}}')) {
            $this->createTable('{{%booked_resource_schedule_assignments}}', [
                'id' => $this->primaryKey(),
                'resourceId' => $this->integer()->notNull(),
                'scheduleId' => $this->integer()->notNull(),
                'sortOrder' => $this->smallInteger()->notNull()->defaultValue(0),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, '{{%booked_resource_schedule_assignments}}', ['resourceId', 'scheduleId'], true);
            $this->addForeignKey(null, '{{%booked_resource_schedule_assignments}}', 'resourceId', '{{%elements}}', 'id', 'CASCADE', 'CASCADE');
            $this->addForeignKey(null, '{{%booked_resource_schedule_assignments}}', 'scheduleId', '{{%booked_schedules}}', 'id', 'CASCADE', 'CASCADE');
        }

        if (!$this->db->tableExists('{{%booked_blackout_dates_resources}}')) {
            $this->createTable('{{%booked_blackout_dates_resources}}', [
                'id' => $this->primaryKey(),
                'blackoutDateId' => $this->integer()->notNull(),
                'resourceId' => $this->integer()->notNull(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, '{{%booked_blackout_dates_resources}}', ['blackoutDateId', 'resourceId'], true);
            $this->addForeignKey(null, '{{%booked_blackout_dates_resources}}', 'blackoutDateId', '{{%booked_blackout_dates}}', 'id', 'CASCADE', 'CASCADE');
            $this->addForeignKey(null, '{{%booked_blackout_dates_resources}}', 'resourceId', '{{%elements}}', 'id', 'CASCADE', 'CASCADE');
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%booked_blackout_dates_resources}}');
        $this->dropTableIfExists('{{%booked_resource_schedule_assignments}}');
        $this->dropTableIfExists('{{%booked_service_resources}}');

        return true;
    }
}
