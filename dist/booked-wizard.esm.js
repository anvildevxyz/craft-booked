// src/web/js/core/emitter.js
var Emitter = class {
  constructor() {
    this._handlers = /* @__PURE__ */ new Map();
  }
  /**
   * Subscribe to `event`. Returns an unsubscribe function.
   * @returns {() => void}
   */
  on(event, handler) {
    if (typeof handler !== "function") {
      throw new TypeError("emitter.on: handler must be a function");
    }
    let set = this._handlers.get(event);
    if (!set) {
      set = /* @__PURE__ */ new Set();
      this._handlers.set(event, set);
    }
    set.add(handler);
    return () => this.off(event, handler);
  }
  /** Subscribe for a single emission. Returns an unsubscribe function. */
  once(event, handler) {
    const off = this.on(event, (payload) => {
      off();
      handler(payload);
    });
    return off;
  }
  /** Remove a specific handler, or all handlers for `event` when omitted. */
  off(event, handler) {
    const set = this._handlers.get(event);
    if (!set) return;
    if (handler) {
      set.delete(handler);
      if (set.size === 0) this._handlers.delete(event);
    } else {
      this._handlers.delete(event);
    }
  }
  /**
   * Emit `event` with `payload`. A handler that throws is isolated: its error
   * is re-emitted on the `error` channel (unless it was itself an `error`
   * emission, to avoid loops) and the remaining handlers still run.
   */
  emit(event, payload) {
    const set = this._handlers.get(event);
    if (!set || set.size === 0) return;
    for (const handler of [...set]) {
      try {
        handler(payload);
      } catch (err) {
        console.error("Booked wizard: event handler threw for", event, err);
        if (event !== "error") {
          this.emit("error", {
            message: err && err.message ? err.message : String(err),
            code: "handler_exception",
            recoverable: true
          });
        }
      }
    }
  }
  /** Drop every subscription (used by wizard.destroy()). */
  clear() {
    this._handlers.clear();
  }
};

// src/web/js/core/machine.js
var STATES = Object.freeze({
  IDLE: "idle",
  LOADING: "loading",
  BROWSING: "browsing",
  HOLDING_LOCK: "holdingLock",
  SUBMITTING: "submitting",
  PAYING: "paying",
  CONFIRMED: "confirmed",
  EXPIRED: "expired",
  ERROR: "error"
});
var TRANSITIONS = Object.freeze({
  [STATES.IDLE]: [STATES.LOADING],
  [STATES.LOADING]: [STATES.BROWSING, STATES.ERROR],
  // SUBMITTING is reachable directly for lock-less flows (events), whose
  // server-side seat lock is best-effort and may not be held.
  [STATES.BROWSING]: [STATES.BROWSING, STATES.HOLDING_LOCK, STATES.SUBMITTING, STATES.ERROR],
  // HOLDING_LOCK → HOLDING_LOCK: re-picking a slot while already holding one.
  [STATES.HOLDING_LOCK]: [STATES.HOLDING_LOCK, STATES.BROWSING, STATES.SUBMITTING, STATES.EXPIRED, STATES.ERROR],
  [STATES.SUBMITTING]: [STATES.CONFIRMED, STATES.PAYING, STATES.EXPIRED, STATES.ERROR],
  [STATES.PAYING]: [STATES.CONFIRMED, STATES.EXPIRED, STATES.ERROR],
  [STATES.CONFIRMED]: [STATES.IDLE],
  // via reset()
  // EXPIRED → HOLDING_LOCK: re-acquiring a fresh lock after an expiry recovers.
  [STATES.EXPIRED]: [STATES.HOLDING_LOCK, STATES.BROWSING, STATES.IDLE],
  [STATES.ERROR]: [STATES.BROWSING, STATES.HOLDING_LOCK, STATES.IDLE]
  // recover / retry / reset
});
var Machine = class {
  /**
   * @param {(change: {from: string, to: string, meta: any}) => void} [onChange]
   *        called after every successful transition (the wizard forwards this
   *        to the emitter as `state:change`).
   */
  constructor(onChange) {
    this._state = STATES.IDLE;
    this._onChange = typeof onChange === "function" ? onChange : () => {
    };
  }
  get state() {
    return this._state;
  }
  /** Is `to` a legal transition from the current state? */
  can(to) {
    const allowed = TRANSITIONS[this._state];
    return Array.isArray(allowed) && allowed.includes(to);
  }
  /**
   * Attempt a transition. Returns true on success. On an illegal transition it
   * returns false and leaves the state unchanged — callers guard on the return
   * value rather than relying on exceptions for expected races (e.g. an
   * expiry arriving just after the user already navigated away).
   */
  transition(to, meta) {
    if (!this.can(to)) return false;
    const from = this._state;
    this._state = to;
    this._onChange({ from, to, meta });
    return true;
  }
  /** Force the machine back to IDLE (destroy/reset paths only). */
  hardReset() {
    const from = this._state;
    this._state = STATES.IDLE;
    if (from !== STATES.IDLE) this._onChange({ from, to: STATES.IDLE, meta: { reason: "reset" } });
  }
};

// src/web/js/core/flow.js
var Flow = class {
  /**
   * @param {FlowDefinition} definition
   * @param {any} context  the wizard context object (read on every query)
   */
  constructor(definition, context) {
    if (!definition || !Array.isArray(definition.steps) || definition.steps.length === 0) {
      throw new TypeError("Flow: definition.steps must be a non-empty array");
    }
    this.id = definition.id;
    this._steps = definition.steps.map((s) => ({
      id: s.id,
      visible: typeof s.visible === "function" ? s.visible : () => true
    }));
    this._ctx = context;
    this._index = this._firstVisibleIndex();
    if (this._index === -1) {
      throw new Error(`Flow "${this.id}": no step is visible for the initial context`);
    }
  }
  /** Rebind the context (e.g. after reset). Does not move the cursor. */
  setContext(context) {
    this._ctx = context;
  }
  _isVisible(step) {
    return step.visible(this._ctx);
  }
  _firstVisibleIndex() {
    return this._steps.findIndex((s) => this._isVisible(s));
  }
  /** The current step's id, or null if somehow none is visible. */
  get currentId() {
    const step = this._steps[this._index];
    return step ? step.id : null;
  }
  /** Ordered ids of every currently-visible step (for a progress indicator). */
  get visibleIds() {
    return this._steps.filter((s) => this._isVisible(s)).map((s) => s.id);
  }
  /** 1-based position of the current step among visible steps, for display. */
  get position() {
    return this.visibleIds.indexOf(this.currentId) + 1;
  }
  /** Total count of currently-visible steps. */
  get total() {
    return this.visibleIds.length;
  }
  /** Peek the next visible step id without moving, or null at the end. */
  peekNext() {
    for (let i = this._index + 1; i < this._steps.length; i++) {
      if (this._isVisible(this._steps[i])) return this._steps[i].id;
    }
    return null;
  }
  /** Peek the previous visible step id without moving, or null at the start. */
  peekPrev() {
    for (let i = this._index - 1; i >= 0; i--) {
      if (this._isVisible(this._steps[i])) return this._steps[i].id;
    }
    return null;
  }
  get canGoNext() {
    return this.peekNext() !== null;
  }
  get canGoBack() {
    return this.peekPrev() !== null;
  }
  /**
   * Advance to the next visible step. Returns the new step id, or null if
   * already at the last visible step (caller decides what "past the end"
   * means — for the booking flow that's the `confirmed` lifecycle state).
   */
  next() {
    for (let i = this._index + 1; i < this._steps.length; i++) {
      if (this._isVisible(this._steps[i])) {
        this._index = i;
        return this._steps[i].id;
      }
    }
    return null;
  }
  /** Step back to the previous visible step. Returns the id, or null at the start. */
  back() {
    for (let i = this._index - 1; i >= 0; i--) {
      if (this._isVisible(this._steps[i])) {
        this._index = i;
        return this._steps[i].id;
      }
    }
    return null;
  }
  /**
   * Jump the cursor directly to `id` (deep-linking). The target must exist and
   * be visible for the current context; otherwise returns false and the cursor
   * does not move.
   */
  goTo(id) {
    const i = this._steps.findIndex((s) => s.id === id);
    if (i === -1 || !this._isVisible(this._steps[i])) return false;
    this._index = i;
    return true;
  }
  /**
   * Deepest visible step at or before `id` — used when a deep link targets a
   * step whose prerequisites don't fully resolve, so we land as far in as the
   * context legitimately allows rather than on a hidden step.
   */
  deepestVisibleUpTo(id) {
    const target = this._steps.findIndex((s) => s.id === id);
    if (target === -1) return this.currentId;
    let last = null;
    for (let i = 0; i <= target; i++) {
      if (this._isVisible(this._steps[i])) last = this._steps[i].id;
    }
    return last;
  }
  /** Reset the cursor to the first visible step. */
  reset() {
    this._index = this._firstVisibleIndex();
  }
};

// src/web/js/core/context.js
var Context = class {
  constructor(initial = {}) {
    this.serviceId = initial.serviceId ?? null;
    this.selectedService = initial.selectedService ?? null;
    this.locationId = initial.locationId ?? null;
    this.selectedLocation = initial.selectedLocation ?? null;
    this.employeeId = initial.employeeId ?? null;
    this.selectedEmployee = initial.selectedEmployee ?? null;
    this.servicePreselected = initial.servicePreselected ?? false;
    this.locationPreselected = initial.locationPreselected ?? false;
    this.services = initial.services ?? [];
    this.extras = initial.extras ?? [];
    this.locations = initial.locations ?? [];
    this.employees = initial.employees ?? [];
    this.eventDates = initial.eventDates ?? [];
    this.questions = initial.questions ?? [];
    this.answers = initial.answers ?? {};
    this.eventDateId = initial.eventDateId ?? null;
    this.locale = initial.locale ?? null;
    this.selectedExtras = initial.selectedExtras ?? {};
    this.date = initial.date ?? null;
    this.time = initial.time ?? null;
    this.endDate = initial.endDate ?? null;
    this.quantity = initial.quantity ?? 1;
    this.slotQuantity = initial.slotQuantity ?? 1;
    this.serviceHasSchedule = initial.serviceHasSchedule ?? false;
    this.isDayService = initial.isDayService ?? false;
    this.isFlexibleDayService = initial.isFlexibleDayService ?? false;
    this.customer = { name: "", email: "", phone: "", notes: "", ...initial.customer ?? {} };
    this.commerce = {
      enabled: false,
      currency: null,
      currencySymbol: null,
      cartUrl: null,
      checkoutUrl: null,
      ...initial.commerce ?? {}
    };
    this.lock = initial.lock ?? null;
    this.reservation = initial.reservation ?? null;
  }
  // ---- Computed: extras ================================================
  /**
   * Σ extra.price × quantity over selected add-ons. Zero once an event date is
   * the active selection — extras are a service concept, and a leftover
   * selection from a service browsed before switching to an event must not
   * inflate the event's price (or get submitted; see Wizard#_buildBookingBody).
   */
  get extrasTotal() {
    if (this.eventDateId != null) return 0;
    let total = 0;
    for (const [extraId, quantity] of Object.entries(this.selectedExtras)) {
      const extra = this.extras.find((e) => e.id === parseInt(extraId, 10));
      if (extra && quantity > 0) total += extra.price * quantity;
    }
    return total;
  }
  /** Σ (extra.duration||0) × quantity — added to slot duration on availability calls. */
  get extrasDuration() {
    let total = 0;
    for (const [extraId, quantity] of Object.entries(this.selectedExtras)) {
      const extra = this.extras.find((e) => e.id === parseInt(extraId, 10));
      if (extra && quantity > 0) total += (extra.duration || 0) * quantity;
    }
    return total;
  }
  // ---- Computed: duration / price =====================================
  /** Inclusive day count for a multi-day range; 0 until both ends are set. */
  get durationDays() {
    if (!this.date || !this.endDate) return 0;
    const start = new Date(this.date);
    const end = new Date(this.endDate);
    return Math.round((end - start) / (1e3 * 60 * 60 * 24)) + 1;
  }
  /** The chosen event date (event flow), resolved from the loaded list, or null. */
  get selectedEvent() {
    if (this.eventDateId == null) return null;
    return this.eventDates.find((e) => e.id === this.eventDateId) ?? null;
  }
  /** Per-service price, applying per-unit day pricing when applicable. */
  get servicePrice() {
    const basePrice = Number(this.selectedService?.price) || 0;
    if (this.isDayService && this.selectedService?.pricingMode === "per_unit" && this.durationDays > 0) {
      return basePrice * this.durationDays;
    }
    return basePrice;
  }
  /**
   * Per-unit price of the current selection: the event date's price in the event
   * flow, otherwise the service price. The event's own price is never zero-rated
   * away like `selectedService` (null for events) would.
   */
  get unitPrice() {
    if (this.selectedEvent) return Number(this.selectedEvent.price) || 0;
    return this.servicePrice;
  }
  /** Display total: unitPrice × quantity + extras. Server remains authoritative. */
  get totalPrice() {
    return this.unitPrice * this.quantity + this.extrasTotal;
  }
  /** Whether the payment branch applies (Commerce enabled and a non-zero total). */
  get requiresPayment() {
    return this.commerce.enabled && this.totalPrice > 0;
  }
  // ---- Mutators (thin; the wizard drives these) =======================
  setService(service) {
    this.selectedService = service ?? null;
    this.serviceId = service?.id ?? null;
    this.selectedExtras = {};
    this.employeeId = null;
    this.selectedEmployee = null;
    this.locationId = null;
    this.selectedLocation = null;
    this.eventDateId = null;
    this.date = null;
    this.time = null;
    this.endDate = null;
    this.isDayService = ["days", "flexible_days"].includes(service?.durationType);
    this.isFlexibleDayService = service?.durationType === "flexible_days";
    this.questions = [];
    this.answers = {};
  }
  setExtraQuantity(extraId, quantity) {
    const id = parseInt(extraId, 10);
    if (quantity > 0) this.selectedExtras[id] = quantity;
    else delete this.selectedExtras[id];
  }
  setAnswer(handle, value) {
    if (value === void 0 || value === null || value === "") delete this.answers[handle];
    else this.answers[handle] = value;
  }
  setCustomer(fields) {
    this.customer = { ...this.customer, ...fields };
  }
  /** Immutable-ish snapshot for `getState()`/events (no methods/getters). */
  snapshot() {
    return {
      serviceId: this.serviceId,
      selectedService: this.selectedService,
      locationId: this.locationId,
      selectedLocation: this.selectedLocation,
      employeeId: this.employeeId,
      selectedEmployee: this.selectedEmployee,
      servicePreselected: this.servicePreselected,
      locationPreselected: this.locationPreselected,
      // Data lists the renderer needs to populate step content.
      services: this.services,
      extras: this.extras,
      locations: this.locations,
      employees: this.employees,
      eventDates: this.eventDates,
      questions: this.questions,
      answers: { ...this.answers },
      eventDateId: this.eventDateId,
      selectedEvent: this.selectedEvent,
      locale: this.locale,
      selectedExtras: { ...this.selectedExtras },
      date: this.date,
      time: this.time,
      endDate: this.endDate,
      quantity: this.quantity,
      slotQuantity: this.slotQuantity,
      isDayService: this.isDayService,
      isFlexibleDayService: this.isFlexibleDayService,
      customer: { ...this.customer },
      commerce: { ...this.commerce },
      lock: this.lock ? { ...this.lock } : null,
      reservation: this.reservation ? { ...this.reservation } : null,
      // computed, included for renderer convenience
      extrasTotal: this.extrasTotal,
      extrasDuration: this.extrasDuration,
      durationDays: this.durationDays,
      totalPrice: this.totalPrice,
      requiresPayment: this.requiresPayment
    };
  }
};

// src/web/js/core/api.js
var ApiError = class extends Error {
  constructor(message, { status = 0, code = "error", body = null } = {}) {
    super(message);
    this.name = "ApiError";
    this.status = status;
    this.code = code;
    this.body = body;
  }
};
var AbortedError = class extends Error {
  constructor(channel) {
    super(`request aborted (channel: ${channel ?? "none"})`);
    this.name = "AbortedError";
    this.aborted = true;
    this.channel = channel ?? null;
  }
};
var DEFAULT_BASE = "/booked/api/v1";
var BookedApi = class {
  /**
   * @param {Object} opts
   * @param {string} [opts.baseUrl]
   * @param {{name: string, value: string}} [opts.csrf]
   * @param {string} [opts.site]                 site handle for GET language context
   * @param {typeof fetch} [opts.fetch]          injectable for tests
   */
  constructor({ baseUrl = DEFAULT_BASE, csrf = null, site = null, fetch: fetchImpl } = {}) {
    this._base = baseUrl.replace(/\/$/, "");
    this._csrf = csrf;
    this._site = site;
    this._fetch = fetchImpl || (typeof fetch === "function" ? fetch.bind(globalThis) : null);
    if (!this._fetch) {
      throw new Error("BookedApi: no fetch implementation available; pass opts.fetch");
    }
    this._channels = /* @__PURE__ */ new Map();
  }
  /** Update the site handle (e.g. after locale change). */
  setSite(site) {
    this._site = site;
  }
  _url(path, query) {
    const url = new URL(this._base + "/" + String(path).replace(/^\//, ""), "http://_relative_");
    if (this._site) url.searchParams.set("site", this._site);
    if (query) {
      for (const [k, v] of Object.entries(query)) {
        if (v !== void 0 && v !== null) url.searchParams.set(k, String(v));
      }
    }
    return url.pathname + (url.search || "");
  }
  _encodeBody(body) {
    const form = new URLSearchParams();
    if (this._csrf && this._csrf.name) form.append(this._csrf.name, this._csrf.value ?? "");
    const encodeScalar = (value) => typeof value === "boolean" ? value ? "1" : "0" : String(value);
    const append = (key, value) => {
      if (value === void 0 || value === null) return;
      if (Array.isArray(value)) {
        for (const item of value) append(`${key}[]`, item);
        return;
      }
      if (typeof value === "object") {
        for (const [subKey, subVal] of Object.entries(value)) append(`${key}[${subKey}]`, subVal);
        return;
      }
      form.append(key, encodeScalar(value));
    };
    if (body) {
      for (const [k, v] of Object.entries(body)) append(k, v);
    }
    return form;
  }
  /**
   * A multipart body for a file upload (question `assets` answers, #146) —
   * form-encoding can't carry binary data, so this is the one request shape
   * that doesn't go through `_encodeBody()`. The browser sets its own
   * `Content-Type` boundary for a `FormData` body, same as it does for the
   * `URLSearchParams` body of every other POST here.
   */
  _buildFormData(fields) {
    const form = new FormData();
    if (this._csrf && this._csrf.name) form.append(this._csrf.name, this._csrf.value ?? "");
    for (const [key, value] of Object.entries(fields)) {
      if (value !== void 0 && value !== null) form.append(key, value);
    }
    return form;
  }
  /**
   * Core request. On a non-2xx response throws ApiError; on supersession
   * throws AbortedError. Callers that pass a `channel` should treat
   * AbortedError as "ignore, newer request in flight".
   *
   * @param {'GET'|'POST'} method
   * @param {string} path
   * @param {Object} [opts]
   * @param {Object} [opts.query]      GET query params
   * @param {Object} [opts.body]       POST fields (form-encoded)
   * @param {FormData} [opts.formData] POST body as multipart instead of form-encoded
   * @param {string} [opts.channel]    stale-guard channel
   */
  async request(method, path, { query, body, formData, channel } = {}) {
    if (channel) {
      const prev = this._channels.get(channel);
      if (prev) prev.abort();
    }
    const controller = new AbortController();
    if (channel) this._channels.set(channel, controller);
    const init = { method, signal: controller.signal, headers: {} };
    if (method === "POST") {
      init.body = formData ?? this._encodeBody(body);
      init.headers["Accept"] = "application/json";
      init.headers["X-Requested-With"] = "XMLHttpRequest";
    } else {
      init.headers["Accept"] = "application/json";
      init.headers["X-Requested-With"] = "XMLHttpRequest";
    }
    let res;
    try {
      res = await this._fetch(this._url(path, query), init);
    } catch (err) {
      if (err && (err.name === "AbortError" || err.aborted)) throw new AbortedError(channel);
      throw new ApiError(err && err.message ? err.message : "network error", { code: "network" });
    } finally {
      if (channel && this._channels.get(channel) === controller) this._channels.delete(channel);
    }
    const text = await res.text();
    let data = null;
    if (text) {
      try {
        data = JSON.parse(text);
      } catch {
        data = null;
      }
    }
    if (!res.ok) {
      const message = data && (data.error || data.message) || `request failed (${res.status})`;
      const code = res.status === 410 ? "expired" : res.status === 429 ? "rate_limited" : "http_error";
      throw new ApiError(message, { status: res.status, code, body: data });
    }
    return data;
  }
  get(path, opts) {
    return this.request("GET", path, opts);
  }
  post(path, opts) {
    return this.request("POST", path, opts);
  }
  /** Abort every in-flight channel request (wizard.destroy()). */
  abortAll() {
    for (const c of this._channels.values()) c.abort();
    this._channels.clear();
  }
  /**
   * Release a lock during page unload via navigator.sendBeacon — the only
   * transport that reliably completes on `beforeunload`. No-op outside a
   * browser or without a token. Returns whether the beacon was queued.
   */
  beaconRelease(token) {
    if (typeof navigator === "undefined" || typeof navigator.sendBeacon !== "function" || !token) {
      return false;
    }
    return navigator.sendBeacon(this._url("locks/release"), this._encodeBody({ token }));
  }
  // ---- Named endpoints (the v1 contract) ==============================
  // Booking data
  services() {
    return this.get("services", { channel: "services" });
  }
  serviceExtras(serviceId) {
    return this.get("services/extras", { query: { serviceId }, channel: "extras" });
  }
  serviceQuestions(serviceId) {
    return this.get("services/questions", { query: { serviceId }, channel: "questions" });
  }
  /**
   * Pre-upload a file for an `assets` question (#146): the booking submission
   * itself stays form-encoded, so the file goes here first and the returned
   * asset id becomes that question's answer.
   */
  uploadQuestionFile(serviceId, handle, file) {
    return this.post("services/questions/upload", { formData: this._buildFormData({ serviceId, handle, file }) });
  }
  employees(serviceId, query) {
    return this.get("services/employees", { query: { serviceId, ...query || {} }, channel: "employees" });
  }
  commerceSettings() {
    return this.get("commerce-settings");
  }
  // Availability
  slots(body) {
    return this.post("availability/slots", { body, channel: "slots" });
  }
  dates(query) {
    return this.get("availability/dates", { query, channel: "dates" });
  }
  endDates(query) {
    return this.get("availability/end-dates", { query, channel: "end-dates" });
  }
  rangeCapacity(query) {
    return this.get("availability/range-capacity", { query, channel: "range-capacity" });
  }
  calendar(body) {
    return this.post("availability/calendar", { body, channel: "calendar" });
  }
  eventDates(query) {
    return this.get("events/dates", { query, channel: "event-dates" });
  }
  // Locks
  createSlotLock(body) {
    return this.post("locks/slot", { body });
  }
  createRangeLock(body) {
    return this.post("locks/range", { body });
  }
  createEventLock(body) {
    return this.post("locks/event", { body });
  }
  extendLock(body) {
    return this.post("locks/extend", { body });
  }
  releaseLock(body) {
    return this.post("locks/release", { body });
  }
  // Booking
  createBooking(body) {
    return this.post("bookings", { body });
  }
  // Direct payments. createPayment authorizes with the reservation's
  // confirmation token; confirmPayment is a UX poll (the webhook is the source
  // of truth). See PRD §7.3.
  createPayment(body) {
    return this.post("payment/create", { body });
  }
  confirmPayment(paymentToken) {
    return this.post("payment/confirm", { body: { paymentToken } });
  }
  // Waitlist
  joinWaitlist(body) {
    return this.post("waitlist", { body });
  }
  joinEventWaitlist(body) {
    return this.post("waitlist/event", { body });
  }
  waitlistConvert(query) {
    return this.get("waitlist/convert", { query });
  }
  // Account
  me() {
    return this.get("me");
  }
  // Management (?manage= token flow). The confirmation token is sent as
  // `manageToken`, never `token`: Craft reserves the `token` query param for
  // tokenized route access, so a value there is rejected with a 400 before the
  // controller runs. The load passes it in the query; cancel passes it in the
  // body (with action=cancel) — neither touches the reserved param.
  manageLoad({ token } = {}) {
    return this.get("manage", { query: { manageToken: token } });
  }
  manageCancel({ token, reason } = {}) {
    return this.post("manage/cancel", { body: { manageToken: token, reason } });
  }
  manageReduce(body) {
    return this.post("manage/reduce", { body });
  }
  manageIncrease(body) {
    return this.post("manage/increase", { body });
  }
  manageReschedule(body) {
    return this.post("manage/reschedule", { body });
  }
};

// src/web/js/core/lock.js
function resolveExpiry(result, now) {
  if (!result) return null;
  if (typeof result.expiresAt === "number") return result.expiresAt;
  if (typeof result.expiresAt === "string") {
    const t = Date.parse(result.expiresAt);
    if (!Number.isNaN(t)) return t;
  }
  if (typeof result.expiresIn === "number") return now() + result.expiresIn * 1e3;
  return null;
}
var KIND_METHOD = {
  slot: "createSlotLock",
  range: "createRangeLock",
  event: "createEventLock"
};
var LockController = class {
  /**
   * @param {Object} opts
   * @param {Object} opts.api                     v1 client (createSlotLock/…, extendLock, releaseLock)
   * @param {(event: string, payload: any) => void} opts.emit
   * @param {number} [opts.warningThresholdMs]    fire lock:expiring this long before expiry (default 60s)
   * @param {() => number} [opts.now]             clock (default Date.now)
   * @param {typeof setTimeout} [opts.setTimer]
   * @param {typeof clearTimeout} [opts.clearTimer]
   */
  constructor({ api, emit, warningThresholdMs = 6e4, now, setTimer, clearTimer } = {}) {
    if (!api) throw new Error("LockController: api is required");
    this._api = api;
    this._emit = typeof emit === "function" ? emit : () => {
    };
    this._warn = warningThresholdMs;
    this._now = now || (() => Date.now());
    this._setTimer = setTimer || ((fn, ms) => setTimeout(fn, ms));
    this._clearTimer = clearTimer || ((h) => clearTimeout(h));
    this._token = null;
    this._expiresAt = null;
    this._extended = false;
    this._warnHandle = null;
    this._expiryHandle = null;
    this._warned = false;
  }
  get token() {
    return this._token;
  }
  get held() {
    return this._token !== null;
  }
  get expiresAt() {
    return this._expiresAt;
  }
  get remainingMs() {
    if (this._expiresAt === null) return 0;
    return Math.max(0, this._expiresAt - this._now());
  }
  /**
   * Acquire a lock of `kind` ('slot'|'range'|'event') with the given request body.
   * Returns `{ acquired, token, expiresAt, message }`. A failed acquisition
   * (slot already taken) resolves with `acquired:false` rather than throwing —
   * the wizard decides whether to block or surface it. Genuine transport errors
   * still reject (ApiError) so they can become an `error` state.
   */
  async acquire(kind, body) {
    const method = KIND_METHOD[kind];
    if (!method) throw new Error(`LockController.acquire: unknown kind "${kind}"`);
    if (this._acquiring) return { acquired: false, busy: true };
    this._acquiring = true;
    try {
      if (this.held) await this.release("superseded");
      const result = await this._api[method](body);
      const token = result && result.token;
      if (!token) {
        return { acquired: false, token: null, expiresAt: null, message: result && (result.message || result.error) };
      }
      this._token = token;
      this._expiresAt = resolveExpiry(result, this._now);
      this._extended = false;
      this._warned = false;
      this._startTimers();
      this._emit("lock:acquired", { token: this._token, expiresAt: this._expiresAt });
      return { acquired: true, token: this._token, expiresAt: this._expiresAt };
    } finally {
      this._acquiring = false;
    }
  }
  _clearTimers() {
    if (this._warnHandle !== null) {
      this._clearTimer(this._warnHandle);
      this._warnHandle = null;
    }
    if (this._expiryHandle !== null) {
      this._clearTimer(this._expiryHandle);
      this._expiryHandle = null;
    }
  }
  _startTimers() {
    this._clearTimers();
    if (this._expiresAt === null) return;
    const remaining = this._expiresAt - this._now();
    const warnIn = remaining - this._warn;
    if (warnIn <= 0) {
      if (!this._warned) {
        this._warned = true;
        this._emit("lock:expiring", { remainingMs: Math.max(0, remaining) });
      }
    } else {
      this._warnHandle = this._setTimer(() => {
        this._warnHandle = null;
        this._warned = true;
        this._emit("lock:expiring", { remainingMs: this.remainingMs });
      }, warnIn);
    }
    this._expiryHandle = this._setTimer(() => {
      this._expiryHandle = null;
      this._onExpire();
    }, Math.max(0, remaining));
  }
  _onExpire() {
    this._clearTimers();
    this._token = null;
    this._expiresAt = null;
    this._emit("lock:expired", {});
  }
  /**
   * Called when the user commits (submit/pay). If the hold is inside the
   * warning window and hasn't been extended yet, perform exactly one silent
   * server-side extension. Idempotent and safe to call when no lock is held.
   */
  async ensureFresh() {
    if (!this.held || this._extended) return;
    if (this.remainingMs > this._warn) return;
    this._clearTimers();
    let result;
    try {
      result = await this._api.extendLock({ token: this._token });
    } catch {
      this._startTimers();
      return;
    }
    if (!result || result.success === false) {
      this._startTimers();
      return;
    }
    this._extended = true;
    const next = resolveExpiry(result, this._now);
    if (next !== null) this._expiresAt = next;
    this._warned = false;
    this._startTimers();
    this._emit("lock:extended", { expiresAt: this._expiresAt });
  }
  /**
   * Release the current lock server-side and stop the timer. Best-effort:
   * a transport failure is swallowed (the lock expires naturally) but the
   * local state is always cleared and `lock:released` emitted.
   */
  async release(reason = "released") {
    const token = this._token;
    this._clearTimers();
    this._token = null;
    this._expiresAt = null;
    this._extended = false;
    this._warned = false;
    if (!token) return;
    try {
      await this._api.releaseLock({ token });
    } catch {
    }
    this._emit("lock:released", { reason });
  }
  /** Payload for a synchronous page-unload release (navigator.sendBeacon). */
  beaconPayload() {
    return this._token ? { token: this._token } : null;
  }
  /** Tear down timers without any network call (wizard.destroy path uses release()). */
  destroy() {
    this._clearTimers();
    this._token = null;
    this._expiresAt = null;
  }
};

// src/web/js/core/i18n.js
var DEFAULTS = Object.freeze({
  "announce.stepChanged": "Step {position} of {total}: {title}",
  "lock.expiring": "Your reservation is held for {minutes} more minute(s).",
  "lock.expired": "Your reserved time has expired. Please choose a time again.",
  "calendar.prevMonth": "Previous month",
  "calendar.nextMonth": "Next month",
  "slot.seatsAvailable": "{count} available",
  "slot.eventLabel": "Event",
  "slot.eventsHeading": "Events",
  "slot.timesHeading": "Available Times",
  "slot.timesHeadingForService": "Available Times \u2014 {service}",
  "error.generic": "Something went wrong. Please try again.",
  "error.booking": "Your booking could not be completed.",
  "error.slotReserved": "That time was just taken. Please choose another.",
  "validation.serviceRequired": "Please choose a service.",
  "validation.slotRequired": "Please choose a date and time.",
  "validation.eventRequired": "Please choose an event date.",
  "validation.nameRequired": "Please enter your name.",
  "validation.emailRequired": "Please enter your email address.",
  "validation.emailInvalid": "Please enter a valid email address.",
  "validation.phoneRequired": "Please enter your phone number.",
  "validation.quantityInvalid": "Please enter a valid quantity.",
  "validation.quantityTooLow": "Quantity is too low.",
  "validation.quantityTooHigh": "Not enough capacity for that quantity.",
  "validation.fieldRequired": "This field is required."
});
function interpolate(template, params) {
  if (!params) return template;
  return template.replace(
    /\{(\w+)\}/g,
    (match, token) => Object.prototype.hasOwnProperty.call(params, token) ? String(params[token]) : match
  );
}
var I18n = class {
  /**
   * @param {Object<string,string>} [table]  overrides merged over DEFAULTS
   * @param {{locale?: string}} [opts]
   */
  constructor(table = {}, { locale = null } = {}) {
    this._table = { ...DEFAULTS, ...table || {} };
    this._locale = locale;
  }
  get locale() {
    return this._locale;
  }
  /** Whether a key is known (in overrides or defaults). */
  has(key) {
    return Object.prototype.hasOwnProperty.call(this._table, key);
  }
  /**
   * Resolve `key` with `{token}` interpolation. Unknown keys fall through to
   * the DEFAULTS, then to the key itself (so nothing renders as blank).
   */
  t(key, params) {
    const template = this._table[key] ?? DEFAULTS[key] ?? key;
    return interpolate(template, params);
  }
  /** Merge additional strings (e.g. late-arriving config). */
  extend(table) {
    Object.assign(this._table, table || {});
  }
};

// src/web/js/core/validation.js
var EMAIL_RE = /^[a-zA-Z0-9.!#$%&'*+/=?^_`{|}~-]+@[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)+$/;
function isValidEmail(email) {
  if (!email || typeof email !== "string") return false;
  return EMAIL_RE.test(email.trim());
}
function isPresent(value) {
  return typeof value === "string" ? value.trim().length > 0 : value != null;
}
function validateCustomer(customer = {}, opts = {}) {
  const errors = {};
  if (!isPresent(customer.name)) errors.name = "validation.nameRequired";
  if (!isPresent(customer.email)) errors.email = "validation.emailRequired";
  else if (!isValidEmail(customer.email)) errors.email = "validation.emailInvalid";
  if (opts.requirePhone && !isPresent(customer.phone)) errors.phone = "validation.phoneRequired";
  return errors;
}
function canLeaveStep(stepId, ctx, opts = {}) {
  switch (stepId) {
    case "service":
      return { ok: ctx.serviceId != null, errors: ctx.serviceId != null ? {} : { service: "validation.serviceRequired" } };
    case "datetime": {
      const ok = ctx.lock != null || ctx.eventDateId != null || (ctx.isDayService ? !!ctx.date && !!ctx.endDate : !!ctx.date && !!ctx.time);
      return { ok, errors: ok ? {} : { datetime: "validation.slotRequired" } };
    }
    case "event": {
      const ok = ctx.lock != null || ctx.eventDateId != null;
      return { ok, errors: ok ? {} : { event: "validation.eventRequired" } };
    }
    case "info": {
      const errors = validateCustomer(ctx.customer, { requirePhone: opts.requirePhone });
      return { ok: Object.keys(errors).length === 0, errors };
    }
    case "questions": {
      const errors = {};
      for (const q of ctx.questions ?? []) {
        if (!q.required || q.type === "lightswitch") continue;
        const answer = ctx.answers?.[q.handle];
        const answered = q.type === "checkboxes" ? Array.isArray(answer) && answer.length > 0 : isPresent(answer);
        if (!answered) errors[q.handle] = "validation.fieldRequired";
      }
      return { ok: Object.keys(errors).length === 0, errors };
    }
    default:
      return { ok: true, errors: {} };
  }
}

// src/web/js/core/flows/booking.js
var bookingFlow = {
  id: "booking",
  steps: [
    { id: "service", visible: (ctx) => !(ctx.servicePreselected || Array.isArray(ctx.services) && ctx.services.length === 1) },
    { id: "extras", visible: (ctx) => Array.isArray(ctx.extras) && ctx.extras.length > 0 },
    { id: "questions", visible: (ctx) => Array.isArray(ctx.questions) && ctx.questions.length > 0 },
    { id: "location", visible: (ctx) => !ctx.locationPreselected && Array.isArray(ctx.locations) && ctx.locations.length > 1 },
    { id: "employee", visible: (ctx) => Array.isArray(ctx.employees) && ctx.employees.length > 1 },
    { id: "datetime", visible: () => true },
    { id: "info", visible: () => true },
    { id: "review", visible: () => true }
  ]
};

// src/web/js/core/flows/event.js
var eventFlow = {
  id: "event",
  steps: [
    { id: "event", visible: () => true },
    { id: "info", visible: () => true },
    { id: "review", visible: () => true }
  ]
};

// src/web/js/core/flows/manage.js
var manageFlow = {
  id: "manage",
  steps: [{ id: "manage", visible: () => true }]
};

// src/web/js/core/wizard.js
var FLOWS = { booking: bookingFlow, event: eventFlow, manage: manageFlow };
var SLOT_STEPS = /* @__PURE__ */ new Set(["datetime", "event"]);
function list(payload, key) {
  return payload && Array.isArray(payload[key]) ? payload[key] : [];
}
function toId(value) {
  if (value == null || value === "") return value;
  const n = Number(value);
  return Number.isFinite(n) ? n : value;
}
var Wizard = class {
  /** @param {import('./types.js').WizardOptions} [options] */
  constructor(options = {}) {
    this._options = options;
    this._emitter = new Emitter();
    this._config = {
      requirePhone: false,
      showNotes: true,
      defaultQuantity: 1,
      siteHandle: options.api?.site ?? null,
      ...options.config ?? {}
    };
    this._i18n = new I18n(
      { ...options.labels ?? {}, ...options.messages ?? {} },
      { locale: options.locale ?? null }
    );
    this._api = options.apiClient || new BookedApi({
      baseUrl: options.api?.baseUrl,
      csrf: options.api?.csrf,
      site: options.api?.site,
      fetch: options.api?.fetch
    });
    this._ctx = new Context({
      serviceId: toId(options.serviceId ?? null),
      quantity: options.config?.defaultQuantity ?? 1,
      customer: options.customer ?? {},
      locale: options.locale ?? null
    });
    this._mode = options.mode === "manage" ? "manage" : "book";
    this._manageToken = options.manageToken ?? null;
    const flowName = this._mode === "manage" ? "manage" : options.flow ?? "booking";
    const flowDef = FLOWS[flowName];
    if (!flowDef) throw new Error(`Wizard: unknown flow "${options.flow}"`);
    this._flow = new Flow(flowDef, this._ctx);
    this._machine = new Machine(({ from, to, meta }) => {
      this._emitter.emit("state:change", { from, to, stepId: this._flow.currentId, meta });
    });
    this._pendingAcquire = null;
    this._lock = new LockController({ api: this._api, emit: (e, p) => this._emitter.emit(e, p) });
    this._pendingPayment = null;
    this._emitter.on("lock:expired", () => this._onLockExpired());
    this._emitter.on("lock:expiring", ({ remainingMs }) => {
      const minutes = Math.max(1, Math.ceil((remainingMs || 0) / 6e4));
      this._emitter.emit("announce", { message: this._i18n.t("lock.expiring", { minutes }), politeness: "polite" });
    });
    this._onUnload = null;
    if (typeof window !== "undefined" && typeof window.addEventListener === "function") {
      this._onUnload = () => {
        const payload = this._lock.beaconPayload();
        if (payload) this._api.beaconRelease(payload.token);
      };
      window.addEventListener("beforeunload", this._onUnload);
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
      context: this._ctx.snapshot()
    };
  }
  // ---- Lifecycle ======================================================
  /** Bootstrap: load commerce settings + services, resolve preselects. */
  async start() {
    if (this._machine.state !== STATES.IDLE) return this.getState();
    if (this._mode === "manage") return this._startManage();
    this._machine.transition(STATES.LOADING);
    try {
      const [commerce, services] = await Promise.all([
        this._api.commerceSettings().catch(() => null),
        this._api.services()
      ]);
      if (commerce) this._applyCommerce(commerce);
      this._ctx.services = list(services, "services");
      this._flow.setContext(this._ctx);
      this._emitter.emit("data:loaded", { kind: "services", items: this._ctx.services });
      if (this._options.serviceId != null) {
        await this._loadServiceData(this._options.serviceId);
        this._ctx.servicePreselected = true;
      } else if (this._flow.id === "booking" && this._ctx.services.length === 1) {
        await this._loadServiceData(this._ctx.services[0].id);
      }
      this._flow.reset();
      await this._applyDeepLinks();
      const conversionToken = this._options.conversionToken;
      if (conversionToken) {
        await this._applyConversion(conversionToken);
      }
      this._machine.transition(STATES.BROWSING);
      this._announceStep("init");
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
      name: entry.userName ?? "",
      email: entry.userEmail ?? "",
      phone: entry.userPhone ?? ""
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
    this._flow.goTo("datetime");
    this._emitter.emit("conversion:loaded", { entry });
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
    if (this._flow.id !== "booking") return;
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
      this._flow.goTo("datetime");
    } else if (locationId != null || employeeId != null) {
      this._flow.reset();
    }
    if (locationId != null || employeeId != null || opts.date) {
      this._emitter.emit("deeplink:loaded", { locationId, employeeId, date: this._ctx.date, time: this._ctx.time });
    }
  }
  _applyCommerce(payload) {
    this._ctx.commerce = {
      enabled: !!payload.commerceEnabled,
      currency: payload.currency ?? null,
      currencySymbol: payload.currencySymbol ?? null,
      cartUrl: payload.cartUrl ?? null,
      checkoutUrl: payload.checkoutUrl ?? null
    };
  }
  // ---- Selection ======================================================
  /** Load extras + employees/locations for a service and set it in context. */
  async _loadServiceData(rawId) {
    const id = toId(rawId);
    const service = this._ctx.services.find((s) => s.id === id) ?? { id };
    this._ctx.setService(service);
    let extras;
    let employees;
    try {
      [extras, employees] = await Promise.all([this._api.serviceExtras(id), this._api.employees(id)]);
    } catch (err) {
      if (err && err.aborted) return;
      this._toError(err);
      return;
    }
    this._ctx.extras = list(extras, "extras");
    this._ctx.employees = list(employees, "employees");
    this._ctx.locations = list(employees, "locations");
    this._ctx.serviceHasSchedule = !!(employees && employees.serviceHasSchedule);
    try {
      const questions = await this._api.serviceQuestions(id);
      this._ctx.questions = list(questions, "questions");
    } catch (err) {
      if (!(err && err.aborted)) this._ctx.questions = [];
    }
    for (const extra of this._ctx.extras) {
      if (extra.isRequired) this._ctx.setExtraQuantity(extra.id, 1);
    }
    if (this._ctx.locations.length === 1) {
      this._ctx.selectedLocation = this._ctx.locations[0];
      this._ctx.locationId = this._ctx.locations[0].id;
    }
    if (this._ctx.employees.length === 1) {
      this._ctx.selectedEmployee = this._ctx.employees[0];
      this._ctx.employeeId = this._ctx.employees[0].id;
    }
    this._flow.setContext(this._ctx);
    this._emitter.emit("data:loaded", { kind: "service", items: { extras: this._ctx.extras, employees: this._ctx.employees } });
  }
  async selectService(id) {
    await this._loadServiceData(id);
    this._emitter.emit("service:selected", { serviceId: id });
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
    if (this._ctx.serviceId != null) {
      let employees;
      try {
        employees = await this._api.employees(this._ctx.serviceId, { locationId: id });
      } catch (err) {
        if (!(err && err.aborted)) this._toError(err);
        return this.getState();
      }
      this._ctx.employees = list(employees, "employees");
      this._ctx.employeeId = null;
      this._ctx.selectedEmployee = null;
      if (this._ctx.employees.length === 1) {
        this._ctx.selectedEmployee = this._ctx.employees[0];
        this._ctx.employeeId = this._ctx.employees[0].id;
      }
      this._flow.setContext(this._ctx);
      this._emitter.emit("data:loaded", { kind: "location", items: { employees: this._ctx.employees } });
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
    this._ctx.eventDateId = null;
    this._ctx.date = date;
    this._ctx.time = time;
    this._ctx.slotQuantity = quantity;
    this._ctx.quantity = quantity;
    const body = this._pruned({ date, startTime: time, ...this._selectionParams({ quantity: true, extrasDuration: true }) });
    return this._acquire("slot", body, () => this._emitter.emit("slot:selected", { date, time, quantity }));
  }
  async selectRange({ startDate, endDate, quantity = 1 } = {}) {
    this._ctx.eventDateId = null;
    this._ctx.date = startDate;
    this._ctx.endDate = endDate;
    this._ctx.slotQuantity = quantity;
    this._ctx.quantity = quantity;
    const body = this._pruned({ date: startDate, endDate, ...this._selectionParams({ quantity: true }) });
    return this._acquire("range", body, () => this._emitter.emit("range:selected", { startDate, endDate, quantity }));
  }
  async selectEventDate(rawId, { quantity = 1 } = {}) {
    const id = toId(rawId);
    this._ctx.date = null;
    this._ctx.time = null;
    this._ctx.eventDateId = id;
    this._ctx.slotQuantity = quantity;
    this._ctx.quantity = quantity;
    const body = this._pruned({ eventDateId: id, quantity });
    return this._acquire("event", body, () => this._emitter.emit("event:selected", { eventDateId: id, quantity }), {
      bestEffort: true
    });
  }
  async _acquire(...args) {
    const run = this._runAcquire(...args);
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
      if (bestEffort) {
        onSuccess();
        return { acquired: false, bestEffort: true };
      }
      if (err && err.status === 400) {
        this._emitter.emit("error", {
          message: err.message || this._i18n.t("error.slotReserved"),
          code: "slot_reserved",
          recoverable: true
        });
        return { acquired: false, message: err.message };
      }
      this._toError(err);
      return { acquired: false, error: err.message };
    }
    if (res.busy) return res;
    if (res.acquired) {
      this._ctx.lock = { token: res.token, expiresAt: res.expiresAt };
      this._machine.transition(STATES.HOLDING_LOCK);
      onSuccess();
    } else {
      this._syncLockAfterFailure();
      if (bestEffort) {
        onSuccess();
        return { ...res, bestEffort: true };
      }
      this._emitter.emit("error", {
        message: res.message || this._i18n.t("error.slotReserved"),
        code: "slot_reserved",
        recoverable: true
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
    if (this._flow.id === "booking") {
      const from = this._flow.currentId;
      if (from !== "datetime" && this._flow.goTo("datetime")) {
        this._emitter.emit("step:change", { from, to: "datetime", direction: "back" });
      }
    }
    const message = this._i18n.t("lock.expired");
    this._emitter.emit("error", { message, code: "lock_expired", recoverable: true });
    this._emitter.emit("announce", { message, politeness: "assertive" });
  }
  // ---- Availability data (for the calendar / slot UI) =================
  /** The service/employee/location that identify a selection, plus optional quantity/extras. */
  _selectionParams({ quantity = false, extrasDuration = false } = {}) {
    const params = {
      serviceId: this._ctx.serviceId,
      employeeId: this._ctx.employeeId,
      locationId: this._ctx.locationId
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
    this._emitter.emit("data:loaded", { kind: "calendar", items: calendar });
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
    this._emitter.emit("data:loaded", { kind: "slots", items: slots, waitlistAvailable });
    return { slots, waitlistAvailable };
  }
  /** Selectable start dates for a day-service month (`YYYY-MM`), or null if superseded. */
  async loadDates({ month } = {}) {
    const params = this._pruned({ ...this._selectionParams({ quantity: true, extrasDuration: true }), month });
    const data = await this._load(() => this._api.dates(params));
    if (data === null) return null;
    const availableDates = data.availableDates || [];
    this._emitter.emit("data:loaded", { kind: "dates", items: availableDates });
    return availableDates;
  }
  /** Valid end dates for a flexible-day service given a start date, or null if superseded. */
  async loadEndDates({ startDate } = {}) {
    const params = this._pruned({ ...this._selectionParams({ quantity: true }), startDate });
    const data = await this._load(() => this._api.endDates(params));
    if (data === null) return null;
    const validEndDates = data.validEndDates || [];
    this._emitter.emit("data:loaded", { kind: "endDates", items: validEndDates });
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
    this._emitter.emit("data:loaded", { kind: "eventDates", items: eventDates });
    return eventDates;
  }
  // ---- Management mode (?manage=) =====================================
  /** Bootstrap the manage flow: load the reservation for the manage token. */
  async _startManage() {
    this._machine.transition(STATES.LOADING);
    try {
      await this._reloadReservation();
      this._machine.transition(STATES.BROWSING);
      this._announceStep("init");
      return this.getState();
    } catch (err) {
      this._toError(err);
      return this.getState();
    }
  }
  async _reloadReservation() {
    const data = await this._api.manageLoad({ token: this._manageToken });
    if (!data || data.success === false) {
      throw new ApiError(data && (data.message || data.error) || this._i18n.t("error.generic"), { code: "not_found" });
    }
    this._ctx.reservation = data;
    this._emitter.emit("manage:loaded", { reservation: data });
  }
  /** Cancel the managed booking. */
  manageCancel({ reason } = {}) {
    return this._manageAction(() => this._api.manageCancel({ token: this._manageToken, reason }), "manage:cancelled");
  }
  manageReduce(reduceBy = 1) {
    return this._manageAction((res) => this._api.manageReduce({ id: res.id, token: this._manageToken, reduceBy }), "manage:updated");
  }
  manageIncrease(increaseBy = 1) {
    return this._manageAction((res) => this._api.manageIncrease({ id: res.id, token: this._manageToken, increaseBy }), "manage:updated");
  }
  /** Reschedule the managed booking to a different date/time. */
  manageReschedule({ date, startTime, endTime } = {}) {
    return this._manageAction(
      (res) => this._api.manageReschedule({ id: res.id, token: this._manageToken, newDate: date, newStartTime: startTime, newEndTime: endTime }),
      "manage:updated"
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
        throw new ApiError(result.message || result.error || this._i18n.t("error.generic"), { code: "manage" });
      }
      await this._reloadReservation().catch((err) => console.warn("Booked: reservation reload failed after update", err));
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
    this._emitter.emit("step:change", { from: stepId, to, direction: "next" });
    this._announceStep();
    return { ok: true, stepId: to };
  }
  goBack() {
    const stepId = this._flow.currentId;
    const to = this._flow.back();
    if (to === null) return { ok: false, atStart: true };
    if (this._lock.held && SLOT_STEPS.has(stepId)) {
      this._lock.release("back-nav");
      this._ctx.lock = null;
      this._machine.transition(STATES.BROWSING);
    }
    this._emitter.emit("step:change", { from: stepId, to, direction: "back" });
    this._announceStep();
    return { ok: true, stepId: to };
  }
  /** Emit a recoverable `error` from a caught exception. */
  _emitRecoverableError(err) {
    this._emitter.emit("error", { message: err.message, code: err.code || "error", recoverable: true });
  }
  /** Emit a validation error with resolved per-field messages + a summary message. */
  _emitValidationError(errors) {
    const messages = {};
    for (const [field, key] of Object.entries(errors)) {
      messages[field] = this._i18n.t(key);
    }
    const first = Object.values(messages)[0];
    this._emitter.emit("error", {
      code: "validation",
      errors,
      // field → i18n key (for field targeting)
      messages,
      // field → resolved text
      message: first || this._i18n.t("error.generic"),
      recoverable: true
    });
  }
  _announceStep() {
    this._emitter.emit("announce", {
      message: this._i18n.t("announce.stepChanged", {
        position: this._flow.position,
        total: this._flow.total,
        title: this._flow.currentId
      }),
      politeness: "polite"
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
    const check = canLeaveStep("info", this._ctx, { requirePhone: this._config.requirePhone });
    if (!check.ok) {
      this._emitValidationError(check.errors);
      return { ok: false, errors: check.errors };
    }
    await this._pendingAcquire?.catch(() => {
    });
    await this._lock.ensureFresh();
    if (!this._machine.transition(STATES.SUBMITTING)) {
      return { ok: false, code: "bad_state", state: this._machine.state };
    }
    try {
      const result = await this._api.createBooking(this._buildBookingBody(fields, addToCart));
      if (result && result.success === false) {
        throw new ApiError(result.message || result.error || this._i18n.t("error.booking"), { code: "booking" });
      }
      if (result && (result.redirectUrl || result.commerce)) {
        this._machine.transition(STATES.PAYING);
        this._emitter.emit("payment:redirect", { url: result.redirectUrl });
        return { ok: true, paying: true, redirectUrl: result.redirectUrl };
      }
      if (result && result.paymentRequired && result.reservation) {
        this._ctx.lock = null;
        this._lock.destroy();
        this._machine.transition(STATES.PAYING);
        this._ctx.reservation = result.reservation;
        this._pendingPayment = {
          reservationId: result.reservation.id,
          token: result.reservation.token,
          paymentToken: null
        };
        this._emitter.emit("payment:required", { reservation: result.reservation });
        return { ok: true, paying: true, paymentRequired: true, reservation: result.reservation };
      }
      this._ctx.lock = null;
      this._lock.destroy();
      const reservation = result.reservation;
      this._ctx.reservation = reservation ?? null;
      this._machine.transition(STATES.CONFIRMED);
      this._emitter.emit("booking:confirmed", { reservation });
      return { ok: true, confirmed: true, reservation };
    } catch (err) {
      if (err && err.code === "expired") {
        this._lock.destroy();
        this._emitter.emit("lock:expired", {});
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
      token: this._pendingPayment.token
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
      const confirmed = this._machine.state === STATES.CONFIRMED || this._machine.transition(STATES.CONFIRMED);
      if (confirmed) {
        this._emitter.emit("booking:confirmed", { reservation: this._ctx.reservation });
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
      addToCart: addToCart ? "1" : "0",
      siteHandle: this._config.siteHandle || ""
    };
    if (this._ctx.eventDateId != null) {
      const body2 = this._pruned({ eventDateId: this._ctx.eventDateId, quantity: this._ctx.quantity, ...customer });
      return { ...body2, ...fields };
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
      ...customer
    });
    if (Object.keys(extras).length > 0) body.extras = extras;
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
      const method = this._flow.id === "event" ? "joinEventWaitlist" : "joinWaitlist";
      const result = await this._api[method](this._pruned(payload));
      this._emitter.emit("waitlist:joined", { result });
      return { ok: true, result };
    } catch (err) {
      this._emitRecoverableError(err);
      return { ok: false, error: err.message };
    }
  }
  // ---- Lock passthrough ===============================================
  async releaseLock() {
    await this._lock.release("manual");
    this._ctx.lock = null;
    if (this._machine.state === STATES.HOLDING_LOCK) this._machine.transition(STATES.BROWSING);
  }
  // ---- Teardown / reset ===============================================
  reset() {
    this._lock.release("reset").catch(() => {
    });
    this._ctx = new Context({ quantity: this._config.defaultQuantity, locale: this._options.locale ?? null });
    this._flow.setContext(this._ctx);
    this._flow.reset();
    this._machine.hardReset();
    return this.getState();
  }
  destroy() {
    if (this._onUnload && typeof window !== "undefined") {
      window.removeEventListener("beforeunload", this._onUnload);
      this._onUnload = null;
    }
    this._lock.release("destroy").catch(() => {
    });
    this._api.abortAll();
    this._emitter.clear();
  }
  // ---- helpers ========================================================
  _toError(err) {
    if (err && err.aborted) return;
    this._machine.transition(STATES.ERROR);
    const message = err instanceof ApiError ? err.message : this._i18n.t("error.generic");
    this._emitter.emit("error", {
      message,
      code: err && err.code || "error",
      recoverable: true
    });
  }
  /** Drop null/undefined keys so the encoder and backend see only real values. */
  _pruned(obj) {
    const out = {};
    for (const [k, v] of Object.entries(obj)) {
      if (v !== null && v !== void 0) out[k] = v;
    }
    return out;
  }
};

// src/web/js/ui/dom.js
function qs(selector, root = document) {
  return root.querySelector(selector);
}
function qsa(selector, root = document) {
  return Array.from(root.querySelectorAll(selector));
}
function cloneTemplate(root, name) {
  const tpl = qs(`template[data-booked-template="${name}"]`, root);
  if (!tpl || !("content" in tpl)) return null;
  return tpl.content.cloneNode(true);
}
function setText(el, value) {
  if (el) el.textContent = value == null ? "" : String(value);
}
function setHidden(el, hidden) {
  if (!el) return;
  el.hidden = !!hidden;
  if (hidden) el.setAttribute("aria-hidden", "true");
  else el.removeAttribute("aria-hidden");
}
function delegate(root, type, selector, handler) {
  const listener = (event) => {
    const start = event.target;
    if (!(start instanceof Element)) return;
    const matched = start.closest(selector);
    if (matched && root.contains(matched)) handler(event, matched);
  };
  root.addEventListener(type, listener);
  return () => root.removeEventListener(type, listener);
}
function focusElement(el) {
  if (!el) return;
  const hadTabindex = el.hasAttribute("tabindex");
  if (!hadTabindex) el.setAttribute("tabindex", "-1");
  try {
    el.focus({ preventScroll: true });
  } catch {
    el.focus();
  }
  if (!hadTabindex) {
    el.addEventListener(
      "blur",
      () => {
        if (el.getAttribute("tabindex") === "-1") el.removeAttribute("tabindex");
      },
      { once: true }
    );
  }
}
var LiveRegion = class {
  /** @param {Element} el an element with role/aria-live already set */
  constructor(el) {
    this._el = el;
  }
  /** @param {string} message @param {'polite'|'assertive'} [politeness] */
  announce(message, politeness = "polite") {
    if (!this._el) return;
    this._el.setAttribute("aria-live", politeness);
    this._el.textContent = "";
    setText(this._el, message);
  }
};

// src/web/js/ui/renderer.js
var SEL = {
  step: "[data-booked-step]",
  stepHeading: "[data-booked-step-heading]",
  progress: "[data-booked-progress]",
  progressCurrent: "[data-booked-progress-current]",
  progressTotal: "[data-booked-progress-total]",
  live: "[data-booked-live]",
  error: "[data-booked-error]",
  loading: "[data-booked-loading]"
};
var Renderer = class {
  /**
   * @param {import('../core/wizard.js').Wizard} wizard
   * @param {Element} root  the mounted wizard container
   */
  constructor(wizard, root) {
    if (!root) throw new Error("Renderer: a root element is required");
    this._wizard = wizard;
    this._root = root;
    this._steps = /* @__PURE__ */ new Map();
    this._mounted = /* @__PURE__ */ new Set();
    this._mountedRegions = /* @__PURE__ */ new Map();
    this._unbinders = [];
    const liveEl = qs(SEL.live, root);
    this._live = liveEl ? new LiveRegion(liveEl) : null;
    this._bindCoreEvents();
    this._bindDomActions();
  }
  /** Register a per-step content renderer: `{ mount?(region, wizard), render(region, wizard), unmount?(region) }`. */
  registerStep(stepId, stepRenderer) {
    this._steps.set(stepId, stepRenderer);
    return this;
  }
  /** Attach a captcha controller whose token refreshes before each submit. */
  setCaptcha(captcha) {
    this._captcha = captcha;
    return this;
  }
  // ---- Core → DOM ======================================================
  _bindCoreEvents() {
    const on = (event, handler) => this._unbinders.push(this._wizard.on(event, handler));
    on("step:change", ({ to }) => this._showStep(to));
    on("state:change", ({ to }) => this._onState(to));
    on("announce", ({ message, politeness }) => this._live?.announce(message, politeness));
    on("error", (payload) => this._showError(payload));
    on("data:loaded", () => {
      this._clearError();
      this._updateActiveStep();
    });
    on("payment:required", () => this._showStep("payment"));
  }
  _onState(lifecycle) {
    if (lifecycle === "loading") this._setLoading(true);
    else this._setLoading(false);
    if (lifecycle === "confirmed") this._showStep("success");
    if (lifecycle === "browsing") this._clearError();
  }
  /**
   * Show one step region, hide the rest, update progress. Moves focus to the
   * step heading only on user-driven navigation (`focus: true`); the initial
   * render passes `focus: false` so the wizard never steals focus on page load.
   */
  _showStep(stepId, { focus = true } = {}) {
    for (const region of qsa(SEL.step, this._root)) {
      setHidden(region, region.getAttribute("data-booked-step") !== stepId);
    }
    const active = this._regionFor(stepId);
    if (active) {
      this._renderStep(stepId, active);
      if (focus) {
        const heading = qs(SEL.stepHeading, active) || active;
        focusElement(heading);
      }
    }
    this._updateProgress();
    this._clearError();
  }
  /** Run a step renderer's one-time mount (first show) then its per-show render. */
  _renderStep(stepId, active) {
    const step = this._steps.get(stepId);
    if (!step) return;
    if (!this._mounted.has(stepId) && typeof step.mount === "function") {
      step.mount(active, this._wizard);
      this._mounted.add(stepId);
      this._mountedRegions.set(stepId, active);
    }
    if (typeof step.render === "function") step.render(active, this._wizard);
  }
  _updateActiveStep() {
    const stepId = this._wizard.stepId;
    const active = this._regionFor(stepId);
    if (active) this._renderStep(stepId, active);
  }
  _regionFor(stepId) {
    return qs(`[data-booked-step="${stepId}"]`, this._root);
  }
  _updateProgress() {
    const state4 = this._wizard.getState();
    const progress = qs(SEL.progress, this._root);
    if (!progress) return;
    setText(qs(SEL.progressCurrent, progress), state4.position);
    setText(qs(SEL.progressTotal, progress), state4.total);
    progress.setAttribute("aria-valuenow", String(state4.position));
    progress.setAttribute("aria-valuemax", String(state4.total));
  }
  _setLoading(isLoading) {
    const el = qs(SEL.loading, this._root);
    if (el) setHidden(el, !isLoading);
    this._root.setAttribute("data-booked-loading-state", isLoading ? "loading" : "idle");
  }
  _showError(payload) {
    const el = qs(SEL.error, this._root);
    if (!el) return;
    if (payload && payload.message) {
      setText(el, payload.message);
      setHidden(el, false);
    }
  }
  _clearError() {
    const el = qs(SEL.error, this._root);
    if (el) {
      setText(el, "");
      setHidden(el, true);
    }
  }
  // ---- DOM → Core ======================================================
  _bindDomActions() {
    const bind = (type, selector, fn) => this._unbinders.push(delegate(this._root, type, selector, fn));
    bind("click", '[data-booked-action="next"]', (e) => {
      e.preventDefault();
      this._wizard.goNext();
    });
    bind("click", '[data-booked-action="back"]', (e) => {
      e.preventDefault();
      this._wizard.goBack();
    });
    bind("click", '[data-booked-action="submit"]', async (e) => {
      e.preventDefault();
      const addToCart = e.target.closest("[data-booked-add-to-cart]") !== null;
      if (this._captcha) {
        try {
          await this._captcha.ensureToken();
        } catch {
        }
      }
      this._wizard.submit({ addToCart, fields: this._collectAntiSpamFields() });
    });
    bind("click", '[data-booked-action="select-service"]', (e, el) => {
      e.preventDefault();
      const id = Number(el.getAttribute("data-booked-id"));
      if (Number.isInteger(id)) this._wizard.selectService(id);
    });
    bind("click", '[data-booked-action="select-location"]', async (e, el) => {
      e.preventDefault();
      const id = Number(el.getAttribute("data-booked-id"));
      if (Number.isInteger(id)) {
        await this._wizard.selectLocation(id);
        this._updateActiveStep();
      }
    });
    bind("click", '[data-booked-action="select-employee"]', (e, el) => {
      e.preventDefault();
      const id = Number(el.getAttribute("data-booked-id"));
      if (Number.isInteger(id)) {
        this._wizard.selectEmployee(id);
        this._updateActiveStep();
      }
    });
    bind("click", '[data-booked-action="select-event"]', (e, el) => {
      e.preventDefault();
      if (el.getAttribute("aria-disabled") === "true") return;
      const id = Number(el.getAttribute("data-booked-id"));
      if (Number.isInteger(id)) {
        this._wizard.selectEventDate(id).then(() => this._updateActiveStep());
      }
    });
    bind("click", '[data-booked-action="extra-increment"]', (e, el) => {
      e.preventDefault();
      this._adjustExtra(el, 1);
    });
    bind("click", '[data-booked-action="extra-decrement"]', (e, el) => {
      e.preventDefault();
      this._adjustExtra(el, -1);
    });
    bind("click", '[data-booked-action="manage-cancel"]', (e) => {
      e.preventDefault();
      this._wizard.manageCancel({});
    });
    bind("click", '[data-booked-action="manage-reduce"]', (e) => {
      e.preventDefault();
      this._wizard.manageReduce(1);
    });
    bind("click", '[data-booked-action="manage-increase"]', (e) => {
      e.preventDefault();
      this._wizard.manageIncrease(1);
    });
  }
  /**
   * Collect anti-spam fields to send with the booking. The honeypot is a
   * visually-hidden input a human never fills but a bot does; its `name`/value
   * pass straight through to the backend's spam check. A captcha token, if a
   * widget populated `[data-booked-captcha-token]`, rides along too.
   */
  _collectAntiSpamFields() {
    const fields = {};
    const honeypot = qs("[data-booked-honeypot]", this._root);
    if (honeypot && honeypot.name) fields[honeypot.name] = honeypot.value || "";
    const captcha = qs("[data-booked-captcha-token]", this._root);
    if (captcha && captcha.value) fields.captchaToken = captcha.value;
    return fields;
  }
  /** Nudge an add-on's quantity within its [min,max] and repaint the active step. */
  _adjustExtra(el, delta) {
    const id = Number(el.getAttribute("data-booked-extra-id"));
    if (!Number.isInteger(id)) return;
    const ctx = this._wizard.getState().context;
    const extra = (ctx.extras || []).find((e) => e.id === id);
    const min = extra && extra.isRequired ? 1 : 0;
    const max = extra && extra.maxQuantity ? extra.maxQuantity : Infinity;
    const current = ctx.selectedExtras[id] || 0;
    const next = Math.min(max, Math.max(min, current + delta));
    if (next !== current) {
      this._wizard.selectExtra(id, next);
      this._updateActiveStep();
    }
  }
  /** Render the initial step after the wizard has started (without stealing focus). */
  syncInitial() {
    this._showStep(this._wizard.stepId, { focus: false });
  }
  destroy() {
    for (const [stepId, region] of this._mountedRegions) {
      const step = this._steps.get(stepId);
      if (step && typeof step.unmount === "function") step.unmount(region);
    }
    this._mountedRegions.clear();
    this._mounted.clear();
    for (const off of this._unbinders) off();
    this._unbinders = [];
    this._steps.clear();
  }
};

// src/web/js/ui/captcha.js
var VENDORS = {
  turnstile: { src: "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit", global: "turnstile" },
  hcaptcha: { src: "https://js.hcaptcha.com/1/api.js?render=explicit", global: "hcaptcha" },
  recaptcha: { srcFor: (key) => `https://www.google.com/recaptcha/api.js?render=${encodeURIComponent(key)}`, global: "grecaptcha" }
};
function loadScript(src, nonce) {
  return new Promise((resolve, reject) => {
    const existing = document.querySelector(`script[src="${src}"]`);
    if (existing) {
      if (existing.dataset.bookedLoaded) resolve();
      else existing.addEventListener("load", () => resolve(), { once: true });
      return;
    }
    const el = document.createElement("script");
    el.src = src;
    el.async = true;
    el.defer = true;
    if (nonce) el.nonce = nonce;
    el.addEventListener("load", () => {
      el.dataset.bookedLoaded = "1";
      resolve();
    }, { once: true });
    el.addEventListener("error", () => reject(new Error("captcha: vendor script failed to load")), { once: true });
    document.head.appendChild(el);
  });
}
async function setupCaptcha(config, root, { nonce = null, loader = loadScript, getVendor } = {}) {
  if (!config || !config.provider || !config.siteKey || !root) return null;
  const vendor = VENDORS[config.provider];
  if (!vendor) return null;
  const resolveVendor = getVendor || ((g2) => typeof window !== "undefined" ? window[g2] : void 0);
  const tokenInput = root.querySelector("[data-booked-captcha-token]");
  const setToken = (t) => {
    if (tokenInput) tokenInput.value = t || "";
  };
  if (config.provider === "recaptcha") {
    await loader(vendor.srcFor(config.siteKey), nonce);
    return {
      async ensureToken() {
        const g2 = resolveVendor("grecaptcha");
        if (!g2 || typeof g2.execute !== "function") return;
        if (typeof g2.ready === "function") await new Promise((r) => g2.ready(r));
        setToken(await g2.execute(config.siteKey, { action: config.action || "booking" }));
      },
      reset() {
        setToken("");
      }
    };
  }
  await loader(vendor.src, nonce);
  const g = resolveVendor(vendor.global);
  const container = root.querySelector("[data-booked-captcha]");
  let widgetId = null;
  if (g && typeof g.render === "function" && container) {
    widgetId = g.render(container, {
      sitekey: config.siteKey,
      callback: (token) => setToken(token),
      "expired-callback": () => setToken(""),
      "error-callback": () => setToken("")
    });
  }
  return {
    // The interactive widgets populate the token on solve; nothing to do here.
    async ensureToken() {
    },
    reset() {
      setToken("");
      const vg = resolveVendor(vendor.global);
      if (vg && typeof vg.reset === "function" && widgetId !== null) vg.reset(widgetId);
    }
  };
}

// src/web/js/ui/format.js
function formatPrice(value, symbol) {
  if (value == null || value === "") return "";
  const n = typeof value === "number" ? value : parseFloat(value);
  if (Number.isNaN(n)) return "";
  return symbol ? `${n.toFixed(2)} ${symbol}` : n.toFixed(2);
}

// src/web/js/ui/steps/service-list.js
function fillCard(fragment, service, currencySymbol) {
  const card = fragment.querySelector('[data-booked-action="select-service"]') || fragment.firstElementChild;
  if (card) {
    card.setAttribute("data-booked-id", String(service.id));
    card.setAttribute("aria-pressed", "false");
  }
  setText(fragment.querySelector('[data-booked-field="name"]'), service.title);
  setText(fragment.querySelector('[data-booked-field="price"]'), formatPrice(service.price, currencySymbol));
  setText(fragment.querySelector('[data-booked-field="duration"]'), service.duration);
  return fragment;
}
var serviceListStep = {
  render(region, wizard) {
    const list2 = qs('[data-booked-list="services"]', region);
    if (!list2) return;
    const { context } = wizard.getState();
    const services = context.services || [];
    const selectedId = context.serviceId;
    const currencySymbol = context.commerce?.currencySymbol;
    list2.replaceChildren();
    for (const service of services) {
      const frag = cloneTemplate(region, "service-card");
      if (!frag) break;
      list2.appendChild(fillCard(frag, service, currencySymbol));
    }
    for (const card of qsa('[data-booked-action="select-service"]', region)) {
      const isSelected = Number(card.getAttribute("data-booked-id")) === selectedId;
      card.setAttribute("aria-pressed", isSelected ? "true" : "false");
    }
  }
};

// src/web/js/ui/steps/extras.js
var extrasStep = {
  render(region, wizard) {
    const container = qs('[data-booked-list="extras"]', region);
    if (!container) return;
    const { context } = wizard.getState();
    const extras = context.extras || [];
    const selected = context.selectedExtras || {};
    const currencySymbol = context.commerce?.currencySymbol;
    container.replaceChildren();
    for (const extra of extras) {
      const frag = cloneTemplate(region, "extra-card");
      if (!frag) break;
      const qty = selected[extra.id] || 0;
      const min = extra.isRequired ? 1 : 0;
      const max = extra.maxQuantity ? extra.maxQuantity : Infinity;
      setText(frag.querySelector('[data-booked-field="name"]'), extra.name ?? extra.title);
      setText(frag.querySelector('[data-booked-field="price"]'), formatPrice(extra.price, currencySymbol));
      setText(frag.querySelector("[data-booked-extra-qty]"), qty);
      const card = frag.firstElementChild;
      if (card && extra.isRequired) card.setAttribute("data-booked-required", "true");
      for (const el of frag.querySelectorAll('[data-booked-extra-id], [data-booked-action^="extra-"]')) {
        el.setAttribute("data-booked-extra-id", String(extra.id));
      }
      const qtyEl = frag.querySelector("[data-booked-extra-qty]");
      if (qtyEl) qtyEl.setAttribute("data-booked-extra-id", String(extra.id));
      const dec = frag.querySelector('[data-booked-action="extra-decrement"]');
      const inc = frag.querySelector('[data-booked-action="extra-increment"]');
      if (dec) dec.disabled = qty <= min;
      if (inc) inc.disabled = qty >= max;
      container.appendChild(frag);
    }
    setText(qs("[data-booked-extras-total]", region), formatPrice(context.extrasTotal, currencySymbol));
  }
};

// src/web/js/ui/steps/questions.js
var cleanups = /* @__PURE__ */ new WeakMap();
function buildInput(fieldEl, question) {
  const mount = qs("[data-booked-question-input]", fieldEl);
  if (!mount) return;
  const name = `question-${question.handle}`;
  switch (question.type) {
    case "textarea": {
      const el = document.createElement("textarea");
      el.setAttribute("data-booked-question", question.handle);
      el.name = name;
      mount.appendChild(el);
      break;
    }
    case "dropdown": {
      const el = document.createElement("select");
      el.setAttribute("data-booked-question", question.handle);
      el.name = name;
      const placeholder = document.createElement("option");
      placeholder.value = "";
      placeholder.disabled = true;
      placeholder.selected = true;
      placeholder.textContent = fieldEl.querySelector("[data-booked-select-placeholder]")?.dataset.bookedSelectPlaceholder ?? "";
      el.appendChild(placeholder);
      for (const opt of question.options ?? []) {
        const optionEl = document.createElement("option");
        optionEl.value = opt.value;
        optionEl.textContent = opt.label;
        el.appendChild(optionEl);
      }
      mount.appendChild(el);
      break;
    }
    case "radio":
    case "checkboxes": {
      const inputType = question.type === "radio" ? "radio" : "checkbox";
      for (const opt of question.options ?? []) {
        const label = document.createElement("label");
        const el = document.createElement("input");
        el.type = inputType;
        el.name = name;
        el.value = opt.value;
        el.setAttribute("data-booked-question", question.handle);
        label.appendChild(el);
        label.appendChild(document.createTextNode(opt.label));
        mount.appendChild(label);
      }
      break;
    }
    case "lightswitch": {
      const el = document.createElement("input");
      el.type = "checkbox";
      el.setAttribute("data-booked-question", question.handle);
      el.name = name;
      mount.appendChild(el);
      break;
    }
    case "assets": {
      const el = document.createElement("input");
      el.type = "file";
      el.setAttribute("data-booked-question", question.handle);
      el.setAttribute("data-booked-question-upload", "true");
      el.name = name;
      mount.appendChild(el);
      break;
    }
    default: {
      const el = document.createElement("input");
      el.type = "text";
      el.setAttribute("data-booked-question", question.handle);
      el.name = name;
      mount.appendChild(el);
      break;
    }
  }
}
function readValue(region, question) {
  if (question.type === "checkboxes") {
    return qsa(`[data-booked-question="${question.handle}"]`, region).filter((el) => el.checked).map((el) => el.value);
  }
  if (question.type === "radio") {
    return qsa(`[data-booked-question="${question.handle}"]`, region).find((el) => el.checked)?.value ?? "";
  }
  if (question.type === "lightswitch") {
    return qs(`[data-booked-question="${question.handle}"]`, region)?.checked ?? false;
  }
  return qs(`[data-booked-question="${question.handle}"]`, region)?.value ?? "";
}
var questionsStep = {
  mount(region, wizard) {
    const offChange = delegate(region, "change", "[data-booked-question]", (event, el) => {
      const handle = el.getAttribute("data-booked-question");
      const question = (wizard.getState().context.questions || []).find((q) => q.handle === handle);
      if (!question) return;
      if (el.hasAttribute("data-booked-question-upload")) {
        this._handleUpload(region, wizard, el, question);
        return;
      }
      wizard.setAnswer(handle, readValue(region, question));
    });
    const offInput = delegate(region, "input", 'input[type="text"][data-booked-question], textarea[data-booked-question]', (event, el) => {
      wizard.setAnswer(el.getAttribute("data-booked-question"), el.value);
    });
    const offError = wizard.on("error", (payload) => {
      if (!payload || payload.code !== "validation" || !payload.messages) return;
      this._applyErrors(region, payload.messages);
    });
    cleanups.set(region, () => {
      offChange();
      offInput();
      offError();
    });
  },
  unmount(region) {
    const off = cleanups.get(region);
    if (off) {
      off();
      cleanups.delete(region);
    }
  },
  render(region, wizard) {
    const container = qs('[data-booked-list="questions"]', region);
    if (!container) return;
    const { context } = wizard.getState();
    const questions = context.questions || [];
    const answers = context.answers || {};
    container.replaceChildren();
    for (const question of questions) {
      const frag = cloneTemplate(region, "question-field");
      if (!frag) break;
      setText(frag.querySelector('[data-booked-field="label"]'), question.label);
      const instructionsEl = frag.querySelector('[data-booked-field="instructions"]');
      setText(instructionsEl, question.instructions);
      setHidden(instructionsEl, !question.instructions);
      const fieldEl = frag.firstElementChild;
      if (fieldEl && question.required) fieldEl.setAttribute("data-booked-required", "true");
      const statusEl = frag.querySelector("[data-booked-field-status]");
      if (statusEl) statusEl.setAttribute("data-booked-field-status", question.handle);
      const errorEl = frag.querySelector("[data-booked-field-error]");
      if (errorEl) errorEl.setAttribute("data-booked-field-error", question.handle);
      buildInput(frag, question);
      const answer = answers[question.handle];
      if (answer !== void 0) {
        if (question.type === "checkboxes" && Array.isArray(answer)) {
          for (const el of frag.querySelectorAll(`[data-booked-question="${question.handle}"]`)) {
            el.checked = answer.includes(el.value);
          }
        } else if (question.type === "radio") {
          for (const el of frag.querySelectorAll(`[data-booked-question="${question.handle}"]`)) {
            el.checked = el.value === answer;
          }
        } else if (question.type === "lightswitch") {
          const el = frag.querySelector(`[data-booked-question="${question.handle}"]`);
          if (el) el.checked = !!answer;
        } else if (question.type === "assets") {
          const text = fieldEl?.dataset.bookedUploadedText || "A file was uploaded.";
          setText(frag.querySelector(`[data-booked-field-status="${question.handle}"]`), text);
          setHidden(frag.querySelector(`[data-booked-field-status="${question.handle}"]`), false);
        } else {
          const el = frag.querySelector(`[data-booked-question="${question.handle}"]`);
          if (el) el.value = answer;
        }
      }
      container.appendChild(frag);
    }
    this._clearErrors(region);
  },
  /**
   * Upload the selected file for an `assets` question and record the
   * resulting asset id as its answer. A failed upload surfaces into that
   * question's own error slot, local to this one input — the customer can
   * retry without losing anything else they've filled in on the step.
   */
  async _handleUpload(region, wizard, el, question) {
    const file = el.files?.[0];
    const statusEl = qs(`[data-booked-field-status="${question.handle}"]`, region);
    const errorEl = qs(`[data-booked-field-error="${question.handle}"]`, region);
    if (!file) return;
    const fieldWrap = el.closest("[data-booked-uploading-text], [data-booked-uploaded-text]");
    setText(errorEl, "");
    setHidden(errorEl, true);
    el.disabled = true;
    setText(statusEl, fieldWrap?.dataset.bookedUploadingText || "Uploading\u2026");
    setHidden(statusEl, false);
    try {
      await wizard.uploadQuestionFile(question.handle, file);
      setText(statusEl, file.name);
    } catch (err) {
      el.value = "";
      setText(statusEl, "");
      setHidden(statusEl, true);
      if (errorEl) {
        setText(errorEl, err?.message || "Upload failed.");
        setHidden(errorEl, false);
      }
      el.setAttribute("aria-invalid", "true");
    } finally {
      el.disabled = false;
    }
  },
  _applyErrors(region, messages) {
    this._clearErrors(region);
    for (const [handle, message] of Object.entries(messages)) {
      const errorEl = qs(`[data-booked-field-error="${handle}"]`, region);
      const inputs = qsa(`[data-booked-question="${handle}"]`, region);
      for (const input of inputs) input.setAttribute("aria-invalid", "true");
      if (errorEl) {
        setText(errorEl, message);
        setHidden(errorEl, false);
      }
    }
  },
  _clearErrors(region) {
    for (const input of qsa("[data-booked-question]", region)) {
      input.removeAttribute("aria-invalid");
    }
    for (const errorEl of qsa("[data-booked-field-error]", region)) {
      setText(errorEl, "");
      setHidden(errorEl, true);
    }
  }
};

// src/web/js/ui/steps/card-list.js
function renderCardList(region, { template, list: list2, action, items, selectedId, fields = ["name", "price"] }) {
  const container = qs(`[data-booked-list="${list2}"]`, region);
  if (!container) return;
  container.replaceChildren();
  for (const item of items || []) {
    const frag = cloneTemplate(region, template);
    if (!frag) break;
    const card = frag.querySelector(`[data-booked-action="${action}"]`) || frag.firstElementChild;
    if (card) {
      card.setAttribute("data-booked-id", String(item.id));
      card.setAttribute("aria-pressed", "false");
    }
    for (const field of fields) {
      setText(frag.querySelector(`[data-booked-field="${field}"]`), item[field]);
    }
    container.appendChild(frag);
  }
  for (const card of qsa(`[data-booked-action="${action}"]`, region)) {
    card.setAttribute("aria-pressed", Number(card.getAttribute("data-booked-id")) === selectedId ? "true" : "false");
  }
}

// src/web/js/ui/steps/location.js
var locationStep = {
  render(region, wizard) {
    const { context } = wizard.getState();
    renderCardList(region, {
      template: "location-card",
      list: "locations",
      action: "select-location",
      items: context.locations,
      selectedId: context.locationId,
      fields: ["name"]
    });
  }
};

// src/web/js/ui/steps/employee.js
var employeeStep = {
  render(region, wizard) {
    const { context } = wizard.getState();
    renderCardList(region, {
      template: "employee-card",
      list: "employees",
      action: "select-employee",
      items: context.employees,
      selectedId: context.employeeId,
      fields: ["name", "bio"]
    });
  }
};

// src/web/js/ui/calendar.js
var DEFAULT_LABELS = {
  prevMonth: "Previous month",
  nextMonth: "Next month",
  weekdays: ["Mo", "Tu", "We", "Th", "Fr", "Sa", "Su"],
  weekdaysLong: ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"],
  months: [
    "January",
    "February",
    "March",
    "April",
    "May",
    "June",
    "July",
    "August",
    "September",
    "October",
    "November",
    "December"
  ]
};
function localeLabels(locale, firstDay) {
  if (!locale) return {};
  try {
    const longMonth = new Intl.DateTimeFormat(locale, { month: "long", timeZone: "UTC" });
    const longDay = new Intl.DateTimeFormat(locale, { weekday: "long", timeZone: "UTC" });
    const shortDay = new Intl.DateTimeFormat(locale, { weekday: "short", timeZone: "UTC" });
    const months = [];
    for (let m = 0; m < 12; m++) months.push(longMonth.format(new Date(Date.UTC(2021, m, 1))));
    const weekdays = [];
    const weekdaysLong = [];
    for (let i = 0; i < 7; i++) {
      const dow = (firstDay + i) % 7;
      const d = new Date(Date.UTC(2021, 7, 1 + dow));
      weekdays.push(shortDay.format(d));
      weekdaysLong.push(longDay.format(d));
    }
    return { months, weekdays, weekdaysLong };
  } catch {
    return {};
  }
}
function pad(n) {
  return String(n).padStart(2, "0");
}
function ymd(y, m, d) {
  return `${y}-${pad(m)}-${pad(d)}`;
}
function parse(str) {
  const [y, m, d] = str.split("-").map(Number);
  return { y, m, d };
}
function daysInMonth(y, m) {
  return new Date(y, m, 0).getDate();
}
function weekdayIndex(y, m, d, firstDay) {
  const js = new Date(y, m - 1, d).getDay();
  return (js - firstDay + 7) % 7;
}
function addDays(str, n) {
  const { y, m, d } = parse(str);
  const dt = new Date(y, m - 1, d + n);
  return ymd(dt.getFullYear(), dt.getMonth() + 1, dt.getDate());
}
var Calendar = class {
  /**
   * @param {Element} container
   * @param {Object} opts
   * @param {string} [opts.month]       initial 'YYYY-MM' (defaults to min or first available)
   * @param {string} [opts.min]         earliest selectable 'YYYY-MM-DD'
   * @param {string} [opts.max]         latest selectable 'YYYY-MM-DD'
   * @param {number} [opts.firstDay]    0=Sunday, 1=Monday (default 1)
   * @param {(date: string) => boolean} [opts.isAvailable]
   * @param {(date: string) => boolean} [opts.hasEvent]  marks a day with `data-has-event` (purely cosmetic; callers decide what "event" means)
   * @param {(date: string) => void} [opts.onSelect]
   * @param {(ym: {year:number, month:number}) => void} [opts.onMonthChange]
   * @param {Object} [opts.labels]
   */
  constructor(container, opts = {}) {
    if (!container) throw new Error("Calendar: container is required");
    this._el = container;
    this._min = opts.min ?? null;
    this._max = opts.max ?? null;
    this._firstDay = opts.firstDay ?? 1;
    this._isAvailable = typeof opts.isAvailable === "function" ? opts.isAvailable : () => true;
    this._hasEvent = typeof opts.hasEvent === "function" ? opts.hasEvent : null;
    this._onSelect = opts.onSelect ?? (() => {
    });
    this._onMonthChange = opts.onMonthChange ?? (() => {
    });
    this._labels = { ...DEFAULT_LABELS, ...localeLabels(opts.locale, opts.firstDay ?? 1), ...opts.labels ?? {} };
    this._mode = opts.mode === "range" ? "range" : "single";
    this._onRangeStart = opts.onRangeStart ?? (() => {
    });
    this._onRangeComplete = opts.onRangeComplete ?? (() => {
    });
    this._rangeStart = null;
    this._rangeEnd = null;
    this._selectingEnd = false;
    const start = opts.month ? parse(`${opts.month}-01`) : this._min ? parse(this._min) : parse(ymd(2026, 1, 1));
    this._year = start.y;
    this._month = start.m;
    this._selected = null;
    this._focused = ymd(this._year, this._month, 1);
    this._build();
    this.render();
  }
  // ---- public API ------------------------------------------------------
  setAvailability(fn) {
    this._isAvailable = typeof fn === "function" ? fn : () => true;
    this.render();
  }
  setSelected(date) {
    this._selected = date;
    if (date) {
      const { y, m } = parse(date);
      this._year = y;
      this._month = m;
      this._focused = date;
    }
    this.render();
  }
  get month() {
    return `${this._year}-${pad(this._month)}`;
  }
  destroy() {
    this._el.replaceChildren();
  }
  // ---- internal --------------------------------------------------------
  _clampToMonth(date) {
    const { y, m } = parse(date);
    if (y === this._year && m === this._month) return date;
    return ymd(this._year, this._month, 1);
  }
  _selectable(date) {
    if (this._min && date < this._min) return false;
    if (this._max && date > this._max) return false;
    return this._isAvailable(date);
  }
  _build() {
    this._el.replaceChildren();
    this._el.setAttribute("role", "group");
    const header = document.createElement("div");
    header.className = "booked-cal__header";
    this._prevBtn = document.createElement("button");
    this._prevBtn.type = "button";
    this._prevBtn.setAttribute("data-booked-cal", "prev");
    this._prevBtn.setAttribute("aria-label", this._labels.prevMonth);
    this._prevBtn.textContent = "\u2039";
    this._label = document.createElement("div");
    this._label.setAttribute("data-booked-cal", "label");
    this._label.setAttribute("aria-live", "polite");
    this._nextBtn = document.createElement("button");
    this._nextBtn.type = "button";
    this._nextBtn.setAttribute("data-booked-cal", "next");
    this._nextBtn.setAttribute("aria-label", this._labels.nextMonth);
    this._nextBtn.textContent = "\u203A";
    header.append(this._prevBtn, this._label, this._nextBtn);
    this._prevBtn.addEventListener("click", () => this._changeMonth(-1));
    this._nextBtn.addEventListener("click", () => this._changeMonth(1));
    this._grid = document.createElement("table");
    this._grid.setAttribute("role", "grid");
    this._grid.setAttribute("data-booked-cal", "grid");
    this._grid.addEventListener("keydown", (e) => this._onKeydown(e));
    this._grid.addEventListener("click", (e) => this._onClick(e));
    this._grid.addEventListener("focusin", (e) => {
      const c = e.target.closest && e.target.closest("[data-booked-date]");
      if (c) this._focused = c.getAttribute("data-booked-date");
    });
    this._el.append(header, this._grid);
  }
  _changeMonth(delta) {
    let m = this._month + delta;
    let y = this._year;
    if (m < 1) {
      m = 12;
      y -= 1;
    } else if (m > 12) {
      m = 1;
      y += 1;
    }
    this._year = y;
    this._month = m;
    this._focused = this._clampToMonth(this._focused);
    this.render();
    this._onMonthChange({ year: y, month: m });
  }
  render() {
    setText(this._label, `${this._labels.months[this._month - 1]} ${this._year}`);
    this._grid.replaceChildren();
    const thead = document.createElement("thead");
    const hrow = document.createElement("tr");
    for (let i = 0; i < 7; i++) {
      const th = document.createElement("th");
      th.scope = "col";
      th.setAttribute("role", "columnheader");
      const idx = (this._firstDay + i) % 7 === 0 ? 6 : (this._firstDay + i - 1) % 7;
      th.setAttribute("aria-label", this._labels.weekdaysLong[idx] ?? "");
      th.textContent = this._labels.weekdays[idx] ?? "";
      hrow.appendChild(th);
    }
    thead.appendChild(hrow);
    this._grid.appendChild(thead);
    const tbody = document.createElement("tbody");
    const total = daysInMonth(this._year, this._month);
    const lead = weekdayIndex(this._year, this._month, 1, this._firstDay);
    let row = document.createElement("tr");
    row.setAttribute("role", "row");
    for (let i = 0; i < lead; i++) row.appendChild(this._emptyCell());
    for (let d = 1; d <= total; d++) {
      if (row.children.length === 7) {
        tbody.appendChild(row);
        row = document.createElement("tr");
        row.setAttribute("role", "row");
      }
      row.appendChild(this._dayCell(ymd(this._year, this._month, d), d));
    }
    while (row.children.length < 7) row.appendChild(this._emptyCell());
    tbody.appendChild(row);
    this._grid.appendChild(tbody);
  }
  _emptyCell() {
    const td = document.createElement("td");
    td.setAttribute("role", "gridcell");
    td.setAttribute("aria-hidden", "true");
    return td;
  }
  _dayCell(date, dayNum) {
    const td = document.createElement("td");
    td.setAttribute("role", "gridcell");
    td.setAttribute("data-booked-date", date);
    td.textContent = String(dayNum);
    td.setAttribute("aria-label", `${dayNum} ${this._labels.months[this._month - 1]} ${this._year}`);
    const selectable = this._selectable(date);
    const isFocused = this._focused === date;
    let isSelected;
    if (this._mode === "range") {
      const isStart = this._rangeStart === date;
      const isEnd = this._rangeEnd === date;
      const inRange = this._rangeStart && this._rangeEnd && date > this._rangeStart && date < this._rangeEnd;
      isSelected = isStart || isEnd;
      if (isStart) td.setAttribute("data-range-start", "true");
      if (isEnd) td.setAttribute("data-range-end", "true");
      if (inRange) td.setAttribute("data-in-range", "true");
    } else {
      isSelected = this._selected === date;
      if (isSelected) td.setAttribute("data-selected", "true");
    }
    td.setAttribute("aria-selected", isSelected ? "true" : "false");
    if (!selectable) td.setAttribute("aria-disabled", "true");
    if (this._hasEvent && this._hasEvent(date)) td.setAttribute("data-has-event", "true");
    td.tabIndex = isFocused ? 0 : -1;
    return td;
  }
  _cellFor(date) {
    return this._grid.querySelector(`[data-booked-date="${date}"]`);
  }
  _focusDate(date, { changedMonth = false } = {}) {
    const { y, m } = parse(date);
    const crossed = y !== this._year || m !== this._month;
    this._focused = date;
    if (crossed) {
      this._year = y;
      this._month = m;
      this.render();
      if (!changedMonth) this._onMonthChange({ year: y, month: m });
    } else {
      for (const cell2 of this._grid.querySelectorAll("[data-booked-date]")) {
        cell2.tabIndex = cell2.getAttribute("data-booked-date") === date ? 0 : -1;
      }
    }
    const cell = this._cellFor(date);
    if (cell) cell.focus();
  }
  _onKeydown(e) {
    const current = this._focused;
    let next = null;
    switch (e.key) {
      case "ArrowRight":
        next = addDays(current, 1);
        break;
      case "ArrowLeft":
        next = addDays(current, -1);
        break;
      case "ArrowDown":
        next = addDays(current, 7);
        break;
      case "ArrowUp":
        next = addDays(current, -7);
        break;
      case "Home":
        next = addDays(current, -weekdayIndex(...Object.values(parse(current)), this._firstDay));
        break;
      case "End":
        next = addDays(current, 6 - weekdayIndex(...Object.values(parse(current)), this._firstDay));
        break;
      case "PageUp":
        next = this._shiftMonth(current, -1);
        break;
      case "PageDown":
        next = this._shiftMonth(current, 1);
        break;
      case "Enter":
      case " ":
        e.preventDefault();
        this._select(current);
        return;
      default:
        return;
    }
    if (next) {
      e.preventDefault();
      this._focusDate(next);
    }
  }
  _shiftMonth(date, delta) {
    const { y, m, d } = parse(date);
    let nm = m + delta;
    let ny = y;
    if (nm < 1) {
      nm = 12;
      ny -= 1;
    } else if (nm > 12) {
      nm = 1;
      ny += 1;
    }
    const clampedDay = Math.min(d, daysInMonth(ny, nm));
    return ymd(ny, nm, clampedDay);
  }
  _onClick(e) {
    const cell = e.target.closest("[data-booked-date]");
    if (cell) this._select(cell.getAttribute("data-booked-date"));
  }
  _select(date) {
    if (!this._selectable(date)) return;
    if (this._mode === "range") {
      this._selectRange(date);
      return;
    }
    this._selected = date;
    this._focused = date;
    this.render();
    const cell = this._cellFor(date);
    if (cell) cell.focus();
    this._onSelect(date);
  }
  _selectRange(date) {
    if (!this._selectingEnd || date < this._rangeStart) {
      this._rangeStart = date;
      this._rangeEnd = null;
      this._selectingEnd = true;
      this._focused = date;
      this.render();
      const cell2 = this._cellFor(date);
      if (cell2) cell2.focus();
      this._onRangeStart(date);
      return;
    }
    this._rangeEnd = date;
    this._selectingEnd = false;
    this._focused = date;
    this.render();
    const cell = this._cellFor(date);
    if (cell) cell.focus();
    this._onRangeComplete({ start: this._rangeStart, end: date });
  }
  /** Programmatically set the selected range (e.g. a fixed-day computed end). */
  setRange(start, end) {
    this._rangeStart = start;
    this._rangeEnd = end;
    this._selectingEnd = false;
    if (start) {
      const { y, m } = parse(start);
      this._year = y;
      this._month = m;
      this._focused = start;
    }
    this.render();
  }
  get rangeStart() {
    return this._rangeStart;
  }
  get rangeEnd() {
    return this._rangeEnd;
  }
};

// src/web/js/ui/steps/datetime.js
var state = /* @__PURE__ */ new WeakMap();
function pad2(n) {
  return String(n).padStart(2, "0");
}
function lastDayOfMonth(year, month) {
  return new Date(Date.UTC(year, month, 0)).getUTCDate();
}
function eventsEligible(wizard) {
  const { servicePreselected, services } = wizard.getState().context;
  return !!servicePreselected || Array.isArray(services) && services.length === 1;
}
function calendarLabels(wizard) {
  return {
    prevMonth: wizard.t("calendar.prevMonth"),
    nextMonth: wizard.t("calendar.nextMonth")
  };
}
function computeFixedEnd(startDate, durationDays) {
  const [y, m, d] = startDate.split("-").map(Number);
  const end = new Date(Date.UTC(y, m - 1, d));
  end.setUTCDate(end.getUTCDate() + Math.max(1, durationDays) - 1);
  return end.toISOString().slice(0, 10);
}
var datetimeStep = {
  mount(region, wizard) {
    const slotList = qs("[data-booked-slots]", region);
    const s = {
      calMap: {},
      eventsByDate: /* @__PURE__ */ new Map(),
      // 'YYYY-MM-DD' → EventDate[], single-slot calendar only
      availSet: /* @__PURE__ */ new Set(),
      validEndSet: /* @__PURE__ */ new Set(),
      pickingEnd: false,
      selectedDate: null,
      cal: null,
      calSig: null,
      qtyMax: 1,
      // capacity of the current selection
      qtyValue: 1,
      reacquire: null
      // (quantity) => Promise — re-locks the current selection
    };
    state.set(region, s);
    this._buildCalendar(region, wizard, s);
    if (slotList) {
      slotList.setAttribute("role", "listbox");
      delegate(slotList, "click", "[data-booked-time]", async (event, el) => {
        if (el.getAttribute("aria-disabled") === "true") return;
        const time = el.getAttribute("data-booked-time");
        const res = await wizard.selectSlot({ date: s.selectedDate, time, quantity: 1 });
        if (res && res.acquired) {
          for (const opt of slotList.querySelectorAll('[role="option"]')) {
            opt.setAttribute("aria-selected", opt.getAttribute("data-booked-time") === time ? "true" : "false");
          }
          s.qtyMax = Number(el.getAttribute("data-booked-capacity")) || 1;
          s.qtyValue = 1;
          s.reacquire = (quantity) => wizard.selectSlot({ date: s.selectedDate, time, quantity });
          this._renderQuantity(region, s);
        }
      });
      delegate(slotList, "click", "[data-booked-event-id]", async (event, el) => {
        if (el.getAttribute("aria-disabled") === "true") return;
        const id = Number(el.getAttribute("data-booked-event-id"));
        if (!Number.isInteger(id)) return;
        const res = await wizard.selectEventDate(id, { quantity: 1 });
        if (res && (res.acquired || res.bestEffort)) {
          for (const opt of slotList.querySelectorAll('[role="option"]')) {
            opt.setAttribute(
              "aria-selected",
              opt.getAttribute("data-booked-event-id") === String(id) ? "true" : "false"
            );
          }
          const evt = (s.eventsByDate.get(s.selectedDate) || []).find((e) => e.id === id);
          s.qtyMax = evt && evt.remainingCapacity > 1 ? evt.remainingCapacity : 1;
          s.qtyValue = 1;
          s.reacquire = (quantity) => wizard.selectEventDate(id, { quantity });
          this._renderQuantity(region, s);
        }
      });
    }
    delegate(region, "click", '[data-booked-action="qty-increment"]', () => this._adjustQuantity(region, s, 1));
    delegate(region, "click", '[data-booked-action="qty-decrement"]', () => this._adjustQuantity(region, s, -1));
    const waitlist = qs("[data-booked-waitlist]", region);
    if (waitlist) {
      delegate(region, "click", '[data-booked-action="join-waitlist"]', async (event) => {
        event.preventDefault();
        const val = (f) => {
          const el = qs(`[data-booked-waitlist] [data-booked-field="${f}"]`, region);
          return el ? el.value : "";
        };
        const { context } = wizard.getState();
        const res = await wizard.joinWaitlist({
          serviceId: context.serviceId,
          employeeId: context.employeeId,
          locationId: context.locationId,
          preferredDate: s.selectedDate,
          userName: val("name"),
          userEmail: val("email"),
          userPhone: val("phone")
        });
        if (res && res.ok) {
          setHidden(qs("[data-booked-waitlist-form]", region), true);
          setHidden(qs("[data-booked-waitlist-success]", region), false);
        }
      });
    }
  },
  /** (Re)build the calendar for the current service type when it changes. */
  _buildCalendar(region, wizard, s) {
    const calContainer = qs("[data-booked-calendar]", region);
    if (!calContainer) return;
    const { context } = wizard.getState();
    const isDay = !!context.isDayService;
    const isFlexible = !!context.isFlexibleDayService;
    const sig = `${context.serviceId}:${isDay ? isFlexible ? "flex" : "fixed" : "single"}`;
    if (s.calSig === sig && s.cal) return;
    s.calSig = sig;
    const now = /* @__PURE__ */ new Date();
    const initialMonth = calContainer.getAttribute("data-booked-initial-month") || `${now.getFullYear()}-${pad2(now.getMonth() + 1)}`;
    const [iy, im] = initialMonth.split("-").map(Number);
    if (isDay) {
      this._buildDayCalendar(region, wizard, s, calContainer, initialMonth, iy, im, isFlexible);
    } else {
      this._buildSingleCalendar(region, wizard, s, calContainer, initialMonth, iy, im);
    }
  },
  _buildSingleCalendar(region, wizard, s, calContainer, initialMonth, iy, im) {
    const isAvailable = (date) => s.calMap[date] && s.calMap[date].isBookable === true || s.eventsByDate.has(date);
    const cal = new Calendar(calContainer, {
      month: initialMonth,
      mode: "single",
      locale: wizard.getState()?.context?.locale,
      labels: calendarLabels(wizard),
      isAvailable,
      hasEvent: (date) => s.eventsByDate.has(date),
      onMonthChange: async ({ year, month }) => {
        const [map, eventsUpdated] = await Promise.all([
          wizard.loadCalendar({ year, month }),
          this._loadEventsForMonth(wizard, s, year, month)
        ]);
        if (map) s.calMap = map;
        if (map || eventsUpdated) cal.setAvailability(isAvailable);
      },
      onSelect: async (date) => {
        s.selectedDate = date;
        this._clearSlots(region, s);
        const res = await wizard.loadSlots({ date });
        if (res) {
          s.waitlistAvailable = res.waitlistAvailable;
          this._renderSlots(region, res.slots, s.eventsByDate.get(date) || [], s, wizard);
        }
      }
    });
    s.cal = cal;
    Promise.all([wizard.loadCalendar({ year: iy, month: im }), this._loadEventsForMonth(wizard, s, iy, im)]).then(
      ([map, eventsUpdated]) => {
        if (map) s.calMap = map;
        if (map || eventsUpdated) cal.setAvailability(isAvailable);
      }
    );
  },
  /**
   * Load event dates for a month into `s.eventsByDate` ('YYYY-MM-DD' → EventDate[]),
   * kept only when they match the currently selected location (or have none) and
   * still have a spot — a sold-out event must not keep a day looking bookable,
   * same as a fully-booked regular day reports `isBookable: false` server-side
   * (AvailabilityService::filterByCapacity). The merged calendar offers no
   * per-event waitlist, so there is nothing useful left to show once it's full.
   * Leaves the map untouched on a superseded/failed request, same as `loadCalendar`
   * — and returns false then, so the caller knows not to force a re-render.
   *
   * A location-less event always passes the location check; a located event
   * needs an exact match, which correctly excludes it when the wizard has no
   * selected location at all (a zero-location service never sets one) rather
   * than letting every location's events leak in.
   *
   * Skips the request entirely when the customer explicitly picked this
   * service from a list of several — see `eventsEligible`.
   */
  async _loadEventsForMonth(wizard, s, year, month) {
    if (!eventsEligible(wizard)) {
      if (s.eventsByDate.size === 0) return false;
      s.eventsByDate = /* @__PURE__ */ new Map();
      return true;
    }
    const dateFrom = `${year}-${pad2(month)}-01`;
    const dateTo = `${year}-${pad2(month)}-${pad2(lastDayOfMonth(year, month))}`;
    const events = await wizard.loadEventDates({ dateFrom, dateTo });
    if (events === null) return false;
    const locationId = wizard.getState().context.locationId;
    const byDate = /* @__PURE__ */ new Map();
    for (const evt of events) {
      if (evt.isFullyBooked) continue;
      if (evt.locationId != null && evt.locationId !== locationId) continue;
      if (!byDate.has(evt.date)) byDate.set(evt.date, []);
      byDate.get(evt.date).push(evt);
    }
    s.eventsByDate = byDate;
    return true;
  },
  _buildDayCalendar(region, wizard, s, calContainer, initialMonth, iy, im, isFlexible) {
    const startAvailability = (d) => s.availSet.has(d);
    const applyStartAvailability = () => {
      s.pickingEnd = false;
      s.cal.setAvailability(startAvailability);
    };
    const cal = new Calendar(calContainer, {
      month: initialMonth,
      mode: "range",
      locale: wizard.getState()?.context?.locale,
      labels: calendarLabels(wizard),
      isAvailable: (date) => s.pickingEnd ? s.validEndSet.has(date) : s.availSet.has(date),
      onMonthChange: async ({ year, month }) => {
        const dates = await wizard.loadDates({ month: `${year}-${pad2(month)}` });
        if (dates) {
          s.availSet = new Set(dates);
          if (!s.pickingEnd) cal.setAvailability(startAvailability);
        }
      },
      onRangeStart: async (start) => {
        s.selectedDate = start;
        if (!isFlexible) {
          const duration = wizard.getState().context.selectedService?.duration || 1;
          const end = computeFixedEnd(start, duration);
          cal.setRange(start, end);
          await wizard.selectRange({ startDate: start, endDate: end });
          await this._offerRangeQuantity(region, s, wizard, start, end);
          return;
        }
        s.pickingEnd = true;
        s.reacquire = null;
        this._renderQuantity(region, s);
        const ends = await wizard.loadEndDates({ startDate: start });
        s.validEndSet = new Set(ends || []);
        cal.setAvailability((d) => s.validEndSet.has(d));
      },
      onRangeComplete: async ({ start, end }) => {
        await wizard.selectRange({ startDate: start, endDate: end });
        applyStartAvailability();
        await this._offerRangeQuantity(region, s, wizard, start, end);
      }
    });
    s.cal = cal;
    const list2 = qs("[data-booked-slots]", region);
    if (list2) list2.replaceChildren();
    wizard.loadDates({ month: `${iy}-${pad2(im)}` }).then((dates) => {
      if (dates) {
        s.availSet = new Set(dates);
        cal.setAvailability(startAvailability);
      }
    });
  },
  render(region, wizard) {
    const s = state.get(region);
    if (!s) return;
    this._buildCalendar(region, wizard, s);
    const { context } = wizard.getState();
    if (!context.isDayService && context.date && s.cal && s.selectedDate !== context.date) {
      s.cal.setSelected(context.date);
      s.selectedDate = context.date;
    }
  },
  /** After a range is booked, show the quantity picker when the range capacity > 1. */
  async _offerRangeQuantity(region, s, wizard, startDate, endDate) {
    const cap = await wizard.loadRangeCapacity({ startDate, endDate });
    s.qtyMax = cap && cap.remainingCapacity ? cap.remainingCapacity : 1;
    s.qtyValue = 1;
    s.reacquire = (quantity) => wizard.selectRange({ startDate, endDate, quantity });
    this._renderQuantity(region, s);
  },
  /** Reflect the quantity picker (shown only when the selection's capacity > 1). */
  _renderQuantity(region, s) {
    const box = qs("[data-booked-slot-quantity]", region);
    if (!box) return;
    const active = !!s.reacquire && s.qtyMax > 1;
    setHidden(box, !active);
    if (!active) return;
    setText(qs("[data-booked-slot-qty-value]", region), s.qtyValue);
    const dec = qs('[data-booked-action="qty-decrement"]', region);
    const inc = qs('[data-booked-action="qty-increment"]', region);
    if (dec) dec.disabled = s.qtyValue <= 1;
    if (inc) inc.disabled = s.qtyValue >= s.qtyMax;
  },
  /** Change the selection quantity within [1, capacity] and re-lock at the new count. */
  async _adjustQuantity(region, s, delta) {
    if (!s.reacquire) return;
    const next = Math.min(s.qtyMax, Math.max(1, s.qtyValue + delta));
    if (next === s.qtyValue) return;
    s.qtyValue = next;
    this._renderQuantity(region, s);
    await s.reacquire(next);
  },
  /** Wipe the slot/event list, quantity picker, and waitlist panel for the day just left. */
  _clearSlots(region, s) {
    const list2 = qs("[data-booked-slots]", region);
    if (list2) list2.replaceChildren();
    s.reacquire = null;
    this._renderQuantity(region, s);
    const waitlist = qs("[data-booked-waitlist]", region);
    if (waitlist) setHidden(waitlist, true);
  },
  _renderSlots(region, slots, events, s, wizard) {
    const list2 = qs("[data-booked-slots]", region);
    if (!list2) return;
    this._clearSlots(region, s);
    const mixed = events.length > 0 && slots.length > 0;
    const selectedEventId = wizard.getState().context.eventDateId;
    if (events.length > 0) {
      if (mixed) list2.appendChild(this._groupHeading(wizard.t("slot.eventsHeading")));
      for (const evt of events) {
        list2.appendChild(this._eventOption(evt, selectedEventId, wizard));
      }
    }
    if (slots.length > 0) {
      if (mixed) {
        const divider = document.createElement("hr");
        divider.className = "booked-slots__divider";
        divider.setAttribute("aria-hidden", "true");
        list2.appendChild(divider);
      }
      const serviceName = wizard.getState().context.selectedService?.title;
      const timesHeading = serviceName ? wizard.t("slot.timesHeadingForService", { service: serviceName }) : wizard.t("slot.timesHeading");
      list2.appendChild(this._groupHeading(timesHeading));
    }
    const selectedTime = wizard.getState().context.time;
    for (const slot of slots) {
      const opt = document.createElement("button");
      opt.type = "button";
      opt.setAttribute("role", "option");
      opt.setAttribute("data-booked-time", slot.time);
      const cap = slot.availableCapacity;
      const unavailable = cap != null && cap < 1;
      if (cap != null) opt.setAttribute("data-booked-capacity", String(cap));
      opt.setAttribute("aria-selected", slot.time === selectedTime ? "true" : "false");
      if (unavailable) opt.setAttribute("aria-disabled", "true");
      opt.textContent = slot.time;
      if (cap != null && cap > 1) {
        const seats = document.createElement("span");
        seats.className = "booked-slot__seats";
        seats.setAttribute("data-booked-slot-seats", "");
        seats.textContent = wizard.t("slot.seatsAvailable", { count: cap });
        opt.appendChild(seats);
      }
      list2.appendChild(opt);
    }
    const waitlist = qs("[data-booked-waitlist]", region);
    if (waitlist) {
      const offer = slots.length === 0 && !!s.waitlistAvailable;
      setHidden(waitlist, !offer);
      if (offer) {
        setHidden(qs("[data-booked-waitlist-form]", region), false);
        setHidden(qs("[data-booked-waitlist-success]", region), true);
      }
    }
  },
  /** Build one event option for the slot listbox — visually and semantically distinct from a time slot. */
  _eventOption(evt, selectedEventId, wizard) {
    const opt = document.createElement("button");
    opt.type = "button";
    opt.setAttribute("role", "option");
    opt.setAttribute("data-booked-event-id", String(evt.id));
    opt.setAttribute("aria-selected", evt.id === selectedEventId ? "true" : "false");
    if (evt.isFullyBooked) opt.setAttribute("aria-disabled", "true");
    const badge = document.createElement("span");
    badge.className = "booked-slot__event-badge";
    badge.textContent = wizard.t("slot.eventLabel");
    opt.appendChild(badge);
    const title = document.createElement("span");
    title.className = "booked-slot__event-title";
    title.textContent = evt.title || "";
    opt.appendChild(title);
    const time = document.createElement("span");
    time.className = "booked-slot__event-time";
    time.textContent = evt.formattedTimeRange || evt.startTime || "";
    opt.appendChild(time);
    return opt;
  },
  /**
   * A purely visual label between the event and time groups in the slot
   * listbox. `aria-hidden` because a listbox's accessible children are its
   * options — a stray labeled node between them is not a standard listbox
   * grouping construct, so screen-reader users get the same list a plain
   * reading of the options already gives them, not a confusing extra stop.
   */
  _groupHeading(text) {
    const h = document.createElement("div");
    h.className = "booked-slots__group-heading";
    h.setAttribute("aria-hidden", "true");
    h.textContent = text;
    return h;
  }
};

// src/web/js/ui/steps/event-date.js
var state2 = /* @__PURE__ */ new WeakMap();
var eventDateStep = {
  mount(region, wizard) {
    const s = { qtyValue: 1, qtyMax: 1 };
    state2.set(region, s);
    const adjust = async (delta) => {
      const selectedId = wizard.getState().context.eventDateId;
      if (selectedId == null) return;
      const next = Math.min(s.qtyMax, Math.max(1, s.qtyValue + delta));
      if (next === s.qtyValue) return;
      s.qtyValue = next;
      this._renderQuantity(region, s);
      await wizard.selectEventDate(selectedId, { quantity: next });
    };
    region.addEventListener("click", (event) => {
      const inc = event.target.closest('[data-booked-action="qty-increment"]');
      const dec = event.target.closest('[data-booked-action="qty-decrement"]');
      if (inc && region.contains(inc)) adjust(1);
      else if (dec && region.contains(dec)) adjust(-1);
    });
    delegate(region, "click", '[data-booked-action="waitlist-event"]', (event, el) => {
      event.preventDefault();
      const id = Number(el.getAttribute("data-booked-id"));
      if (!Number.isInteger(id)) return;
      s.waitlistEventId = id;
      const wl = qs("[data-booked-waitlist]", region);
      if (!wl) return;
      setText(qs("[data-booked-waitlist-event]", region), el.querySelector('[data-booked-field="title"]')?.textContent ?? "");
      setHidden(qs("[data-booked-waitlist-form]", region), false);
      setHidden(qs("[data-booked-waitlist-success]", region), true);
      setHidden(wl, false);
      qs('[data-booked-waitlist] [data-booked-field="name"]', region)?.focus();
    });
    delegate(region, "click", '[data-booked-action="join-waitlist"]', async (event) => {
      event.preventDefault();
      if (s.waitlistEventId == null) return;
      const val = (f) => {
        const el = qs(`[data-booked-waitlist] [data-booked-field="${f}"]`, region);
        return el ? el.value : "";
      };
      const res = await wizard.joinWaitlist({
        eventDateId: s.waitlistEventId,
        userName: val("name"),
        userEmail: val("email"),
        userPhone: val("phone")
      });
      if (res && res.ok) {
        setHidden(qs("[data-booked-waitlist-form]", region), true);
        setHidden(qs("[data-booked-waitlist-success]", region), false);
      }
    });
    wizard.loadEventDates().then(() => this.render(region, wizard));
  },
  render(region, wizard) {
    const list2 = qs('[data-booked-list="events"]', region);
    if (!list2) return;
    const { context } = wizard.getState();
    const events = context.eventDates || [];
    const selectedId = context.eventDateId;
    const currencySymbol = context.commerce?.currencySymbol;
    list2.replaceChildren();
    for (const event of events) {
      const frag = cloneTemplate(region, "event-card");
      if (!frag) break;
      const card = frag.querySelector('[data-booked-action="select-event"]') || frag.firstElementChild;
      if (card) {
        card.setAttribute("data-booked-id", String(event.id));
        card.setAttribute("aria-pressed", "false");
        if (event.isFullyBooked) {
          card.setAttribute("data-booked-action", "waitlist-event");
          card.setAttribute("data-booked-soldout", "true");
        }
      }
      setText(frag.querySelector('[data-booked-field="title"]'), event.title);
      setText(frag.querySelector('[data-booked-field="date"]'), event.formattedDate ?? event.date);
      setText(frag.querySelector('[data-booked-field="time"]'), event.formattedTimeRange ?? event.startTime);
      setText(frag.querySelector('[data-booked-field="capacity"]'), event.remainingCapacity);
      setText(frag.querySelector('[data-booked-field="price"]'), formatPrice(event.price, currencySymbol));
      setHidden(frag.querySelector("[data-booked-waitlist-hint]"), !event.isFullyBooked);
      list2.appendChild(frag);
    }
    for (const card of qsa('[data-booked-action="select-event"]', region)) {
      card.setAttribute("aria-pressed", Number(card.getAttribute("data-booked-id")) === selectedId ? "true" : "false");
    }
    setHidden(qs("[data-booked-events-empty]", region), events.length > 0);
    const s = state2.get(region);
    if (s) {
      const selected = context.selectedEvent;
      s.qtyMax = selected && selected.remainingCapacity > 1 ? selected.remainingCapacity : 1;
      s.qtyValue = Math.min(s.qtyValue, s.qtyMax);
      if (selectedId == null) s.qtyValue = 1;
      this._renderQuantity(region, s);
    }
  },
  /** Reflect the event quantity picker (shown only when capacity > 1). */
  _renderQuantity(region, s) {
    const box = qs("[data-booked-event-quantity]", region);
    if (!box) return;
    const active = s.qtyMax > 1;
    setHidden(box, !active);
    if (!active) return;
    setText(qs("[data-booked-event-qty-value]", region), s.qtyValue);
    const dec = qs('[data-booked-event-quantity] [data-booked-action="qty-decrement"]', region);
    const inc = qs('[data-booked-event-quantity] [data-booked-action="qty-increment"]', region);
    if (dec) dec.disabled = s.qtyValue <= 1;
    if (inc) inc.disabled = s.qtyValue >= s.qtyMax;
  }
};

// src/web/js/ui/steps/customer-info.js
var FIELDS = ["name", "email", "phone", "notes"];
var cleanups2 = /* @__PURE__ */ new WeakMap();
var customerInfoStep = {
  mount(region, wizard) {
    const offInput = delegate(region, "input", "[data-booked-field]", (event, el) => {
      const field = el.getAttribute("data-booked-field");
      if (FIELDS.includes(field)) wizard.setCustomer({ [field]: el.value });
    });
    const offError = wizard.on("error", (payload) => {
      if (!payload || payload.code !== "validation" || !payload.messages) return;
      this._applyErrors(region, payload.messages);
    });
    cleanups2.set(region, () => {
      offInput();
      offError();
    });
  },
  unmount(region) {
    const off = cleanups2.get(region);
    if (off) {
      off();
      cleanups2.delete(region);
    }
  },
  render(region, wizard) {
    const { context } = wizard.getState();
    for (const field of FIELDS) {
      const input = qs(`[data-booked-field="${field}"]`, region);
      if (input && document.activeElement !== input) input.value = context.customer?.[field] ?? "";
    }
    this._clearErrors(region);
  },
  _applyErrors(region, messages) {
    this._clearErrors(region);
    for (const [field, message] of Object.entries(messages)) {
      const input = qs(`[data-booked-field="${field}"]`, region);
      const errorEl = qs(`[data-booked-field-error="${field}"]`, region);
      if (input) {
        input.setAttribute("aria-invalid", "true");
        if (errorEl && errorEl.id) input.setAttribute("aria-describedby", errorEl.id);
      }
      if (errorEl) {
        setText(errorEl, message);
        setHidden(errorEl, false);
      }
    }
  },
  _clearErrors(region) {
    for (const input of qsa("[data-booked-field]", region)) {
      input.removeAttribute("aria-invalid");
    }
    for (const errorEl of qsa("[data-booked-field-error]", region)) {
      setText(errorEl, "");
      setHidden(errorEl, true);
    }
  }
};

// src/web/js/ui/steps/review.js
function setRow(region, key, value) {
  const dd = qs(`[data-booked-summary="${key}"]`, region);
  if (!dd) return;
  const empty = value === null || value === void 0 || value === "";
  setText(dd, empty ? "" : value);
  setHidden(dd, empty);
  const dt = dd.previousElementSibling;
  if (dt && dt.tagName === "DT") setHidden(dt, empty);
}
var reviewStep = {
  render(region, wizard) {
    const { context } = wizard.getState();
    const svc = context.selectedService || {};
    const evt = context.selectedEvent || null;
    const currencySymbol = context.commerce?.currencySymbol;
    setRow(region, "service", evt ? evt.title ?? "" : svc.title ?? "");
    setRow(region, "employee", evt ? "" : context.selectedEmployee?.name ?? "");
    const evtLocationName = evt?.locationId != null ? (context.locations || []).find((l) => l.id === evt.locationId)?.name ?? "" : "";
    setRow(region, "location", evt ? evtLocationName : context.selectedLocation?.name ?? "");
    const isRange = context.isDayService && context.endDate;
    setRow(region, "date", isRange ? "" : context.date ?? (evt ? evt.formattedDate ?? evt.date ?? "" : ""));
    setRow(region, "time", isRange ? "" : context.time ?? (evt ? evt.formattedTimeRange ?? evt.startTime ?? "" : ""));
    setRow(region, "date-range", isRange ? `${context.date} \u2013 ${context.endDate}` : "");
    setRow(region, "duration", isRange ? context.durationDays : "");
    setRow(region, "quantity", evt || context.quantity > 1 ? context.quantity : "");
    setRow(region, "extras-total", context.extrasTotal > 0 ? formatPrice(context.extrasTotal, currencySymbol) : "");
    setRow(region, "customer-name", context.customer?.name ?? "");
    setRow(region, "customer-email", context.customer?.email ?? "");
    setRow(region, "total", context.totalPrice > 0 ? formatPrice(context.totalPrice, currencySymbol) : "");
    const paymentNotice = qs("[data-booked-payment-notice]", region);
    if (paymentNotice) setHidden(paymentNotice, !context.requiresPayment);
  }
};

// src/web/js/ui/steps/success.js
function setRow2(region, key, value) {
  const dd = qs(`[data-booked-summary="${key}"]`, region);
  if (!dd) return;
  const empty = value === null || value === void 0 || value === "";
  setText(dd, empty ? "" : value);
  setHidden(dd, empty);
  const dt = dd.previousElementSibling;
  if (dt && dt.tagName === "DT") setHidden(dt, empty);
}
var successStep = {
  render(region, wizard) {
    const { context } = wizard.getState();
    const r = context.reservation || {};
    setText(qs('[data-booked-summary="status"]', region), r.statusLabel ?? r.status ?? "");
    setText(qs('[data-booked-summary="booking-id"]', region), r.id ?? r.reference ?? "");
    const evt = context.selectedEvent;
    const appointment = r.formattedDateTime ?? (context.isDayService && context.endDate ? `${context.date} \u2013 ${context.endDate}` : [context.date ?? evt?.formattedDate ?? evt?.date, context.time ?? evt?.formattedTimeRange ?? evt?.startTime].filter(Boolean).join(" "));
    setText(qs('[data-booked-summary="appointment"]', region), appointment);
    setRow2(region, "quantity", evt || context.quantity > 1 ? context.quantity : "");
    setText(qs('[data-booked-summary="customer-email"]', region), context.customer?.email ?? "");
  }
};

// src/web/js/ui/steps/manage.js
var cleanups3 = /* @__PURE__ */ new WeakMap();
var state3 = /* @__PURE__ */ new WeakMap();
function pad3(n) {
  return String(n).padStart(2, "0");
}
function calendarLabels2(wizard) {
  return {
    prevMonth: wizard.t("calendar.prevMonth"),
    nextMonth: wizard.t("calendar.nextMonth")
  };
}
var manageStep = {
  mount(region, wizard) {
    const s = { cal: null, calMap: {}, selectedDate: null, selected: null };
    state3.set(region, s);
    const rerender = () => this.render(region, wizard);
    const offs = [
      wizard.on("manage:loaded", rerender),
      wizard.on("manage:updated", rerender),
      wizard.on("manage:cancelled", rerender),
      delegate(region, "click", "[data-booked-reschedule-slot]", (e, el) => {
        this._selectSlot(region, s, el);
      }),
      delegate(region, "click", '[data-booked-action="manage-reschedule-submit"]', async (e, el) => {
        if (!s.selected || el.disabled) return;
        el.disabled = true;
        const result = await wizard.manageReschedule(s.selected);
        if (!result.ok) el.disabled = false;
      })
    ];
    cleanups3.set(region, () => {
      offs.forEach((off) => off());
      s.cal?.destroy();
    });
  },
  unmount(region) {
    const off = cleanups3.get(region);
    if (off) {
      off();
      cleanups3.delete(region);
    }
    state3.delete(region);
  },
  render(region, wizard) {
    const r = wizard.getState().context.reservation;
    if (!r) return;
    setText(qs('[data-booked-manage="service"]', region), r.serviceName);
    setText(qs('[data-booked-manage="datetime"]', region), r.formattedDateTime);
    setText(qs('[data-booked-manage="status"]', region), r.statusLabel);
    setText(qs('[data-booked-manage="quantity"]', region), r.quantity);
    setText(qs('[data-booked-manage="customer"]', region), r.customerName);
    const cancelled = r.status === "cancelled";
    setHidden(qs("[data-booked-manage-actions]", region), cancelled || !r.canCancel);
    setHidden(qs("[data-booked-manage-cancelled]", region), !cancelled);
    const dec = qs('[data-booked-action="manage-reduce"]', region);
    if (dec) dec.disabled = !(r.quantity > 1);
    const reschedulePanel = qs("[data-booked-manage-reschedule]", region);
    if (reschedulePanel) {
      setHidden(reschedulePanel, !r.canReschedule);
      if (r.canReschedule) this._ensureCalendar(region, wizard, reschedulePanel);
    }
    const s = state3.get(region);
    if (s && s.lastDateTime != null && s.lastDateTime !== r.formattedDateTime) {
      this._resetPicker(region, s);
    }
    if (s) s.lastDateTime = r.formattedDateTime;
  },
  /** Builds the reschedule calendar once; a re-render after a successful
   * reschedule reuses it rather than rebuilding, so the panel just shows the
   * new current month with the slot list cleared. */
  _ensureCalendar(region, wizard, panel) {
    const s = state3.get(region);
    if (s.cal) return;
    const calContainer = qs("[data-booked-manage-reschedule-calendar]", panel);
    if (!calContainer) return;
    const isAvailable = (date) => s.calMap[date]?.isBookable === true;
    const now = /* @__PURE__ */ new Date();
    const initialMonth = calContainer.getAttribute("data-booked-initial-month") || `${now.getFullYear()}-${pad3(now.getMonth() + 1)}`;
    const [iy, im] = initialMonth.split("-").map(Number);
    const cal = new Calendar(calContainer, {
      month: initialMonth,
      mode: "single",
      locale: wizard.getState()?.context?.locale,
      labels: calendarLabels2(wizard),
      isAvailable,
      onMonthChange: async ({ year, month }) => {
        const map = await wizard.manageLoadCalendar({ year, month });
        if (map) {
          s.calMap = map;
          cal.setAvailability(isAvailable);
        }
      },
      onSelect: async (date) => {
        s.selectedDate = date;
        s.selected = null;
        this._setSubmitEnabled(region, false);
        const res = await wizard.manageLoadSlots({ date });
        this._renderSlots(region, res ? res.slots : []);
      }
    });
    s.cal = cal;
    wizard.manageLoadCalendar({ year: iy, month: im }).then((map) => {
      if (map) {
        s.calMap = map;
        cal.setAvailability(isAvailable);
      }
    });
  },
  /** Collapses the picker back to its unopened state: no day selected, no
   * slots shown, submit disabled. Used after a reschedule succeeds. */
  _resetPicker(region, s) {
    const list2 = qs("[data-booked-manage-reschedule-slots]", region);
    const empty = qs("[data-booked-manage-reschedule-empty]", region);
    list2?.replaceChildren();
    setHidden(empty, true);
    s.selected = null;
    s.selectedDate = null;
    this._setSubmitEnabled(region, false);
    s.cal?.setSelected(null);
  },
  _renderSlots(region, slots) {
    const list2 = qs("[data-booked-manage-reschedule-slots]", region);
    const empty = qs("[data-booked-manage-reschedule-empty]", region);
    if (!list2) return;
    list2.replaceChildren();
    setHidden(empty, slots.length > 0);
    for (const slot of slots) {
      const cap = slot.availableCapacity;
      const unavailable = cap != null && cap < 1;
      const opt = document.createElement("button");
      opt.type = "button";
      opt.setAttribute("role", "option");
      opt.setAttribute("data-booked-reschedule-slot", "");
      opt.setAttribute("data-booked-reschedule-start", slot.time);
      opt.setAttribute("data-booked-reschedule-end", slot.endTime ?? "");
      opt.setAttribute("aria-selected", "false");
      if (unavailable) opt.setAttribute("aria-disabled", "true");
      opt.textContent = slot.time;
      list2.appendChild(opt);
    }
  },
  _selectSlot(region, s, el) {
    if (el.getAttribute("aria-disabled") === "true") return;
    const list2 = el.closest("[data-booked-manage-reschedule-slots]");
    for (const opt of list2.querySelectorAll("[data-booked-reschedule-slot]")) {
      opt.setAttribute("aria-selected", opt === el ? "true" : "false");
    }
    s.selected = {
      date: s.selectedDate,
      startTime: el.getAttribute("data-booked-reschedule-start"),
      endTime: el.getAttribute("data-booked-reschedule-end")
    };
    this._setSubmitEnabled(region, true);
  },
  _setSubmitEnabled(region, enabled) {
    const btn = qs('[data-booked-action="manage-reschedule-submit"]', region);
    if (btn) btn.disabled = !enabled;
  }
};

// src/web/js/ui/steps/payment.js
var STRIPE_JS_SRC = "https://js.stripe.com/v3/";
var stripeJsPromise = null;
function loadStripeJs(win) {
  const w = win || (typeof window !== "undefined" ? window : null);
  if (!w || !w.document) return Promise.reject(new Error("Stripe.js requires a browser"));
  if (w.Stripe) return Promise.resolve(w.Stripe);
  if (stripeJsPromise) return stripeJsPromise;
  stripeJsPromise = new Promise((resolve, reject) => {
    let script = w.document.querySelector("script[data-booked-stripe-js]");
    if (!script) {
      script = w.document.createElement("script");
      script.src = STRIPE_JS_SRC;
      script.async = true;
      script.setAttribute("data-booked-stripe-js", "");
      (w.document.head || w.document.body).appendChild(script);
    }
    const finish = () => w.Stripe ? resolve(w.Stripe) : reject(new Error("Stripe.js loaded without a global"));
    const fail = () => {
      script.remove();
      stripeJsPromise = null;
      reject(new Error("Stripe.js failed to load"));
    };
    script.addEventListener("load", finish);
    script.addEventListener("error", fail);
  });
  return stripeJsPromise;
}
function createPaymentStep(opts = {}) {
  const pollDelayMs = opts.pollDelayMs ?? 1500;
  const maxPolls = opts.maxPolls ?? 8;
  const getWin = () => opts.win || (typeof window !== "undefined" ? window : null);
  const wait = (ms) => new Promise((resolve) => {
    const w = getWin();
    (w && w.setTimeout ? w.setTimeout : setTimeout)(resolve, ms);
  });
  const state4 = { stripe: null, elements: null, started: false, paying: false };
  return {
    async mount(region, wizard) {
      const t = (k, p) => wizard.t(k, p);
      const els = {
        status: qs("[data-booked-payment-status]", region),
        error: qs("[data-booked-payment-error]", region),
        pay: qs('[data-booked-action="pay"]', region),
        target: qs("[data-booked-payment-element]", region)
      };
      const showError = (msg) => {
        if (els.error) {
          setText(els.error, msg);
          setHidden(els.error, false);
        }
      };
      const clearError = () => {
        if (els.error) {
          setText(els.error, "");
          setHidden(els.error, true);
        }
      };
      const setStatus = (msg) => els.status && setText(els.status, msg || "");
      const setPayEnabled = (on) => {
        if (els.pay) els.pay.disabled = !on;
      };
      if (els.pay) {
        setPayEnabled(false);
        els.pay.addEventListener("click", (e) => {
          e.preventDefault();
          this._pay(wizard, { t, els, showError, clearError, setStatus, setPayEnabled });
        });
      }
      await this._begin(wizard, { t, els, showError, clearError, setStatus, setPayEnabled });
    },
    /** Create the payment, load Stripe, and mount the Payment Element. */
    async _begin(wizard, ui) {
      if (state4.started) return;
      state4.started = true;
      const { t, els, showError, clearError, setStatus, setPayEnabled } = ui;
      clearError();
      setStatus(t("payment.preparing"));
      try {
        const res = await wizard.createDirectPayment();
        if (!res || !res.clientSecret) throw new Error(t("payment.unavailable"));
        const publishableKey = res.config && res.config.publishableKey;
        if (!publishableKey) throw new Error(t("payment.unavailable"));
        const Stripe = await loadStripeJs(getWin());
        state4.stripe = Stripe(publishableKey);
        state4.elements = state4.stripe.elements({ clientSecret: res.clientSecret });
        const paymentElement = state4.elements.create("payment");
        paymentElement.mount(els.target || "[data-booked-payment-element]");
        setStatus("");
        setPayEnabled(true);
      } catch (err) {
        setStatus("");
        showError(err && err.message || t("payment.unavailable"));
      }
    },
    /** Confirm the payment with Stripe, then poll the server for finalization. */
    async _pay(wizard, ui) {
      const { t, els, showError, clearError, setStatus, setPayEnabled } = ui;
      if (state4.paying || !state4.stripe || !state4.elements) return;
      state4.paying = true;
      setPayEnabled(false);
      clearError();
      setStatus(t("payment.processing"));
      let confirmError = null;
      try {
        const win = getWin();
        const returnUrl = win && win.location ? win.location.href : void 0;
        const res = await state4.stripe.confirmPayment({
          elements: state4.elements,
          ...returnUrl ? { confirmParams: { return_url: returnUrl } } : {},
          redirect: "if_required"
        });
        confirmError = res && res.error;
      } catch (err) {
        confirmError = err || new Error("confirm failed");
      }
      if (confirmError) {
        setStatus("");
        showError(confirmError.message || t("payment.failed"));
        setPayEnabled(true);
        state4.paying = false;
        return;
      }
      for (let i = 0; i < maxPolls; i++) {
        try {
          const result = await wizard.confirmDirectPayment();
          if (result && result.paid) return;
        } catch {
        }
        if (i < maxPolls - 1) await wait(pollDelayMs);
      }
      setStatus(t("payment.finalizing"));
    }
  };
}

// src/web/js/ui/index.js
var version = "1.0.0-dev";
function registerDefaultSteps(renderer) {
  renderer.registerStep("service", serviceListStep);
  renderer.registerStep("extras", extrasStep);
  renderer.registerStep("questions", questionsStep);
  renderer.registerStep("location", locationStep);
  renderer.registerStep("employee", employeeStep);
  renderer.registerStep("datetime", datetimeStep);
  renderer.registerStep("event", eventDateStep);
  renderer.registerStep("info", customerInfoStep);
  renderer.registerStep("review", reviewStep);
  renderer.registerStep("success", successStep);
  renderer.registerStep("payment", createPaymentStep());
  renderer.registerStep("manage", manageStep);
}
function resolveMount(mount) {
  if (!mount) return null;
  if (typeof mount === "string") return document.querySelector(mount);
  if (mount instanceof Element) return mount;
  return null;
}
function create(options = {}) {
  const wizard = new Wizard(options);
  const root = resolveMount(options.mount);
  if (!root) {
    return wizard;
  }
  const renderer = new Renderer(wizard, root);
  registerDefaultSteps(renderer);
  if (options.captcha && options.captcha.provider) {
    setupCaptcha(options.captcha, root, { nonce: options.nonce }).then((captcha) => captcha && renderer.setCaptcha(captcha)).catch((err) => console.warn("Booked: captcha setup failed", err));
  }
  const offReady = wizard.on("state:change", ({ to }) => {
    if (to === "browsing") {
      offReady();
      renderer.syncInitial();
    }
  });
  const controller = {
    wizard,
    renderer,
    start: () => wizard.start(),
    destroy: () => {
      renderer.destroy();
      wizard.destroy();
    }
  };
  if (options.autoStart !== false) {
    wizard.start();
  }
  return controller;
}
function autoInit(root = typeof document !== "undefined" ? document : null) {
  if (!root || typeof root.querySelectorAll !== "function") return [];
  const controllers = [];
  for (const el of root.querySelectorAll("[data-booked-wizard][data-booked-auto]")) {
    if (el.__bookedController) continue;
    let config = {};
    const cfgEl = el.querySelector('script[type="application/json"][data-booked-config]');
    if (cfgEl) {
      try {
        config = JSON.parse(cfgEl.textContent || "{}");
      } catch (err) {
        console.error("Booked: invalid wizard config JSON", err);
      }
    }
    const controller = create({ ...config, mount: el });
    el.__bookedController = controller;
    controllers.push(controller);
  }
  return controllers;
}
if (typeof document !== "undefined" && typeof document.addEventListener === "function") {
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", () => autoInit());
  } else {
    Promise.resolve().then(() => autoInit());
  }
}
var index_default = { version, create, autoInit };
export {
  Renderer,
  Wizard,
  autoInit,
  create,
  index_default as default,
  version
};
