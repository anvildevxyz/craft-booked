# Live payment integration tests

Behavioural tests for direct payments that run the **real plugin code against a
real database and Stripe test mode**. They assert actual persisted state —
covering the money/concurrency behaviours the unit suite can't (there is no
in-process Craft test harness, so DB-bound payment paths are otherwise only
source-scan-tested). They complement the Playwright browser E2E in `tests/e2e/`.

## What `resource-element.php` covers

Issue #160, for resources (#147). It saves, validates, queries and deletes a
real resource. It proves the delete guard: a future confirmed, pending or
multi-day booking that holds the resource blocks the delete, through the
element and through Craft's Delete action, and the CP delete dialog gets an
active blocker with no way around it. Past, cancelled and trashed bookings do
not block. Self-cleaning.

```
ddev exec php plugins/craft-booked/tests/integration-live/resource-element.php
```

`resource-fixture.php` is the fixture CLI for the browser spec
`tests/e2e/resources-cp.spec.ts` (create, edit, refused delete, delete in the
CP). The spec reads the CP login from `BOOKED_CP_USER` and
`BOOKED_CP_PASSWORD`, so no credentials live in the repo:

```
BOOKED_E2E_URL=https://craft-plugin-dev.ddev.site/wizard/service \
BOOKED_CP_USER=… BOOKED_CP_PASSWORD=… \
npx playwright test -c tests/e2e/playwright.config.ts resources-cp
```

## What the other `resource-*.php` scripts cover

All for resources (#147), and all self-cleaning. Run them after a change to availability or booking:

- `resource-rental.php`: a room shared by two staff-less services, with parallel
  bookings for the last unit in separate processes (`support/book-worker.php`).
- `resource-engine.php`: employee and room, per-seat units, whole-day and
  multi-day bookings, buffers, blackouts, reschedule, restore and soft locks.
- `resource-surfaces.php`: Twig, GraphQL, MCP, staff scoping, webhooks, emails,
  ICS, CSV, condition rule, utilisation and the waitlist.

The browser spec is `tests/e2e/resource-rental.spec.ts`.

## What `availability-golden.php` covers

Issue #159, for resources (#147). It records what the availability engine
returns for services **without** resources, and compares later runs with that
record. It covers the employee-less path, the employee-schedule path, the
service-schedule-with-employees path, the multi-day start dates and
`isSlotAvailable()`. The fixtures include a full group slot, a misaligned
booking, a buffer, a cross-service booking that blocks an employee, a party of
two and a timeless booking. The probe date is fixed in 2031, so the calendar
cannot change the result. Self-cleaning.

```
ddev exec php plugins/craft-booked/tests/integration-live/availability-golden.php           # compare
ddev exec php plugins/craft-booked/tests/integration-live/availability-golden.php capture   # rewrite the snapshot
```

The snapshot is `golden/availability-golden.json`. Capture only when a change
to availability is intended. Say so in the PR, and commit the new snapshot in
the same PR.

## Seeding reservations (since #88)

A reservation row's id is a foreign key to `elements`, so a raw INSERT into
`booked_reservations` is refused. PHP scripts use `support/reservations.php`
(`bookedSeedReservation()`, `bookedPurgeReservations()`). Shell scripts use
`support/seed-reservation.php`, which prints the new id. A seeded booking gets
its `activeSlotKey` like a real booking, so two single-seat bookings for one
employee on one slot are refused.

`schedule-capacity.php` and `schedule-capacity-regression.php` still need
fixed dev services (`SERVICE_ID`, default 1236, plus `MULTIDAY_SERVICE_ID` and
`EMPLOYEE_SERVICE_ID`). When the service does not exist, they now exit with
code 1. Before, they printed a message and exited with 0. Pass the ids
inside the container, for example
`ddev exec env SERVICE_ID=123 php plugins/craft-booked/tests/integration-live/schedule-capacity.php`,
because `ddev exec` does not forward the caller's environment.

## What `question-upload-volume-sources-mismatch.php` covers

Issue #146 — the plugin's global "Upload Volume" setting (`questionUploadVolumeUid`)
can point at a volume an Assets question field's own "Sources" setting doesn't
include. Found by live browser testing: a real booking submission succeeded
with every other answer type persisted correctly, but the uploaded file's
relation read back as `null` — Craft accepted the upload and created the
asset, then silently couldn't resolve the relation back onto the reservation.
`actionUploadQuestionFile()` now checks the field's `sources` against the
configured volume and rejects the upload up front. Needs a real HTTP
round-trip (session-bound CSRF token + multipart upload), so this drives the
live endpoint with curl rather than calling the controller action directly.
Seeds its own field/service; restores the Settings volume and cleans up
regardless of outcome.

```
ddev exec php plugins/craft-booked/tests/integration-live/question-upload-volume-sources-mismatch.php
```

## What `question-answers-booking-submission.php` covers

Issue #146 Phase 6 — a text, a lightswitch, and an `assets`-type question
answer, carried by `BookingService::populateReservation()` onto a saved
`Reservation` and read back correctly after reload. The only live script
here that exercises an Assets-type answer (the others cover a scalar field);
seeds its own fields/service/asset and cleans them all up.

```
ddev exec php plugins/craft-booked/tests/integration-live/question-answers-booking-submission.php
```

## What `service-questions-endpoint.php` covers

Issue #146 — the field-layout data `booked/api/v1/services/questions`
builds its response from (the endpoint the public wizard calls right after
a service is selected), with one field of each type the wizard step knows
how to draw: text, dropdown (with its options), and a required lightswitch.
Seeds a temporary field layout on a real service and restores it
regardless of outcome.

```
ddev exec php plugins/craft-booked/tests/integration-live/service-questions-endpoint.php
```

## What `graphql-reservation-field-values.php` covers

Issue #146 — `createBookedReservation`/`updateBookedReservation`'s
`fieldValues` input, through the actual `ReservationMutations` resolvers
(reflected into directly, since they're `protected` and reaching them via a
real GraphQL query needs a full schema + permission scope this test doesn't
set up). No custom JSON scalar exists in this schema, so `fieldValues`
travels as a JSON string both ways — confirms the encode side
(`ReservationInterface`) and decode side (`decodeFieldValues()`) agree.
Needs a real bookable "Private Lesson" service on this install.
Self-cleaning.

```
ddev exec php plugins/craft-booked/tests/integration-live/graphql-reservation-field-values.php
```

## What `mcp-reservation-field-values.php` covers

Issue #146 — `booked_create_booking`/`booked_update_reservation`'s
`fieldValues` parameter, through the actual MCP tool methods (not just the
`BookingService` pipeline underneath them, covered by
`booking-form-pipeline.php`). `guardWrite()` enforces "Allow MCP write
operations" for real, not just as tool metadata, so this toggles that
setting for the duration. Needs a real bookable "Private Lesson" service on
this install. Self-cleaning — restores the setting and the service's
original field layout regardless of outcome.

```
ddev exec php plugins/craft-booked/tests/integration-live/mcp-reservation-field-values.php
```

## What `booking-form-pipeline.php` covers

Issue #146 — custom field answers have to flow BookingForm ->
getReservationData() -> BookingService::populateReservation() the same way
for the wizard, the REST alias, and MCP, all of which share this one
pipeline. Confirms the form validates and carries `fieldValues` through, and
that `populateReservation()` actually applies them to a real Reservation via
`setFieldValues()`. Self-cleaning (seeds its own service and field).

```
ddev exec php plugins/craft-booked/tests/integration-live/booking-form-pipeline.php
```

## What `service-reservation-field-layout.php` covers

Issue #146 — a Service owns a field layout for its custom booking questions;
a Reservation has no layout of its own, resolving to whichever service it
booked via `Reservation::getFieldLayout()`. Confirms the layout id and a
saved field value both survive a real save/reload cycle, and that a
reservation with no service resolves no field layout at all. Self-cleaning.

```
ddev exec php plugins/craft-booked/tests/integration-live/service-reservation-field-layout.php
```

## What `reservation-condition-rules.php` covers

Issue #89 — the native bookings index's filter-HUD condition rules
(`ReservationEmployeeConditionRule` and friends) all pass an array of
selected ids into `ReservationQuery::employeeId()`/`serviceId()`/
`locationId()`/`eventDateId()`, which were typed `?int` only — selecting any
single value in the filter HUD 500'd the whole index with a TypeError.
Reading the condition rule's source gives no reason to suspect this; it only
surfaces when a real selection reaches the query. Read-only, no fixture
seeding, nothing to clean up.

```
ddev exec php plugins/craft-booked/tests/integration-live/reservation-condition-rules.php
```

## What `soft-lock-capacity.php` covers

Issue #74 — a soft lock on a multi-capacity (group) slot must hold only the
seats it reserves, not blank the whole slot. Runs the real `AvailabilityService`
slot soft-lock filter against a real lock record and asserts a capacity-10 slot
survives a single hold (one seat consumed) while a single-capacity slot is still
fully removed. Self-cleaning.

```
ddev exec php plugins/craft-booked/tests/integration-live/soft-lock-capacity.php
```

## What `reservations-as-elements-migration.php` covers

Issue #88 — `m261109_000000_reservations_as_elements` gives every legacy,
Commerce-free booking an element row and remaps its id, and it's one-way
(`safeDown()` refuses to revert). Drops the live `booked_reservations.id ->
elements.id` FK to reproduce a pre-upgrade install, seeds synthetic orphan
rows (including linked `booked_payments`, `booked_order_reservations` and
`booked_reservation_extras` rows), runs the real migration class, and asserts
the remap end-to-end — ids move, confirmation tokens and status don't, child
rows follow, an unrelated existing reservation is untouched, and a second run
is a no-op. Self-cleaning; restores the FK in a `finally` regardless of
outcome.

```
ddev exec php plugins/craft-booked/tests/integration-live/reservations-as-elements-migration.php
```

## What `payments.sh` covers

1. **Happy path** — `payment/create` → confirm the PaymentIntent → **webhook** →
   the reservation is confirmed and the payment marked paid.
2. **Currency consistency** — the stored `payment.currency` matches the install
   currency resolver (no forced-USD divergence).
3. **GC paid-exclusion (critical)** — the pending-payment garbage collector does
   **not** cancel a booking that has a paid payment record (the paid-but-cancelled
   race guard).
4. **GC cancels the abandoned** — an unpaid stale `pending` booking *is* GC'd.
5. **Reconcile** — `booked/payments/reconcile` flips a `pending` record whose
   Stripe intent is actually paid (missed-webhook recovery).
6. **Dashboard refund sync** — a `charge.refunded` webhook reconciles the record's
   `refundedAmount`/status (absolute, monotonic).

## Prerequisites

- DDEV running, with the plugin in **`direct`** payment mode and Stripe **test**
  keys + a webhook secret matching an active `stripe listen`.
- The Stripe CLI authenticated (test mode), and a listener forwarding the webhook:

  ```bash
  stripe listen --forward-to https://your-site.ddev.site/index.php?p=booked/api/v1/payment/webhook/stripe
  ```

- A bookable priced service (defaults to id `1236`; override with `SERVICE_ID`).

## Run

```bash
bash tests/integration-live/payments.sh
```

The script seeds its own reservations/payments, asserts, and cleans up after
itself. Exit code is non-zero on any failure.

> These require live infrastructure (DDEV + Stripe test mode), so they run
> out-of-band rather than in the unit `composer test` run — the same model as the
> Playwright E2E. Wire them into CI behind a job that provisions both.
