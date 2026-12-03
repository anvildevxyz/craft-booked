<?php

namespace anvildev\booked\elements\db;

use craft\elements\db\ElementQuery;
use craft\helpers\Db;

/**
 * @method \anvildev\booked\elements\BookableResource[]|array all($db = null)
 * @method \anvildev\booked\elements\BookableResource|array|null one($db = null)
 * @method \anvildev\booked\elements\BookableResource|array|null nth(int $n, ?\yii\db\Connection $db = null)
 */
class BookableResourceQuery extends ElementQuery
{
    public mixed $locationId = null;
    public ?bool $enabled = null;

    public function locationId(mixed $value): static
    {
        $this->locationId = $value;
        return $this;
    }

    public function enabled(?bool $value = true): static
    {
        $this->enabled = $value;
        return $this;
    }

    protected function beforePrepare(): bool
    {
        if (!parent::beforePrepare()) {
            return false;
        }

        $t = 'booked_resources';
        $this->joinElementTable($t);

        $this->query->addSelect(["$t.quantity", "$t.locationId"]);

        if ($this->enabled !== null) {
            $this->subQuery->andWhere(Db::parseParam('elements.enabled', (int)$this->enabled));
        }

        if ($this->locationId !== null) {
            $this->subQuery->andWhere(Db::parseNumericParam("$t.locationId", $this->locationId));
        }

        return true;
    }
}
