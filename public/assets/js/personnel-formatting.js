/* Structured personnel fields only; server policy remains authoritative. */
(() => {
  "use strict";
  const rules = {"NAMES":["first_name","middle_name","last_name","former_name","nickname","spouse_name","emergency_name","full_name","contact_name","guest_evaluator_name"],"PLACES":["address","address_line","barangay","city","province","country","permanent_address_line","permanent_barangay","permanent_city","permanent_province","permanent_country","birth_place","province_of_origin","spouse_work_address","emergency_address","nationality","additional_citizenship","religion","spouse_occupation","emergency_relationship","languages_spoken"],"ACRONYMS":["HR","IT","GE","THM","MAQ","PRC","PIS","STI","CHED","TESDA","DEPED","DOLE","DSWD","NCR","PH","USA","UK","UAE","SSS","TIN","HDMF","OFW","BSIT","BSCS","BSIS","BSED","BEED","BSBA","BSHM","BSTM","MBA","MIT","MSIT","MSc","PhD","EdD","ICT","SHS","JHS","SQL","PHP","HTML","CSS","API","AI","CPR","BLS","LET","LEPT","CPA","RN","LPT","NC","II","III","IV","VI","VII","VIII","IX","XI","XII"],"PARTICLES":["de","del","dela","la","las","los","da","das","do","dos","di","du","van","von","der","den","bin","al"],"CONNECTORS":["a","an","and","as","at","by","for","from","in","of","on","or","the","to","with"]};
  const names = new Set(rules.NAMES), places = new Set(rules.PLACES);
  const acronyms = new Map(rules.ACRONYMS.map(word => [word.toLowerCase(),word]));
  const particles = new Set(rules.PARTICLES), connectors = new Set(rules.CONNECTORS);
  const title = word => { const lower = Array.from(word.toLowerCase()); return (lower.shift()?.toUpperCase() || '') + lower.join(''); };
  function words(value, name) {
    const mixed = /\p{Lu}[\p{L}\p{M}]*\p{Ll}|\p{Ll}[\p{L}\p{M}]*\p{Lu}/u.test(value);
    let first = true;
    return value.replace(/[\p{L}\p{M}]+(?:[0-9]+[\p{L}\p{M}0-9]*)?/gu, word => {
      const initial = first; first = false;
      const lower=word.toLowerCase(), upper=word.toUpperCase();
      if (/\d/u.test(word)) return word;
      if (!name && acronyms.has(lower)) return acronyms.get(lower);
      if (word!==lower && word!==upper) return word;
      if (name && particles.has(lower)) {
        if (lower==='dela') return mixed && word===lower ? lower : title(word);
        if (!initial || (mixed && word===lower)) return lower;
      }
      if (!name && !initial && (particles.has(lower)||connectors.has(lower))) return lower;
      if (name && /^mc\p{L}{2,}$/iu.test(word)) return 'Mc'+title(word.slice(2));
      return title(word);
    });
  }
  function format(field, value) {
    value=value.trim();
    if (names.has(field)) return words(value,true);
    if (places.has(field)) return words(value,false);
    if (field==='suffix') {
      const lower=value.toLowerCase();
      if (['jr','jr.','sr','sr.'].includes(lower)) return title(lower.slice(0,2))+'.';
      if (/^(ii|iii|iv|v|vi|vii|viii|ix|x)$/.test(lower)) return value.toUpperCase();
      return words(value,true);
    }
    if (['email','official_email'].includes(field)) return value.toLowerCase();
    return value;
  }
  window.FHSPersonnelFormatting={format};
  // Only change editable structured fields after the user leaves them, never
  // while typing, and never alter login emails or other account identifiers.
  document.addEventListener('focusout', event => {
    const input=event.target;
    if (!(input instanceof HTMLInputElement) || input.disabled || input.readOnly || !['text','email'].includes(input.type)) return;
    const registration=!!input.form?.querySelector('[name="first_name"]') && !!input.form?.querySelector('[name="last_name"]');
    const applicantForm=registration && !!input.form?.querySelector('[name="date_of_birth"], [name="position_id"], [name="address_line"]');
    if (!(names.has(input.name) && registration) && !(applicantForm && (places.has(input.name)||['suffix','email','official_email'].includes(input.name)))) return;
    const next=format(input.name,input.value);
    if (next===input.value || (input.maxLength>=0 && next.length>input.maxLength)) return;
    input.value=next;
    input.dispatchEvent(new Event('input',{bubbles:true}));
  });
})();
