<?php

namespace anvildev\booked\traits;

use Craft;
use Throwable;

/**
 * Runs a migration's safeUp()/safeDown() without the transaction that
 * craft\db\Migration::up()/down() opens around them.
 *
 * MySQL commits implicitly on every DDL statement (CREATE TABLE, ALTER TABLE),
 * so that transaction is already gone when the migration ends. Yii tolerates
 * this on Craft 5; Craft 6 commits through Laravel, which throws "There is no
 * active transaction", and the migration is never recorded as applied. Use
 * this only in migrations whose every step is idempotent, so a failed run can
 * simply run again.
 */
trait RunsWithoutTransaction
{
    public function up(bool $throwExceptions = false): bool
    {
        try {
            if ($this->safeUp() === false) {
                return false;
            }
        } catch (Throwable $e) {
            Craft::error('Migration ' . static::class . ' failed: ' . $e->getMessage(), __METHOD__);
            if ($throwExceptions) {
                throw $e;
            }
            echo '    > ' . $e->getMessage() . "\n";
            return false;
        }

        $this->afterUp();
        return true;
    }

    public function down(bool $throwExceptions = false): bool
    {
        try {
            if ($this->safeDown() === false) {
                return false;
            }
        } catch (Throwable $e) {
            Craft::error('Migration ' . static::class . ' failed: ' . $e->getMessage(), __METHOD__);
            if ($throwExceptions) {
                throw $e;
            }
            echo '    > ' . $e->getMessage() . "\n";
            return false;
        }

        $this->afterDown();
        return true;
    }
}
