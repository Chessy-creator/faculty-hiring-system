/* Phase 1: shared, non-destructive field feedback; public application summaries. */
(() => {
  'use strict';
  const selector = 'input, select, textarea';
  const publicPage = document.body.classList.contains('web-application-public');
  const touched = new WeakSet(), feedback = new WeakMap();
  let sequence = 0;
  const editFirst = c => c instanceof HTMLElement && !!c.closest('form[data-validation-after-edit]');
  const eligible = c => c instanceof HTMLElement && c.matches(selector) && c.willValidate && !(editFirst(c) && c.classList.contains('fhs-schedule-original')) && !c.closest('[aria-hidden="true"]') && !['button','submit','reset','hidden','image'].includes(c.type);
  const nameFields = new Set(['first_name','middle_name','last_name','former_name','nickname','spouse_name','emergency_name','full_name','contact_name']);
  const mobileFields = new Set(['phone','emergency_phone','mobile','mobile_number','phone_number']);
  const contactFields = new Set(['secondary_phone','work_phone','spouse_contact']);
  const nameChars = /^[\p{L}\p{M} .’'ʼ\p{Pd}]*$/u;
  const isName = c => c instanceof HTMLInputElement && nameFields.has(c.name);
  const isMobile = c => c instanceof HTMLInputElement && (mobileFields.has(c.name) || c.hasAttribute('data-ph-mobile'));
  const isContact = c => c instanceof HTMLInputElement && (isMobile(c) || contactFields.has(c.name));
  const isEmail = c => c instanceof HTMLInputElement && c.type === 'email';
  const mobileMessage = 'Enter a Philippine mobile number (e.g., +63 923 443 4362).';
  const nameMessage = 'Use letters, spaces, hyphens, apostrophes or periods only.';
  const contactMessage = 'Enter a valid contact number using digits and an optional country code.';
  function canonicalMobile(raw) {
    const v = raw.trim();
    if (!/^\+?[0-9 ]+$/.test(v)) return null;
    const digits = v.replace(/[+ ]/g,'');
    if (!v.startsWith('+') && /^09\d{9}$/.test(digits)) return '+63' + digits.slice(1);
    if (!v.startsWith('+') && /^9\d{9}$/.test(digits)) return '+63' + digits;
    if (/^639\d{9}$/.test(digits)) return '+' + digits;
    return null;
  }
  function displayMobile(number) {
    const local = number.slice(3);
    return '+63 ' + [local.slice(0,3),local.slice(3,6),local.slice(6)].filter(Boolean).join(' ');
  }
  // Mobile controls display only the national number. The country code is
  // a separate, non-editable visual element; empty optional inputs stay empty.
  const groupLocal = local => [local.slice(0,3),local.slice(3,6),local.slice(6)].filter(Boolean).join(' ');
  function localFrom(raw) {
    const full = canonicalMobile(raw);
    if (full) return full.slice(3);
    if (/^9[0-9 ]*$/.test(raw) && raw.replace(/ /g,'').length <= 10) return raw.replace(/ /g,'');
    return null;
  }
  function fixedMobile(c) { return isMobile(c) && c.dataset.fhsFixedPrefix === '1'; }
  function setupFixedMobile(c) {
    if (fixedMobile(c)) return;
    const wrap = document.createElement('span');
    wrap.className = 'fhs-mobile-control';
    const prefix = document.createElement('span');
    prefix.className = 'fhs-mobile-prefix'; prefix.textContent = '+63';
    prefix.setAttribute('aria-hidden','true');
    c.before(wrap); wrap.append(prefix,c);
    c.dataset.fhsFixedPrefix = '1';
    c.placeholder = '923 443 4362'; c.maxLength = 12;
    c.pattern = '9[0-9]{2} ?[0-9]{3} ?[0-9]{4}';
    c.title = 'Enter 10 digits starting with 9; the +63 country code is fixed.';
    c.autocomplete = 'tel-national';
  }
  function formatFixedMobile(c) {
    const old = c.value;
    if (!old) return;
    const local = localFrom(old);
    if (local === null) return; // Preserve invalid legacy/autofill values for explicit correction.
    const next = groupLocal(local);
    if (old === next) return;
    const remaining = old.slice(c.selectionStart ?? old.length).replace(/\D/g,'').length;
    c.value = next;
    if (document.activeElement === c) setLocalCaret(c,Math.max(0,local.length-remaining));
  }
  function setLocalCaret(c, index) {
    let pos = 0, count = 0;
    while (pos < c.value.length && count < index) { if (/\d/.test(c.value[pos])) count++; pos++; }
    try { c.setSelectionRange(pos,pos); } catch (_) {}
  }
  function editFixedMobile(c,e) {
    const start = c.selectionStart ?? c.value.length, end = c.selectionEnd ?? start;
    if (/^deleteContent(Backward|Forward)$/.test(e.inputType) && /^9[0-9 ]*$/.test(c.value)) {
      const local = c.value.replace(/ /g,'');
      let left = c.value.slice(0,start).replace(/ /g,'').length, right = c.value.slice(0,end).replace(/ /g,'').length;
      if (start === end || left === right) {
        if (e.inputType === 'deleteContentBackward') left = Math.max(0,left-1);
        else right = Math.min(local.length,right+1);
      }
      // Let users clear the field, but do not prevent correction of invalid values.
      const next = local.slice(0,left)+local.slice(right);
      e.preventDefault();
      if (next && !next.startsWith('9')) { c.value = next; setLocalCaret(c,left); }
      else { c.value = groupLocal(next); setLocalCaret(c,left); }
      c.dispatchEvent(new Event('input',{bubbles:true}));
      return;
    }
    if (!e.inputType.startsWith('insert') || e.data == null) return;
    // A bulk replacement/autofill can contain the full local or international number.
    const bulk = e.data.length > 1 && canonicalMobile(proposedValue(c,e.data));
    if (bulk) {
      e.preventDefault(); c.value = groupLocal(bulk.slice(3)); setLocalCaret(c,10);
      c.dispatchEvent(new Event('input',{bubbles:true})); return;
    }
    if (!/^\d+$/.test(e.data)) { e.preventDefault(); return; }
    const next = proposedValue(c,e.data).replace(/ /g,'');
    if (!/^9\d{0,9}$/.test(next)) e.preventDefault();
  }
  function validContact(raw, mobile) {
    const value = raw.trim();
    if (!value) return true;
    if (canonicalMobile(value)) return true;
    if (mobile || !/^\+?[0-9 ]+$/.test(value)) return false;
    const d = value.replace(/[+ ]/g,'');
    return /^\d{7,15}$/.test(d) && !/^(09|639)/.test(d) && !(!value.startsWith('+') && d.startsWith('9')) && !(value.startsWith('+') && d.startsWith('0'));
  }
  function contactIssue(c) {
    const value = c.value.trim();
    if (!value) return '';
    if (isName(c) && (!nameChars.test(value) || !/\p{L}/u.test(value))) return nameMessage;
    if (fixedMobile(c) && !/^9[0-9]{2} ?[0-9]{3} ?[0-9]{4}$/.test(value)) return mobileMessage;
    if (isContact(c) && !validContact(value,isMobile(c))) return isMobile(c) ? mobileMessage : contactMessage;
    if (isEmail(c)) {
      // Browser type=email accepts single-label domains and consecutive local dots.
      const parts = value.split('@'), local = parts[0], domain = parts[1] || '';
      if (parts.length !== 2 || !local || local.startsWith('.') || local.endsWith('.') || local.includes('..') || !/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/i.test(domain) || c.validity.typeMismatch) return 'Enter a valid email address (e.g., name@gmail.com).';
    }
    return '';
  }
  function syncContact(c) {
    if (isName(c) || isContact(c) || isEmail(c)) c.setCustomValidity(contactIssue(c));
  }
  function setupContact(c) {
    if (!eligible(c)) return;
    if (isContact(c)) {
      c.inputMode = 'numeric';
      if (isMobile(c)) {
        setupFixedMobile(c);
        formatFixedMobile(c);
      } else {
        const normalized = canonicalMobile(c.value);
        if (normalized) c.value = displayMobile(normalized);
      }
    }
    syncContact(c);
  }
  // Recognize a mobile prefix immediately, not only a complete number.
  // Leave other numbers (including permitted landlines) and invalid legacy
  // values untouched. Spaces are always generated by the formatter.
  // Only prefixes that can become a Philippine mobile number are allowed
  // during keyboard entry. 0 and 6 are temporary local/country prefixes.
  function mobilePrefixAllowed(raw) {
    if (!/^\+?[0-9 ]*$/.test(raw)) return false;
    const digits = raw.replace(/[+ ]/g,'');
    if (!digits) return true;
    if (raw.startsWith('+')) return /^(?:6|63|639[0-9]{0,9})$/.test(digits);
    return /^(?:0|6|63|09[0-9]{0,9}|639[0-9]{0,9}|9[0-9]{0,9})$/.test(digits);
  }
  function progressiveMobile(raw) {
    if (!/^\+?[0-9 ]+$/.test(raw)) return null;
    const digits = raw.replace(/[+ ]/g,'');
    let local;
    if (raw.startsWith('+63') && digits.startsWith('63')) local = digits.slice(2);
    else if (!raw.startsWith('+') && digits.startsWith('09')) local = digits.slice(1);
    else if (!raw.startsWith('+') && digits.startsWith('639')) local = digits.slice(2);
    else if (!raw.startsWith('+') && digits.startsWith('9')) local = digits;
    else return null;
    if (local.length > 10) return null;
    return local ? displayMobile('+63' + local) : '';
  }
  function setCaretByRemainingDigits(c, after) {
    let caret = c.value.length;
    while (caret > 4 && c.value.slice(caret).replace(/\D/g,'').length < after) caret--;
    try { c.setSelectionRange(caret,caret); } catch (_) {}
  }
  function formatContact(c) {
    if (fixedMobile(c)) { formatFixedMobile(c); return; }
    const old = c.value;
    if (!isMobile(c) && old.startsWith('+63') && !old.replace(/ /g,'').startsWith('+639')) return;
    const formatted = progressiveMobile(old);
    if (formatted === null || old === formatted) return;
    const pos = c.selectionStart ?? old.length;
    const after = old.slice(pos).replace(/\D/g,'').length;
    c.value = formatted;
    if (document.activeElement === c) setCaretByRemainingDigits(c,after);
  }
  function proposedValue(c, text) {
    return c.value.slice(0,c.selectionStart ?? c.value.length) + text + c.value.slice(c.selectionEnd ?? c.value.length);
  }
  // Prevent unwanted keyboard characters rather than silently changing a name.
  document.addEventListener('beforeinput', e => {
    const c = e.target;
    if (!eligible(c) || !e.cancelable || e.isComposing) return;
    if (fixedMobile(c)) { editFixedMobile(c,e); return; }
    // Treat the generated country code and spaces as formatting, not editable
    // digits. Backspace/delete at a separator removes the adjacent digit.
    if (isContact(c) && (isMobile(c) || c.value.startsWith('+63 9')) && /^\+63 [0-9 ]+$/.test(c.value) && /^deleteContent(Backward|Forward)$/.test(e.inputType)) {
      const start = c.selectionStart ?? c.value.length, end = c.selectionEnd ?? start;
      const local = c.value.slice(4).replace(/\D/g,'');
      const index = pos => c.value.slice(4,Math.max(4,pos)).replace(/\D/g,'').length;
      let left = index(start), right = index(end);
      if (start === end || left === right) {
        if (e.inputType === 'deleteContentBackward') left = Math.max(0,left-1);
        else right = Math.min(local.length,right+1);
      }
      e.preventDefault();
      if (left === right) return;
      const remaining = local.slice(0,left) + local.slice(right);
      if (isMobile(c) && remaining && !remaining.startsWith('9')) return;
      c.value = remaining ? displayMobile('+63'+remaining) : '';
      setCaretByRemainingDigits(c,remaining.length-left);
      c.dispatchEvent(new Event('input',{bubbles:true}));
      return;
    }
    if (!e.inputType.startsWith('insert') || e.data == null) return;
    if (isName(c) && !nameChars.test(e.data)) e.preventDefault();
    if (isContact(c)) {
      // Permit a complete valid autofill/replacement, not manually typed punctuation.
      if (e.inputType === 'insertReplacementText' && validContact(proposedValue(c,e.data),isMobile(c))) return;
      if (!/^\d+$/.test(e.data)) { e.preventDefault(); return; }
      if ((isMobile(c) || c.value.startsWith('+63 9')) && /^\+63 [0-9 ]+$/.test(c.value) && (c.selectionStart ?? 0) < 4 && (c.selectionEnd ?? 0) < c.value.length) {
        try { c.setSelectionRange(4, Math.max(4,c.selectionEnd ?? 4)); } catch (_) {}
      }
      const next = proposedValue(c,e.data);
      const digits = next.replace(/\D/g,'');
      const max = /^\+?63/.test(next) ? 12 : /^0/.test(next) ? 11 : 10;
      if (isMobile(c) && (digits.length > max || !mobilePrefixAllowed(next))) e.preventDefault();
    }
  },true);
  // Accept familiar pasted local/international mobile formats; reject mixed
  // characters instead of turning a mistyped number/name into a different identity.
  document.addEventListener('paste', e => {
    const c = e.target;
    if (!eligible(c) || (!isName(c) && !isContact(c))) return;
    const pasted = e.clipboardData?.getData('text');
    if (pasted == null) return;
    if (isName(c)) { if (!nameChars.test(pasted)) e.preventDefault(); return; }
    e.preventDefault();
    const text = pasted.trim();
    if (fixedMobile(c)) {
      const whole = canonicalMobile(text);
      if (whole) { c.value = groupLocal(whole.slice(3)); setLocalCaret(c,10); }
      else {
        const next = proposedValue(c,text), local = localFrom(next);
        if (local === null || !/^[0-9 ]+$/.test(text)) { render(c,label(c)+': '+mobileMessage); return; }
        c.value = groupLocal(local); setLocalCaret(c,local.length);
      }
      c.dispatchEvent(new Event('input',{bubbles:true})); return;
    }
    const next = proposedValue(c,text);
    if (!/^\+?[0-9 ]+$/.test(next)) { render(c,label(c)+': '+(isMobile(c)?mobileMessage:contactMessage)); return; }
    const normalized = canonicalMobile(next);
    if (isMobile(c) && !normalized && !validContact(next,true)) { render(c,label(c)+': '+mobileMessage); return; }
    if (!isMobile(c) && !validContact(next,false)) { render(c,label(c)+': '+contactMessage); return; }
    c.value = normalized ? displayMobile(normalized) : next;
    c.dispatchEvent(new Event('input',{bubbles:true}));
  },true);
  document.addEventListener('input', e => {
    const c = e.target;
    if (!eligible(c) || e.isComposing) return;
    if (isContact(c)) formatContact(c);
    syncContact(c);
  },true);
  document.addEventListener('focusin', e => {if (eligible(e.target)) setupContact(e.target);},true);
  document.querySelectorAll('input').forEach(setupContact);
  // Keep the submitted value canonical for both regular and FormData/AJAX posts.
  // Invalid/empty values remain unchanged for existing server-side validation.
  document.addEventListener('formdata', e => {
    if (!(e.target instanceof HTMLFormElement)) return;
    Array.from(e.target.elements).forEach(c => {
      if (!fixedMobile(c) || !c.name || c.disabled || e.formData.getAll(c.name).length !== 1) return;
      const number = canonicalMobile(c.value);
      if (number) e.formData.set(c.name,number);
    });
  });
  function label(c) {
    if (c.dataset.validationLabel) return c.dataset.validationLabel;
    if (c.getAttribute('aria-label')) return c.getAttribute('aria-label');
    let l = c.labels?.[0];
    if (!l && c.previousElementSibling?.matches('label')) l = c.previousElementSibling;
    if (!l) l = c.parentElement?.querySelector(':scope > label');
    let name = '';
    if (l) {
      const copy = l.cloneNode(true);
      copy.querySelectorAll('input,select,textarea,button,small,[data-intake-indicator],.fhs-field-error,.fhs-mobile-prefix').forEach(n => n.remove());
      name = copy.textContent.replace(/\s+/g,' ').replace(/\s*\*\s*$/,'').trim();
    }
    if (!name) name = (c.name || c.id || 'Field').replace(/[_\[\]]+/g,' ').trim();
    const qualification = c.closest('fieldset.web-app-qualification');
    if (qualification) name = qualification.querySelector('legend')?.textContent.trim() + ': ' + name;
    return name.charAt(0).toUpperCase() + name.slice(1);
  }
  function issue(c) {
    if (!eligible(c)) return '';
    syncContact(c);
    const v = c.validity, name = label(c);
    if (v.valueMissing || (publicPage && c.required && !['checkbox','radio','file','select-one','select-multiple'].includes(c.type) && !c.value.trim())) {
      if (c.type === 'checkbox') return name + ' is required.';
      if (c.type === 'file') return name + ' must be uploaded.';
      if (c.tagName === 'SELECT' || c.type === 'radio') return name + ' must be selected.';
      return name + ' is required.';
    }
    if (publicPage && c.type === 'file' && c.name === 'replacement' && c.files.length) {
      const file = c.files[0];
      if (!/\.(pdf|jpe?g|png|docx)$/i.test(file.name)) return name + ': use PDF, JPG, JPEG, PNG or DOCX.';
      if (!file.size || file.size > 5 * 1024 * 1024) return name + ': files must be greater than 0 bytes and at most 5 MB.';
    }
    const custom = contactIssue(c);
    if (custom) return name + ': ' + custom;
    if (v.typeMismatch && c.type === 'email') return name + ': enter a valid email address.';
    if (v.patternMismatch) return name + ': ' + (c.title || (c.name === 'code' ? 'Enter the six-digit verification code.' : 'Use the required format.'));
    if (v.rangeOverflow && c.name === 'date_of_birth') return name + ' cannot be in the future.';
    if (!v.valid) return name + ': ' + c.validationMessage;
    return '';
  }
  function render(c, message) {
    const previous = feedback.get(c);
    if (!message) {
      if (previous) {
        previous.node.remove(); c.classList.remove('fhs-field-invalid');
        if (previous.aria === null) c.removeAttribute('aria-invalid'); else c.setAttribute('aria-invalid', previous.aria);
        const ids = (c.getAttribute('aria-describedby') || '').split(/\s+/).filter(id => id && id !== previous.node.id);
        if (ids.length) c.setAttribute('aria-describedby',ids.join(' ')); else c.removeAttribute('aria-describedby');
        feedback.delete(c);
      }
      return;
    }
    if (previous && previous.node.isConnected) { if (previous.node.textContent !== message) previous.node.textContent = message; return; }
    const node = document.createElement('span');
    node.id = 'fhs-validation-' + (++sequence); node.className = 'fhs-field-error';
    node.setAttribute('aria-live','polite'); node.textContent = message;
    feedback.set(c,{node,aria:c.getAttribute('aria-invalid')});
    c.classList.add('fhs-field-invalid'); c.setAttribute('aria-invalid','true');
    c.setAttribute('aria-describedby', [c.getAttribute('aria-describedby'),node.id].filter(Boolean).join(' '));
    // Put feedback after the wrapping label for checkboxes/radios; do not split their text.
    const wrapped = c.closest('label');
    if (wrapped && ['checkbox','radio'].includes(c.type)) wrapped.after(node); else if (fixedMobile(c)) c.closest('.fhs-mobile-control').after(node); else c.after(node);
  }
  function check(c) { const msg = issue(c); render(c,msg); return msg; }
  function validate(scope) {
    const controls = scope instanceof HTMLFormElement ? Array.from(scope.elements) : Array.from(scope.querySelectorAll(selector));
    const errors = [];
    controls.forEach(c => {
      if (!eligible(c)) { if (feedback.has(c)) render(c,''); return; }
      touched.add(c);
      const message = check(c);
      if (message) errors.push({message,control:c});
    });
    return errors;
  }
  function show(errors, reveal) {
    if (!errors.length) return true;
    const unique = Array.from(new Map(errors.map(e => [e.message,e])).values());
    const first = errors.find(e => e.control)?.control;
    const dialog = document.createElement('dialog');
    dialog.className = 'fhs-validation-dialog';
    dialog.setAttribute('aria-labelledby','fhs-validation-title');
    const heading = document.createElement('h2'); heading.id = 'fhs-validation-title'; heading.textContent = 'Please check your application';
    const intro = document.createElement('p'); intro.textContent = 'Complete or correct the following before continuing:';
    const list = document.createElement('ul');
    unique.forEach(e => {const li = document.createElement('li'); li.textContent = e.message; list.append(li);});
    const button = document.createElement('button'); button.type = 'button'; button.className = 'web-app-btn-primary'; button.textContent = 'Review fields';
    dialog.append(heading,intro,list,button); document.body.append(dialog);
    const finish = () => {
      dialog.remove();
      if (first?.isConnected) {
        if (reveal) reveal(first);
        first.focus(); first.scrollIntoView({block:'center',behavior:'smooth'});
      }
    };
    if (typeof dialog.showModal !== 'function') { dialog.remove(); window.alert(unique.map(e => e.message).join('\n')); finish(); return false; }
    dialog.addEventListener('close',finish,{once:true});
    button.addEventListener('click',() => dialog.close()); dialog.showModal(); button.focus();
    return false;
  }
  document.addEventListener('input', e => {
    const c = e.target;
    if (!eligible(c) || (editFirst(c) && !e.isTrusted && !touched.has(c))) return;
    touched.add(c); check(c);
  });
  document.addEventListener('change', e => {
    const c = e.target;
    if (!eligible(c) || (editFirst(c) && !e.isTrusted && !touched.has(c))) return;
    touched.add(c); check(c);
    if (c.type === 'radio') Array.from(c.form?.elements || []).filter(other => other !== c && other.type === 'radio' && other.name === c.name && touched.has(other)).forEach(check);
  });
  document.addEventListener('focusout', e => {if (eligible(e.target) && (!editFirst(e.target) || touched.has(e.target))) {touched.add(e.target);check(e.target);}});
  document.addEventListener('invalid', e => {if (eligible(e.target)) {touched.add(e.target);check(e.target);}},true);
  document.addEventListener('reset', e => { if (e.target instanceof HTMLFormElement) { const controls=Array.from(e.target.elements); controls.forEach(c => { if(feedback.has(c)) render(c,''); touched.delete(c); }); queueMicrotask(() => controls.forEach(setupContact)); } });
  window.FHSFormValidation = {validate, show, check, refresh(c) {if (touched.has(c)) check(c);}};
  if (!publicPage) {
    document.addEventListener('submit', e => {
      if (!(e.target instanceof HTMLFormElement) || e.submitter?.formNoValidate) return;
      const bad = Array.from(e.target.elements).filter(c => eligible(c) && (isName(c) || isContact(c) || isEmail(c)) && check(c));
      if (bad.length) { e.preventDefault(); e.stopImmediatePropagation(); bad[0].reportValidity(); }
    },true);
  }
  if (publicPage) {
    // Keep native HTML validation when JS is disabled. Only the public portal
    // uses the summary; internal multi-action forms keep native submission rules.
    document.querySelectorAll('form').forEach(form => {form.noValidate = true;});
    document.addEventListener('submit', e => {
      const form = e.target;
      if (!(form instanceof HTMLFormElement) || e.submitter?.formNoValidate) return;
      const errors = validate(form);
      if (typeof form.fhsExtraValidation === 'function') errors.push(...form.fhsExtraValidation());
      if (!errors.length) return;
      e.preventDefault(); e.stopImmediatePropagation();
      show(errors,form.fhsRevealInvalid);
    },true);
  }
})();
