// <cohete-commands>: a dashboard built from the catalog of cohete/mcp (`GET /commands`), one form per command, run with
// `POST /commands/{name}`. An ES module without build or dependencies; serve it from `Cohete\Mcp\Http\CommandsUi::path()`.
//
//   <cohete-commands catalog="/commands" run="/commands" lang="es" currency="EUR"></cohete-commands>
//
// - `fetcher` (property): the fetch used for EVERY request (default: window.fetch). The library knows nothing about
//   cookies or CSRF: give it one that adds your header. Set it before the element connects (or the catalog is asked again).
// - `texts` (property): overrides any of the texts (see TEXTS). `lang` (attribute, or the closest `lang`): en | es.
// - Events: `cohete-commands:unauthorized` (a 401: the app decides, e.g. go to its login), `cohete-commands:result`
//   ({name, response}) after every run.
// - What the browser does is a convenience: the SERVER validates, confirms destructive commands and decides.
// - Not in v1: streaming answers (NDJSON / SSE). They are not read: "use it from the console".
//
// Security: everything that comes from the server is written with textContent or setAttribute, never as HTML, and a
// link is only a link if it is http(s).

const NAME = /^[a-z][a-z0-9_.:-]*$/;

/**
 * Runs one command. Never throws: `{ok: true, status, result}` or `{ok: false, status, error}`, with `error` in the
 * library's uniform shape `{kind, code?, message, fields?}`. status 0: the network failed (`kind: 'network'`).
 * A streaming answer (not JSON) is not read: `{ok: false, error: {kind: 'stream', code: 'streaming_response'}}`.
 */
export async function runCommand(run, name, input, { fetcher } = {}) {
  if (!NAME.test(String(name))) {
    return { ok: false, status: 0, error: { kind: 'validation', code: 'bad_name', message: `Not a command name: ${name}` } };
  }
  const doFetch = fetcher ?? ((...args) => fetch(...args));
  let response;
  try {
    response = await doFetch(`${String(run).replace(/\/+$/, '')}/${name}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(input ?? {}),
      credentials: 'same-origin',
    });
  } catch (e) {
    return { ok: false, status: 0, error: { kind: 'network', code: 'network_error', message: String(e?.message ?? e) } };
  }
  return readAnswer(response);
}

async function readAnswer(response) {
  const status = response.status;
  const type = (response.headers.get('Content-Type') ?? '').toLowerCase();
  if (!type.includes('application/json')) {
    try { await response.body?.cancel(); } catch { /* already closed */ }
    if (response.ok) {
      return { ok: false, status, error: { kind: 'stream', code: 'streaming_response', message: 'The command answers as a stream' } };
    }
    return { ok: false, status, error: errorOf(status, null) };
  }
  let body = null;
  try { body = await response.json(); } catch { /* an empty or broken body */ }
  if (response.ok) {
    return { ok: true, status, result: body };
  }
  return { ok: false, status, error: errorOf(status, body?.error) };
}

function errorOf(status, error) {
  if (error && typeof error === 'object' && typeof error.message === 'string') {
    return error;
  }
  const kind = status === 401 ? 'unauthorized' : status === 403 ? 'forbidden' : status === 404 ? 'not_found' : status >= 500 ? 'internal' : 'http';
  return { kind, code: kind, message: typeof error === 'string' ? error : `HTTP ${status}` };
}

const TEXTS = {
  en: {
    loading: 'Loading…',
    empty: 'There are no commands for you.',
    other: 'Other',
    expired: 'Your session has expired',
    notFound: 'That command does not exist or you cannot use it',
    network: 'No connection with the server',
    stream: 'This command answers as a stream: use it from the console',
    run: 'Run',
    query: 'Query',
    running: 'Running…',
    destructive: 'Run (cannot be undone)',
    confirmField: (field) => `Type the value of «${field}» again to confirm`,
    confirmName: (name) => `Type «${name}» to confirm`,
    invalidAmount: 'Not a valid amount (e.g. 12.50)',
    invalidJson: 'Not valid JSON',
    invalidNumber: 'Not a valid number',
    open: 'Open',
    done: 'Done',
    failed: 'It failed',
  },
  es: {
    loading: 'Cargando…',
    empty: 'No tienes comandos.',
    other: 'Otros',
    expired: 'Tu sesión ha caducado',
    notFound: 'Ese comando no existe o no puedes usarlo',
    network: 'Sin conexión con el panel',
    stream: 'Este comando responde en flujo: úsalo por consola',
    run: 'Ejecutar',
    query: 'Consultar',
    running: 'Ejecutando…',
    destructive: 'Ejecutar (no se deshace)',
    confirmField: (field) => `Escribe otra vez el valor de «${field}» para confirmar`,
    confirmName: (name) => `Escribe «${name}» para confirmar`,
    invalidAmount: 'Importe no válido (por ejemplo, 12,50)',
    invalidJson: 'JSON no válido',
    invalidNumber: 'Número no válido',
    open: 'Abrir',
    done: 'Hecho',
    failed: 'Ha fallado',
  },
};

const CSS = `
.cc-root{display:block;max-width:48rem;font:inherit}
.cc-root *,.cc-root *::before,.cc-root *::after{box-sizing:border-box}
.cc-group{margin:0 0 .75rem;border:1px solid #ccc;border-radius:.5rem}
.cc-group>summary{padding:.75rem;font-weight:600;font-size:1.1em;cursor:pointer;min-height:44px}
.cc-command{margin:.5rem .75rem;border-top:1px solid #e5e5e5}
.cc-command>summary{padding:.6rem 0;cursor:pointer;min-height:44px}
.cc-name{font-family:monospace;font-weight:600}
.cc-description{display:block;color:#555;font-size:.9em}
.cc-form{display:flex;flex-direction:column;gap:.75rem;padding:.25rem 0 .75rem}
.cc-field{display:flex;flex-direction:column;gap:.25rem;min-width:0}
.cc-field label{font-weight:600}
.cc-field.cc-check{flex-direction:row;align-items:center;gap:.5rem}
.cc-field input:not([type=checkbox]),.cc-field select,.cc-field textarea{width:100%;max-width:100%;min-height:44px;padding:.5rem;font:inherit}
.cc-field input[type=checkbox]{width:24px;height:24px}
.cc-required{color:#b00020}
.cc-help{color:#555;font-size:.85em}
.cc-field-error{color:#b00020;font-size:.9em}
.cc-field [aria-invalid=true]{border-color:#b00020;outline:1px solid #b00020}
.cc-button{min-height:44px;padding:.5rem 1rem;font:inherit;font-weight:600;border-radius:.4rem;border:1px solid #333;background:#222;color:#fff;cursor:pointer;width:100%}
.cc-button:disabled{opacity:.55;cursor:not-allowed}
.cc-button.cc-danger{background:#b00020;border-color:#b00020}
.cc-output:empty{display:none}
.cc-output{padding:.5rem 0}
.cc-message{font-size:1.25em;font-weight:600;margin:.25rem 0 .5rem}
.cc-error{color:#b00020;font-weight:600;margin:.25rem 0}
.cc-dl{display:grid;grid-template-columns:minmax(0,max-content) minmax(0,1fr);gap:.25rem .75rem;margin:0}
.cc-dl dt{font-weight:600}
.cc-dl dd{margin:0;overflow-wrap:anywhere}
.cc-table-wrap{overflow-x:auto;max-width:100%}
.cc-table{border-collapse:collapse}
.cc-table th,.cc-table td{border:1px solid #ddd;padding:.25rem .5rem;text-align:left}
.cc-pre{white-space:pre-wrap;overflow-wrap:anywhere;max-width:100%;margin:0}
.cc-status{margin:.5rem 0}
.cc-link{display:inline-flex;align-items:center;min-height:44px}
`;

function injectStyle() {
  if (document.getElementById('cohete-commands-style')) {
    return;
  }
  const style = document.createElement('style');
  style.id = 'cohete-commands-style';
  style.textContent = CSS;
  document.head.appendChild(style);
}

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined && text !== null) node.textContent = String(text);
  return node;
}

/** The main type of a JSON Schema property (`['string', 'null']` is a nullable string). */
function typeOf(schema) {
  const t = schema?.type;
  if (Array.isArray(t)) return t.find((x) => x !== 'null') ?? 'string';
  return t ?? 'any';
}

/** "12,50", "12.50", "12", "1.234,50" -> 1250 (cents, an integer), or null. Strings all the way: no float rounding. */
export function parseCents(text) {
  let s = String(text).replace(/[\s€$£]/g, '');
  const negative = s.startsWith('-');
  if (negative) s = s.slice(1);
  const lastSep = Math.max(s.lastIndexOf(','), s.lastIndexOf('.'));
  let whole = s;
  let frac = '';
  if (lastSep !== -1 && s.length - lastSep - 1 <= 2) {
    whole = s.slice(0, lastSep);
    frac = s.slice(lastSep + 1);
  }
  whole = whole.replace(/[.,](?=\d{3}(?:[.,]|$))/g, '');
  if (!/^\d+$/.test(whole) || !/^\d{0,2}$/.test(frac)) return null;
  const cents = Number(whole) * 100 + Number(frac.padEnd(2, '0'));
  if (!Number.isSafeInteger(cents)) return null;
  return negative ? -cents : cents;
}

function safeHref(value) {
  const s = String(value).trim();
  return /^https?:/i.test(s) ? s : null;
}

let counter = 0;

class CoheteCommands extends HTMLElement {
  #fetcher = null;
  #texts = {};
  #loadedWith = undefined;
  #generation = 0;

  constructor() {
    super();
    // A property set before the element was defined (upgrade): take it as ours.
    for (const prop of ['fetcher', 'texts']) {
      if (Object.prototype.hasOwnProperty.call(this, prop)) {
        const value = this[prop];
        delete this[prop];
        this[prop] = value;
      }
    }
  }

  get fetcher() { return this.#fetcher; }

  set fetcher(fn) {
    this.#fetcher = typeof fn === 'function' ? fn : null;
    // Already asked with another fetch: ask again, so that every request goes through this one.
    if (this.isConnected && this.#loadedWith !== undefined && this.#loadedWith !== this.#fetcher) {
      this.load();
    }
  }

  get texts() { return this.#texts; }

  set texts(value) { this.#texts = value && typeof value === 'object' ? value : {}; }

  connectedCallback() {
    injectStyle();
    this.classList.add('cc-root');
    if (this.#loadedWith === undefined) {
      queueMicrotask(() => { if (this.isConnected && this.#loadedWith === undefined) this.load(); });
    }
  }

  #t(key, ...args) {
    const lang = (this.closest('[lang]')?.getAttribute('lang') ?? 'en').slice(0, 2).toLowerCase();
    const text = this.#texts[key] ?? (TEXTS[lang] ?? TEXTS.en)[key] ?? TEXTS.en[key];
    return typeof text === 'function' ? text(...args) : text;
  }

  #lang() {
    return this.closest('[lang]')?.getAttribute('lang') || undefined;
  }

  #fetch(...args) {
    return (this.#fetcher ?? ((...a) => fetch(...a)))(...args);
  }

  /** Asks the catalog and builds the forms again. */
  async load() {
    const generation = ++this.#generation;
    this.#loadedWith = this.#fetcher;
    this.replaceChildren(el('p', 'cc-status', this.#t('loading')));
    let answer;
    try {
      const response = await this.#fetch(this.getAttribute('catalog') ?? '/commands', {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      });
      answer = await readAnswer(response);
    } catch (e) {
      answer = { ok: false, status: 0, error: { kind: 'network', code: 'network_error', message: String(e?.message ?? e) } };
    }
    if (generation !== this.#generation) return;
    if (!answer.ok) {
      this.replaceChildren(this.#statusError(answer));
      if (answer.status === 401) this.#unauthorized();
      return;
    }
    const commands = Array.isArray(answer.result?.commands) ? answer.result.commands : [];
    if (commands.length === 0) {
      this.replaceChildren(el('p', 'cc-status', this.#t('empty')));
      return;
    }
    const groups = new Map();
    for (const command of commands) {
      const group = command.group || this.#t('other');
      if (!groups.has(group)) groups.set(group, []);
      groups.get(group).push(command);
    }
    const nodes = [];
    for (const [group, list] of groups) {
      const details = el('details', 'cc-group');
      details.dataset.group = group;
      details.open = nodes.length === 0;
      details.append(el('summary', null, group));
      for (const command of list) details.append(this.#command(command));
      nodes.push(details);
    }
    this.replaceChildren(...nodes);
  }

  #unauthorized() {
    this.dispatchEvent(new CustomEvent('cohete-commands:unauthorized', { bubbles: true, composed: true }));
  }

  #statusError(answer) {
    const p = el('p', 'cc-error', this.#errorText(answer));
    p.setAttribute('role', 'alert');
    return p;
  }

  #errorText(answer) {
    if (answer.status === 401) return this.#t('expired');
    if (answer.error?.kind === 'network') return this.#t('network');
    if (answer.error?.kind === 'stream') return this.#t('stream');
    if (answer.status === 404 && (answer.error?.code === 'unknown_use_case' || answer.error?.code === 'not_found')) return this.#t('notFound');
    return answer.error?.message || this.#t('failed');
  }

  #command(command) {
    const id = `cc-${++counter}`;
    const details = el('details', 'cc-command');
    details.dataset.command = command.name;
    const summary = el('summary');
    summary.append(el('span', 'cc-name', command.name));
    if (command.description) summary.append(el('span', 'cc-description', command.description));
    details.append(summary);

    const form = el('form', 'cc-form');
    form.noValidate = false;
    const schema = command.input ?? {};
    const required = new Set(Array.isArray(schema.required) ? schema.required : []);
    const fields = [];
    for (const [name, prop] of Object.entries(schema.properties ?? {})) {
      if (command.destructive && name === 'confirm') continue;
      const field = this.#field(`${id}-${name}`, name, prop ?? {}, required.has(name));
      fields.push(field);
      form.append(field.wrap);
    }

    let confirm = null;
    if (command.destructive) {
      const label = command.confirm?.field ? this.#t('confirmField', command.confirm.field) : this.#t('confirmName', command.confirm?.value ?? command.name);
      // Not `required`: the disabled button is the browser's guard; a forced submit must reach the server, which decides.
      confirm = this.#field(`${id}-confirm`, 'confirm', { type: 'string' }, false, label);
      confirm.input.setAttribute('aria-required', 'true');
      confirm.input.autocomplete = 'off';
      confirm.wrap.classList.add('cc-confirm');
      form.append(confirm.wrap);
    }

    const button = el('button', 'cc-button');
    button.type = 'submit';
    const idleText = command.destructive ? this.#t('destructive') : command.readOnly ? this.#t('query') : this.#t('run');
    button.textContent = idleText;
    if (command.destructive) {
      button.classList.add('cc-danger');
      button.disabled = true;
      confirm.input.addEventListener('input', () => { button.disabled = confirm.input.value.trim() === ''; });
    }
    form.append(button);

    const output = el('div', 'cc-output');
    output.setAttribute('aria-live', 'polite');

    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (button.disabled) return;
      for (const f of [...fields, confirm].filter(Boolean)) this.#setFieldError(f, null);
      output.replaceChildren();
      const input = {};
      let invalid = false;
      for (const f of fields) {
        const read = f.read();
        if (read.error) { this.#setFieldError(f, read.error); invalid = true; continue; }
        if (read.value !== undefined) input[f.name] = read.value;
      }
      if (confirm && confirm.input.value !== '') input.confirm = confirm.input.value;
      if (invalid) return;

      button.disabled = true;
      button.textContent = this.#t('running');
      button.setAttribute('aria-busy', 'true');
      const answer = await runCommand(this.getAttribute('run') ?? '/commands', command.name, input, { fetcher: (...a) => this.#fetch(...a) });
      button.removeAttribute('aria-busy');
      button.textContent = idleText;
      button.disabled = command.destructive ? confirm.input.value.trim() === '' : false;
      this.dispatchEvent(new CustomEvent('cohete-commands:result', { bubbles: true, detail: { name: command.name, response: answer } }));
      if (answer.ok) {
        output.replaceChildren(...this.#result(answer.result, command.output));
        return;
      }
      output.replaceChildren(this.#statusError(answer));
      if (answer.status === 401) this.#unauthorized();
      const byField = new Map([...fields, confirm].filter(Boolean).map((f) => [f.name, f]));
      for (const [key, message] of Object.entries(answer.error?.fields ?? {})) {
        const f = byField.get(String(key).split('.')[0]);
        if (f) this.#setFieldError(f, String(message), true);
      }
    });

    details.append(form, output);
    return details;
  }

  #field(id, name, schema, required, labelText) {
    const type = typeOf(schema);
    const format = schema.format;
    const wrap = el('div', 'cc-field');
    wrap.dataset.field = name;
    const label = el('label', null, labelText ?? schema.title ?? name);
    label.htmlFor = id;
    if (required) {
      const star = el('span', 'cc-required', ' *');
      star.setAttribute('aria-hidden', 'true');
      label.append(star);
    }
    const enumValues = Array.isArray(schema.enum) ? schema.enum.filter((v) => v !== null) : null;
    let input;
    let read;
    const text = () => input.value.trim();

    if (enumValues) {
      input = el('select');
      // Not required: the empty option means "none". Required: it is the placeholder, and the browser refuses it.
      input.append(Object.assign(el('option', null, '—'), { value: '' }));
      for (const v of enumValues) {
        const option = el('option', null, v);
        option.value = String(v);
        input.append(option);
      }
      if (schema.default !== undefined && schema.default !== null) input.value = String(schema.default);
      read = () => {
        if (input.value === '') return { value: undefined };
        const v = enumValues.find((x) => String(x) === input.value);
        return { value: v };
      };
    } else if (type === 'boolean') {
      wrap.classList.add('cc-check');
      input = el('input');
      input.type = 'checkbox';
      input.checked = schema.default === true;
      read = () => ({ value: input.checked });
    } else if (format === 'cents') {
      input = el('input');
      input.type = 'text';
      input.inputMode = 'decimal';
      input.autocomplete = 'off';
      if (Number.isInteger(schema.default)) input.value = (schema.default / 100).toFixed(2).replace('.', this.#lang()?.startsWith('en') ? '.' : ',');
      read = () => {
        if (text() === '') return { value: undefined };
        const cents = parseCents(text());
        return cents === null ? { error: this.#t('invalidAmount') } : { value: cents };
      };
    } else if (type === 'integer' || type === 'number') {
      input = el('input');
      input.type = 'number';
      input.step = type === 'integer' ? '1' : 'any';
      if (schema.minimum !== undefined) input.min = String(schema.minimum);
      if (schema.maximum !== undefined) input.max = String(schema.maximum);
      if (typeof schema.default === 'number') input.value = String(schema.default);
      read = () => {
        if (text() === '') return { value: undefined };
        const n = Number(text());
        if (!Number.isFinite(n) || (type === 'integer' && !Number.isInteger(n))) return { error: this.#t('invalidNumber') };
        return { value: n };
      };
    } else if (type === 'string' && (format === 'date' || format === 'date-time')) {
      input = el('input');
      input.type = format === 'date' ? 'date' : 'datetime-local';
      read = () => {
        if (text() === '') return { value: undefined };
        if (format === 'date') return { value: text() };
        const d = new Date(text());
        return Number.isNaN(d.getTime()) ? { error: this.#t('invalidNumber') } : { value: d.toISOString() };
      };
    } else if (type === 'string' || (type === 'any' && !schema.properties)) {
      input = el('input');
      input.type = format === 'email' ? 'email' : format === 'uri' ? 'url' : 'text';
      if (schema.maxLength !== undefined) input.maxLength = schema.maxLength;
      if (schema.minLength !== undefined) input.minLength = schema.minLength;
      if (typeof schema.default === 'string') input.value = schema.default;
      read = () => (input.value === '' ? { value: undefined } : { value: input.value });
    } else {
      // A nested object or a list: JSON by hand. It works, it is not pretty.
      input = el('textarea');
      input.rows = 4;
      input.spellcheck = false;
      if (schema.default !== undefined) input.value = JSON.stringify(schema.default);
      read = () => {
        if (text() === '') return { value: undefined };
        try { return { value: JSON.parse(text()) }; } catch { return { error: this.#t('invalidJson') }; }
      };
    }
    input.id = id;
    input.name = name;
    if (required && type !== 'boolean') input.required = true;
    if (required) input.setAttribute('aria-required', 'true');

    const describedBy = [];
    let help = null;
    if (schema.description && !labelText) {
      help = el('span', 'cc-help', schema.description);
      help.id = `${id}-help`;
      describedBy.push(help.id);
    }
    const error = el('span', 'cc-field-error');
    error.id = `${id}-error`;
    error.hidden = true;
    if (describedBy.length) input.setAttribute('aria-describedby', describedBy.join(' '));

    if (type === 'boolean') wrap.append(input, label); else wrap.append(label, input);
    if (help) wrap.append(help);
    wrap.append(error);
    return { name, wrap, input, error, read, describedBy };
  }

  #setFieldError(field, message, focus = false) {
    if (message === null) {
      field.error.hidden = true;
      field.error.textContent = '';
      field.input.removeAttribute('aria-invalid');
      if (field.describedBy.length) field.input.setAttribute('aria-describedby', field.describedBy.join(' '));
      else field.input.removeAttribute('aria-describedby');
      return;
    }
    field.error.textContent = message;
    field.error.hidden = false;
    field.input.setAttribute('aria-invalid', 'true');
    field.input.setAttribute('aria-describedby', [...field.describedBy, field.error.id].join(' '));
    if (focus && !document.activeElement?.matches?.('[aria-invalid=true]')) field.input.focus();
  }

  /** The result, from the output schema: an object as a <dl> (its `message` on top), a list as a table, else JSON. */
  #result(value, schema) {
    if (!schema || value === null || typeof value !== 'object') {
      return [el('pre', 'cc-pre', JSON.stringify(value ?? null, null, 2))];
    }
    const nodes = [];
    const props = schema.properties ?? {};
    const lead = ['message', 'mensaje'].find((k) => typeof value[k] === 'string' && typeOf(props[k] ?? { type: 'string' }) === 'string');
    if (lead) nodes.push(el('p', 'cc-message', value[lead]));
    if (Array.isArray(value)) {
      nodes.push(this.#table(value, schema.items ?? {}));
      return nodes;
    }
    const dl = el('dl', 'cc-dl');
    for (const [key, v] of Object.entries(value)) {
      if (key === lead) continue;
      const dd = el('dd');
      dd.dataset.key = key;
      dd.append(this.#value(v, props[key] ?? {}));
      dl.append(el('dt', null, props[key]?.title ?? key), dd);
    }
    nodes.push(dl);
    return nodes;
  }

  #table(rows, itemSchema) {
    const wrap = el('div', 'cc-table-wrap');
    if (!rows.every((r) => r && typeof r === 'object' && !Array.isArray(r))) {
      wrap.append(el('pre', 'cc-pre', JSON.stringify(rows, null, 2)));
      return wrap;
    }
    const props = itemSchema.properties ?? {};
    const columns = [...new Set([...Object.keys(props), ...rows.flatMap((r) => Object.keys(r))])];
    const table = el('table', 'cc-table');
    const head = el('tr');
    for (const c of columns) head.append(el('th', null, props[c]?.title ?? c));
    table.append(el('thead'), el('tbody'));
    table.tHead.append(head);
    for (const row of rows) {
      const tr = el('tr');
      for (const c of columns) {
        const td = el('td');
        td.append(this.#value(row[c], props[c] ?? {}));
        tr.append(td);
      }
      table.tBodies[0].append(tr);
    }
    wrap.append(table);
    return wrap;
  }

  #value(v, schema) {
    if (v === null || v === undefined) return document.createTextNode('—');
    const format = schema.format;
    if (format === 'uri' && typeof v === 'string') {
      const href = safeHref(v);
      if (href === null) return document.createTextNode(v);
      const a = el('a', 'cc-link', this.#t('open'));
      a.setAttribute('href', href);
      a.setAttribute('target', '_blank');
      a.setAttribute('rel', 'noopener noreferrer');
      a.setAttribute('title', href);
      return a;
    }
    if (format === 'cents' && Number.isInteger(v)) {
      const currency = this.getAttribute('currency') || 'EUR';
      return document.createTextNode(new Intl.NumberFormat(this.#lang(), { style: 'currency', currency }).format(v / 100));
    }
    if ((format === 'date-time' || format === 'date') && typeof v === 'string') {
      const d = new Date(v);
      if (!Number.isNaN(d.getTime())) {
        const options = format === 'date' ? { dateStyle: 'medium', timeZone: 'UTC' } : { dateStyle: 'medium', timeStyle: 'short' };
        const time = el('time', null, new Intl.DateTimeFormat(this.#lang(), options).format(d));
        time.setAttribute('datetime', v);
        return time;
      }
    }
    if (typeof v === 'boolean') return document.createTextNode(v ? '✓' : '✗');
    if (Array.isArray(v)) return this.#table(v, schema.items ?? {});
    if (typeof v === 'object') return el('pre', 'cc-pre', JSON.stringify(v, null, 2));
    return document.createTextNode(String(v));
  }
}

if (!customElements.get('cohete-commands')) {
  customElements.define('cohete-commands', CoheteCommands);
}

export { CoheteCommands };
