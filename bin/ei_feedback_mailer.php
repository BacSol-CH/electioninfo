<?php
/**
 * electioninfo Feedback-Mailer (läuft auf CT 106, CLI only).
 *
 * Versendet alle offenen, nicht-quarantänierten Feedbacks als eine Mail an
 * kontakt@electioninfo.ch — mit dem vollen Export als Text-Anhang.
 * Kein Agent liest den Feedback-Inhalt; der Text geht (nach Strip
 * unsichtbarer Zeichen beim Speichern, feedback_sanitize) direkt an den
 * Menschen.
 *
 * Aufruf:  php ei_feedback_mailer.php [--dry]
 * Loggt:   /var/log/ei_feedback_mailer.log (nur Metadaten, kein Volltext)
 * Exit:    0 = Mail versendet oder nichts zu senden, 1 = Fehler
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
$argv = $_SERVER['argv'] ?? [];
$DRY = in_array('--dry', $argv, true);

define('DB', '/var/lib/electioninfo/feedback.db');
define('MAIL_LOG', '/var/log/ei_feedback_mailer.log');
define('SMTP_HOST', 'mail.electioninfo.ch');  // CT106 kennt die Mailcow-WG nicht
define('SMTP_PORT', 587);
define('MAIL_FROM', 'kontakt@electioninfo.ch');
define('MAIL_TO', 'kontakt@electioninfo.ch');
define('PW_FILE', '/etc/ei_feedback_mailer_pass');

function mlog(string $msg): void {
    @file_put_contents(MAIL_LOG, date('c') . ' ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

/** Einfacher SMTP-Client: STARTTLS + AUTH LOGIN + MIME mit 1 Anhang. */
function smtp_send(string $subject, string $body, string $attachName, string $attachText): bool {
    $pw = trim((string)@file_get_contents(PW_FILE));
    if ($pw === '') { mlog('FEHLER: PW-Datei fehlt (' . PW_FILE . ')'); return false; }

    $boundary = 'ei-fb-' . bin2hex(random_bytes(8));
    $hdr  = "Date: " . gmdate('r') . "\r\n";
    $hdr .= "From: electioninfo.ch Feedback <" . MAIL_FROM . ">\r\n";
    $hdr .= "To: <" . MAIL_TO . ">\r\n";
    // Nicht-ASCII im Betreff RFC2047-codieren (Reader zeigen sonst Mojibake)
    $hdr .= "Subject: " . preg_replace_callback('/[^\x20-\x7E]+/', static function (array $m): string { return '=?UTF-8?B?' . base64_encode($m[0]) . '?='; }, $subject) . "\r\n";
    $hdr .= "Message-ID: <" . bin2hex(random_bytes(10)) . '@electioninfo.ch>' . "\r\n";
    $hdr .= "MIME-Version: 1.0\r\n";
    $hdr .= "Content-Type: multipart/mixed; boundary=\"" . $boundary . "\"\r\n";
    $hdr .= "Auto-Submitted: auto-generated\r\n";

    // Kompletter Body base64: verhindert dass Umlauts/Gesstriche (\u{2014}) bei
    // 8bit-Durchreichelei im Client als \u{FFFD} landen (Fund im ersten Live-Mail).
    $msg  = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
          . chunk_split(base64_encode($body . "\r\n"), 76, "\r\n");
    $msg .= "--{$boundary}\r\n"
          . "Content-Type: text/plain; charset=UTF-8; name=\"" . $attachName . "\"\r\n"
          . "Content-Disposition: attachment; filename=\"" . $attachName . "\"\r\n"
          . "Content-Transfer-Encoding: base64\r\n\r\n"
          . chunk_split(base64_encode($attachText), 76, "\r\n");
    $msg .= "--{$boundary}--\r\n";

    $fp = @stream_socket_client('tcp://' . SMTP_HOST . ':' . SMTP_PORT, $en, $es, 15);
    if (!$fp) { mlog("FEHLER: connect $es"); return false; }
    $expect = static function (int ...$codes) use ($fp) {
        $buf = '';
        while ($line = fgets($fp, 1024)) {
            $buf .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        return in_array((int)substr($buf, 0, 3), $codes, true);
    };
    $send = static function (string $cmd) use ($fp): void { fwrite($fp, $cmd . "\r\n"); };
    try {
        if (!$expect(220)) throw new Exception('greet');
        $send('EHLO electioninfo.ch');           if (!$expect(250)) throw new Exception('ehlo');
        $send('STARTTLS');                        if (!$expect(220)) throw new Exception('starttls');
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT))
            throw new Exception('crypto');
        $send('EHLO electioninfo.ch');           if (!$expect(250)) throw new Exception('ehlo2');
        $send('AUTH LOGIN');                      if (!$expect(334)) throw new Exception('auth');
        $send(base64_encode(MAIL_FROM));          if (!$expect(334)) throw new Exception('auth-user');
        $send(base64_encode($pw));                if (!$expect(235)) throw new Exception('auth-pass');
        $send('MAIL FROM:<' . MAIL_FROM . '>');   if (!$expect(250)) throw new Exception('mailfrom');
        $send('RCPT TO:<' . MAIL_TO . '>');       if (!$expect(250, 251)) throw new Exception('rcpt');
        $send('DATA');                            if (!$expect(354)) throw new Exception('data');
        // Headers wurden gebaut, aber NIE mitgeschickt — Reader zeigte deshalb
        // den nackten MIME-Kopf + Base64-Rohstuff als Mailtext (Fund im
        // zweiten Live-Mail 6.9.). Jetzt: hdr . msg vor dem Dot-Stuffing.
        $send(preg_replace('/^\./m', '..', $hdr . $msg) . '.');   // Dot-Stuffing
        if (!$expect(250)) throw new Exception('accepted');
        $send('QUIT');
        return true;
    } catch (Exception $ex) {
        mlog('FEHLER: SMTP ' . $ex->getMessage());
        return false;
    } finally {
        @fclose($fp);
    }
}

// --- offene, nicht-quarantänierte Einträge -----------------------------------
if (!is_file(DB)) { echo "DB fehlt\n"; exit(1); }
$d = new PDO('sqlite:' . DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$hasGate = true;
try { $d->query('SELECT quarantined FROM feedback LIMIT 0'); } catch (Throwable $e) { $hasGate = false; }
// Alles Offene — auch Quarantäne: der Mensch liest, nicht der Agent.
// Quarantäne-Einträge werden im Export nur als solche gekennzeichnet.
$rows = $d->query(
    $hasGate
      ? 'SELECT id, created, kind, contact, risk, quarantined, text FROM feedback WHERE processed=0 ORDER BY id'
      : 'SELECT id, created, kind, NULL AS risk, 0 AS quarantined, text FROM feedback ORDER BY id'
)->fetchAll(PDO::FETCH_ASSOC);

if (!$rows) { echo "KEINE_OFFENEN_EINTRAEGE_KEIN_MAIL\n"; exit(0); }

$fn = 'feedback-' . date('Ymd-His') . '.txt';
$export = "electioninfo.ch — Feedback-Export " . date('c') . "\n"
        . str_repeat('=', 60) . "\n\n";
foreach ($rows as $r) {
    $flags = [];
    if ((int)($r['quarantined'] ?? 0) === 1) $flags[] = 'Quarantäne(' . ($r['risk'] ?: '?') . ')';
    $export .= '#' . $r['id'] . '  ' . $r['created'] . '  [' . ($r['kind'] ?: 'allg') . ']'
             . (($r['contact'] ?? '') !== '' ? '  Kontakt: ' . $r['contact'] : '')
             . ($flags ? '  ACHTUNG ' . implode(' ', $flags) : '') . "\n"
             . $r['text'] . "\n\n";
}
$ids = implode(', ', array_column($rows, 'id'));
$body = "Hallo,\n\nes gibt " . count($rows) . " offene Feedback-Einträge (IDs: $ids).\n"
      . "Unsichtbare Zeichen sind beim Empfang schon entfernt — was hier\n"
      . "steht, ist alles, was gesendet wurde.\n\n"
      . "------------------------------------------------------------\n\n"
      . $export
      . "\n------------------------------------------------------------\n"
      . "Derselbe Export als Anhang: $fn\n\n"
      . "— electioninfo.ch Automatik\n";
$subject = 'electioninfo.ch: ' . count($rows) . ' offenes Feedback (#' . str_replace(', ', ' #', $ids) . ')';

if ($DRY) {
    echo "DRY-RUN — würde senden:\nBetreff: $subject\nAn: $ids\nAnhang: $fn (" . strlen($export) . " B)\n";
    exit(0);
}
if (smtp_send($subject, $body, $fn, $export)) {
    // Verarbeitete Entries aus dem Watch-Loop nehmen (sonst mailingt jeder neue
    // Eintrag die ganze offene Liste erneut — Fund im ersten Live-Betrieb).
    // Rows bleiben gespeichert bis zur manuellen Löschung nach dem Lesen.
    $in = implode(',', array_map('intval', array_column($rows, 'id')));
    $d->exec("UPDATE feedback SET processed=1 WHERE id IN ($in)");
    mlog("OK mail gesendet ids=[$ids] anhang=$fn processed=1 gesetzt");
    echo "MAIL_GESENDET ids=[$ids]\n";
    exit(0);
}
mlog("ABORT mailversand fehlgeschlagen ids=[$ids]");
echo "MAIL_FEHLER\n";
exit(1);
