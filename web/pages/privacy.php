<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** /privacy — Datenschutz */
$title = 'Datenschutz';
ei_set_desc('Datenschutz bei example.org: keine Cookies, keine Konten, keine Analytik, keine Zugriffslogs — '
  . 'dein Abstimmungs-Vergleich lebt nur in deinem Browser, Feedback-Texte werden nach dem Lesen gelöscht.');
ob_start(); ?>
<h1>Datenschutz</h1>
<p class="meta">Stand: September 2026</p>

<h2>Grundsatz: wir speichern keine personenbezogenen Daten</h2>
<p>example.org ist ein privates, nicht-kommerzielles Informationsprojekt. Es gibt keine
Konten, keine Kommentare, keine Newsletter und keine Analytik. Wir setzen keinerlei Cookies,
kein Google Analytics, keine Social-Media-Plugins und keine externen Skripte oder
Schriftarten ein — alle Dateien werden von unserem eigenen Server ausgeliefert.</p>

<h2>Ihr Vergleich lebt nur in Ihrem Browser</h2>
<p>Im <a href="<?= e(url('compare')) ?>">Abstimmungs-Vergleich</a> werden Ihre Antworten
ausschliesslich im lokalen Speicher Ihres Browsers (localStorage) abgelegt — nicht auf dem Server,
nicht in einem Cookie. Der Server sieht sie nur in dem Moment, in dem Sie die Auswertung anfordern,
und berechnet daraus die Rangliste; gespeichert, weitergegeben oder mit Ihnen verknüpft wird dabei
nichts. Mit «Neu starten» bzw. «Antworten löschen» im Vergleich räumen Sie den lokalen Speicher —
danach ist nichts mehr vorhanden. Ohne JavaScript bleibt die Experten-Tabelle vollständig benutzbar;
auch dort reisen Ihre Angaben nur im Moment des Absendens zum Server.</p>

<h2>Server-Logdateien: keine IP, keine Browserkennung</h2>
<p>Wir protokollieren keine Zugriffe. Es werden weder IP-Adressen noch Zeitpunkt, aufgerufene
Adresse oder Browser-Kennung (User-Agent) gespeichert. Es existiert weder eine Zugriffsstatistik
noch eine Fehlerbeobachtung, die Personen zuordnen könnte. Der Betrieb der Website ist dadurch
bewusst «blind» — was dem Datenschutz dient und für ein Projekt ohne Nutzerkonten ohne Weiteres
tragbar ist.</p>

<h2>Personen- und Abstimmungsdaten</h2>
<p>Die auf dieser Site gezeigten Daten (Namen, Parteien, Kantone, Abstimmungsverhalten von
Parlamentarier:innen) stammen ausschliesslich aus der offiziellen, öffentlichen
OData-Schnittstelle des Schweizer Parlaments (<a href="https://www.parlament.ch" rel="noopener">parlament.ch</a>)
und betreffen Personen des öffentlichen Lebens in ihrer amtlichen Tätigkeit.
Wenn Sie trotzdem eine Berichtigung oder Löschung einer Person bemängeln möchten,
genügt eine kurze Nachricht an <a href="mailto:hello@example.com">hello@example.com</a>
— wir prüfen es und kommen dem, soweit vertretbar, nach.</p>

<h2>Ihre Rechte</h2>
<p>Es gelten das Schweizer DSG und, wo anwendbar, die DSGVO. Sie haben jederzeit Recht auf
Auskunft, Berichtigung und Löschung. Da wir über Sie nichts speichern — keine Konten, keine
Cookies, keine Zugriffsprotokolle — können wir Ihnen jeweils bestätigen, dass keine Daten
über Sie vorliegen; was Ihr Browser lokal speichert (Vergleichs-Antworten), haben nur Sie in
der Hand und löschen es selbst über «Neu starten»/«Antworten löschen» oder die Browser-Einstellungen.</p>

<h2>Hinweis</h2>
<p>Dieses Projekt ist <b>unabhängig und nicht offiziell</b>; es steht in keiner Verbindung zum
Schweizer Parlament oder einer Partei. Inhalte dienen der politischen Meinungsbildung;
trotz sorgfältiger Datenübernahme aus parlament.ch wird für Richtigkeit keine Gewähr übernommen.</p>

<p><a href="<?= e(url('home')) ?>">← Zur Startseite</a></p>
<?php $body = ob_get_clean();
