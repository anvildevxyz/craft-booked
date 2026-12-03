<?php

/**
 * Live check for the places that show resources (#147): Twig, GraphQL, MCP and
 * the staff-scoping rule (#167); webhooks, emails, calendar files, CSV,
 * condition rules, utilisation and the waitlist (#168).
 *
 * Self-cleaning, also after a failure.
 *
 * Usage (from the Craft project root, DDEV):
 *   ddev exec php plugins/craft-booked/tests/integration-live/resource-surfaces.php
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\BookableResource;
use anvildev\booked\elements\conditions\ReservationResourceConditionRule;
use anvildev\booked\elements\Employee;
use anvildev\booked\elements\exporters\ReservationCsvExporter;
use anvildev\booked\elements\Reservation;
use anvildev\booked\elements\Schedule;
use anvildev\booked\elements\Service;
use anvildev\booked\helpers\IcsHelper;
use anvildev\booked\mcp\support\Presenter;
use anvildev\booked\records\WaitlistRecord;
use craft\elements\User;
use craft\models\GqlSchema;

const PREFIX = 'RES167';
const DATE = '2031-03-11'; // a Tuesday

$plugin = Booked::getInstance();
$resources = $plugin->getResources();
$elements = Craft::$app->getElements();

$pass = $fail = 0;
$check = function(string $label, bool $condition, mixed $detail = '') use (&$pass, &$fail): void {
    echo $condition ? "  \u{2713} {$label}\n" : "  \u{2717} {$label} — " . json_encode($detail) . "\n";
    $condition ? $pass++ : $fail++;
};

$purge = function() use ($elements): void {
    Craft::$app->getUser()->setIdentity(null);
    WaitlistRecord::deleteAll(['like', 'userEmail', 'res167-%', false]);
    bookedPurgeReservations(['like', 'userEmail', 'res167-%', false]);
    foreach ([Service::class, BookableResource::class, Employee::class, Schedule::class] as $class) {
        foreach ($class::find()->siteId('*')->status(null)->trashed(null)->all() as $element) {
            if (str_starts_with((string)$element->title, PREFIX)) {
                $elements->deleteElement($element, true);
            }
        }
    }
    foreach (User::find()->status(null)->email('res167-*')->all() as $user) {
        $elements->deleteElement($user, true);
    }
};
$save = function($element, string $title) use ($elements) {
    $element->title = PREFIX . " {$title}";
    if (!$elements->saveElement($element)) {
        throw new RuntimeException("could not save {$title}: " . json_encode($element->getErrors()));
    }
    return $element;
};

$purge();

try {
    $open = $save(new Schedule(['workingHours' => array_fill_keys(range(1, 7), ['enabled' => true, 'start' => '09:00', 'end' => '11:00', 'breakStart' => null, 'breakEnd' => null, 'capacity' => 1])]), 'Open 9-11');
    $room = $save(new BookableResource(['quantity' => 2]), 'Studio');
    $resources->setSchedulesForResource($room->id, [$open->id]);
    $service = function(string $title, int $units) use ($save, $resources, $room): Service {
        $service = $save(new Service(['duration' => 60]), $title);
        $resources->setRequirementsForService($service->id, [['resourceId' => $room->id, 'quantity' => $units]]);
        return $service;
    };
    $rental = $service('Rental', 2);
    $other = $service('Other rental', 1);
    $book = fn(Service $s, string $time, string $tag) => $plugin->getBooking()->createReservation([
        'userName' => PREFIX, 'userEmail' => "res167-{$tag}@example.test", 'bookingDate' => DATE, 'startTime' => $time, 'serviceId' => $s->id, 'quantity' => 1,
    ]);
    $booking = $book($rental, '09:00', 'rental');
    $name = PREFIX . ' Studio';
    $expected = [['id' => $room->id, 'title' => $name, 'quantity' => 2]];

    echo "Read surfaces (#167)\n";
    $view = Craft::$app->getView();
    $twig = $view->renderString(
        '{{ craft.booked.resources().id(' . $room->id . ').one().title }}|{% for r in booking.reservedResources %}{{ r.title }} {{ r.quantity }}{% endfor %}',
        ['booking' => $booking], $view::TEMPLATE_MODE_SITE,
    );
    $check('Twig reads a resource and a reservation\'s resources', $twig === "{$name}|{$name} 2", $twig);
    $check('MCP presents both', Presenter::reservation($booking)['resources'] === $expected && Presenter::resource($room)['quantity'] === 2);

    Craft::$app->getUser()->setIdentity(User::find()->admin(true)->status(null)->one());
    $gql = Craft::$app->getGql();
    $run = function(array $scope) use ($gql, $room, $booking): array {
        $gql->flushCaches();
        return $gql->executeQuery(
            new GqlSchema(['id' => random_int(1, 1 << 30), 'name' => PREFIX, 'scope' => $scope]),
            in_array('bookedResources:read', $scope, true)
                ? "{ bookedResource(id: {$room->id}) { title quantity } bookedReservations(id: {$booking->id}) { resources { id title quantity } } }"
                : "{ bookedReservations(id: {$booking->id}) { resources { id } } }",
        );
    };
    $result = $run(['bookedReservations:read', 'bookedResources:read']);
    $check('GraphQL returns the resource and the reservation\'s resources', ($result['data']['bookedResource']['quantity'] ?? null) === 2 && ($result['data']['bookedReservations'][0]['resources'] ?? null) === $expected, $result);
    $result = $run(['bookedReservations:read']);
    $check('a schema without the new scope gets no resources', array_key_exists('bookedReservations', $result['data'] ?? []) && $result['data']['bookedReservations'][0]['resources'] === null, $result);

    echo "\nStaff scoping\n";
    $visible = function(array $permissions, string $tag) use ($elements, $plugin, $save, $booking): array {
        $user = new User(['username' => "res167-{$tag}", 'email' => "res167-{$tag}@example.test", 'active' => true]);
        $elements->saveElement($user, false);
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, $permissions);
        $save(new Employee(['email' => $user->email, 'userId' => $user->id]), "Staff {$tag}");
        $user = User::find()->id($user->id)->one();
        Craft::$app->getUser()->setIdentity($user);
        $plugin->getPermission()->clearCache();
        $query = Reservation::find()->siteId('*')->id($booking->id);
        return [$plugin->getPermission()->scopeReservationQuery($query)->exists(), $booking->canView($user)];
    };
    $base = ['accesscp', 'accessplugin-booked', 'booked-accessplugin', 'booked-viewbookings'];
    $check('staff do not see a resource-only booking', ($v = $visible($base, 'plain')) === [false, false], $v);
    $check('staff with "Manage resources" do', ($v = $visible([...$base, 'booked-manageresources'], 'rooms')) === [true, true], $v);
    $check('staff with "Manage bookings" do', ($v = $visible([...$base, 'booked-managebookings'], 'desk')) === [true, true], $v);
    Craft::$app->getUser()->setIdentity(null);

    echo "\nOutbound surfaces (#168)\n";
    $webhook = $plugin->getWebhook();
    $check('the webhook payload lists the resources', $webhook->buildPayload('booking.created', $booking)['data']['resources'] === $expected);
    $flat = $webhook->buildPayload('booking.created', $booking, [], 'flat');
    $check('so does the flat payload', ($flat['resource_names'] ?? null) === $name, $flat);
    $html = $plugin->emailRender->renderConfirmationEmail($booking, $plugin->getSettings());
    $check('the confirmation email names the room', str_contains($html, $name));
    $ics = str_replace("\r\n ", '', IcsHelper::generate($booking));
    $check('the calendar file names it as the location', str_contains($ics, "LOCATION:{$name}"), $ics);
    $csv = (new ReservationCsvExporter())->export(Reservation::find()->siteId('*')->id($booking->id));
    $check('the CSV has the room', str_contains($csv, $name), $csv);

    $booking2 = $book($other, '10:00', 'other');
    $unrelated = $save(new BookableResource(), 'Unrelated');
    $rule = new ReservationResourceConditionRule();
    $matches = function(BookableResource $resource) use ($rule, $booking, $booking2): array {
        $rule->setElementIds([$resource->id]);
        $query = Reservation::find()->siteId('*')->id([$booking->id, $booking2->id]);
        $rule->modifyQuery($query);
        return [(int)$query->count(), $rule->matchElement($booking)];
    };
    $check('the condition rule filters by resource', $matches($room) === [2, true] && $matches($unrelated) === [0, false], [$matches($room), $matches($unrelated)]);

    $row = array_column($resources->getUtilization(DATE, DATE), null, 'id')[$room->id];
    // 2 hours × 2 units open; 1 hour × 2 units and 1 hour × 1 unit booked.
    $check('utilisation is 3 of 4 unit-hours', $row['openHours'] === 4.0 && $row['bookedHours'] === 3.0 && $row['utilizationPct'] === 75.0, $row);

    $wait = function(string $tag, Service $s): WaitlistRecord {
        $entry = new WaitlistRecord();
        $entry->setAttributes(['serviceId' => $s->id, 'preferredDate' => DATE, 'userName' => PREFIX, 'userEmail' => "res167-{$tag}@example.test", 'status' => WaitlistRecord::STATUS_ACTIVE, 'priority' => 0], false);
        $entry->save(false);
        return $entry;
    };
    $entry = $wait('waiting', $rental);
    $bystander = $wait('bystander', $save(new Service(['duration' => 60]), 'No resources'));
    $plugin->getBooking()->cancelReservation($booking2->id);
    $entry->refresh();
    $bystander->refresh();
    $check('freeing a unit through one service notifies the waitlist of the other', $entry->status === WaitlistRecord::STATUS_NOTIFIED, $entry->status);
    $check('a service that does not share the room is not notified', $bystander->status === WaitlistRecord::STATUS_ACTIVE, $bystander->status);
} catch (\Throwable $e) {
    $check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $purge();
}

echo "\npassed {$pass}, failed {$fail}\n";
exit($fail > 0 ? 1 : 0);
