<?php

namespace anvildev\booked\tests\Unit\Controllers;

use anvildev\booked\tests\Support\TestCase;

class BookingsControllerTest extends TestCase
{
    private string $controllerSource;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controllerSource = file_get_contents(
            dirname(__DIR__, 3) . '/src/controllers/cp/BookingsController.php'
        );
    }

    public function testActionSaveUsesScopedReservationForExistingBookings(): void
    {
        $this->assertStringNotContainsString(
            'ReservationFactory::find()->siteId(\'*\')->id($id)->one()',
            $this->controllerSource,
            'actionSave must not use unscoped ReservationFactory::find() for existing bookings — use findScopedReservation() instead'
        );
    }

    public function testActionResendSmsUsesScopedReservation(): void
    {
        $this->assertStringNotContainsString(
            'bookingService->getReservationById',
            $this->controllerSource,
            'actionResendSms must not use unscoped getReservationById — use findScopedReservation() instead'
        );
    }

    public function testActionSaveValidatesStatusAgainstWhitelist(): void
    {
        // Verify that actionSave validates the submitted status via in_array + getStatuses
        $this->assertStringContainsString(
            'ReservationRecord::getStatuses()',
            $this->controllerSource,
            'actionSave must validate status against ReservationRecord::getStatuses()'
        );
    }

    public function testActionUpdateStatusValidatesAgainstWhitelist(): void
    {
        // Both actionSave and actionUpdateStatus must validate — need at least 2 occurrences
        $this->assertGreaterThanOrEqual(
            2,
            substr_count($this->controllerSource, 'ReservationRecord::getStatuses()'),
            'Both actionSave and actionUpdateStatus must validate status against ReservationRecord::getStatuses()'
        );
    }

    public function testRefusedSaveRendersTheSameFormAsTheEditPage(): void
    {
        // A refused save (for example a room that is already booked) must show
        // the form with its message. With only the form options the template
        // misses `currency` and fails with a Twig error (#147).
        $this->assertSame(
            1,
            substr_count($this->controllerSource, "renderTemplate('booked/bookings/edit'"),
            'Only renderEditForm() may render booked/bookings/edit'
        );
        $this->assertStringNotContainsString(
            "['reservation' => \$reservation],\n",
            $this->controllerSource,
            'Do not render the booking form with the reservation alone; call renderEditForm()'
        );
        $this->assertGreaterThanOrEqual(5, substr_count($this->controllerSource, 'renderEditForm($reservation)'));
    }
}
