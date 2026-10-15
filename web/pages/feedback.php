<?php
if (!defined('FRONT_CONTROLLER')) { http_response_code(403); exit('Direkter Zugriff nicht erlaubt.'); } // FRONT_CONTROLLER

/** /feedback — Feedback-Kanal. Text landet in einer kleinen SQLite-DB
 *  (ausserhalb des Deploy-Baums, siehe feedback_db_path() in lib.php).
 *  Kein Cookie, keine IP, kein User-Agent — nur was du selbst schreibst. */
$GLOBALS['noindex_page'] = true; // Feedback-Seite soll nie indexiert werden

$DISCLAIMER = 'Wir lesen jedes Feedback und nutzen es, um diese Website zu verbessern. '
  . 'Dein Text wird dafür kurz auf unserem Server gespeichert und danach gelöscht. '
  . 'Schreib bitte keine personenbezogenen Daten über Dritte und keine rechtlich '
  . 'heiklen Details — das hier ist kein Rechtsberatungskanal.';

$sent = false; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $text = trim((string)($_POST['fb_text'] ?? ''));
    $contact = trim((string)($_POST['fb_contact'] ?? ''));
    $kind = in_array($_POST['fb_kind'] ?? '', ['allgemein', 'finish'], true) ? (string)$_POST['fb_kind'] : 'allgemein';
    $hlen = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
    if ($hlen < 3) {
        $err = 'Bitte schreib uns ein paar Zeichen — das Feld ist leer geblieben.';
    } elseif ($hlen > 4000) {
        $err = 'So lang? Bitte auf 4000 Zeichen kürzen (aktuell: ' . $hlen . ').';
    } elseif (mb_strlen($contact) > 120) {
        $err = 'Die Kontaktangabe ist zu lang (max. 120 Zeichen).';
    } else {
        $guards = [
            'hp'  => trim((string)($_POST['fb_site'] ?? '')),
            't0'  => (int)($_POST['fb_t'] ?? 0),
            'js'  => (string)($_POST['fb_js'] ?? ''),
            'tok' => (string)($_POST['fb_tok'] ?? ''),
        ];
        if (!feedback_form_ok($guards['tok'])) {
            $err = 'Das Formular ist abgelaufen — bitte Seite neu laden und erneut senden.';
        } else {
        try {
            $res = feedback_save($kind, $text, $contact !== '' ? $contact : null, $guards);
            if ($res === -2) {
                $err = 'Bitte aktiviere JavaScript für das Absenden (Anti-Spam) oder schreib an hello@example.com.';
            } else {
                $sent = true; // res===0: still verworfen (Bot/Rate) — Danke-Screen trotzdem, Angreifer lernt nichts
            }
        } catch (Throwable $ex) {
            error_log('electioninfo feedback: ' . $ex->getMessage());
            $err = 'Da ist etwas schiefgelaufen — bitte später erneut versuchen oder an hello@example.com schreiben.';
        }
        }
    }
}

$title = 'Feedback';
ei_set_desc('Feedback zu example.org: was ist unklar, was fehlt, was ist kaputt? Dein Text wird kurz auf dem Server '
  . 'gespeichert, gelesen und danach gelöscht — ohne Cookie, ohne IP-Protokoll, ohne Tracking.');
ob_start(); ?>
<h1>Feedback</h1>
<p class="meta">Was ist unklar, was fehlt, was ist kaputt? Kurze Hinweise reichen.</p>

<?php if ($sent): ?>
<p class="hint" style="border-color:var(--yes,#2c7)"><b>Danke!</b> Dein Feedback ist angekommen.
Wir lesen es, bauen ein was hilft und löschen die Nachricht anschliessend.</p>
<p><a href="<?= e(url('home')) ?>">Zur Startseite</a> ·
   <a href="<?= e(url('compare')) ?>">Zum Vergleich</a></p>
<?php else: ?>
<form method="post" action="<?= e(url('feedback')) ?>">
  <input type="hidden" name="fb_kind" value="allgemein">
  <input type="hidden" name="fb_t" value="<?= time() ?>">
  <input type="hidden" name="fb_tok" value="<?= e(feedback_form_token()) ?>">
  <input type="hidden" name="fb_js" value="0">
  <p style="position:absolute;left:-9999px" aria-hidden="true"><label>Bitte frei lassen<input type="text" name="fb_site" tabindex="-1" autocomplete="off"></label></p>
  <?php /* M-C (M7): Feld-Font >=16px (1rem) — iOS Safari zoomt sonst automatisch
     in jedes Formularfeld (<16px), was den Schirm aufbläst. type=email +
     inputmode=email bringt dazu die passende Mobil-Tastatur. */ ?>
  <p><label for="fbtext"><b>Dein Feedback</b></label><br>
  <textarea id="fbtext" name="fb_text" rows="6" maxlength="4000" required
    style="width:100%;max-width:640px;box-sizing:border-box;font-size:1rem"
    placeholder="z.B. «Die Parteifarben sind mir zu ähnlich» oder «Seite für Volksabstimmungen fehlt»"></textarea></p>
  <p><label for="fbcontact"> Kontakt (optional — nur wenn du eine Antwort willst)</label><br>
  <input id="fbcontact" type="email" name="fb_contact" maxlength="120" inputmode="email" autocomplete="email" style="width:100%;max-width:640px;box-sizing:border-box;font-size:1rem"
    placeholder="E-Mail">
  <br><small class="muted">Ohne Angabe können wir nicht antworten — das Feld bleibt einfach leer.</small></p>
  <?php if ($err !== ''): ?><p class="hint" style="border-color:var(--no,#c33)">⚠️ <?= e($err) ?></p><?php endif; ?>
  <p class="small muted" style="max-width:640px"><?= e($DISCLAIMER) ?></p>
  <p><button type="submit" class="bigbtn">Absenden →</button></p>
</form>
<script>document.querySelector('form[method=post]').addEventListener('submit',function(e){this.elements.fb_js.value='1';});</script>
<?php endif; ?>
<?php
$body = ob_get_clean();
