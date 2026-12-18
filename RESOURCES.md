# Rooms and equipment (resources)

A **resource** is a room, a station or a piece of equipment that a booking needs. A service lists the resources that it needs. Booked offers a time only when every one of them is free.

Two services that need the same room block each other. This is the main difference from [schedule capacity](AVAILABILITY.md#capacity-management), which counts each service separately.

Services without resources work as before.

## Set up a resource

1. Go to **Booked → Resources** and create a resource. You need the **Manage resources** permission.
2. Set the **quantity**: the number of identical units. Three projectors are one resource with quantity 3. A booking reserves units, not a named unit.
3. Select a **location** if the resource belongs to one location only.
4. Select one or more schedules as **opening hours**. With no schedule, the resource follows the hours of the service.

To close a resource for repair, create a blackout date and select the resource. The rest of the business stays open.

You cannot delete a resource that future bookings hold. Move or cancel those bookings first, or disable the resource.

## Add resources to a service

Open the service and add rows to **Required resources**. Each row has a quantity and a **per seat** switch:

| Example | Quantity | Per seat | A booking for 10 people reserves |
|---|---|---|---|
| A class needs one room | 1 | Off | 1 room |
| Each person needs a mat | 1 | On | 10 mats |

When you change the list, upcoming bookings of the service get the new units. Booked does not cancel bookings that no longer fit, so check the calendar after a change.

### With and without staff

- **Service with employees:** a time is free when one employee **and** every resource are free.
- **Service without employees:** a room rental. If the service has no schedule, its hours come from the opening hours of its resources. An employee's day off does not close it.

## What blocks a resource

- Bookings of every service that uses it, when they are pending, confirmed or a no-show. Only a cancellation frees the units, the same as for the employee and the seats.
- Holds of other customers who are in the booking form.
- Buffers. Between two bookings, Booked keeps the longer buffer of the two services.
- A whole-day or multi-day booking blocks every hour of those days.

Booked checks the units again when it saves a booking, also for changes in the control panel and for restored bookings. Two customers who book the last unit at the same moment get one booking and one clear refusal.

One exception: a paid Craft Commerce order always becomes a booking, because the customer has paid.

## Where resources appear

- **Twig:** `craft.booked.resources()` and `reservation.reservedResources`
- **GraphQL:** `bookedResources`, and `resources` on a reservation. See [GraphQL](GRAPHQL.md#resources).
- **MCP:** `booked_list_resources`, and `resources` on a reservation
- **Notifications:** emails, calendar files and [webhooks](WEBHOOKS.md)
- **Control panel:** the booking detail, a condition rule and a CSV column for bookings, and **Reports → Utilization**
- **Waitlist:** when a cancellation frees a unit, customers who wait for another service with that resource get a message, if their service has a free time that day

```twig
{% for resource in reservation.reservedResources %}
  {{ resource.title }} × {{ resource.quantity }}
{% endfor %}
```

### Staff access

Staff who see only their own employees' bookings do not see bookings without staff. Give them **Manage resources** to show the bookings that hold a resource.

## Multi-site

A resource is the same on every site, like a location, an employee or a schedule. Services are different: they can have a title, a description and a price for each site.

- A resource has one title, one quantity, one location, one set of opening hours and one enabled state for all sites.
- The title of a resource is not translated. Emails and calendar files in every language show the same resource name. Name a resource so that customers of every site understand it.
- The required resources of a service are the same on every site.
- Bookings from every site count. A room that a customer books on one site is not free on the other sites.

## Limits

- **Event dates do not use resources.** An event and a rental can take the same room at the same time. Add a blackout date for the room on the day of the event.
- Customers cannot choose a specific unit or resource.
- Resources have no price.
- Resources do not sync with Google or Outlook calendars.

## Move from "employee-less service with schedule capacity"

Before resources, a room was often a service without employees and with a capacity on its schedule. Two such services did not block each other.

1. Create a resource for the room. Set its quantity to the number of identical rooms.
2. Select the schedule of the service as the opening hours of the resource.
3. Add the resource to **Required resources** on every service that uses the room. Upcoming bookings reserve the room immediately.
4. Check the calendar for bookings of different services that overlap. Booked did not block them before, so move them by hand.
5. Remove the schedule from the service if the hours of the room are enough. If you keep it, its capacity still applies as a second limit.
