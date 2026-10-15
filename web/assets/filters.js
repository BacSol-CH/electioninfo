/* U-B (ux-2026-09-09e, BacSol 09.09 abends): Progressive Enhancement für die
 * Filter-Bar aus filter_bar() (web/lib.php) — immer offen (F1, PHP-Seite),
 * Sofort-Anwendung (F2) und Scroll-Retention nach Filter-Submit (F4).
 * Ohne JS passiert nichts davon: der «Filtern»-Button bleibt als normaler
 * GET-Submit-Fluss erhalten, Filter kumulieren trotzdem (hidden-Carry in
 * filter_bar). Kein CSS hier — native Controls + bestehende .filters-Regeln.
 *
 * F4-Begründung (Ticket-Wahl c statt a/b): (a) fetch+swap ist gesperrt — kein
 * Tabellencontainer der Filterseiten trägt eine stabile ID
 * (votes/politicians/politician/vote/partei rendern <table class="list"> ohne
 * id, teils in caller-eigenen <details class="rollcall">, vote.php hat zwei
 * Bars pro Seite) — und Aufrufer-Dateien sind nicht leasebar. Also (c)
 * sessionStorage: scrollY vor jeder Bar-Submission sichern, nach dem Neuladen
 * einmal wiederherstellen — robust gegen PHP-Render-Pipeline und Seiten-Cache
 * (kein Server-State). Beim Restore setzt (b) zusätzlich
 * history.scrollRestoration='manual', damit der Browser nicht mit seiner
 * nativen (bei veränderter Listenlänge falschen) Wiederherstellung
 * konkurriert; ohne Saved-Target bleibt 'auto' und Back/Forward verhalten.
 *
 * F2-Extra: Submit der Bar wird abgefangen und per Hand aufgebaut — leere
 * select/radio-Felder reisen NICHT mit (nativer GET-Submit schreibt sonst
 * party=&chamber=… hinters hidden-Carry und das letztewinscht-Regelwerk des
 * Query-Parsers würde gesetzte Params anderer Gruppen auslöschen; sichtbar
 * wurde das als «p=votes&chamber=&…»-URL im Browser-Test 09.09).
 */
(function () {
  'use strict';
  var KEY = '***';
  /* U-E (E4, ux-2026-09-09e): offene <details>-Dreiecke überleben den
   * Filter-Submit nicht — die Seite lädt neu und alles ist zu. Darum wie bei
   * der Scroll-Lösung (F4): BEFORE-SUBMIT die offenen Dreiecke in
   * sessionStorage (Schlüssel: Index im DOM + class + Summary-Textanfang,
   * damit verschobene Indizes nicht falsch wiederöffnen), AFTER-LOAD einmal
   * wieder auf open setzen. */
  var DKEY = 'ei.ei-details';
  /* TRI-01 (BacSol-Runde 7): das «Ausgangslage …»-Dreieck der Wizard-Karten
   * (compare.php, article.qcard im #wizard) bleibt default-closed — die
   * Wiederöffnen-Merkerei darf es nie wieder aufreissen. Darum beidseitig
   * ausgenommen: saveOpen nimmt es nie auf, restoreOpen öffnet es nie.
   * Eng gefasst auf Wizard-Karten (Summary-Anfang + qcard/#wizard-Nähe),
   * damit andere Dreiecke — auch künftige mit «Ausgangslage»-Summary und
   * die Filtrier-/Spalten-Dreiecke (fix/r7b) — unberührt bleiben.
   * Heute läuft filters.js auf dem Vergleich nicht (kein filter_bar() dort);
   * die Ausnahme ist die vom Ticket verlangte Sicherung gegen den Fall,
   * dass sich das je ändert. */
  var isAusgangslageTriangle = function (d) {
    var s = d.querySelector('summary');
    var txt = s ? (s.textContent || '').replace(/\s+/g, ' ').trim() : '';
    if (!/^Ausgangslage\b/.test(txt)) return false;
    return !!(d.closest && (d.closest('#wizard') || d.closest('article.qcard')));
  };
  var detailsSig = function (d, i) {
    var s = d.querySelector('summary');
    var txt = s ? (s.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 60) : '';
    return i + '|' + (d.className || '') + '|' + txt;
  };
  var saveOpen = function () {
    try {
      var all = document.querySelectorAll('details');
      var open = [];
      for (var i = 0; i < all.length; i++) {
        if (!all[i].open || isAusgangslageTriangle(all[i])) continue;
        open.push(detailsSig(all[i], i));
      }
      sessionStorage.setItem(DKEY, JSON.stringify(open));
    } catch (e) {}
  };
  var restoreOpen = function () {
    var raw = null;
    try { raw = sessionStorage.getItem(DKEY); if (raw !== null) sessionStorage.removeItem(DKEY); } catch (e) { return; }
    if (!raw) return;
    var want;
    try { want = JSON.parse(raw); } catch (e) { return; }
    if (!Array.isArray(want) || !want.length) return;
    var apply = function () {
      var all = document.querySelectorAll('details');
      for (var i = 0; i < all.length; i++) {
        if (all[i].open) continue;
        if (isAusgangslageTriangle(all[i])) continue;
        if (want.indexOf(detailsSig(all[i], i)) !== -1) all[i].open = true;
      }
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', apply);
    else apply();
  };
  restoreOpen();
  var save = function () {
    saveOpen();
    try { sessionStorage.setItem(KEY, String(window.scrollY | 0)); } catch (e) {}
  };

  /* --- Restore: zieht genau einmal --- */
  var target = NaN;
  try {
    var saved = sessionStorage.getItem(KEY);
    if (saved !== null) { sessionStorage.removeItem(KEY); target = parseInt(saved, 10); }
  } catch (e) {}
  if (target > 0) {
    if ('scrollRestoration' in history) {
      try { history.scrollRestoration = 'manual'; } catch (e) {}
    }
    var tries = 0;
    var restore = function () {
      // Die neue Liste kann beim ersten Frame noch kürzer sein als gespeichert
      // (Bilder/Pager); rAF-Schleife bis das Ziel scrollbar ist — nach ~60
      // Frames (1 s) wird abgebrochen, dann ist Seitenanfang ehrlich.
      if (window.scrollY >= target || ++tries > 60 ||
          target + window.innerHeight <= document.documentElement.scrollHeight) {
        window.scrollTo(0, target);
      } else {
        requestAnimationFrame(restore);
      }
    };
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', function () { requestAnimationFrame(restore); });
    } else {
      requestAnimationFrame(restore);
    }
  }

  var inBar = function (el) {
    var f = el.form || (el.closest ? el.closest('form') : null);
    return f && f.classList.contains('filters') ? f : null;
  };

  var doSubmit = function (f) {
    var fd = new FormData(f);
    var keys = [];
    fd.forEach(function (v, k) {
      if (typeof v === 'string' && v !== '' && keys.indexOf(k) === -1) keys.push(k);
    });
    var qs = keys.map(function (k) {
      return encodeURIComponent(k) + '=' + encodeURIComponent(fd.get(k));
    }).join('&');
    var base = (f.getAttribute('action') || location.pathname || '/').split('?')[0];
    location.href = qs ? base + '?' + qs : base;
  };

  /* --- F2 + F4: select/radio/checkbox der Bar ⇒ Scroll sichern, dann
     Submit. Capture-Phase läuft vor inline-onchange-Handlern — partei.php
     submit't schon heute selbst über form.submit() (KEIN submit-Event!);
     darum save() VOR dem Überspringen: auch dieser Pfad behält den Scroll.
     Ein zweiter Submit daneben wäre Doppel-Navigation, darum: Feld mit
     eigenem onchange wird übergangen. --- */
  document.addEventListener('change', function (ev) {
    var el = ev.target;
    if (!el || !el.tagName) return;
    var t = el.type;
    if (t !== 'select-one' && t !== 'select-multiple' && t !== 'radio' && t !== 'checkbox') return;
    var f = inBar(el);
    if (!f) return;
    save();
    if (el.getAttribute('onchange')) return; // Aufrufer submit't selbst (alt)
    el.form.dataset.eiSubmitting = '1';      // submit-Listener: nicht doppelt
    doSubmit(el.form);
  }, true);

  /* --- U-E (E4): Sortier-Links der Bar sind reine GET-Links (kein submit) —
   * auch sie laden die Seite neu, also vor der Navigation die offenen
   * Dreiecke sichern. Reset-Links bleiben unsaniert: «alles zu» ist dort
   * erwünschtes Verhalten. --- */
  document.addEventListener('click', function (ev) {
    var a = ev.target && ev.target.closest ? ev.target.closest('a.sort') : null;
    if (a && inBar(a)) saveOpen();
  }, true);

  /* --- F2-Submit + F4 für Button/Enter-Pfad: Bar-Submit abfangen, leer-
     freie URL bauen. data-Guard verhindert Rekursion/Doppelspeicherung. --- */
  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f || !f.classList || !f.classList.contains('filters')) return;
    if (f.dataset.eiSubmitting === '1') return;
    ev.preventDefault();
    save();
    doSubmit(f);
  }, true);
})();
