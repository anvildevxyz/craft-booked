/**
 * BookedWizard — the headless facade that composes the core.
 *
 * Ties the lifecycle machine, step cursor, context, API client, lock timer,
 * i18n and validation into one driveable object. It makes NO DOM assumptions:
 * a renderer (M2) subscribes to its events; a headless caller drives it with
 * the programmatic methods. This is the semver'd public surface from
 * docs/WIZARD_CORE_DESIGN.md §4.
 */
import { Emitter } from './emitter.js';
import { Machine, STATES } from './machine.js';
import { Flow } from './flow.js';
import { Context } from './context.js';
import { BookedApi, ApiError } from './api.js';
import { LockController } from './lock.js';
import { I18n } from './i18n.js';
import { canLeaveStep } from './validation.js';
import { bookingFlow } from './flows/booking.js';
import { eventFlow } from './flows/event.js';
import { manageFlow } from './flows/manage.js';

const FLOWS = { booking: bookingFlow, event: eventFlow, manage: manageFlow };

/** Steps whose selection acquires the soft lock — leaving one backwards drops the hold. */
const SLOT_STEPS = new Set(['datetime', 'event']);

/** Extract a list from a `{[key]: [...]}` JSON envelope. */
function list(payload, key) {
  return payload && Array.isArray(payload[key]) ? payload[key] : [];
}

/**
 * Normalise an element id to the number the API returns.
 *
 * Ids reach the wizard as numbers from the API but as strings from a deep link
 * (`?serviceId=12`) or an integrator's config, and every lookup against a loaded
 * list is strict. Anything that is not a usable id is passed through untouched
 * so the caller's own null/undefined handling still sees what it expects.
 */
function toId(value) {
  if (value == null || value === '') return value;
  const n = Number(value);
  return Number.isFinite(n) ? n : value;
}

export class Wizard {
  /** @param {import('./types.js').WizardOptions} [options] */
  constructor(options = {}) {
    this._options = options;
    this._emitter = new Emitter();

    this._config = {
      requirePhone: false,
      showNotes: true,
      defaultQuantity: 1,
      siteHandle: options.api?.site ?? null,
      ...(options.config ?? {}),
    };

    this._i18n = new I18n(
      { ...(options.labels ?? {}), ...(options.messages ?? {}) },
      { locale: options.locale ?? null },
    );

    // API client: accept an injected instance (tests) or build from config.
    this._api =
      options.apiClient ||
      new BookedApi({
        baseUrl: options.api?.baseUrl,
        csrf: options.api?.csrf,
        site: options.api?.site,
        fetch: options.api?.fetch,
      });

    this._ctx = new Context({
      serviceId: toId(options.serviceId ?? null),
      quantity: options.config?.defaultQuantity ?? 1,
      customer: options.customer ?? {},
      locale: options.locale ?? null,
    });

    // `?manage=` runs the management flow; otherwise the booking/event flow.
    this._mode = options.mode === 'manage' ? 'manage' : 'book';
    this._manageToken = options.manageToken ?? null;
    const flowName = this._mode === 'manage' ? 'manage' : (options.flow ?? 'booking');
    const flowDef = FLOWS[flowName];
    if (!flowDef) throw new Error(`Wizard: unknown flow "${options.flow}"`);
    this._flow = new Flow(flowDef, this._ctx);

    this._machine = new Machine(({ from, to, meta }) => {
      this._emitter.emit('state:change', { from, to, stepId: this._flow.currentId, meta });
    });

    this._pendingAcquire = null;
    this._lock = new LockController({ api: this._api, emit: (e, p) => this._emitter.emit(e, p) });

    // Direct-payment (Commerce-free) state: set after a `payment:required`
    // submit result and consumed by the payment step's createDirectPayment()/
    // confirmDirectPayment() calls. Null in every non-direct flow.
    this._pendingPayment = null;

    // React to the hold timer: a timer-driven expiry must clear the selection,
    // move the machine to `expired`, and send the user back to re-pick — none of
    // which happens on its own. `lock:expiring` drives the aria-live countdown.
    this._emitter.on('lock:expired', () => this._onLockExpired());
    this._emitter.on('lock:expiring', ({ remainingMs }) => {
      const minutes = Math.max(1, Math.ceil((remainingMs || 0) / 60000));
      this._emitter.emit('announce', { message: this._i18n.t('lock.expiring', { minutes }), politeness: 'polite' });
    });

    // Best-effort lock release on page unload (browser only).
    this._onUnload = null;
    if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
      this._onUnload = () => {
        const payload = this._lock.beaconPayload();
        if (payload) this._api.beaconRelease(payload.token);
      };
      window.addEventListener('beforeunload', this._onUnload);
    }
  }

  // ---- Subscriptions ==================================================
  on(event, handler) {
    return this._emitter.on(event, handler);
  }
  once(event, handler) {
    return this._emitter.once(event, handler);
  }
  off(event, handler) {
    this._emitter.off(event, handler);
  }

  /** Resolve an i18n key (with `{token}` interpolation) — the localized string. */
  t(key, params) {
    return this._i18n.t(key, params);
  }

  // ---- Introspection ==================================================
  get state() {
    return this._machine.state;
  }
  get stepId() {
    return this._flow.currentId;
  }
  getState() {
    return {
      lifecycle: this._machine.state,
      stepId: this._flow.currentId,
      position: this._flow.position,
      total: this._flow.total,
      context: this._ctx.snapshot(),
    };
  }

  // ---- Lifecycle ======================================================

  /** Bootstrap: load commerce settings + services, resolve preselects. */
  async start() {
    if (this._machine.state !== STATES.IDLE) return this.getState();
    if (this._mode === 'manage') return this._startManage();
    this._machine.transition(STATES.LOADING);
    try {
      const [commerce, services] = await Promise.all([
        this._api.commerceSettings().catch(() => null),
        this._api.services(),
      ]);
      if (commerce) this._applyCommerce(commerce);
      this._ctx.services = list(services, 'services');
      this._flow.setContext(this._ctx);
      this._emitter.emit('data:loaded', { kind: 'services', items: this._ctx.services });

      if (this._options.serviceId != null) {
        await this._loadServiceData(this._options.serviceId);
        // The integrator chose the service, so skip the service step even when
        // several services exist (the selection is still shown on review).
        this._ctx.servicePreselected = true;
      } else if (this._flow.id === 'booking' && this._ctx.services.length === 1) {
        // A lone service is auto-selected so its step can be skipped, the same
        // way a lone location/employee is handled in _loadServiceData(). Event
        // bookings carry no service, so the event flow is left alone.
        await this._loadServiceData(this._ctx.services[0].id);
      }

      // The cursor was seeded before any of the above resolved, so it can still
      // sit on a step the loaded selections just made invisible.
      this._flow.reset();

      // Deep links: an integrator may prefill location/date/time via config.
      await this._applyDeepLinks();

      // Waitlist conversion: a "your slot is open" link prefills who/what.
      const conversionToken = this._options.conversionToken;
      if (conversionToken) {
        await this._applyConversion(conversionToken);
      }

      this._machine.transition(STATES.BROWSING);
      this._announceStep('init');
      return this.getState();
    } catch (err) {
      this._toError(err);
      return this.getState();
    }
  }

  /**
   * Prefill from a waitlist-conversion token: the customer's details and the
   * originally-requested service/location/employee, then land on the date/time
   * step so they reconfirm an available slot (a fresh lock is acquired there,
   * not carried over from the waitlist entry). Best-effort — a bad/expired
   * token is ignored so the wizard still opens normally.
   */
  async _applyConversion(token) {
    let entry;
    try {
      entry = await this._api.waitlistConvert({ conversionToken: token });
    } catch {
      return;
    }
    if (!entry || entry.success === false) return;

    this._ctx.setCustomer({
      name: entry.userName ?? '',
      email: entry.userEmail ?? '',
      phone: entry.userPhone ?? '',
    });
    if (entry.serviceId) await this._loadServiceData(entry.serviceId);
    if (entry.locationId != null) {
      this._ctx.locationId = entry.locationId;
      this._ctx.selectedLocation = this._ctx.locations.find((l) => l.id === entry.locationId) ?? null;
    }
    if (entry.employeeId != null) {
      this._ctx.employeeId = entry.employeeId;
      this._ctx.selectedEmployee = this._ctx.employees.find((e) => e.id === entry.employeeId) ?? null;
    }
    this._flow.setContext(this._ctx);
    this._flow.goTo('datetime');
    this._emitter.emit('conversion:loaded', { entry });
  }

  /**
   * Apply integrator deep-link prefills (config). A preselected location scopes
   * the employees and skips the location step; a preselected date opens the
   * calendar on that day (the customer still confirms the slot, which acquires
   * the lock — a link never carries a lock in). Only booking-flow selections a
   * loaded service actually offers are honored.
   */
  async _applyDeepLinks() {
    const opts = this._options;
    if (this._flow.id !== 'booking') return;

    const locationId = opts.locationId != null ? Number(opts.locationId) : null;
    if (locationId != null && this._ctx.locations.some((l) => l.id === locationId)) {
      await this.selectLocation(locationId);
      this._ctx.locationPreselected = true;
    }

    const employeeId = opts.employeeId != null ? Number(opts.employeeId) : null;
    if (employeeId != null && this._ctx.employees.some((e) => e.id === employeeId)) {
      this._ctx.employeeId = employeeId;
      this._ctx.selectedEmployee = this._ctx.employees.find((e) => e.id === employeeId) ?? null;
    }

    if (opts.date) {
      this._ctx.date = String(opts.date);
      if (opts.time) this._ctx.time = String(opts.time);
    }
    this._flow.setContext(this._ctx);

    if (opts.date) {
      this._flow.goTo('datetime');
    } else if (locationId != null || employeeId != null) {
      // Prefills may have hidden the step the cursor was seated on by the earlier
      // reset() (which runs before deep links); re-seat it on the first visible step.
      this._flow.reset();
    }

    if (locationId != null || employeeId != null || opts.date) {
      this._emitter.emit('deeplink:loaded', { locationId, employeeId, date: this._ctx.date, time: this._ctx.time });
    }
  }

  _applyCommerce(payload) {
    this._ctx.commerce = {
      enabled: !!payload.commerceEnabled,
      currency: payload.currency ?? null,
      currencySymbol: payload.currencySymbol ?? null,
      cartUrl: payload.cartUrl ?? null,
      checkoutUrl: payload.checkoutUrl ?? null,
    };
  }

  // ---- Selection ======================================================

  /** Load extras + employees/locations for a service and set it in context. */
  async _loadServiceData(rawId) {
    // Ids arrive as strings from a `?serviceId=` deep link and as numbers from
    // the API, and the lookup below is strict. Without this the match failed and
    // the service fell back to a bare `{ id }` carrying no durationType, price
    // or pricingMode — which rendered a multi-day service as an appointment.
    const id = toId(rawId);
    const service = this._ctx.services.find((s) => s.id === id) ?? { id };
    this._ctx.setService(service);

    // Don't swallow: extras/employees/locations are core to the flow, and a
    // failed employees load would otherwise silently drop the employee step.
    let extras;
    let employees;
    try {
      [extras, employees] = await Promise.all([this._api.serviceExtras(id), this._api.employees(id)]);
    } catch (err) {
      if (err && err.aborted) return;
      this._toError(err);
      return;
    }

    this._ctx.extras = list(extras, 'extras');
    this._ctx.employees = list(employees, 'employees');
    this._ctx.locations = list(employees, 'locations');
    this._ctx.serviceHasSchedule = !!(employees && employees.serviceHasSchedule);

    // Questions are optional, unlike the above: a failed load just means no
    // custom questions this time, not a broken booking flow, so this is
    // fetched separately and never aborts service selection on its own.
    try {
      const questions = await this._api.serviceQuestions(id);
      this._ctx.questions = list(questions, 'questions');
    } catch (err) {
      if (!(err && err.aborted)) this._ctx.questions = [];
    }

    // Required add-ons are pre-selected at quantity 1.
    for (const extra of this._ctx.extras) {
      if (extra.isRequired) this._ctx.setExtraQuantity(extra.id, 1);
    }

    // A lone location/employee is auto-selected so its step can be skipped.
    if (this._ctx.locations.length === 1) {
      this._ctx.selectedLocation = this._ctx.locations[0];
      this._ctx.locationId = this._ctx.locations[0].id;
    }
    if (this._ctx.employees.length === 1) {
      this._ctx.selectedEmployee = this._ctx.employees[0];
      this._ctx.employeeId = this._ctx.employees[0].id;
    }

    this._flow.setContext(this._ctx);
    this._emitter.emit('data:loaded', { kind: 'service', items: { extras: this._ctx.extras, employees: this._ctx.employees } });
  }

  async selectService(id) {
    await this._loadServiceData(id);
    this._emitter.emit('service:selected', { serviceId: id });
    return this.getState();
  }

  selectExtra(id, quantity = 1) {
    this._ctx.setExtraQuantity(id, quantity);
    this._flow.setContext(this._ctx);
    return this.getState();
  }
  clearExtra(id) {
    this._ctx.setExtraQuantity(id, 0);
    this._flow.setContext(this._ctx);
    return this.getState();
  }

  /** Record a customer's answer to one of the selected service's custom questions (#146). */
  setAnswer(handle, value) {
    this._ctx.setAnswer(handle, value);
    return this.getState();
  }

  /**
   * Upload a file for an `assets` question (#146) and record the returned
   * asset id as that question's answer. Rejects (ApiError) on failure — a
   * failed upload is local to one input, not a wizard-wide error, so the
   * caller (the questions step renderer) is left to surface it, rather than
   * this going through the shared `error` event channel.
   */
  async uploadQuestionFile(handle, file) {
    const result = await this._api.uploadQuestionFile(this._ctx.serviceId, handle, file);
    this._ctx.setAnswer(handle, result.assetId);
    return this.getState();
  }

  async selectLocation(rawId) {
    const id = toId(rawId);
    this._ctx.locationId = id;
    this._ctx.selectedLocation = this._ctx.locations.find((l) => l.id === id) ?? null;

    // Re-fetch employees scoped to the chosen location. Staff who can't work
    // this location must drop off the employee step — otherwise the customer can
    // pick one and land on an all-disabled calendar with no error. The backend
    // already supports the location filter.
    if (this._ctx.serviceId != null) {
      let employees;
      try {
        employees = await this._api.employees(this._ctx.serviceId, { locationId: id });
      } catch (err) {
        if (!(err && err.aborted)) this._toError(err);
        return this.getState();
      }
      this._ctx.employees = list(employees, 'employees');
      // A prior pick may not serve this location; reset, then auto-select a lone option.
      this._ctx.employeeId = null;
      this._ctx.selectedEmployee = null;
      if (this._ctx.employees.length === 1) {
        this._ctx.selectedEmployee = this._ctx.employees[0];
        this._ctx.employeeId = this._ctx.employees[0].id;
      }
      this._flow.setContext(this._ctx);
      this._emitter.emit('data:loaded', { kind: 'location', items: { employees: this._ctx.employees } });
    }
    return this.getState();
  }
  selectEmployee(rawId) {
    const id = toId(rawId);
    this._ctx.employeeId = id;
    this._ctx.selectedEmployee = this._ctx.employees.find((e) => e.id === id) ?? null;
    return this.getState();
  }

  setCustomer(fields) {
    this._ctx.setCustomer(fields);
    return this.getState();
  }

  // ---- Slot / range / event selection (acquire lock) ==================

  async selectSlot({ date, time, quantity = 1 } = {}) {
    // Supersedes any event picked earlier in the same datetime step (booking
    // flow's merged calendar) — the two selections are mutually exclusive.
    this._ctx.eventDateId = null;
    this._ctx.date = date;
    this._ctx.time = time;
    // Both counts track the picked quantity: `slotQuantity` drives lock/availability,
    // `quantity` is what the booking body posts and the price total multiplies by.
    this._ctx.slotQuantity = quantity;
    this._ctx.quantity = quantity;
    const body = this._pruned({ date, startTime: time, ...this._selectionParams({ quantity: true, extrasDuration: true }) });
    return this._acquire('slot', body, () => this._emitter.emit('slot:selected', { date, time, quantity }));
  }

  async selectRange({ startDate, endDate, quantity = 1 } = {}) {
    this._ctx.eventDateId = null;
    this._ctx.date = startDate;
    this._ctx.endDate = endDate;
    this._ctx.slotQuantity = quantity;
    this._ctx.quantity = quantity;
    const body = this._pruned({ date: startDate, endDate, ...this._selectionParams({ quantity: true }) });
    return this._acquire('range', body, () => this._emitter.emit('range:selected', { startDate, endDate, quantity }));
  }

  async selectEventDate(rawId, { quantity = 1 } = {}) {
    // The fourth selector, normalised like the other three: an integrator can
    // pass this straight from a URL, where it is a string.
    const id = toId(rawId);
    // Supersedes any slot/range picked earlier in the same datetime step
    // (booking flow's merged calendar) — the two selections are mutually exclusive.
    this._ctx.date = null;
    this._ctx.time = null;
    this._ctx.eventDateId = id;
    this._ctx.slotQuantity = quantity;
    this._ctx.quantity = quantity;
    const body = this._pruned({ eventDateId: id, quantity });
    // Event seat locks are best-effort server-side: the selection stands even
    // when the lock can't be held.
    return this._acquire('event', body, () => this._emitter.emit('event:selected', { eventDateId: id, quantity }), {
      bestEffort: true,
    });
  }

  async _acquire(...args) {
    const run = this._runAcquire(...args);
    // A second call while one is in flight is dropped as busy; keep the first.
    if (this._pendingAcquire) return run;
    this._pendingAcquire = run;
    try {
      return await run;
    } finally {
      this._pendingAcquire = null;
    }
  }

  async _runAcquire(kind, body, onSuccess, { bestEffort = false } = {}) {
    let res;
    try {
      res = await this._lock.acquire(kind, body);
    } catch (err) {
      this._syncLockAfterFailure();
      // Best-effort (events): the selection stands without a held lock.
      if (bestEffort) {
        onSuccess();
        return { acquired: false, bestEffort: true };
      }
      // The backend returns 400 (jsonError default) for a taken slot — surface it
      // as recoverable and stay on the step, not a fatal error.
      if (err && err.status === 400) {
        this._emitter.emit('error', {
          message: err.message || this._i18n.t('error.slotReserved'),
          code: 'slot_reserved',
          recoverable: true,
        });
        return { acquired: false, message: err.message };
      }
      this._toError(err);
      return { acquired: false, error: err.message };
    }
    // A concurrent acquisition was already in flight — drop this one silently.
    if (res.busy) return res;

    if (res.acquired) {
      this._ctx.lock = { token: res.token, expiresAt: res.expiresAt };
      this._machine.transition(STATES.HOLDING_LOCK);
      onSuccess();
    } else {
      // The prior lock (if any) was already released by acquire(); resync so
      // ctx.lock and the machine don't advertise a hold that no longer exists.
      this._syncLockAfterFailure();
      if (bestEffort) {
        onSuccess();
        // Flag it like the catch branch above does — callers (the merged
        // calendar's click handler) key their UI update off `bestEffort`,
        // not just `acquired`, since the selection stands either way.
        return { ...res, bestEffort: true };
      }
      this._emitter.emit('error', {
        message: res.message || this._i18n.t('error.slotReserved'),
        code: 'slot_reserved',
        recoverable: true,
      });
    }
    return res;
  }

  /** Resync ctx.lock + machine to the LockController's real state after a failed acquire. */
  _syncLockAfterFailure() {
    this._ctx.lock = this._lock.held ? { token: this._lock.token, expiresAt: this._lock.expiresAt } : null;
    if (!this._lock.held && this._machine.state === STATES.HOLDING_LOCK) {
      this._machine.transition(STATES.BROWSING);
    }
  }

  /** Central handler for a lost lock (timer expiry or a 410 at submit). */
  _onLockExpired() {
    this._ctx.lock = null;
    const s = this._machine.state;
    if (s === STATES.HOLDING_LOCK || s === STATES.SUBMITTING || s === STATES.PAYING) {
      this._machine.transition(STATES.EXPIRED);
    }
    // Send the booking flow back to re-pick a slot.
    if (this._flow.id === 'booking') {
      const from = this._flow.currentId;
      if (from !== 'datetime' && this._flow.goTo('datetime')) {
        this._emitter.emit('step:change', { from, to: 'datetime', direction: 'back' });
      }
    }
    // Surface after the step change (which clears stale errors), so the banner sticks.
    const message = this._i18n.t('lock.expired');
    this._emitter.emit('error', { message, code: 'lock_expired', recoverable: true });
    this._emitter.emit('announce', { message, politeness: 'assertive' });
  }

  // ---- Availability data (for the calendar / slot UI) =================

  /** The service/employee/location that identify a selection, plus optional quantity/extras. */
  _selectionParams({ quantity = false, extrasDuration = false } = {}) {
    const params = {
      serviceId: this._ctx.serviceId,
      employeeId: this._ctx.employeeId,
      locationId: this._ctx.locationId,
    };
    if (quantity) params.quantity = this._ctx.slotQuantity > 1 ? this._ctx.slotQuantity : null;
    if (extrasDuration) params.extrasDuration = this._ctx.extrasDuration || null;
    return params;
  }

  /**
   * Run an availability request. Returns its data, or null when the request was
   * superseded (a newer selection aborted it) or failed — a failure surfaces via
   * `_toError`. Callers post-process the data (pick, emit, side effects).
   */
  async _load(call) {
    try {
      return await call();
    } catch (err) {
      if (err && err.aborted) return null;
      this._toError(err);
      return null;
    }
  }

  /**
   * Month availability map for the current selection —
   * `{ 'YYYY-MM-DD': { isBookable, hasAvailability, isBlackedOut } }`, or null if
   * superseded. Emits `data:loaded` (kind 'calendar').
   */
  async loadCalendar({ year, month } = {}) {
    const params = this._pruned({ ...this._selectionParams({ quantity: true, extrasDuration: true }), year, month });
    const data = await this._load(() => this._api.calendar(params));
    if (data === null) return null;
    const calendar = data.calendar || {};
    this._emitter.emit('data:loaded', { kind: 'calendar', items: calendar });
    return calendar;
  }

  /**
   * Bookable time slots for a date — `{ slots, waitlistAvailable }`, or null if
   * superseded. Records the date on the context; emits `data:loaded` ('slots').
   */
  async loadSlots({ date } = {}) {
    const params = this._pruned({ date, ...this._selectionParams({ quantity: true, extrasDuration: true }) });
    const data = await this._load(() => this._api.slots(params));
    if (data === null) return null;
    const slots = data.slots || [];
    const waitlistAvailable = !!data.waitlistAvailable;
    this._ctx.date = date;
    this._emitter.emit('data:loaded', { kind: 'slots', items: slots, waitlistAvailable });
    return { slots, waitlistAvailable };
  }

  /** Selectable start dates for a day-service month (`YYYY-MM`), or null if superseded. */
  async loadDates({ month } = {}) {
    const params = this._pruned({ ...this._selectionParams({ quantity: true, extrasDuration: true }), month });
    const data = await this._load(() => this._api.dates(params));
    if (data === null) return null;
    const availableDates = data.availableDates || [];
    this._emitter.emit('data:loaded', { kind: 'dates', items: availableDates });
    return availableDates;
  }

  /** Valid end dates for a flexible-day service given a start date, or null if superseded. */
  async loadEndDates({ startDate } = {}) {
    const params = this._pruned({ ...this._selectionParams({ quantity: true }), startDate });
    const data = await this._load(() => this._api.endDates(params));
    if (data === null) return null;
    const validEndDates = data.validEndDates || [];
    this._emitter.emit('data:loaded', { kind: 'endDates', items: validEndDates });
    return validEndDates;
  }

  /** Remaining capacity for a multi-day range (tightest day wins), or null if superseded. */
  async loadRangeCapacity({ startDate, endDate } = {}) {
    const params = this._pruned({ ...this._selectionParams(), startDate, endDate });
    const data = await this._load(() => this._api.rangeCapacity(params));
    if (data === null) return null;
    return { remainingCapacity: data.remainingCapacity, startDate: data.startDate, endDate: data.endDate };
  }

  /**
   * Event dates, stored on the context. A month-scoped call (the booking flow's
   * merged calendar) must not drop the already-selected event just because it
   * falls outside the newly-loaded month — `selectedEvent`/`unitPrice`/the
   * review step all resolve it by looking it up in this list. Emits `data:loaded`.
   */
  async loadEventDates(query = {}) {
    const data = await this._load(() => this._api.eventDates(this._pruned(query)));
    if (data === null) return null;
    const eventDates = data.eventDates || [];
    const selectedId = this._ctx.eventDateId;
    if (selectedId != null && !eventDates.some((e) => e.id === selectedId)) {
      const previouslySelected = this._ctx.eventDates.find((e) => e.id === selectedId);
      if (previouslySelected) eventDates.push(previouslySelected);
    }
    this._ctx.eventDates = eventDates;
    this._emitter.emit('data:loaded', { kind: 'eventDates', items: eventDates });
    return eventDates;
  }

  // ---- Management mode (?manage=) =====================================

  /** Bootstrap the manage flow: load the reservation for the manage token. */
  async _startManage() {
    this._machine.transition(STATES.LOADING);
    try {
      await this._reloadReservation();
      this._machine.transition(STATES.BROWSING);
      this._announceStep('init');
      return this.getState();
    } catch (err) {
      this._toError(err);
      return this.getState();
    }
  }

  async _reloadReservation() {
    const data = await this._api.manageLoad({ token: this._manageToken });
    if (!data || data.success === false) {
      throw new ApiError((data && (data.message || data.error)) || this._i18n.t('error.generic'), { code: 'not_found' });
    }
    this._ctx.reservation = data;
    this._emitter.emit('manage:loaded', { reservation: data });
  }

  /** Cancel the managed booking. */
  manageCancel({ reason } = {}) {
    return this._manageAction(() => this._api.manageCancel({ token: this._manageToken, reason }), 'manage:cancelled');
  }

  manageReduce(reduceBy = 1) {
    return this._manageAction((res) => this._api.manageReduce({ id: res.id, token: this._manageToken, reduceBy }), 'manage:updated');
  }

  manageIncrease(increaseBy = 1) {
    return this._manageAction((res) => this._api.manageIncrease({ id: res.id, token: this._manageToken, increaseBy }), 'manage:updated');
  }

  /** Reschedule the managed booking to a different date/time. */
  manageReschedule({ date, startTime, endTime } = {}) {
    return this._manageAction(
      (res) => this._api.manageReschedule({ id: res.id, token: this._manageToken, newDate: date, newStartTime: startTime, newEndTime: endTime }),
      'manage:updated',
    );
  }

  /**
   * Month availability for the reschedule picker — scoped to the managed
   * reservation's own service/employee/location server-side (via the manage
   * token, never trusted from this call), and excluding the reservation's own
   * slot so it doesn't read as unavailable against itself. Returns null on a
   * superseded or failed request; unlike loadCalendar(), a failure here does
   * not flip the whole manage view into an error state — reschedule is one
   * optional panel among several, not something the rest of the page depends
   * on being available.
   */
  async manageLoadCalendar({ year, month } = {}) {
    try {
      const data = await this._api.calendar({ year, month, manageToken: this._manageToken });
      return data && data.success !== false ? data.calendar || {} : null;
    } catch {
      return null;
    }
  }

  /** Bookable time slots for a reschedule date, scoped the same way as manageLoadCalendar(). */
  async manageLoadSlots({ date } = {}) {
    try {
      const data = await this._api.slots({ date, manageToken: this._manageToken });
      return data && data.success !== false ? { slots: data.slots || [] } : null;
    } catch {
      return null;
    }
  }

  /** Run a management mutation on the loaded reservation, then reload and emit `event`. */
  async _manageAction(call, event) {
    const res = this._ctx.reservation;
    if (!res) return { ok: false };
    try {
      const result = await call(res);
      if (result && result.success === false) {
        throw new ApiError(result.message || result.error || this._i18n.t('error.generic'), { code: 'manage' });
      }
      await this._reloadReservation().catch((err) => console.warn('Booked: reservation reload failed after update', err));
      this._emitter.emit(event, { reservation: this._ctx.reservation });
      return { ok: true };
    } catch (err) {
      this._emitRecoverableError(err);
      return { ok: false, error: err.message };
    }
  }

  // ---- Navigation =====================================================

  goNext() {
    const stepId = this._flow.currentId;
    const check = canLeaveStep(stepId, this._ctx, { requirePhone: this._config.requirePhone });
    if (!check.ok) {
      this._emitValidationError(check.errors);
      return { ok: false, errors: check.errors };
    }
    const to = this._flow.next();
    if (to === null) return { ok: false, atEnd: true };
    this._emitter.emit('step:change', { from: stepId, to, direction: 'next' });
    this._announceStep();
    return { ok: true, stepId: to };
  }

  goBack() {
    const stepId = this._flow.currentId;
    const to = this._flow.back();
    if (to === null) return { ok: false, atStart: true };
    // Only leaving the slot-selection step itself drops the hold (the customer is
    // going back to re-pick). The lock is legitimately held across info/review, so
    // navigating back *within* those steps must NOT release it.
    if (this._lock.held && SLOT_STEPS.has(stepId)) {
      this._lock.release('back-nav');
      this._ctx.lock = null;
      this._machine.transition(STATES.BROWSING);
    }
    this._emitter.emit('step:change', { from: stepId, to, direction: 'back' });
    this._announceStep();
    return { ok: true, stepId: to };
  }

  /** Emit a recoverable `error` from a caught exception. */
  _emitRecoverableError(err) {
    this._emitter.emit('error', { message: err.message, code: err.code || 'error', recoverable: true });
  }

  /** Emit a validation error with resolved per-field messages + a summary message. */
  _emitValidationError(errors) {
    const messages = {};
    for (const [field, key] of Object.entries(errors)) {
      messages[field] = this._i18n.t(key);
    }
    const first = Object.values(messages)[0];
    this._emitter.emit('error', {
      code: 'validation',
      errors, // field → i18n key (for field targeting)
      messages, // field → resolved text
      message: first || this._i18n.t('error.generic'),
      recoverable: true,
    });
  }

  _announceStep() {
    this._emitter.emit('announce', {
      message: this._i18n.t('announce.stepChanged', {
        position: this._flow.position,
        total: this._flow.total,
        title: this._flow.currentId,
      }),
      politeness: 'polite',
    });
  }

  // ---- Submit =========================================================

  /**
   * Validate, refresh the hold, and create the booking. Renderer-supplied
   * fields (captchaToken, honeypot) merge into the body; the core never reads
   * the DOM. Resolves to a result object; expected domain failures surface as
   * states/events, not exceptions.
   */
  async submit({ fields = {}, addToCart = false } = {}) {
    const check = canLeaveStep('info', this._ctx, { requirePhone: this._config.requirePhone });
    if (!check.ok) {
      this._emitValidationError(check.errors);
      return { ok: false, errors: check.errors };
    }

    // Without its token, the customer's own hold would refuse the booking.
    await this._pendingAcquire?.catch(() => {});
    await this._lock.ensureFresh();
    if (!this._machine.transition(STATES.SUBMITTING)) {
      return { ok: false, code: 'bad_state', state: this._machine.state };
    }

    try {
      const result = await this._api.createBooking(this._buildBookingBody(fields, addToCart));
      if (result && result.success === false) {
        throw new ApiError(result.message || result.error || this._i18n.t('error.booking'), { code: 'booking' });
      }
      if (result && (result.redirectUrl || result.commerce)) {
        this._machine.transition(STATES.PAYING);
        this._emitter.emit('payment:redirect', { url: result.redirectUrl });
        return { ok: true, paying: true, redirectUrl: result.redirectUrl };
      }
      // Direct payment: booking created *pending*, paid in-page before confirming.
      if (result && result.paymentRequired && result.reservation) {
        // Drop the soft lock before PAYING so its expiry can't strand a paid booking.
        this._ctx.lock = null;
        this._lock.destroy();
        this._machine.transition(STATES.PAYING);
        this._ctx.reservation = result.reservation;
        this._pendingPayment = {
          reservationId: result.reservation.id,
          token: result.reservation.token,
          paymentToken: null,
        };
        this._emitter.emit('payment:required', { reservation: result.reservation });
        return { ok: true, paying: true, paymentRequired: true, reservation: result.reservation };
      }
      this._ctx.lock = null;
      this._lock.destroy();
      const reservation = result.reservation;
      // Set the reservation on the context BEFORE the CONFIRMED transition: the
      // renderer shows the success step on `state:change → confirmed`, so the
      // id/status/appointment must already be in context or the screen renders
      // with an empty booking id.
      this._ctx.reservation = reservation ?? null;
      this._machine.transition(STATES.CONFIRMED);
      this._emitter.emit('booking:confirmed', { reservation });
      return { ok: true, confirmed: true, reservation };
    } catch (err) {
      if (err && err.code === 'expired') {
        // The lock is gone server-side: tear down the client hold and emit the
        // same `lock:expired` a timer expiry would — the internal handler runs
        // the recovery (clears lock, → expired, back to re-pick).
        this._lock.destroy();
        this._emitter.emit('lock:expired', {});
        return { ok: false, expired: true };
      }
      this._machine.transition(STATES.ERROR);
      this._emitRecoverableError(err);
      return { ok: false, error: err.message };
    }
  }

  // ---- Direct (Commerce-free) payments ================================

  /**
   * Create the gateway payment for the pending reservation produced by a
   * direct-payment `submit()`. Returns the gateway bootstrap the payment step
   * needs to mount Stripe Elements (`clientSecret`, `publishableKey`) plus the
   * signed `paymentToken` used to poll for confirmation. Returns null when
   * there is no pending direct payment (e.g. free booking, wrong mode).
   *
   * @returns {Promise<null | {clientSecret?: string, publishableKey?: string, paymentToken?: string, [k: string]: any}>}
   */
  async createDirectPayment() {
    if (!this._pendingPayment) return null;
    const res = await this._api.createPayment({
      reservationId: this._pendingPayment.reservationId,
      token: this._pendingPayment.token,
    });
    if (res && res.paymentToken) {
      this._pendingPayment.paymentToken = res.paymentToken;
    }
    return res;
  }

  /**
   * Poll the gateway for the pending payment's status. The server is the source
   * of truth — `payment/confirm` finalizes the reservation (webhook-idempotent),
   * so when it reports `paid` we move the machine to `confirmed` and emit
   * `booking:confirmed` exactly as a free/Commerce booking would.
   *
   * @returns {Promise<{paid: boolean, status?: string, [k: string]: any}>}
   */
  async confirmDirectPayment() {
    if (!this._pendingPayment || !this._pendingPayment.paymentToken) {
      return { paid: false };
    }
    const res = await this._api.confirmPayment(this._pendingPayment.paymentToken);
    if (res && res.paid) {
      this._ctx.lock = null;
      this._lock.destroy();
      // Only announce the booking as confirmed if the machine actually reached
      // CONFIRMED — never emit booking:confirmed from an inconsistent state.
      const confirmed =
        this._machine.state === STATES.CONFIRMED || this._machine.transition(STATES.CONFIRMED);
      if (confirmed) {
        this._emitter.emit('booking:confirmed', { reservation: this._ctx.reservation });
      }
    }
    return res || { paid: false };
  }

  _buildBookingBody(fields, addToCart) {
    const customer = {
      customerName: this._ctx.customer.name,
      customerEmail: this._ctx.customer.email,
      customerPhone: this._ctx.customer.phone,
      notes: this._ctx.customer.notes,
      softLockToken: this._lock.token,
      addToCart: addToCart ? '1' : '0',
      siteHandle: this._config.siteHandle || '',
    };

    // An event booking carries no service, employee, location, date, time, or
    // extras. Context may still hold these from browsing a service first. Keep
    // them out of the body — the backend reads date, time, and location from
    // the EventDate record instead.
    if (this._ctx.eventDateId != null) {
      const body = this._pruned({ eventDateId: this._ctx.eventDateId, quantity: this._ctx.quantity, ...customer });
      return { ...body, ...fields };
    }

    const extras = {};
    for (const [id, qty] of Object.entries(this._ctx.selectedExtras)) {
      if (qty > 0) extras[id] = qty;
    }
    const body = this._pruned({
      serviceId: this._ctx.serviceId,
      employeeId: this._ctx.employeeId,
      locationId: this._ctx.locationId,
      date: this._ctx.date,
      time: this._ctx.time,
      quantity: this._ctx.quantity,
      ...customer,
    });
    if (Object.keys(extras).length > 0) body.extras = extras;
    // Answers to the booked service's custom questions (#146).
    if (Object.keys(this._ctx.answers).length > 0) body.fields = { ...this._ctx.answers };
    if (this._ctx.isDayService && this._ctx.endDate) {
      body.endDate = this._ctx.endDate;
      delete body.time;
    }
    return { ...body, ...fields };
  }

  // ---- Waitlist =======================================================
  async joinWaitlist(payload = {}) {
    try {
      const method = this._flow.id === 'event' ? 'joinEventWaitlist' : 'joinWaitlist';
      const result = await this._api[method](this._pruned(payload));
      this._emitter.emit('waitlist:joined', { result });
      return { ok: true, result };
    } catch (err) {
      this._emitRecoverableError(err);
      return { ok: false, error: err.message };
    }
  }

  // ---- Lock passthrough ===============================================
  async releaseLock() {
    await this._lock.release('manual');
    this._ctx.lock = null;
    if (this._machine.state === STATES.HOLDING_LOCK) this._machine.transition(STATES.BROWSING);
  }

  // ---- Teardown / reset ===============================================
  reset() {
    this._lock.release('reset').catch(() => {});
    this._ctx = new Context({ quantity: this._config.defaultQuantity, locale: this._options.locale ?? null });
    this._flow.setContext(this._ctx);
    this._flow.reset();
    this._machine.hardReset();
    return this.getState();
  }

  destroy() {
    if (this._onUnload && typeof window !== 'undefined') {
      window.removeEventListener('beforeunload', this._onUnload);
      this._onUnload = null;
    }
    this._lock.release('destroy').catch(() => {});
    this._api.abortAll();
    this._emitter.clear();
  }

  // ---- helpers ========================================================
  _toError(err) {
    // AbortedError means a superseded request — ignore rather than surfacing.
    if (err && err.aborted) return;
    this._machine.transition(STATES.ERROR);
    const message = err instanceof ApiError ? err.message : this._i18n.t('error.generic');
    this._emitter.emit('error', {
      message,
      code: (err && err.code) || 'error',
      recoverable: true,
    });
  }

  /** Drop null/undefined keys so the encoder and backend see only real values. */
  _pruned(obj) {
    const out = {};
    for (const [k, v] of Object.entries(obj)) {
      if (v !== null && v !== undefined) out[k] = v;
    }
    return out;
  }
}

/** Public factory — the documented entry point. */
export function create(options) {
  return new Wizard(options);
}
