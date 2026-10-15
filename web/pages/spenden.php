<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** /spenden — Monero-Spende (statischer QR, kein externer Dienst) */
$title = 'Spenden';
ei_set_desc('example.org spenden: Server, Strom und Entwicklung — anonym mit Monero (XMR), ohne Konto '
  . 'und ohne dass wir erfahren, wer gespendet hat. Verwendung und Ablauf klar dokumentiert.');
$xmr = '835HCNvwokhLidN8gW9KNnK3yMhJN5kecFJjDcwf2FAMFvyKJ7aS4vWSSaEWERVeWC47VrjorwMbndroF3Af9YRmJZYJvmW';
ob_start(); ?>
<h1>Spenden</h1>
<p class="meta">Stand: September 2026</p>

<p>Diese Seite kostet Betrieb: Server, Strom und Bandbreite — und vor allem
Entwicklung, Wartung und Weiterentwicklung. Die Datenabgleiche mit dem Parlament
laufen zum Glück automatisiert. Spenden ermöglichen, dass sie weiterläuft — ohne
Werbung, ohne Verkauf eurer Daten, ohne Tracking.</p>

<?php /* D-2-Faltung (08.09): Erlärer-Prosa default-closed hinter <details>;
       * Kernpunkt steht in der Summary. QR, Adresse und «Wohin fliesst das
       * Geld?» bleiben sichtbar — Transparenz ist der Sinn der Seite. */ ?>
<details><summary>Warum Monero? — Absender, Empfänger und Betrag für Aussenstehende nicht sichtbar</summary>
<p>Monero (Kürzel <b>XMR</b>) ist digitales Geld, bei dem Absender, Empfänger und
Betrag für Aussenstehende nicht sichtbar sind — anders als bei Bitcoin, wo jede
Übertragung öffentlich nachlesbar ist. Für euch heisst das: keine Bank, kein
Konto, kein Name. Für uns: wir sehen nur, dass eine Spende eingegangen ist —
nicht, wer sie geschickt hat. Genau so wollen wir das.</p>
</details>

<h2>So kommst du zu Monero</h2>
<p>In drei Schritten:</p>
<ol>
<li><b>Kaufen:</b> Bei einer Börse deiner Wahl (z.B. Kraken, Coinify, Strike)
ein kleines bisschen XMR kaufen — schon ab ein paar Franken möglich.</li>
<li><b>Auszahlen:</b> Auf der Börse «Auszahlen / Withdraw» wählen und die unten
stehende Monero-Adresse einfügen (am besten kopieren, nicht abschreiben).</li>
<li><b>Fertig:</b> Nach dem Eingang ist die Spende wirksam. Eine Bestätigung,
Quittung oder Registrierung braucht es nicht — und gibt es bewusst auch nicht.</li>
</ol>
<p class="hint">Tipp: Monero hat Gebühren von wenigen Rappen und ist meist
innert Minuten da. Wenn eine Börse Monero nicht anbietet, ist sie für diesen
Zweck die falsche.</p>

<h2>Wohin fliesst das Geld?</h2>
<p>Klar benannt, ohne Werbezettel:</p>
<ul>
<li><b>Infrastruktur:</b> Server, Domain, Strom und Bandbreite für den Betrieb
von example.org.</li>
<li><b>Entwicklung, Wartung, Weiterentwicklung:</b> Code schreiben und
aktuell halten, neue Abstimmungsarten anpassen, Fehler beheben — das ist der
grösste Posten. Der laufende Datenabgleich mit parlament.ch passiert dagegen
automatisiert.</li>
<li><b>Reserven:</b> Rücklage für schlechte Monate, grössere Anpassungen oder
neue Vorlagen, die wir übernehmen wollen.</li>
</ul>
<p>Es gibt keinen Verein, keine Stiftung und keine Geschäftsstelle hinter dieser
Seite. Was reinkommt, fliesst direkt in den Betrieb — abzüglich dessen, was
Strom und Provider kosten.</p>

<h2>Was nach einer Spende passiert — und was nicht</h2>
<p>Du bekommst <b>keine</b> E-Mail-Bestätigung, <b>keinen</b> Namen auf einer
Spenderliste und <b>keine</b> Möglichkeit, uns mitzuteilen, dass du gespendet
hast. Das ist Absicht: Anonymität funktioniert nur, wenn wir gar keine Daten
dazu sammeln. Unsere Buchhaltung ist ein Zähler in der Wallet — mehr nicht.</p>
<p>Wenn du uns trotzdem etwas zur Spende sagen willst (z.B. «weiter so» oder
ein Thema, das dir fehlt): nutze <a href="<?= e(url('feedback')) ?>">das Feedback-Formular</a> —
die Nachricht und die Spende bleiben voneinander getrennt.</p>

<h2>Monero-Adresse</h2>
<p class="spende-qr"><img src="/assets/spende-xmr.png" width="240" height="240"
   alt="QR-Code der Monero-Spendeadresse"></p>
<p><code class="spende-addr" id="xmr"><?= e($xmr) ?></code></p>
<p><button type="button" class="btn" id="copy-xmr">Adresse kopieren</button></p>
<p class="hint">Achtung beim manuellen Abschreibens: Die Adresse beginnt mit «8»
und ist 95 Zeichen lang; nach dem Kopieren lieber den Anfang prüfen, als mühsam
nachkorrigieren.</p>

<p><a href="<?= e(url('home')) ?>">← Zur Startseite</a> · <a href="<?= e(url('privacy')) ?>">Datenschutz</a></p>
<script>
document.getElementById('copy-xmr').addEventListener('click', function () {
  navigator.clipboard.writeText(document.getElementById('xmr').textContent.trim());
  this.textContent = 'Kopiert ✓';
});
</script>
<?php $body = ob_get_clean();
