<?php

namespace anvildev\booked\tests\Unit\Models;

use anvildev\booked\models\forms\BookingForm;
use anvildev\booked\tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * BookingForm Model Test
 *
 * Tests the BookingForm model validation and functionality
 */
class BookingFormTest extends TestCase
{
    public function testRequiredFieldsValidation(): void
    {
        $form = new BookingForm();

        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('userName', $form->getErrors());
        $this->assertArrayHasKey('userEmail', $form->getErrors());
        $this->assertArrayHasKey('bookingDate', $form->getErrors());
        $this->assertArrayHasKey('startTime', $form->getErrors());
        $this->assertArrayHasKey('endTime', $form->getErrors());
        $this->assertArrayHasKey('serviceId', $form->getErrors());
    }

    public function testValidDataPassesValidation(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
        ]);

        $this->assertTrue($form->validate());
        $this->assertEmpty($form->getErrors());
    }

    public function testEmailValidation(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'invalid-email',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
        ]);

        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('userEmail', $form->getErrors());
    }

    public function testEmailIsLowercased(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'JOHN@EXAMPLE.COM',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
        ]);

        $form->validate();
        $this->assertEquals('john@example.com', $form->userEmail);
    }

    public function testStringFieldsMaxLength(): void
    {
        $longString = str_repeat('a', 300);

        $form = new BookingForm([
            'userName' => $longString,
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
        ]);

        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('userName', $form->getErrors());
    }

    public function testInputSanitization(): void
    {
        $form = new BookingForm([
            'userName' => '<script>alert("xss")</script>John Doe',
            'userEmail' => 'john@example.com',
            'userPhone' => '<b>+1234567890</b>',
            'notes' => '<a href="#">Test</a>',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
        ]);

        $form->validate();

        $this->assertStringNotContainsString('<script>', $form->userName);
        $this->assertStringNotContainsString('<b>', $form->userPhone);
        $this->assertStringNotContainsString('<a', $form->notes);
    }

    public function testInputTrimming(): void
    {
        $form = new BookingForm([
            'userName' => '  John Doe  ',
            'userEmail' => '  john@example.com  ',
            'userPhone' => '  +1234567890  ',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
        ]);

        $form->validate();

        $this->assertEquals('John Doe', $form->userName);
        $this->assertEquals('john@example.com', $form->userEmail);
        $this->assertEquals('+1234567890', $form->userPhone);
    }

    public function testBookingDateMustBeValidFormat(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '15-06-2025', // Wrong format
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
        ]);

        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('bookingDate', $form->getErrors());
    }

    public function testStartTimeValidFormat(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
        ]);

        $this->assertTrue($form->validate());
    }

    public function testStartTimeAcceptsWithSeconds(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00:00',
            'endTime' => '15:00:00',
            'serviceId' => 1,
        ]);

        $this->assertTrue($form->validate());
    }

    public function testStartTimeRejectsInvalidFormat(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '2pm', // Invalid format (should be HH:MM)
            'endTime' => '15:00',
            'serviceId' => 1,
        ]);

        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('startTime', $form->getErrors());
    }

    public function testEndTimeRejectsInvalidHours(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '25:00', // Invalid hour
            'serviceId' => 1,
        ]);

        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('endTime', $form->getErrors());
    }

    public function testServiceIdAcceptsIntegerStrings(): void
    {
        // PHP's typed properties convert string numbers to integers
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => '123', // String representation should work
        ]);

        $this->assertTrue($form->validate());
        $this->assertSame(123, $form->serviceId); // Converted to int
    }

    public function testEmployeeIdIsOptional(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'employeeId' => null,
        ]);

        $this->assertTrue($form->validate());
    }

    public function testEmployeeIdAcceptsIntegerStrings(): void
    {
        // PHP's typed properties convert string numbers to integers
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'employeeId' => '456', // String representation should work
        ]);

        $this->assertTrue($form->validate());
        $this->assertSame(456, $form->employeeId); // Converted to int
    }

    public function testLocationIdIsOptional(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'locationId' => null,
        ]);

        $this->assertTrue($form->validate());
    }

    public function testQuantityDefaultsToOne(): void
    {
        $form = new BookingForm();

        $this->assertEquals(1, $form->quantity);
    }

    public function testQuantityMustBePositive(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'quantity' => 0,
        ]);

        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('quantity', $form->getErrors());
    }

    public function testQuantityMustBeAtLeastOne(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'quantity' => -5,
        ]);

        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('quantity', $form->getErrors());
    }

    public function testUserTimezoneDefaultsToNull(): void
    {
        $form = new BookingForm();

        $this->assertNull($form->userTimezone);
    }

    public function testUserTimezoneValidation(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'userTimezone' => 'Invalid/Timezone',
        ]);

        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('userTimezone', $form->getErrors());
    }

    public function testUserTimezoneAcceptsValidTimezones(): void
    {
        $validTimezones = [
            'Europe/London',
            'America/New_York',
            'Asia/Tokyo',
            'UTC',
        ];

        foreach ($validTimezones as $timezone) {
            $form = new BookingForm([
                'userName' => 'John Doe',
                'userEmail' => 'john@example.com',
                'bookingDate' => '2025-06-15',
                'startTime' => '14:00',
                'endTime' => '15:00',
                'serviceId' => 1,
                'userTimezone' => $timezone,
            ]);

            $this->assertTrue($form->validate(), "Failed for timezone: {$timezone}");
        }
    }

    public function testNotesAreOptional(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'notes' => null,
        ]);

        $this->assertTrue($form->validate());
    }

    public function testPhoneIsOptional(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'userPhone' => null,
        ]);

        $this->assertTrue($form->validate());
    }

    public function testExtrasDefaultToEmptyArray(): void
    {
        $form = new BookingForm();

        $this->assertIsArray($form->extras);
        $this->assertEmpty($form->extras);
    }

    public function testHoneypotIsOptional(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'honeypot' => null,
        ]);

        $this->assertTrue($form->validate());
    }

    public function testCaptchaTokenIsOptional(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'captchaToken' => null,
        ]);

        $this->assertTrue($form->validate());
    }

    // =========================================================================
    // Phone validation (when SMS enabled)
    // =========================================================================

    public function testPhoneWithLettersRejectedWhenSmsEnabled(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'userPhone' => 'call me maybe',
            'smsEnabled' => true,
        ]);

        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('userPhone', $form->getErrors());
    }

    public function testPhoneWithLettersAcceptedWhenSmsDisabled(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'userPhone' => 'call me maybe',
            'smsEnabled' => false,
        ]);

        $this->assertTrue($form->validate());
    }

    public function testInternationalPhoneFormatPreservedWhenSmsEnabled(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'userPhone' => '+41 79 123 45 67',
            'smsEnabled' => true,
        ]);

        $this->assertTrue($form->validate());
        $this->assertEquals('+41 79 123 45 67', $form->userPhone);
    }

    #[DataProvider('validPhoneNumbersProvider')]
    public function testValidPhoneNumbersAcceptedWhenSmsEnabled(string $phone): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'userPhone' => $phone,
            'smsEnabled' => true,
        ]);

        $this->assertTrue($form->validate(), "Phone '{$phone}' should be valid");
    }

    public static function validPhoneNumbersProvider(): array
    {
        return [
            'E.164 format' => ['+41791234567'],
            'E.164 with spaces' => ['+41 79 123 45 67'],
            'US format with dashes' => ['+1-555-123-4567'],
            'US format with parens' => ['(555) 123-4567'],
            'European with leading zero' => ['079 123 45 67'],
            'Digits only' => ['0791234567'],
            'International with dots' => ['+49.171.1234567'],
            'Digits with dashes' => ['555-123-4567'],
        ];
    }

    #[DataProvider('invalidPhoneNumbersProvider')]
    public function testInvalidPhoneNumbersRejectedWhenSmsEnabled(string $phone): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'userPhone' => $phone,
            'smsEnabled' => true,
        ]);

        $this->assertFalse($form->validate(), "Phone '{$phone}' should be invalid");
        $this->assertArrayHasKey('userPhone', $form->getErrors());
    }

    public static function invalidPhoneNumbersProvider(): array
    {
        return [
            'plain text' => ['call me maybe'],
            'letters mixed with digits' => ['123abc456'],
            'email address' => ['test@example.com'],
            'url' => ['http://example.com'],
            'letters only' => ['abcdef'],
        ];
    }

    public function testNullPhoneAcceptedWhenSmsEnabled(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'userPhone' => null,
            'smsEnabled' => true,
        ]);

        $this->assertTrue($form->validate());
    }

    public function testEmptyPhoneAcceptedWhenSmsEnabled(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'userPhone' => '',
            'smsEnabled' => true,
        ]);

        $this->assertTrue($form->validate());
    }

    public function testSmsEnabledDefaultsToFalse(): void
    {
        $form = new BookingForm();

        $this->assertFalse($form->smsEnabled);
    }

    // =========================================================================
    // Extras cross-service validation
    // =========================================================================

    public function testExtrasFromWrongServiceAreRejected(): void
    {
        $form = new class([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'extras' => [10 => 1, 99 => 2],
        ]) extends BookingForm {
            protected function getValidExtraIdsForService(int $serviceId): array
            {
                // Service 1 only has extras 10 and 20
                return [10, 20];
            }
        };

        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('extras', $form->getErrors());
    }

    public function testExtrasMatchingServicePassValidation(): void
    {
        $form = new class([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
            'extras' => [10 => 1, 20 => 2],
        ]) extends BookingForm {
            protected function getValidExtraIdsForService(int $serviceId): array
            {
                return [10, 20, 30];
            }
        };

        $this->assertTrue($form->validate());
    }

    public function testExtrasValidationSkippedWhenServiceIdIsNull(): void
    {
        $form = new BookingForm([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'eventDateId' => 5,
            'extras' => [10 => 1],
        ]);

        // serviceId is null, so cross-service check is skipped.
        // This should pass (eventDateId satisfies the conditional required rule).
        $this->assertTrue($form->validate());
    }

    public function testBookingFormDoesNotUseHtmlspecialcharsForStorage(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/models/forms/BookingForm.php');
        $this->assertStringNotContainsString('htmlspecialchars', $source,
            'BookingForm must not use htmlspecialchars at storage layer');
    }

    public function testAmpersandNotDoubleEncoded(): void
    {
        $form = new BookingForm([
            'userName' => 'Tom & Jerry',
            'userEmail' => 'tom@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
        ]);

        $form->validate();

        $this->assertEquals('Tom & Jerry', $form->userName);
    }

    // =========================================================================
    // fieldValues (#146) — answers to the booked service's custom questions
    // =========================================================================

    private function validFormData(array $overrides = []): array
    {
        return array_merge([
            'userName' => 'John Doe',
            'userEmail' => 'john@example.com',
            'bookingDate' => '2025-06-15',
            'startTime' => '14:00',
            'endTime' => '15:00',
            'serviceId' => 1,
        ], $overrides);
    }

    public function testFieldValuesDefaultsToAnEmptyArray(): void
    {
        $form = new BookingForm();
        $this->assertSame([], $form->fieldValues);
    }

    public function testValidFieldValuesPassValidation(): void
    {
        $form = new BookingForm($this->validFormData([
            'fieldValues' => ['tShirtSize' => 'Large', 'waiverAccepted' => true],
        ]));

        $this->assertTrue($form->validate());
    }

    public function testAHandleThatIsNotAStringFailsValidation(): void
    {
        $form = new BookingForm($this->validFormData([
            'fieldValues' => [0 => 'Large'],
        ]));

        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('fieldValues', $form->getErrors());
    }

    public function testAMalformedHandleFailsValidation(): void
    {
        $form = new BookingForm($this->validFormData([
            'fieldValues' => ['not a valid handle!' => 'value'],
        ]));

        $this->assertFalse($form->validate());
        $this->assertArrayHasKey('fieldValues', $form->getErrors());
    }

    public function testGetReservationDataIncludesFieldValues(): void
    {
        $form = new BookingForm($this->validFormData([
            'fieldValues' => ['tShirtSize' => 'Large'],
        ]));

        $this->assertSame(['tShirtSize' => 'Large'], $form->getReservationData()['fieldValues']);
    }
}
