/* round7.js — BacSol-Runde 7 (WIZ-01-Begleitung). Einmaliges Enhance-Script
 * auf dem Standard-Wizard (compare.php bindet es per eigenem <script>-Tag
 * ein; lib.php-Dateien sind lease-fremd, darum passiert das Anhängen des
 * Frische-Parameters am DOM statt am href im PHP-Template).
 *
 * WIZ-01: «Vergleich starten» = frischer Start. Der Entry-Button des
 * Headers (lib.php-Zeile <a class="cta" href="/compare">Vergleich starten</a>,
 * auf JEDER Seite im Layout) führt auf denselben Wizard-Entry ohne Reset —
 * alte Antworten im localStorage zählten weiter (Ticket-Diagnose). Hier
 * bekommt genau dieser Link ?fresh=1; compare.js löscht bei diesem
 * Parameter die Wizard-Zustände, BEVOR der Wizard sie liest, und entfernt
 * das fresh danach wieder aus der URL (F5 auf der frischen Seite frisst die
 * soeben gegebene Antwort nicht; Reload mitten im Wizard behält den Stand).
 *
 * Kein anderer Link wird getaggt: «zum Vergleich», «zurück zu deinen
 * Antworten», «Eigenen Vergleich starten» (geteilter Stand) und das
 * Auswerten-Formular bedeuten ausdrücklich WEITER so wie sie stehen.
 *
 * Grenze (Leader-Nachtrag nötig): auf Seiten ohne dieses Script (home.php,
 * /votes, …) trägt der Header-CTA das fresh noch nicht — dort bleibt der
 * Klick-Einstieg wartungsfrei erst nach einem Einzeiler in lib.php
 * (url('compare', ['fresh' => 1]) am CTA) bzw. home.php vollständig.
 * Auf dem Vergleich selbst — wo der Bug («ich hänge in meinem Alt-Stand»)
 * zuschlägt — wirkt der Reset ab hier. */
(function () {
  'use strict';
  try {
    var links = document.querySelectorAll('a.cta[href]');
    for (var i = 0; i < links.length; i++) {
      var a = links[i];
      if (!/^Vergleich starten$/.test((a.textContent || '').trim())) continue;
      if (!/\/compare$/.test(a.getAttribute('href'))) continue; /* nur der Wizard-Entry */
      var url = new URL(a.href, window.location.origin);
      if (url.searchParams.has('fresh')) continue;
      url.searchParams.set('fresh', '1');
      a.href = url.pathname + url.search;
      a.title = 'Frischer Start — deine gespeicherten Antworten in diesem Browser werden geleert';
    }
  } catch (e) {}
})();
