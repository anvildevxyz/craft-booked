<?php

namespace anvildev\booked\elements\deletionblockers;

use anvildev\booked\Booked;
use anvildev\booked\elements\Reservation;
use Craft;
use craft\elements\deletionblockers\BaseDeletionBlocker;
use craft\helpers\Cp;

/**
 * Blocks deleting resources that future bookings still hold (#160).
 *
 * The blocker has no resolving action on purpose: the bookings must be moved
 * or cancelled first, because nothing else stops their units being
 * double-booked once the resource is gone. Needs Craft 5.10+.
 */
class ResourceBookingsBlocker extends BaseDeletionBlocker
{
    /** @var int[] */
    private array $reservationIds = [];

    public function init(): void
    {
        parent::init();

        $resourceIds = array_map('intval', $this->elements->ids()->all());
        $this->reservationIds = Booked::getInstance()->getResources()->getFutureHoldingReservationIds($resourceIds);
    }

    public function isActive(): bool
    {
        return !empty($this->reservationIds);
    }

    public function getSummary(): string
    {
        return Craft::t('booked', 'resource.deleteBlockedSummary', [
            'count' => count($this->reservationIds),
            'numResources' => $this->elements->count(),
        ]);
    }

    public function getDetails(): ?string
    {
        return Cp::elementIndexHtml(Reservation::class, [
            'context' => 'pane',
            'sources' => false,
            'jsSettings' => [
                'criteria' => [
                    'id' => $this->reservationIds,
                    'status' => null,
                ],
            ],
        ]);
    }

    public function getActions(): array
    {
        return [];
    }
}
