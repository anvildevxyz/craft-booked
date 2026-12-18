<?php

namespace anvildev\booked\elements\traits;

use anvildev\booked\Booked;

/**
 * For an element that can be the scope of a blackout date: a location, an
 * employee or a resource. Its hard delete cascades the scope rows, so the
 * blackouts that lose their whole scope are turned off (#202).
 */
trait ScopesBlackoutDates
{
    /** @var int[]|null The blackouts that listed this element, read before the delete. */
    private ?array $scopedBlackoutIds = null;

    protected function rememberScopedBlackouts(): void
    {
        if ($this->hardDelete && $this->id) {
            $this->scopedBlackoutIds = Booked::getInstance()?->getBlackoutDate()->getBlackoutIdsScopedTo((int)$this->id);
        }
    }

    protected function deactivateLostBlackouts(): void
    {
        if ($this->hardDelete) {
            // Null (not read before) checks every blackout.
            Booked::getInstance()?->getBlackoutDate()->deactivateLostScopes($this->scopedBlackoutIds);
        }
    }
}
