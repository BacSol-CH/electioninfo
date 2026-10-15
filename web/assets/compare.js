/* electioninfo — Vergleich ohne Cookies/Session. Alle Antworten leben im
 * localStorage (KEY ei_cmp_v2: {voteId: 1|2|3}, 0 = gelöscht); der Wizard-
 * index in ei_cmp_wiz; mit «Weiter ›» übersprungene Karten in ei_cmp_skip
 * ({voteId: 1} — Skip zählt als Karten-Abschluss für den Abschluss-Screen,
 * nie als Antwort; T02). Der Server sieht die Karte ausschliesslich als
 * verstecktes JSON-Feld (input.jstate) im Moment des Absendens und speichert
 * nichts. Kein Cookie, keine Session, kein Server-Log von IP/Browser.
 * v2: Polaritäts-Fix 09/2026 — Antworten unter ei_cmp_v1 wurden gegen die
 * Roh-Achse (Empfehlungs-Polarität) gegeben und zählen nicht mehr mit.
 * Ticket 03: der Antwortensatz ist zusätzlich als URL-Parameter s teilbar
 * (history.replaceState bei jeder Änderung); beim Laden gilt URL s >
 * localStorage. Server-Dekodierung: web/pages/compare.php — zustandslos.
 * N14 (defensive Doku): Die Karten-Labels («Ja bedeutet …») kommen FERTIG
 * geflippt vom Server (vote_reco_flip/pv_axis_nr — Volksfrage-Achse). Der
 * Client speichert und überträgt ausschliesslich rohe Antwort-Codes 1|2|3
 * (Ja|Nein|Enthaltung auf DER angezeigten Achse) — achsen-agnostisch by design.
 * Jede künftige client-seitige Ja→Empfehlung-Nachableitung (z.B. aus
 * data-Attributen) würde die Achse ein zweites Mal verbiegen und verletzt den
 * Polaritäts-Contract: Flip-Autorität ist einzig der Server. */
(function () {
  'use strict';
  var KEY = 'ei_cmp_v2', WKEY = 'ei_cmp_wiz', SKEY = 'ei_cmp_skip';

  /* WIZ-01 (BacSol-Runde 7): «Vergleich starten» = frischer Start. Der
   * Einstieg über den Button trägt ?fresh=1 (round7.js taggt die
   * «Vergleich starten»-Links auf dieser Seite); die Wizard-Altstände
   * werden geleert, BEVOR der Wizard zum ersten Mal liest.
   * Trust-the-code-Abweichung vom Ticket-Wortlaut: die Ticket-Diagnose
   * nennt Zeile 22 mit KEY='ei_cmp_wiz' + SKEY und will damit «alte
   * Antworten zählen nicht» — im Code trägt Zeile 22 aber drei Schlüssel:
   * ei_cmp_v2 (Antworten) + ei_cmp_wiz (Index) + ei_cmp_skip (Skips).
   * Ohne den Wisch der Antworten bliebe der diagnosierte Bug intakt
   * (closedCount aus Uralt-Antworten => nach einer Antwort «geschlossen»
   * => Auto-Auswertung; Start spränge zur einen offenen Karte statt «alle
   * Karten mit frischem Zähler»). Gewischt wird darum derselbe Dreiklang
   * wie beim «Neu starten» (wizreset).
   * Nur dieser Einstieg: der Parameter wird nach dem Konsumieren aus der
   * URL entfernt, damit ein F5 auf der ersten frischen Seite nicht die
   * soeben gegebene Antwort frisst; Reload/Blättern/Auswerten mitten im
   * Wizard behalten den Stand wie bisher. */
  if (/[?&]fresh=1(?:&|$)/.test(window.location.search || '')) {
    try {
      localStorage.removeItem(KEY);
      localStorage.removeItem(WKEY);
      localStorage.removeItem(SKEY);
    } catch (e) {}
    try {
      var fp = new URLSearchParams(window.location.search || '');
      fp.delete('fresh');
      var fqs = fp.toString();
      window.history.replaceState(null, '', window.location.pathname
        + (fqs ? '?' + fqs : '') + (window.location.hash || ''));
    } catch (e) {}
  }

/* Antwortensatz-URL-Format (Ticket 03, teilen): Query-Parameter s trägt den
 * komprimierten Antwortensatz {vote-id: antwort} als base64url(JSON) — JSON ein
 * Objekt mit String-Keys (vote-id numerisch), Werte 1|2|3 (Ja|Nein|Enthaltung);
 * base64url = Base64 mit '-'/'_' statt '+'/'/', ohne Padding ('='). Leerer oder
 * fehlerhafter Parameter wird ignoriert.
 * Kode: web/assets/compare.js, Dekode: web/pages/compare.php — zustandslos. */
  function b64urlEncode(str) {
    return btoa(str).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }
  function b64urlDecode(s) {
    var t = s.replace(/-/g, '+').replace(/_/g, '/');
    while (t.length % 4) t += '=';
    return atob(t);
  }
  function encodeState(m) { return b64urlEncode(JSON.stringify(m)); }
  function decodeState(s) { /* -> Map oder null bei fehlerhaftem Parameter */
    try {
      var o = JSON.parse(b64urlDecode(s));
      if (!o || typeof o !== 'object' || Array.isArray(o)) return null;
      var clean = {};
      for (var k in o) {
        var v = o[k] | 0;
        if (/^[0-9]+$/.test(k) && v >= 1 && v <= 3) clean[k] = v;
      }
      for (var k2 in clean) return clean; // leerer Satz = kein URL-State -> LS-Fallback
      return null;
    } catch (e) { return null; }
  }
  function urlParamS() {
    try {
      var m = /[?&]s=([^&]*)/.exec(window.location.search || '');
      return m && m[1] ? decodeState(decodeURIComponent(m[1])) : null;
    } catch (e) { return null; }
  }
  /* Zentrale Mutation: localStorage + URL (nur s setzen/löschen, Rest bleibt). */
  function applyState(m) {
    cmpConsumed = true; /* P22: ab der ersten eigenen Änderung zählt der eigene
                           Stand; der Seed des gespeicherten Links ist verbraucht */
    save(m);
    try {
      var params = new URLSearchParams(window.location.search || '');
      if (answeredCount(m)) params.set('s', encodeState(m)); else params.delete('s');
      params.delete('l'); /* P22: eigene Antwort überschreibt den gespeicherten Satz — der Token verlässt die URL */
      var qs = params.toString();
      window.history.replaceState(null, '', window.location.pathname
        + (qs ? '?' + qs : '') + (window.location.hash || ''));
    } catch (e) {}
  }

  /* Hinweis auf invalidierte v1-Antworten (einmalig); v1-Rest wird gelöscht. */
  function v1Notice() {
    try {
      var old = JSON.parse(localStorage.getItem('ei_cmp_v1') || 'null');
      if (old === null) return;
      var n = 0; for (var k in old) if (old[k] > 0) n++;
      localStorage.removeItem('ei_cmp_v1');
      if (n > 0) {
        var w = document.getElementById('wizard') || document.getElementById('exgrid');
        if (w) {
          var p = document.createElement('p');
          p.className = 'hint';
          p.textContent = 'Hinweis: Deine ' + n + ' gespeicherten Antworten von vor dem 04.09.2026 wurden ungültig gemacht — bei Volksinitiativen wurde bis anhin über die Parlamentsempfehlung abgestimmt statt über die Vorlage. Bitte starte den Vergleich neu.';
          w.parentNode.insertBefore(p, w);
        }
      }
    } catch (e) {}
  }

  /* P22 (Vergleich speichern): gespeicherte Kurzlinks (/compare?l=<Token>)
   * senden den Antwortsatz serverseitig im JSON-Block #cmpseed mit — er ist
   * gegen die Identitäten des aktuellen Korpus re-ankert (bin/savecmp.php).
   * Priorität im Client: Seed > URL-Parameter s > localStorage, aber nur bis
   * zur ersten eigenen Änderung: danach zählt der eigene Satz (der Seed ist
   * verbraucht und das l-Argument verschwindet bei jeder Mutation aus der
   * URL). Ohne Seed-Block (kein Token, unbekannt, leer) bleibt alles exakt
   * beim bisherigen Verhalten — old ?s=-Links sind von diesem Zweig unberührt. */
  var cmpSeedData = null, cmpSeedRead = false, cmpConsumed = false;
  function cmpSeed() {
    if (!cmpSeedRead) {
      cmpSeedRead = true;
      try {
        var el = document.getElementById('cmpseed');
        if (el) {
          var o = JSON.parse(el.textContent || '{}');
          if (o && typeof o === 'object' && !Array.isArray(o)) {
            var seed = {};
            for (var k in o) {
              var v = o[k] | 0;
              if (/^[0-9]+$/.test(k) && v >= 1 && v <= 3) seed[k] = v;
            }
            for (var k2 in seed) cmpSeedData = seed; // leerer Seed = kein Zustand -> URL/LS-Pfad
          }
        }
      } catch (e) { cmpSeedData = null; }
    }
    return cmpConsumed ? null : cmpSeedData;
  }
  function load() {
    // Priorität beim Laden: gespeicherter Link (P22) > URL-Parameter s > localStorage.
    var seed = cmpSeed();
    if (seed) return seed;
    var fromUrl = urlParamS();
    if (fromUrl) return fromUrl;
    try {
      var o = JSON.parse(localStorage.getItem(KEY) || '{}');
      var clean = {};
      for (var k in o) {
        var v = o[k] | 0;
        if (/^[0-9]+$/.test(k) && v >= 1 && v <= 3) clean[k] = v;
      }
      return clean;
    } catch (e) { return {}; }
  }
  function save(m) { try { localStorage.setItem(KEY, JSON.stringify(m)); } catch (e) {} }
  function wizIdx() { var n = parseInt(localStorage.getItem(WKEY) || '0', 10); return isNaN(n) ? 0 : n; }
  function setWiz(n) { try { localStorage.setItem(WKEY, String(n)); } catch (e) {} }
  function answeredCount(m) { var n = 0; for (var k in m) if (m[k] > 0) n++; return n; }

  /* T02: Skip-Merksatz (SKEY: {voteId: 1}). Eine Karte gilt als
   * «abgeschlossen», sobald sie beantwortet ODER mit «Weiter ›» übersprungen
   * wurde — nur so findet der Wizard-Ende-Pfad zum Abschluss-Screen. Ein
   * später gesetztes Startseiten-Gate (T04) existiert nicht mehr. */
  function loadSkip() {
    try {
      var o = JSON.parse(localStorage.getItem(SKEY) || '{}'), clean = {};
      for (var k in o) if (/^[0-9]+$/.test(k) && o[k] | 0) clean[k] = 1;
      return clean;
    } catch (e) { return {}; }
  }
  function saveSkip(s) { try { localStorage.setItem(SKEY, JSON.stringify(s)); } catch (e) {} }

  /* Jedes Formular mit verstecktem .jstate-Feld vor dem Absenden frisch befüllen.
   * .jskip (T02): dieselbe Übung für den Skip-Merksatz — der Abschluss-Trigger
   * (#wizfinish) muss dem Server sagen, welche Karten bewusst übersprungen
   * wurden («abgeschlossen» ≠ «beantwortet»). Skips reisen NIE im s-Link mit. */
  function syncStates() {
    var s = JSON.stringify(load());
    var els = document.querySelectorAll('input.jstate');
    for (var i = 0; i < els.length; i++) els[i].value = s;
    var sk = JSON.stringify(loadSkip());
    var sks = document.querySelectorAll('input.jskip');
    for (var j = 0; j < sks.length; j++) sks[j].value = sk;
  }
  document.addEventListener('submit', syncStates, true);
  window.addEventListener('pageshow', syncStates); // Back-Forward-Cache

  /* ---------- EXPERTEN-TABELLE ---------- */
  var grid = document.getElementById('exgrid');
  if (grid) {
    var rows = grid.querySelectorAll('tr[data-vid]');
    var meta = document.getElementById('exmeta');
    function paint() {
      var m = load(), tot = answeredCount(m);
      for (var i = 0; i < rows.length; i++) {
        var vid = rows[i].getAttribute('data-vid');
        var radios = rows[i].querySelectorAll('input[type=radio]');
        rows[i].className = '';
        for (var r = 0; r < radios.length; r++) {
          var v = parseInt(radios[r].value, 10);
          var on = m.hasOwnProperty(vid) && m[vid] === v;
          radios[r].checked = on;
        }
        if (m.hasOwnProperty(vid)) rows[i].className = 'answered';
      }
      if (meta) meta.textContent = tot + (tot === 1 ? ' Antwort' : ' Antworten') + ' gespeichert — nur in diesem Browser';
    }
    /* Klick aufs aktive Radio zählt ab (BacSol 07.09, Item-8-Grenze):
     * Radios nativ nicht abwählbar — mousedown merkt sich den Aktiven-
     * Zustand, click räumt auf. change greift nur bei echten Wechseln
     * (A→B oder leer→A); nach change feuert click immer, also ist die
     * Reihenfolge change (setzt) → click (löscht bei was='1') korrekt. */
    grid.addEventListener('mousedown', function (ev) {
      var t = ev.target;
      var inp = t.matches && t.matches('input[type=radio]') ? t
        : (t.closest ? t.closest('label.rb') && t.closest('label.rb').querySelector('input[type=radio]') : null);
      if (!inp) return;
      inp.dataset.was = inp.checked ? '1' : '';
    });
    grid.addEventListener('change', function (ev) {
      var inp = ev.target;
      if (!inp.matches || !inp.matches('input[type=radio]')) return;
      var vid = inp.getAttribute('data-vid'), m = load();
      var v = parseInt(inp.value, 10);
      /* Feedback #20 item 8 (07.09): kein «keine Angabe»-Radio mehr.
       * change feuert bei Radios nur beim AKTIVIEREN (Browser-nativ),
       * Abwahl läuft ausschliesslich über den click-Handler unten. */
      if (v >= 1 && v <= 3) m[vid] = v; else delete m[vid];
      applyState(m); paint();
    });
    grid.addEventListener('click', function (ev) {
      var inp = ev.target;
      if (!inp.matches || !inp.matches('input[type=radio]')) return;
      if (inp.dataset.was !== '1') return;
      inp.dataset.was = '';
      if (!inp.checked) return; /* Tastatur o. ä.: native Regel greift schon */
      inp.checked = false;
      var m = load();
      delete m[inp.getAttribute('data-vid')];
      applyState(m); paint();
      inp.blur(); /* damit ein Raum-Klick nicht erneut aktiviert */
    });
    var exr = document.getElementById('exreset');
    if (exr) exr.addEventListener('click', function () {
      if (confirm('Alle Antworten in diesem Browser löschen?')) { applyState({}); paint(); }
    });
    paint();
  }

  /* ---------- STANDARD-WIZARD ---------- */
  var wiz = document.getElementById('wizard');
  if (wiz) {
    var cards = [].slice.call(wiz.querySelectorAll('.qcard'));
    var prog = document.getElementById('wizprog');
    var metaW = document.getElementById('wizmeta');
    var countW = document.getElementById('wizcount');
    var intro = document.getElementById('wizintro'); /* Feedback #20 item 7:
     * die Anleitung ist die erste Seite des Quiz — der Server liefert
     * #wizard[hidden]; JS zeigt sie erst nach «Los geht's». Ohne JS greift
     * das <noscript>-<style> in compare.php (Karten bleiben sichtbar). */
    /* I-35 (Fix-Board 09.09): Fortschritts-Zeile auf der Anleitung — beim
     * Wiedereintritt («‹ zurück» auf Karte 1) sieht der Nutzer, dass sein
     * Stand erhalten bleibt, statt «bei Null» zu fürchten. Volltext bleibt
     * stehen (BacSol T04), die Zeile ergänzt. */
    var introProg = document.getElementById('wizproghint');
    var introProgN = document.getElementById('wizproghintn');
    function paintIntroProgress() {
      if (!introProg) return;
      var n = uniAnswered();
      if (n > 0 && n < cards.length) {
        if (introProgN) introProgN.textContent = String(n);
        introProg.hidden = false;
      } else {
        introProg.hidden = true;
      }
    }
    function showIntro(on) {
      if (!intro) return;
      intro.hidden = !on;
      wiz.hidden = !!on;
      if (on && prog) prog.value = 0;
      if (on) paintIntroProgress();
      if (on) window.scrollTo(0, 0);
      if (typeof barSync === 'function') barSync(); /* ANSWER-01-Nachtrag (Verifizierer-Befund B): ohne diesen Aufruf bliebe beim Zurück zur Startseite ein veralteter Leisten-Zustand bis zum nächsten Scroll/Resize — unsichtbar heute, aber ein Ghost-Bar-Risiko bei jeder künftigen CSS-Umbauung. */
    }
    function uniAnswered() {
      var m = load(), n = 0;
      cards.forEach(function (c) { if (m[c.getAttribute('data-vid')] > 0) n++; });
      return n;
    }
    /* T02: «abgeschlossen» = beantwortet ODER bewusst mit «Weiter ›»
     * übersprungen (SKEY). Skip zählt nie als Antwort, nur als Karten-Abschluss. */
    function closedCount() {
      var m = load(), sk = loadSkip(), n = 0;
      cards.forEach(function (c) {
        var vid = c.getAttribute('data-vid');
        if (m[vid] > 0 || sk[vid]) n++;
      });
      return n;
    }
    function show(i) {
      i = Math.max(0, Math.min(cards.length - 1, i));
      setWiz(i);
      var m = load();
      for (var c = 0; c < cards.length; c++) cards[c].hidden = (c !== i);
      if (prog) prog.value = i;
      if (metaW) metaW.textContent = 'Frage ' + (i + 1) + ' / ' + cards.length + ' (' + uniAnswered() + ' beantwortet)';
      if (countW) countW.textContent = 'Frage ' + (i + 1) + ' / ' + cards.length;
      var backBtn = cards[i].querySelector('[data-back]');
      /* T04 (08.09): «‹ zurück» gibt es auf JEDER Karte — auf Karte 1 führt
       * es zur Startseite (Anleitung) zurück, ohne Antworten zu löschen
       * (Handler im Klick-Block unten). */
      if (backBtn) {
        backBtn.style.visibility = 'visible';
        backBtn.setAttribute('title', i === 0 ? 'Zurück zur Anleitung' : 'Zur vorherigen Frage');
      }
      var btns = cards[i].querySelectorAll('[data-ans]');
      var cur = m[cards[i].getAttribute('data-vid')] || 0;
      /* Ergebnis-Zeile (beide Kammern) erst nach der Antwort sichtbar — so
       * bleibt das Urteil unbeeinflusst (Versprechen auf der Karte). */
      var cr = cards[i].querySelector('.cardres');
      if (cr) cr.hidden = !(cur > 0);
      for (var b = 0; b < btns.length; b++) {
        btns[b].className = btns[b].className.replace(/ cur/g, '');
        /* T03 (08.09): der Auswahl-Rahmen gehört nur auf die tatsächlich
         * gewählte Antwort (cur ∈ {1,2,3}); der Skip-Button (data-ans=0)
         * wird nie gerahmt — auf unbeantworteten Karten hat kein Button .cur. */
        if (cur > 0 && parseInt(btns[b].getAttribute('data-ans'), 10) === cur) btns[b].className += ' cur';
      }
      window.scrollTo(0, 0);
      barSync(); /* ANSWER-01: Leiste an den neuen Kartenstand anpassen */
    }
    /* ---------- ANSWER-01 (Feedback #21.5b, BacSol-Wort 14.09 «ja») ----------
     * Klebende Antwortleiste (#ansbar, Markup compare.php, CSS style.css):
     * klebt an der Unterkante des SICHTBAREN BEREICHS, solange eine Karte
     * offen ist — Ja / Nein / Enthaltung / Weiter › + «‹ zurück» + Zähler
     * «Frage X / N» (Spiegel von #wizcount). Warum eine globale Leiste statt
     * des bestehenden I-07-Klebens: die Karten-Aktionsleiste (#wizard
     * .qcard>form) klebt am Karten-Rand, nicht am Viewport — ihr
     * sticky-Kontext ist die Karte selbst. Ist die Karte höher als der
     * Viewport (ERL-01 macht den Langtext immer offen → hohe Karten),
     * erscheint der Streifen erst, wenn man die Karte ganz durchgescrollt
     * hat: genau das «immer runterscrollen zum Antworten» (#21.5b).
     * Die Leiste ersetzt das Karten-Kleben (CSS body.ansbar-on blendet
     * #wizard .qcard>form mit visibility:hidden aus — Layout bleibt, Knöpfe
     * werden aus der Leiste durchgereicht), also zeigt immer GENAU eine
     * Knopfreihe — von Anfang an, ohne Scrollen.
     * Reine Affordance-Duplikatin: jeder Leisten-Klick wird an den echten
     * Button der aktuellen Karte weitergereicht (.click()); Antwort-, Skip-
     * und Abschlusslogik bleibt ungeteilt im einen Klick-Handler unten —
     * kein eigener Zustandszweig, keine Scoring-Kopie. Ohne JS/ohne Leiste
     * bleibt alles beim bisherigen I-07-Zustand (hidden-Attribut).
     * Kurz-Screen-Schutz: die Leiste weicht, sobald das Footer-Formular
     * «Auswerten» (#wizfoot) in den Viewport läuft — sie überdeckt es nie. */
    var bar = document.getElementById('ansbar');
    var barCount = document.getElementById('ansbarcount');
    var foot = document.getElementById('wizfoot');
    function currentCard() {
      for (var i = 0; i < cards.length; i++) if (!cards[i].hidden) return cards[i];
      return null;
    }
    function barSync() {
      /* Ausnahmensicher: die Leiste ist eine reine Affordance-Duplikatin —
       * wenn ihre Messung in einer ungewohnten Umgebung scheitert (alter
       * Browser ohne getBoundingClientRect, Test-Harness ohne dieses
       * Element), weicht sie still und die kanonischen Karten-Knöpfe
       * bleiben wie bisher sichtbar und bedienbar (I-07-Zustand). */
      if (!bar) return;
      try {
        var showBar = false;
        var card = null;
        if (!wiz.hidden) {
          card = currentCard();
          if (card && card.getBoundingClientRect) {
            var vh = window.innerHeight || 0;
            var cr = card.getBoundingClientRect();
            var footTop = (foot && foot.getBoundingClientRect) ? foot.getBoundingClientRect().top : vh + 1;
            showBar = cr.top < vh && cr.bottom > 0 && footTop >= vh;
          }
        }
        if (document.body && document.body.classList) document.body.classList.toggle('ansbar-on', showBar);
        bar.hidden = !showBar;
        if (!showBar) return;
        if (barCount && countW) barCount.textContent = countW.textContent;
        var m = load();
        var cur = m[card.getAttribute('data-vid')] || 0;
        var bb = bar.querySelectorAll('[data-bar-ans]');
        for (var b = 0; b < bb.length; b++) {
          bb[b].className = bb[b].className.replace(/ cur/g, '');
          /* T03-Regel gespiegelt: Rahmen nur auf der gewählten Antwort, nie am
           * Skip (data-bar-ans=0, cur ∈ {1,2,3}). */
          if (cur > 0 && parseInt(bb[b].getAttribute('data-bar-ans'), 10) === cur) bb[b].className += ' cur';
        }
        /* «‹ zurück»-Titel spiegeln (Karte 1: «Zurück zur Anleitung», T04) —
         * der Klick wird unten an den kanonischen Button weitergereicht. */
        var bk = bar.querySelector('[data-bar-back]');
        var canonBack = card.querySelector('[data-back]');
        if (bk && canonBack) bk.title = canonBack.getAttribute('title') || '';
      } catch (e) {
        try {
          bar.hidden = true;
          if (document.body && document.body.classList) document.body.classList.remove('ansbar-on');
        } catch (e2) { /* nichts weiter — Knöpfe der Karte bleiben der Weg */ }
      }
    }
    window.addEventListener('scroll', barSync, { passive: true });
    window.addEventListener('resize', barSync);
    barSync();
    wiz.addEventListener('click', function (ev) {
      /* ANSWER-01: Leisten-Knöpfe leiten an den kanonischen Button gleicher
       * Stufe der aktuellen Karte weiter — der re-entry-Klick läuft durch
       * den einen Handler unten. Identitäts-Prüfung (Knopf sitzt physisch in
       * #ansbar) statt closest(): so fallen Klicks auf echte Kartenknöpfe —
       * auch die durchgereichten — sicher durch und nehmen den normalen
       * Pfad; die Beantwortungslogik bleibt ein einziges Mal im Code. */
      if (bar && ev.target && bar.contains(ev.target)) {
        var barVal = ev.target.getAttribute ? ev.target.getAttribute('data-bar-ans') : null;
        var isBarBack = ev.target.getAttribute ? ev.target.hasAttribute('data-bar-back') : false;
        if (barVal !== null || isBarBack) {
          ev.preventDefault();
          var cc = currentCard();
          if (cc) {
            var canon = isBarBack ? cc.querySelector('[data-back]')
                                  : cc.querySelector('[data-ans="' + barVal + '"]');
            if (canon && canon.click) canon.click();
          }
          return;
        }
      }
      var back = ev.target.closest ? ev.target.closest('[data-back]') : null;
      if (back) {
        ev.preventDefault();
        /* T04 (08.09): «‹ zurück» auf der ERSTEN Karte führt zur Startseite
         * (Anleitung) zurück — Antworten bleiben erhalten, «Los geht's»
         * bringt einen auf die nächste offene Karte zurück. */
        if (wizIdx() === 0) { showIntro(true); return; }
        show(wizIdx() - 1);
        return;
      }
      var btn = ev.target.closest ? ev.target.closest('[data-ans]') : null;
      if (!btn) return;
      ev.preventDefault();
      var card = btn.closest('.qcard');
      var vid = card.getAttribute('data-vid');
      var idx = cards.indexOf(card);
      var a = parseInt(btn.getAttribute('data-ans'), 10);
      var m = load(), sk = loadSkip();
      /* T02: «abgeschlossen» ≠ «beantwortet» — Skip (a===0) merkt die Karte
       * in SKEY (unbeantwortet!), eine spätere echte Antwort löst den Skip
       * wieder ab. Der Antwortensatz selbst bleibt unverändert 1|2|3|delete. */
      if (a === 0) { delete m[vid]; sk[vid] = 1; }
      else { m[vid] = a; delete sk[vid]; }
      saveSkip(sk);
      applyState(m);
      /* Ticket 04 (Nirando): keine Auto-Direkt-Auswertung mehr. Erst wenn JEDE
       * Karte abgeschlossen ist (beantwortet ODER bewusst übersprungen, T02),
       * führt die Interaktion auf der letzten Karte zum Abschluss-Screen
       * («geschafft» + Top-3 + CTA). requestSubmit feuert das submit-Event,
       * damit syncStates jstate UND jskip frisch befüllt. */
      var fin = document.getElementById('wizfinish');
      if (fin && closedCount() >= cards.length && answeredCount(m) > 0) {
        if (fin.requestSubmit) fin.requestSubmit(); else fin.submit();
        return;
      }
      if (idx >= cards.length - 1) {
        /* T02: Ende erreicht, aber es gibt noch offene Karten (nie beantwortet,
         * nie geskippt) — statt lautlos auf derselben Karte einzuklemmen,
         * zurück zur ersten offenen Karte blättern (dieselbe Regel wie beim
         * Start: nächste offene Karte). */
        var firstOpen = idx, om = load(), osk = loadSkip();
        for (var oi = 0; oi < cards.length; oi++) {
          var ovid = cards[oi].getAttribute('data-vid');
          if (!(om[ovid] > 0) && !osk[ovid]) { firstOpen = oi; break; }
        }
        show(firstOpen);
        return;
      }
      show(idx + 1);
    });
    var wr = document.getElementById('wizreset');
    if (wr) wr.addEventListener('click', function () {
      if (confirm('Fortschritt und alle Antworten in diesem Browser löschen?')) {
        setWiz(0); applyState({});
        try { localStorage.removeItem(SKEY); } catch (e) {}
        show(0); showIntro(true);
      }
    });
    /* T04 (08.09, BacSol): die Startseite (#wizintro) ist bei JEDEM Besuch
     * die erste Seite — das alte Intro-Lese-Gate in localStorage (einmal
     * Anleitung gelesen = für immer übersprungen) fällt ersatzlos weg.
     * Antworten bleiben erhalten; «Los geht's» öffnet die nächste offene
     * Karte. Ohne JS greift wie bisher das <noscript>-<style> in compare.php. */
    var ws = document.getElementById('wizstart');
    if (ws) ws.addEventListener('click', function () {
      showIntro(false);
      show(wizIdx());
    });
    var startIndex = Math.min(wizIdx(), Math.max(0, cards.length - 1));
    /* Feedback #8: bei wiedergefundenen Antworten startet der Wizard bei der
     * nächsten offenen Karte, nicht am Ende des beantworteten Bands. T02:
     * «offen» = weder beantwortet noch geskippt. */
    (function () {
      var m = load(), sk = loadSkip(); if (!answeredCount(m) && !closedCount()) return;
      for (var i = 0; i < cards.length; i++) {
        var vid = cards[i].getAttribute('data-vid');
        if (!(m[vid] > 0) && !sk[vid]) { startIndex = i; return; }
      }
    })();
    show(startIndex);
    showIntro(true); /* T04: Startseite bei jedem Besuch — kein Gate mehr. */
  }
  v1Notice();
})();
