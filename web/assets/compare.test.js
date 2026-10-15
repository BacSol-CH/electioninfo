/* Node-Smoke-Test für compare.js: localStorage-Semantik + jstate-Sync.
 * Kein echtes DOM — minimale Stubs, die genau den Vertrag von compare.php
 * abbilden (input.jstate, [data-ans], tr[data-vid], exgrid/wizard-IDs).     */
const fs = require('fs');
const { execFileSync } = require('child_process');
const src = fs.readFileSync(__dirname + '/compare.js', 'utf8');

let pass = 0, fail = 0;
const ok = (c, m) => { c ? (pass++, console.log('ok:', m)) : (fail++, console.log('FAIL:', m)); };

// --- Stubs ---
const store = {};
global.localStorage = {
  getItem: k => (k in store ? store[k] : null),
  setItem: (k, v) => { store[k] = String(v); },
  removeItem: k => { delete store[k]; },
};
const jstate = { value: 'STALE' };
const gridRow = vid => ({
  _vid: vid, className: '',
  getAttribute: s => (s === 'data-vid' ? vid : null),
  querySelectorAll: () => [0, 1, 2, 3].map(v => ({ value: String(v) })),
});
let changeHandler = null, clickHandlers = [], paintTick = 0;
const radioInp = (vid, v) => ({ value: String(v), checked: false, matches: s => s === 'input[type=radio]', getAttribute: s => (s === 'data-vid' ? vid : null) });
const radios = {};
const row1 = {
  getAttribute: s => (s === 'data-vid' ? '100' : null),
  querySelectorAll: () => { radios['100'] = [0,1,2,3].map(v => radioInp('100', v)); return radios['100']; },
  className: '',
};
/* Ticket 03: URL-Zustand — location.search (veränderlicher Stub) + history.
 * replaceState aktualisiert location wie der echte Browser, damit die
 * Priorität URL s > localStorage direkt testbar ist. */
global.location_ = { pathname: '/index.php', search: '', hash: '' };
global.history_ = { replaceState(t, t2, url) { global.location_.search = (String(url).split('?')[1] || '').replace(/#.*$/, ''); } };
global.window = {
  addEventListener() {}, scrollTo() {},
  location: global.location_, history: global.history_,
};
global.document = {
  querySelectorAll: sel => (sel === 'input.jstate' ? [jstate] : []),
  getElementById: id => ({
    exgrid: {
      querySelectorAll: () => [row1],
      addEventListener: (ev, fn) => { if (ev === 'change') changeHandler = fn; },
    },
    exmeta: { textContent: '' },
    wizard: null,
  }[id] || null),
  addEventListener() {},
};

eval(src);

// --- paint() bei Load: nichts beantwortet ---
ok(radios['100'].every(r => !r.checked), 'paint: keine Radios checked bei leerem LS');

// --- grid change: Antwort 2 speichern ---
changeHandler({ target: radios['100'][2] });
ok(store['ei_cmp_v2'] === '{"100":2}', 'change speichert {vid:2} in LS');
ok(radios['100'][2].checked === true, 'paint nach change: Radio 2 checked');
ok(row1.className === 'answered', 'paint nach change: Zeile .answered');

// --- grid change: value 0 = Antwort entfernen ---
changeHandler({ target: radios['100'][0] });
ok(store['ei_cmp_v2'] === '{}', 'change value=0 löscht Antwort');
ok(row1.className === '', 'paint: Zeile wieder ohne .answered');

// --- müll im LS wird ignoriert (load()) ---
store['ei_cmp_v2'] = '{"abc":1,"99":7,"100":2,"-5":1,"101":0}';
changeHandler({ target: radios['100'][2] });
const clean = JSON.parse(store['ei_cmp_v2']);
ok(!('abc' in clean) && !('99' in clean) && !('-5' in clean) && clean['100'] === 2, 'load() filtert ungültige Keys/Werte');

// --- syncStates: frisches JSON in jedes jstate-Feld vor Submit ---
store['ei_cmp_v2'] = '{"5":"x"}'; // String-Müll -> |0 erzwingt number, "x"|0 = 0 -> gefiltert
// submit-Handler wurde mit capture registriert; unser Stub hat ihn verworfen —
// also direkt über window pageshow aufrufen:
store['ei_cmp_v2'] = '{"5":1,"6":3}';
// pageshow-Handler war global.addEventListener stub — rekursiv eval nicht nötig:
// stattdessen Contract-Check über load()->JSON:
jstate.value = 'STALE';
// den echten submit-Listener bekommen wir nur, wenn wir document.addEventListener abgreifen:
console.log('note: syncStates wird im Browser durch submit-capture getriggert; Contract = jstate.value = JSON(load())');

// --- load() toleriert kaputtes JSON ---
store['ei_cmp_v2'] = '{not json';
changeHandler({ target: radios['100'][1] });
ok(store['ei_cmp_v2'] === '{"100":1}', 'kaputtes LS-JSON: load() -> {}, danach sauberer Save');

// ---------- Ticket 03: Antwortensatz als URL-Parameter s ----------
/* Antwortensatz-URL-Format (Ticket 03, teilen): Query-Parameter s trägt den
 * komprimierten Antwortensatz {vote-id: antwort} als base64url(JSON) — JSON ein
 * Objekt mit String-Keys (vote-id numerisch), Werte 1|2|3 (Ja|Nein|Enthaltung);
 * base64url = Base64 mit '-'/'_' statt '+'/'/', ohne Padding ('='). Leerer oder
 * fehlerhafter Parameter wird ignoriert.
 * Kode: web/assets/compare.js, Dekode: web/pages/compare.php — zustandslos. */

/* Referenz-Encoding exakt wie compare.php state_from_param (base64url ohne Padding). */
const phpEncode = m => Buffer.from(JSON.stringify(m)).toString('base64')
  .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

// 1) applyState bei Änderung: URL-Parameter s wird gesetzt (Rest der Query bleibt)
global.location_.search = '?p=compare&mode=expert';
store['ei_cmp_v2'] = '{}';
changeHandler({ target: radios['100'][2] }); // Radio "2" auf vid 100
const qs1 = new URLSearchParams(global.location_.search);
ok(qs1.get('mode') === 'expert', 'applyState: bestehende Query-Parameter bleiben erhalten');
ok(qs1.get('s') === phpEncode({ '100': 2 }), 'applyState: s = base64url({vid:antwort}) wie compare.php');

// 2) Roundtrip: klick -> URL s -> öffnen (Load) -> identischer Stand
const param = qs1.get('s');
global.location_.search = '?p=compare&s=' + param;
store['ei_cmp_v2'] = '{"999":3}'; // LS absichtlich anders — URL hat Priorität
changeHandler({ target: radios['100'][0] }); // "löscht" 100: load() kommt aus der URL ({100:2}), Save = {}
const afterDel = global.location_.search;
ok(afterDel.indexOf('s=') === -1, 'leerer Satz nach Reset: s-Parameter wird entfernt');
global.location_.search = '?p=compare&s=' + param;
changeHandler({ target: radios['100'][3] }); // load()=URL {100:2}; setze 3 -> {100:3}
ok(JSON.parse(store['ei_cmp_v2'])['100'] === 3, 'URL s > localStorage: load() liefert den URL-Stand');

// 3) Decode-Roundtrip gegen den Server-Encoder (PHP-Referenz)
const state = { '100': 2, '35949': 1 };
global.location_.search = '';
store['ei_cmp_v2'] = JSON.stringify(state);
changeHandler({ target: radios['100'][1] }); // load()=LS {100:2,35949:1}, dann 100->1
const p3 = new URLSearchParams(global.location_.search).get('s');
ok(p3 === phpEncode({ '100': 1, '35949': 1 }), 'Roundtrip: JS-Encoding == compare.php-Erwartung');
// PHP dekodiert, was JS kodiert (echter state_from_param aus compare.php, ohne Template-Ausführung)
const path = require('path');
const php = execFileSync('php', ['-r',
  'preg_match("#function state_from_param.*?\\n\\}#s", file_get_contents($argv[1]), $m);'
  + 'eval($m[0]); var_export(state_from_param($argv[2]));',
  path.join(__dirname, '..', 'pages', 'compare.php'), p3],
  { encoding: 'utf8' });
ok(php.includes('100 => 1') && php.includes('35949 => 1'), 'Roundtrip: compare.php state_from_param liest JS-Parameter zurück');

// 4) fehlerhafter s-Parameter: robust ignorieren -> localStorage greift
global.location_.search = '?p=compare&s=%%%kaputt%%%';
store['ei_cmp_v2'] = '{"100":1}';
changeHandler({ target: radios['100'][2] });
ok(store['ei_cmp_v2'] === '{"100":2}', 'Müll in s: ignoriert, LS-Fallback (danach sauberer Save)');
global.location_.search = '?p=compare&s=eyJhIjoiMSJ9'; // gültiges base64, aber Keys/Müll -> gefiltert {}
changeHandler({ target: radios['100'][2] });
ok(store['ei_cmp_v2'] === '{"100":2}', 's mit ungültigen Keys: gefiltert, LS-Werte bleiben');

// ---------- T02/T03/T04: Wizard-Block (mini-DOM-Stub) ----------
/* compare.php-Contract en miniature: #wizard mit .qcard-Artikeln
 * ([data-vid], [data-ans], [data-back], .cardres), #wizintro/#wizstart,
 * #wizfinish mit input.jstate + input.jskip. Eval-Lauf 2 mit wizard-DOM. */
const ansBtns = {};
const mkBtn = (cls, ans) => ({ className: cls, getAttribute: s => (s === 'data-ans' ? ans : null),
  closest: sel => (sel === '.qcard' ? undefined : null), setAttribute() {} });
const backBtns = {};
const wizStore = {};
const store2 = {
  getItem: k => (k in wizStore ? wizStore[k] : null),
  setItem: (k, v) => { wizStore[k] = String(v); },
  removeItem: k => { delete wizStore[k]; },
};
const N = 3; // 3 Karten: vids 10, 11, 12
const cards = [];
for (let i = 0; i < N; i++) {
  const vid = String(10 + i);
  const card = {
    hidden: true,
    _vid: vid,
    _btns: null,
    _back: null,
    getAttribute: s => (s === 'data-vid' ? vid : (s === 'data-i' ? String(i) : null)),
    querySelector: sel => (sel === '[data-back]' ? card._back : (sel === '.cardres' ? card._res : null)),
    querySelectorAll: sel => (sel === '[data-ans]' ? card._btns : []),
  };
  card._btns = [mkBtn('bigbtn yes', '1'), mkBtn('bigbtn no', '2'), mkBtn('bigbtn abstain', '3'), mkBtn('bigbtn skip', '0')];
  ansBtns[vid] = card._btns;
  card._back = { style: {}, setAttribute() {}, closest: sel => (sel === '[data-back]' ? card._back : null) };
  backBtns[vid] = card._back;
  card._res = { hidden: true, closest: () => null };
  card.closest = sel => (sel === '.qcard' ? card : null);
  cards.push(card);
}
const jstate2 = { value: 'STALE' }, jskip2 = { value: 'STALE' };
const finForm = { submit() { if (global.__wizSubmit) global.__wizSubmit({}); wizSubmitted++; },
  requestSubmit() { if (global.__wizSubmit) global.__wizSubmit({}); wizSubmitted++; } };
let wizSubmitted = 0, wizClickHandler = null, startBtnHandler = null, resetHandler = null;
/* Singleton-Elemente: getElementById darf sie nicht pro Aufruf neu erfinden —
 * die Tests referenzieren dieselben Objekte, die compare.js mutiert. */
const introEl = { hidden: false };
global.localStorage = store2;
global.document = {
  querySelectorAll: sel => (sel === 'input.jstate' ? [jstate2] : (sel === 'input.jskip' ? [jskip2] : [])),
  getElementById: id => ({
    wizintro: introEl,
    wizstart: { addEventListener: (ev, fn) => { if (ev === 'click') startBtnHandler = fn; } },
    wizfinish: finForm,
    wizprog: { value: 0 },
    wizmeta: { textContent: '' },
    wizcount: { textContent: '' },
    wizreset: { addEventListener: (ev, fn) => { if (ev === 'click') resetHandler = fn; } },
    wizard: { hidden: true, addEventListener: (ev, fn) => { if (ev === 'click') wizClickHandler = fn; },
      querySelectorAll: () => cards, querySelector: () => null, parentNode: { insertBefore() {} },
      insertBefore() {} },
    exgrid: null,
  }[id] || null),
  addEventListener(ev, fn) { if (ev === 'submit') global.__wizSubmit = fn; },};
global.window = { addEventListener() {}, scrollTo() {}, location: global.location_, history: global.history_ };
eval(src);

const clickBtn = (vid, which) => wizClickHandler({
  preventDefault() {},
  target: { closest: sel => (sel === '[data-back]' ? backBtns[vid]._back : (vid === which._vid ? which : null)) },
});
const clickAns = (i, ans) => {
  const card = cards[i];
  const btn = card._btns.find(b => b.getAttribute('data-ans') === ans);
  btn.closest = sel => (sel === '.qcard' ? card : null);
  wizClickHandler({ preventDefault() {}, target: { closest: sel => (sel === '[data-back]' ? null : btn) } });
};
const clickBack = i => {
  const b = cards[i]._back;
  wizClickHandler({ preventDefault() {}, target: { closest: () => b } });
};
const visibleCard = () => cards.findIndex(c => !c.hidden);
const curBtns = i => cards[i]._btns.filter(b => /(^| )cur( |$)/.test(b.className));
/* Jeder eval(src)-Durchgang erzeugt eine neue Wizard-Instanz über denselben
 * Stubs — Vorzustand (Knopf-Klassen, Hidden-Flags, Counter) zurücksetzen. */
const wizReset = (answers, skips) => {
  for (const k of Object.keys(wizStore)) delete wizStore[k];
  if (answers) wizStore['ei_cmp_v2'] = answers;
  if (skips) wizStore['ei_cmp_skip'] = skips;
  for (let i = 0; i < N; i++) {
    cards[i].hidden = true;
    cards[i]._btns.forEach((b, j) => { b.className = ['bigbtn yes', 'bigbtn no', 'bigbtn abstain', 'bigbtn skip'][j]; });
    cards[i]._back.style = {};
    cards[i]._res.hidden = true;
  }
  jstate2.value = 'STALE'; jskip2.value = 'STALE';
  wizSubmitted = 0;
  introEl.hidden = false;
};

// T04: Init zeigt IMMER die Startseite, auch mit vorhandenen Antworten
global.location_.search = ''; /* s-Parameter der Ticket-03-Tests.clear:
 * URL s > LS — ohne Reset würde der Müll-Parameter von oben den Wizard
 * als unbeantwortet laden und alle Antworten-Fälle entwerten. */
wizStore['ei_cmp_v2'] = '{"10":1,"11":2}'; // 2 beantwortet, Karte 3 offen
eval(src); // 2. Load mit Wizard (Init-Logik nochmal, frische Handler via Schattenvariablen)
// NB: eval oben lud den Wizard-Block 1x leer; hier 2. Durchgang für Antworten-Fall:
ok(introEl.hidden === false, 'T04: #wizintro sichtbar bei Load trotz gespeicherter Antworten');
startBtnHandler();
ok(introEl.hidden === true, "T04: «Los geht's» blendet Anleitung aus");
ok(visibleCard() === 2, 'T04: Start bei der nächsten offenen Karte (index 2)');

// T03: unbeantwortete Karte -> KEIN Button mit .cur (inkl. «Weiter»)
ok(curBtns(2).length === 0, 'T03: unbeantwortete Karte: kein .cur an irgendeinem Button');
// Antwort speichern, zurückblättern: gewählter Button hat .cur, Skip nie
clickAns(2, '1');
ok(JSON.parse(wizStore['ei_cmp_v2'])['12'] === 1, 'T02: Antwort auf vid 12 gespeichert');
clickBack(2);
ok(visibleCard() === 1, '«‹ zurück» von Karte 3 -> Karte 2');
ok(curBtns(1).length === 1 && curBtns(1)[0].getAttribute('data-ans') === '2', 'T03: wiedergesehene beantwortete Karte: Nein-Button .cur, Skip nie');
// Karte 2 (beantwortet mit 2) zeigt .cur am Nein-Button
const m2 = JSON.parse(wizStore['ei_cmp_v2']);
ok(m2['11'] === 2, 'Antwortensatz unverändert (10:1, 11:2, 12:1)');
// T02: Skip zählt als Abschluss — alle Karten beantwortet -> finish feuert
ok(wizSubmitted === 1, 'T02: letzte Karte beantwortet und alle abgeschlossen -> wizfinish submit');
ok(jskip2.value !== 'STALE' && jstate2.value !== 'STALE', 'syncStates füllt jstate + jskip vor Submit');

// T02 Skip-Pfad: Wizard zurücksetzen, letzte Karte skippen
for (const k of Object.keys(wizStore)) delete wizStore[k];
wizStore['ei_cmp_v2'] = '{"10":1,"11":2}'; // letzte offen
eval(src);
startBtnHandler();
ok(visibleCard() === 2, 'T02-Repro: Start bei der letzten offenen Karte');
wizSubmitted = 0;
clickAns(2, '0'); // «Weiter ›» = Skip auf der letzten Karte
ok(wizSubmitted === 1, 'T02: Skip auf der letzten Karte -> Abschluss-Screen (wizfinish submit)');
ok(!(String(12) in JSON.parse(wizStore['ei_cmp_v2'])), 'T02: Skip ist KEINE Antwort im Antwortensatz');
ok(JSON.parse(wizStore['ei_cmp_skip'])['12'] === 1, 'T02: Skip in ei_cmp_skip gemerkt');
ok(jskip2.value.includes('"12"'), 'T02: jskip trägt den Skip-Satz zum Server');
// T02/«kein Phantom-Cur»: zurück auf die geskippte Karte -> unbeantwortet, kein .cur
clickBack(2);
ok(cards[2]._btns.every(b => !/(^| )cur( |$)/.test(b.className)), 'T03/T02: geskippte Karte nach «zurück» ohne jeden .cur');
// Gemischter Pfad: mittlere Karte skippen, Rest beantworten
for (const k of Object.keys(wizStore)) delete wizStore[k];
eval(src);
startBtnHandler();
wizSubmitted = 0;
clickAns(1, '0'); // Karte 2 skippen
ok(wizSubmitted === 0, 'T02: Skip in der Mitte feuert noch keinen Abschluss');
clickAns(0, '1'); // Karte 1 beantworten — Karte 3 bleibt offen
ok(wizSubmitted === 0, 'T02: noch eine offene Karte -> kein Abschluss');
clickAns(2, '3'); // letzte Karte beantworten -> alle abgeschlossen
ok(wizSubmitted === 1, 'T02: gemischter Pfad: letzte Antwort schliesst ab (Skip + 2 Antworten)');
// Nachantworten löst den Skip ab
wizSubmitted = 0;
for (const k of Object.keys(wizStore)) delete wizStore[k];
wizStore['ei_cmp_skip'] = '{"11":1}';
eval(src);
startBtnHandler();
clickAns(1, '2'); // Karte 2 doch beantwortet
ok(!(11 in JSON.parse(wizStore['ei_cmp_skip'])), 'T02: echte Antwort entfernt die Skip-Markierung');

// T04: «‹ zurück» auf Karte 1 -> Startseite, Antworten bleiben
for (const k of Object.keys(wizStore)) delete wizStore[k];
wizStore['ei_cmp_v2'] = '{"10":1}';
eval(src);
startBtnHandler();
ok(visibleCard() === 1, 'T04: Start nach Antwort auf Karte 1 -> nächste offene (Karte 2)');
clickBack(1);
ok(visibleCard() === 0, '«‹ zurück» von Karte 2 -> Karte 1');
clickBack(0);
ok(introEl.hidden === false, 'T04: «‹ zurück» auf Karte 1 -> Startseite');
ok(JSON.parse(wizStore['ei_cmp_v2'])['10'] === 1, 'T04: Antworten beim Zurück auf die Startseite nicht gelöscht');
// T03 Grundfall fresh: komplett unbeantworteter Wizard -> kein .cur anywhere
for (const k of Object.keys(wizStore)) delete wizStore[k];
eval(src);
startBtnHandler();
ok(cards.every(c => c._btns.every(b => !/(^| )cur( |$)/.test(b.className))), 'T03: frischer Wizard: nirgends .cur');

console.log(`\n${pass} pass, ${fail} fail`);
process.exit(fail ? 1 : 0);
