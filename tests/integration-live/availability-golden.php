<?php

/**
 * Golden availability snapshot (issue #159, for resources #147).
 *
 * Records what the availability engine returns today for services WITHOUT
 * resources, and compares later runs with that record. Resource work changes
 * the engine in every slot path. A service without a resource requirement must
 * still give exactly the same result, and this script is the guard for that.
 *
 * Fixtures (all self-made, removed again after the run, also after a failure):
 *
 *   A  no employees, service schedule capacity 3, 60 min        employee-less path
 *   B  2 employees with their own schedule, 30 min, buffer 15  employee-schedule path
 *   C  2 employees, service schedule capacity 3, 60 min        service-schedule-with-employees path
 *   D  no employees, 2-day service, service schedule capacity 2 multi-day path
 *
 * The bookings include a full group slot, a misaligned booking, a cross-service
 * booking that blocks an employee, a party of two, and a timeless (multi-day)
 * booking on the probe date.
 *
 * The probe date is fixed and far in the future, so the calendar and real
 * bookings cannot change the result.
 *
 * Usage (from the Craft project root, DDEV):
 *   ddev exec php plugins/craft-booked/tests/integration-live/availability-golden.php           # compare
 *   ddev exec php plugins/craft-booked/tests/integration-live/availability-golden.php capture   # rewrite the snapshot
 *
 * Capture only on purpose: when a change to availability is intended, say so in
 * the PR and commit the new snapshot with it.
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\Employee;
use anvildev\booked\elements\Schedule;
use anvildev\booked\elements\Service;

const GOLDEN_PREFIX = 'GOLDEN147';
const GOLDEN_FILE = __DIR__ . '/golden/availability-golden.json';
const PROBE_DATE = '2031-03-04'; // a Tuesday
const NEXT_DATE = '2031-03-05';
const RANGE_START = '2031-03-03';
const RANGE_END = '2031-03-12';

$mode = $argv[1] ?? 'compare';
if (!in_array($mode, ['compare', 'capture'], true)) {
    fwrite(STDERR, "Unknown mode '{$mode}'. Use 'compare' or 'capture'.\n");
    exit(2);
}

$elements = Craft::$app->getElements();
$plugin = Booked::getInstance();
$marker = 'golden147-' . bin2hex(random_bytes(4));

/** Element id => stable label, so the snapshot does not depend on ids. */
$labels = [];

$purge = function() use ($elements): void {
    bookedPurgeReservations(['like', 'confirmationToken', 'golden147-%', false]);

    foreach ([Service::class, Employee::class, Schedule::class] as $class) {
        foreach ($class::find()->siteId('*')->status(null)->trashed(null)->all() as $element) {
            if (!str_starts_with((string)$element->title, GOLDEN_PREFIX)) {
                continue;
            }
            if ($element instanceof Service) {
                bookedPurgeReservations(['serviceId' => $element->id]);
            }
            $elements->deleteElement($element, true);
        }
    }
};

$saveOrFail = function(\craft\base\Element $element, string $what) use ($elements, &$labels): void {
    if (!$elements->saveElement($element)) {
        throw new RuntimeException("{$what}: " . implode(', ', $element->getErrorSummary(true)));
    }
    $labels[$element->id] = $what;
};

$schedule = function(string $label, ?int $capacity, bool $withBreak, array $closedDays = []) use ($saveOrFail): Schedule {
    $hours = [];
    foreach (range(1, 7) as $day) {
        $hours[$day] = in_array($day, $closedDays, true)
            ? ['enabled' => false]
            : [
                'enabled' => true,
                'start' => '09:00',
                'end' => '17:00',
                'breakStart' => $withBreak ? '12:00' : null,
                'breakEnd' => $withBreak ? '13:00' : null,
                'capacity' => $capacity,
            ];
    }

    $schedule = new Schedule();
    $schedule->title = GOLDEN_PREFIX . " Schedule {$label}";
    $schedule->workingHours = $hours;
    $saveOrFail($schedule, "schedule:{$label}");

    return $schedule;
};

$service = function(string $label, string $durationType, int $duration, int $bufferAfter = 0) use ($saveOrFail): Service {
    $service = new Service();
    $service->title = GOLDEN_PREFIX . " Service {$label}";
    $service->durationType = $durationType;
    $service->duration = $duration;
    $service->bufferBefore = 0;
    $service->bufferAfter = $bufferAfter;
    $saveOrFail($service, "service:{$label}");

    return $service;
};

$employee = function(string $label, int $serviceId) use ($saveOrFail): Employee {
    $employee = new Employee();
    $employee->title = GOLDEN_PREFIX . " Employee {$label}";
    $employee->email = strtolower("golden147-{$label}@example.test");
    $employee->serviceIds = [$serviceId];
    $employee->workingHours = array_fill_keys(range(1, 7), ['enabled' => false]);
    $saveOrFail($employee, "employee:{$label}");

    return $employee;
};

$book = function(string $tag, Service $service, ?Employee $employee, string $date, ?string $start, ?string $end, int $quantity = 1, ?string $endDate = null) use ($marker): void {
    bookedSeedReservation([
        'userName' => GOLDEN_PREFIX . " {$tag}",
        'userEmail' => 'golden147@example.test',
        'bookingDate' => $date,
        'endDate' => $endDate,
        'startTime' => $start,
        'endTime' => $end,
        'serviceId' => $service->id,
        'employeeId' => $employee?->id,
        'quantity' => $quantity,
        'confirmationToken' => "{$marker}-{$tag}",
    ]);
};

/**
 * Replace fixture ids with labels and sort map keys, so a run is comparable
 * with the snapshot. Ids appear as values (employeeId), inside lists
 * (availableEmployeeIds) and as map keys (seatsByEmployee). Fixture ids are
 * large element ids, so they cannot collide with times, seats or durations.
 */
$normalize = function(mixed $value) use (&$normalize, &$labels): mixed {
    if (is_array($value)) {
        $isList = array_is_list($value);
        $out = [];
        foreach ($value as $k => $v) {
            $k = !$isList && is_int($k) && isset($labels[$k]) ? $labels[$k] : $k;
            $out[$k] = $normalize($v);
        }
        if (!$isList) {
            ksort($out);
        }
        return $out;
    }
    if (is_int($value) && isset($labels[$value])) {
        return $labels[$value];
    }
    return $value;
};

$fresh = function() use ($plugin): void {
    $plugin->getAvailability()->clearSlotCache();
    $plugin->getScheduleAssignment()->clearServiceScheduleCache();
};

$slots = function(string $date, Service $service, ?Employee $employee = null, int $quantity = 1) use ($plugin, $fresh, $normalize): array {
    $fresh();
    return $normalize($plugin->getAvailability()->getAvailableSlots($date, $employee?->id, null, $service->id, $quantity));
};

$check = function(Service $service, ?Employee $employee, string $start, string $end, int $quantity = 1) use ($plugin, $fresh): bool {
    $fresh();
    return $plugin->getAvailability()->isSlotAvailable(PROBE_DATE, $start, $end, $employee?->id, null, $service->id, $quantity);
};

$purge();
echo "Golden availability snapshot ({$mode}), probe date " . PROBE_DATE . "\n";

$exit = 0;
try {
    $assign = $plugin->getScheduleAssignment();

    // A: employee-less, capacity 3, lunch break.
    $scheduleA = $schedule('A', 3, true);
    $a = $service('A', 'minutes', 60);
    $assign->setSchedulesForService($a->id, [$scheduleA->id]);

    // B: two employees on their own schedule (no capacity), 30 min + 15 min buffer.
    $scheduleB = $schedule('B', null, true);
    $b = $service('B', 'minutes', 30, 15);
    $b1 = $employee('B1', $b->id);
    $b2 = $employee('B2', $b->id);
    $assign->setSchedulesForEmployee($b1->id, [$scheduleB->id]);
    $assign->setSchedulesForEmployee($b2->id, [$scheduleB->id]);

    // C: two employees working the service schedule, capacity 3.
    $scheduleC = $schedule('C', 3, false);
    $c = $service('C', 'minutes', 60);
    $c1 = $employee('C1', $c->id);
    $c2 = $employee('C2', $c->id);
    $assign->setSchedulesForService($c->id, [$scheduleC->id]);

    // D: 2-day employee-less service, capacity 2, closed on Sundays.
    $scheduleD = $schedule('D', 2, false, [7]);
    $d = $service('D', 'days', 2);
    $assign->setSchedulesForService($d->id, [$scheduleD->id]);

    // Bookings.
    $book('A-0900-1', $a, null, PROBE_DATE, '09:00', '10:00');
    $book('A-0900-2', $a, null, PROBE_DATE, '09:00', '10:00');
    $book('A-1000-q2', $a, null, PROBE_DATE, '10:00', '11:00', 2);
    $book('A-1530-q3', $a, null, PROBE_DATE, '15:30', '16:30', 3);
    $book('B1-1000', $b, $b1, PROBE_DATE, '10:00', '10:30');
    $book('B2-on-C-1100', $c, $b2, PROBE_DATE, '11:00', '12:00');
    $book('C1-1400-1', $c, $c1, PROBE_DATE, '14:00', '15:00');
    $book('C1-1400-2', $c, $c1, PROBE_DATE, '14:00', '15:00');
    $book('C1-1400-3', $c, $c1, PROBE_DATE, '14:00', '15:00');
    $book('C2-1400-q2', $c, $c2, PROBE_DATE, '14:00', '15:00', 2);
    $book('D-0304-0305', $d, null, PROBE_DATE, null, null, 1, NEXT_DATE);
    $book('D-0306-0307-q2', $d, null, '2031-03-06', null, null, 2, '2031-03-07');

    $result = [
        'slots' => [
            'A any q1' => $slots(PROBE_DATE, $a),
            'A any q2' => $slots(PROBE_DATE, $a, null, 2),
            'A any q3' => $slots(PROBE_DATE, $a, null, 3),
            'A next day' => $slots(NEXT_DATE, $a),
            'B any' => $slots(PROBE_DATE, $b),
            'B B1' => $slots(PROBE_DATE, $b, $b1),
            'B B2' => $slots(PROBE_DATE, $b, $b2),
            'C any q1' => $slots(PROBE_DATE, $c),
            'C any q3' => $slots(PROBE_DATE, $c, null, 3),
            'C C1' => $slots(PROBE_DATE, $c, $c1),
            'C C2' => $slots(PROBE_DATE, $c, $c2),
        ],
        'isSlotAvailable' => [
            'A 09:00 q1' => $check($a, null, '09:00', '10:00'),
            'A 09:00 q2' => $check($a, null, '09:00', '10:00', 2),
            'A 10:00 q1' => $check($a, null, '10:00', '11:00'),
            'A 15:30 q1' => $check($a, null, '15:30', '16:30'),
            'A 12:00 break' => $check($a, null, '12:00', '13:00'),
            'B B1 10:00' => $check($b, $b1, '10:00', '10:30'),
            'B B1 10:30 buffer' => $check($b, $b1, '10:30', '11:00'),
            'B B2 11:00 cross-service' => $check($b, $b2, '11:00', '11:30'),
            'B any 11:00' => $check($b, null, '11:00', '11:30'),
            'C C1 14:00' => $check($c, $c1, '14:00', '15:00'),
            'C C2 14:00 q1' => $check($c, $c2, '14:00', '15:00'),
            'C C2 14:00 q2' => $check($c, $c2, '14:00', '15:00', 2),
            'C any 14:00 q1' => $check($c, null, '14:00', '15:00'),
        ],
        'multiDayStartDates' => [
            'D q1' => $plugin->getMultiDayAvailability()->getAvailableStartDates(RANGE_START, RANGE_END, $d->id),
            'D q2' => $plugin->getMultiDayAvailability()->getAvailableStartDates(RANGE_START, RANGE_END, $d->id, null, null, 2),
        ],
    ];

    $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

    if ($mode === 'capture') {
        file_put_contents(GOLDEN_FILE, $json);
        $count = array_sum(array_map('count', $result['slots']));
        echo "Captured {$count} slots, " . count($result['isSlotAvailable']) . " slot checks and "
            . count($result['multiDayStartDates']) . " multi-day ranges to " . basename(GOLDEN_FILE) . "\n";
    } else {
        if (!is_file(GOLDEN_FILE)) {
            throw new RuntimeException('No snapshot yet. Run with "capture" on main first.');
        }
        $expected = json_decode((string)file_get_contents(GOLDEN_FILE), true);
        $actual = json_decode($json, true);

        $differences = [];
        foreach ($expected as $group => $cases) {
            foreach ($cases as $case => $value) {
                $got = $actual[$group][$case] ?? null;
                if ($got !== $value) {
                    $differences[] = "{$group} / {$case}\n    expected: " . json_encode($value) . "\n    actual:   " . json_encode($got);
                }
            }
        }
        foreach ($actual as $group => $cases) {
            foreach (array_diff_key($cases, $expected[$group] ?? []) as $case => $_) {
                $differences[] = "{$group} / {$case}: new case, not in the snapshot";
            }
        }

        if (empty($differences)) {
            echo "  \u{2713} availability matches the snapshot\n";
        } else {
            echo "  \u{2717} " . count($differences) . " difference(s) from the snapshot:\n\n" . implode("\n\n", $differences) . "\n";
            $exit = 1;
        }
    }
} catch (\Throwable $e) {
    echo "  \u{2717} threw: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    $exit = 1;
} finally {
    $purge();
}

exit($exit);
