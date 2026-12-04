/* Native date/time inputs with unrestricted time-picker display. Scheduling policy remains authoritative. */
(() => {
  'use strict';
  const script = document.querySelector('script[src*="recruitment-schedule-picker.js"]');
  if (!script) return;
  const endpoint = new URL('../../schedule-availability.php', script.src);
  const zone = 'Asia/Manila';
  const firstStart = 6 * 60;
  const lastStart = 17 * 60; // 60-minute appointment must finish by 6 PM.
  const quarter = 15;
  const toTime = minutes => `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
  const fromTime = value => {
    if (!/^\d{2}:\d{2}$/.test(value)) return NaN;
    const [h, m] = value.split(':').map(Number);
    return h * 60 + m;
  };
  const phNow = () => {
    const parts = new Intl.DateTimeFormat('en-CA', {
      timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit',
      hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
    }).formatToParts(new Date());
    const values = Object.fromEntries(parts.map(part => [part.type, part.value]));
    return { day: `${values.year}-${values.month}-${values.day}`, minute: (+values.hour) * 60 + (+values.minute) };
  };
  const nextDay = day => {
    const [year, month, date] = day.split('-').map(Number);
    return new Date(Date.UTC(year, month - 1, date + 1)).toISOString().slice(0, 10);
  };
  const earliestToday = now => Math.max(firstStart, Math.ceil((now.minute + 1) / quarter) * quarter);
  const minDay = now => earliestToday(now) > lastStart ? nextDay(now.day) : now.day;
  const make = (tag, className, content) => {
    const element = document.createElement(tag);
    element.className = className;
    if (content !== undefined) element.textContent = content;
    return element;
  };
  const fetchSlots = async parameters => {
    const url = new URL(endpoint);
    Object.entries(parameters).forEach(([name, value]) => url.searchParams.set(name, String(value)));
    const response = await fetch(url.toString(), {
      credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}
    });
    if (!response.ok) throw new Error('Availability unavailable');
    const result = await response.json();
    if (!result.ok || !Array.isArray(result.slots)) throw new Error(result.error || 'Availability unavailable');
    return result.slots;
  };

  function enhance(source) {
    if (source.dataset.scheduleInitialized) return;
    const form = source.closest('form');
    if (!form) return;
    source.dataset.scheduleInitialized = '1';
    const required = source.required;
    const stage = source.dataset.scheduleStage || 'hr_examination';
    const process = source.dataset.scheduleProcess || '0';
    const mode = source.dataset.scheduleMode || 'onsite';
    const venueField = (stage === 'teaching_demo' && source.name === 'demo_at')
      ? form.querySelector('[name="demo_venue"]')
      : form.querySelector('[name="proposed_venue"], [name="exam_venue"], [name="demo_venue"], [name="venue"]');
    const venue = () => source.dataset.scheduleVenue || (venueField ? venueField.value.trim() : '');

    const box = make('div', 'fhs-schedule-picker');
    const fields = make('div', 'fhs-schedule-picker-fields');
    const dateLabel = make('label', 'fhs-schedule-field');
    const dateCaption = make('span', '', 'Date');
    const date = make('input', 'fhs-schedule-date');
    date.type = 'date';
    date.required = required;
    dateLabel.append(dateCaption, date);
    const timeLabel = make('label', 'fhs-schedule-field');
    const timeCaption = make('span', '', 'Start time');
    const time = make('input', 'fhs-schedule-time');
    time.type = 'time';
    time.required = required;
    // Deliberately do not set min/max/step on the native time picker.
    // This preserves the browser's original, unrestricted hour/minute controls.
    timeLabel.append(timeCaption, time);
    fields.append(dateLabel, timeLabel);
    const status = make('p', 'fhs-schedule-status');
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    box.append(fields);
    // Intake keeps the scheduling form compact; other forms retain their guidance.
    if (!source.hasAttribute('data-schedule-hide-help')) {
      box.append(make('p', 'fhs-schedule-help', 'Philippine time · 6:00 AM–6:00 PM · 60-minute appointment · 15-minute increments.'));
    }
    box.append(status);
    (source.closest('label') || source).insertAdjacentElement('afterend', box);

    const initial = source.value;
    source.required = false; // Replaced with two visible, validatable fields.
    source.classList.add('fhs-schedule-original');
    source.tabIndex = -1;
    if (/^\d{4}-\d\d-\d\dT\d\d:\d\d/.test(initial)) {
      date.value = initial.slice(0, 10);
      time.value = initial.slice(11, 16);
    }
    let requestId = 0;
    let checkedDay = '';
    let busy = null;
    let loading = false;
    let unavailable = false;

    function refreshBounds() {
      const now = phNow();
      date.min = minDay(now); // Past dates are greyed out by the native picker.
      // Only the date picker has a native min; time choices stay visually unrestricted.
      date.required = required || !!time.value;
      time.required = required || !!date.value;
    }
    function syncDisabled() {
      // Intake's existing mutually-exclusive screening decisions toggle the original input.
      // Mirror that state even when the enhanced fields were created afterwards.
      const disabled = source.disabled;
      date.disabled = disabled;
      time.disabled = disabled;
      box.classList.toggle('fhs-schedule-inactive', disabled);
    }
    new MutationObserver(syncDisabled).observe(source, {attributes: true, attributeFilter: ['disabled']});

    function updateSource() {
      const value = date.value && time.value ? `${date.value}T${time.value}` : '';
      if (source.value !== value) {
        source.value = value;
        source.dispatchEvent(new Event('input', {bubbles: true}));
        source.dispatchEvent(new Event('change', {bubbles: true}));
      }
    }
    function validate() {
      refreshBounds();
      let message = '';
      const minutes = fromTime(time.value);
      const now = phNow();
      const earliest = date.value === now.day ? earliestToday(now) : firstStart;
      if (date.value && date.value < date.min) message = 'Choose a future date with available working hours.';
      else if (time.value && (!Number.isFinite(minutes) || minutes < earliest || minutes > lastStart || minutes % quarter !== 0)) {
        message = 'Choose a time in 15-minute increments, between 6:00 AM and 5:00 PM (appointment ends by 6 PM).';
      } else if (date.value && time.value && checkedDay === date.value && busy && busy.has(time.value)) {
        message = 'This time is already booked or has passed. Choose another time.';
      } else if (date.value && time.value && loading) {
        message = 'Checking availability for this time…';
      }
      date.setCustomValidity(date.value && date.value < date.min ? message : '');
      time.setCustomValidity(message && date.value >= date.min ? message : '');
      if (message) status.textContent = message;
      else if (date.value && time.value && unavailable) {
        status.textContent = 'Live availability could not be loaded. The server will check the appointment before saving.';
      } else if (!loading) status.textContent = '';
      return !message;
    }
    async function loadDay() {
      const currentRequest = ++requestId;
      checkedDay = '';
      busy = null;
      unavailable = false;
      loading = !!date.value && !date.disabled;
      validate();
      if (!loading) return;
      try {
        const slots = await fetchSlots({date: date.value, stage, process, mode, venue: venue()});
        if (currentRequest !== requestId) return;
        busy = new Set(slots.filter(slot => !slot.available).map(slot => slot.time));
        checkedDay = date.value;
        loading = false;
        validate();
      } catch (_) {
        if (currentRequest !== requestId) return;
        loading = false;
        unavailable = true;
        validate(); // Server remains authoritative if live availability cannot load.
      }
    }
    date.addEventListener('focus', refreshBounds);
    time.addEventListener('focus', refreshBounds);
    date.addEventListener('change', () => {
      // Intake's Change Decision action clears the date; also clear its former time.
      if (!date.value) time.value = '';
      refreshBounds(); updateSource(); loadDay();
    });
    time.addEventListener('input', () => { updateSource(); validate(); });
    time.addEventListener('change', () => { updateSource(); validate(); });
    if (venueField) {
      venueField.addEventListener('change', loadDay);
      venueField.addEventListener('blur', loadDay);
    }
    form.addEventListener('submit', event => {
      updateSource();
      if (!date.value && !time.value && !required) return;
      if ((!date.value || !time.value) || !validate()) {
        event.preventDefault();
        if (!date.value) date.focus();
        else time.focus();
      }
    });
    syncDisabled();
    refreshBounds();
    loadDay();
  }

  document.querySelectorAll('input[type="datetime-local"][data-schedule-picker]').forEach(source => {
    const collapsible = source.closest('details');
    if (collapsible && !collapsible.open) {
      collapsible.addEventListener('toggle', () => { if (collapsible.open) enhance(source); });
    } else enhance(source);
  });
})();
