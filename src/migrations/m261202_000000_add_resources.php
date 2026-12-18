<?php

namespace anvildev\booked\migrations;

use anvildev\booked\traits\RunsWithoutTransaction;
use craft\db\Migration;

/**
 * Adds resources (#147): the resource element table and the units each
 * reservation holds. Later slices add service requirements and resource
 * schedules in their own migrations.
 */
class m261202_000000_add_resources extends Migration
{
    use RunsWithoutTransaction;

    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%booked_resources}}')) {
            $this->createTable('{{%booked_resources}}', [
                'id' => $this->primaryKey(),
                'quantity' => $this->integer()->notNull()->defaultValue(1),
                'locationId' => $this->integer()->null(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->addForeignKey(null, '{{%booked_resources}}', 'id', '{{%elements}}', 'id', 'CASCADE', null);
            $this->addForeignKey(null, '{{%booked_resources}}', 'locationId', '{{%elements}}', 'id', 'SET NULL', null);
            $this->createIndex(null, '{{%booked_resources}}', 'locationId');
        }

        if (!$this->db->tableExists('{{%booked_reservation_resources}}')) {
            $this->createTable('{{%booked_reservation_resources}}', [
                'id' => $this->primaryKey(),
                'reservationId' => $this->integer()->notNull(),
                'resourceId' => $this->integer()->notNull(),
                'quantity' => $this->integer()->notNull()->defaultValue(1),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->addForeignKey(null, '{{%booked_reservation_resources}}', 'reservationId', '{{%booked_reservations}}', 'id', 'CASCADE', 'CASCADE');
            $this->addForeignKey(null, '{{%booked_reservation_resources}}', 'resourceId', '{{%elements}}', 'id', 'CASCADE', 'CASCADE');
            $this->createIndex(null, '{{%booked_reservation_resources}}', ['reservationId', 'resourceId'], true);
            $this->createIndex(null, '{{%booked_reservation_resources}}', 'resourceId');
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%booked_reservation_resources}}');
        $this->dropTableIfExists('{{%booked_resources}}');

        return true;
    }
}
