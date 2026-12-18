<?php

namespace anvildev\booked\elements\db;

use anvildev\booked\validators\LegacyQueryParam;
use craft\elements\db\ElementQuery;

/**
 * @method \anvildev\booked\elements\BookableResource[]|array all($db = null)
 * @method \anvildev\booked\elements\BookableResource|array|null one($db = null)
 * @method \anvildev\booked\elements\BookableResource|array|null nth(int $n, ?\yii\db\Connection $db = null)
 */
class BookableResourceQuery extends ElementQuery
{
    // Craft 6-only. See EmployeeQuery for the full explanation of this
    // property and the elementQueryBeforeQuery() override below -
    // replaces the Craft 5 beforePrepare()/joinElementTable() pattern,
    // confirmed dead as of Craft 6.0.0 (MIGRATION_PLAN.md finding #10).
    protected string $table = 'booked_resources';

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

    // Craft 6-only. See EmployeeQuery::elementQueryBeforeQuery() for why
    // this uses $this->query (not the now-nonexistent $subQuery) and
    // Laravel's own where() (not Db::parseParam() through andWhere()).
    protected function elementQueryBeforeQuery(): void
    {
        parent::elementQueryBeforeQuery();

        $this->query->addSelect(['booked_resources.quantity', 'booked_resources.locationId']);

        if ($this->enabled !== null) {
            $this->query->where('elements.enabled', (bool)$this->enabled);
        }

        LegacyQueryParam::apply($this->query, 'booked_resources.locationId', $this->locationId);
    }
}
