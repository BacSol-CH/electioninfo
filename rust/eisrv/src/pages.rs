//! Statische Seitenfamilie privacy/spenden — Port von `web/pages/privacy.php`
//! und `web/pages/spenden.php`. Der HTML-Rumpf ist wortgleich kopiert; einzige
//! Naht: die Domain-Strings (im Referenz-Checkout electioninfo.ch, im
//! veroeffentlichten Baum example.org) kommen aus Config.

use crate::chrome::{e, url, PageCtx};
use crate::config::Config;

pub struct PageOut {
    pub ctx: PageCtx<'static>,
    pub body: String,
}

/// /privacy — Datenschutz.
pub fn privacy(cfg: &Config) -> PageOut {
    let desc: &'static str = Box::leak(
        format!(
            "Datenschutz bei {}: keine Cookies, keine Konten, keine Analytik, keine Zugriffslogs — \
             dein Abstimmungs-Vergleich lebt nur in deinem Browser, Feedback-Texte werden nach dem Lesen gelöscht.",
            cfg.domain
        )
        .into_boxed_str(),
    );
    let mail = cfg.mail.as_str();
    let body = format!(
        concat!(
            "<h1>Datenschutz</h1>\n",
            "<p class=\"meta\">Stand: September 2026</p>\n",
            "\n",
            "<h2>Grundsatz: wir speichern keine personenbezogenen Daten</h2>\n",
            "<p>{domain} ist ein privates, nicht-kommerzielles Informationsprojekt. Es gibt keine\n",
            "Konten, keine Kommentare, keine Newsletter und keine Analytik. Wir setzen keinerlei Cookies,\n",
            "kein Google Analytics, keine Social-Media-Plugins und keine externen Skripte oder\n",
            "Schriftarten ein — alle Dateien werden von unserem eigenen Server ausgeliefert.</p>\n",
            "\n",
            "<h2>Ihr Vergleich lebt nur in Ihrem Browser</h2>\n",
            "<p>Im <a href=\"{u_compare}\">Abstimmungs-Vergleich</a> werden Ihre Antworten\n",
            "ausschliesslich im lokalen Speicher Ihres Browsers (localStorage) abgelegt — nicht auf dem Server,\n",
            "nicht in einem Cookie. Der Server sieht sie nur in dem Moment, in dem Sie die Auswertung anfordern,\n",
            "und berechnet daraus die Rangliste; gespeichert, weitergegeben oder mit Ihnen verknüpft wird dabei\n",
            "nichts. Mit «Neu starten» bzw. «Antworten löschen» im Vergleich räumen Sie den lokalen Speicher —\n",
            "danach ist nichts mehr vorhanden. Ohne JavaScript bleibt die Experten-Tabelle vollständig benutzbar;\n",
            "auch dort reisen Ihre Angaben nur im Moment des Absendens zum Server.</p>\n",
            "\n",
            "<h2>Server-Logdateien: keine IP, keine Browserkennung</h2>\n",
            "<p>Wir protokollieren keine Zugriffe. Es werden weder IP-Adressen noch Zeitpunkt, aufgerufene\n",
            "Adresse oder Browser-Kennung (User-Agent) gespeichert. Es existiert weder eine Zugriffsstatistik\n",
            "noch eine Fehlerbeobachtung, die Personen zuordnen könnte. Der Betrieb der Website ist dadurch\n",
            "bewusst «blind» — was dem Datenschutz dient und für ein Projekt ohne Nutzerkonten ohne Weiteres\n",
            "tragbar ist.</p>\n",
            "\n",
            "<h2>Personen- und Abstimmungsdaten</h2>\n",
            "<p>Die auf dieser Site gezeigten Daten (Namen, Parteien, Kantone, Abstimmungsverhalten von\n",
            "Parlamentarier:innen) stammen ausschliesslich aus der offiziellen, öffentlichen\n",
            "OData-Schnittstelle des Schweizer Parlaments (<a href=\"https://www.parlament.ch\" rel=\"noopener\">parlament.ch</a>)\n",
            "und betreffen Personen des öffentlichen Lebens in ihrer amtlichen Tätigkeit.\n",
            "Wenn Sie trotzdem eine Berichtigung oder Löschung einer Person bemängeln möchten,\n",
            "genügt eine kurze Nachricht an <a href=\"mailto:{mail}\">{mail}</a>\n",
            "— wir prüfen es und kommen dem, soweit vertretbar, nach.</p>\n",
            "\n",
            "<h2>Ihre Rechte</h2>\n",
            "<p>Es gelten das Schweizer DSG und, wo anwendbar, die DSGVO. Sie haben jederzeit Recht auf\n",
            "Auskunft, Berichtigung und Löschung. Da wir über Sie nichts speichern — keine Konten, keine\n",
            "Cookies, keine Zugriffsprotokolle — können wir Ihnen jeweils bestätigen, dass keine Daten\n",
            "über Sie vorliegen; was Ihr Browser lokal speichert (Vergleichs-Antworten), haben nur Sie in\n",
            "der Hand und löschen es selbst über «Neu starten»/«Antworten löschen» oder die Browser-Einstellungen.</p>\n",
            "\n",
            "<h2>Hinweis</h2>\n",
            "<p>Dieses Projekt ist <b>unabhängig und nicht offiziell</b>; es steht in keiner Verbindung zum\n",
            "Schweizer Parlament oder einer Partei. Inhalte dienen der politischen Meinungsbildung;\n",
            "trotz sorgfältiger Datenübernahme aus parlament.ch wird für Richtigkeit keine Gewähr übernommen.</p>\n",
            "\n",
            "<p><a href=\"/\">← Zur Startseite</a></p>\n"
        ),
        domain = e(&cfg.domain),
        u_compare = e(&url("compare", &[])),
        mail = e(mail),
    );
    let ctx = PageCtx {
        title: "Datenschutz",
        desc: Some(desc),
        canonical: Some("/privacy".to_string()),
        ..Default::default()
    };
    PageOut { ctx, body }
}

/// /spenden — Monero-Spende (statischer QR, kein externer Dienst).
pub fn spenden(cfg: &Config) -> PageOut {
    let desc: &'static str = Box::leak(
        format!(
            "{} spenden: Server, Strom und Entwicklung — anonym mit Monero (XMR), ohne Konto \
             und ohne dass wir erfahren, wer gespendet hat. Verwendung und Ablauf klar dokumentiert.",
            cfg.domain
        )
        .into_boxed_str(),
    );
    let xmr = "835HCNvwokhLidN8gW9KNnK3yMhJN5kecFJjDcwf2FAMFvyKJ7aS4vWSSaEWERVeWC47VrjorwMbndroF3Af9YRmJZYJvmW";
    let body = format!(
        concat!(
            "<h1>Spenden</h1>\n",
            "<p class=\"meta\">Stand: September 2026</p>\n",
            "\n",
            "<p>Diese Seite kostet Betrieb: Server, Strom und Bandbreite — und vor allem\n",
            "Entwicklung, Wartung und Weiterentwicklung. Die Datenabgleiche mit dem Parlament\n",
            "laufen zum Glück automatisiert. Spenden ermöglichen, dass sie weiterläuft — ohne\n",
            "Werbung, ohne Verkauf eurer Daten, ohne Tracking.</p>\n",
            "<p class=\"hint\">Der ganze Quelltext ist öffentlich:\n",
            "<a href=\"https://git.bacsol.ch/bacsol/electioninfo\">git.bacsol.ch/bacsol/electioninfo</a>.</p>\n",
            "\n",
            "<details><summary>Warum Monero? — Absender, Empfänger und Betrag für Aussenstehende nicht sichtbar</summary>\n",
            "<p>Monero (Kürzel <b>XMR</b>) ist digitales Geld, bei dem Absender, Empfänger und\n",
            "Betrag für Aussenstehende nicht sichtbar sind — anders als bei Bitcoin, wo jede\n",
            "Übertragung öffentlich nachlesbar ist. Für euch heisst das: keine Bank, kein\n",
            "Konto, kein Name. Für uns: wir sehen nur, dass eine Spende eingegangen ist —\n",
            "nicht, wer sie geschickt hat. Genau so wollen wir das.</p>\n",
            "</details>\n",
            "\n",
            "<h2>So kommst du zu Monero</h2>\n",
            "<p>In drei Schritten:</p>\n",
            "<ol>\n",
            "<li><b>Kaufen:</b> Bei einer Börse deiner Wahl (z.B. Kraken, Coinify, Strike)\n",
            "ein kleines bisschen XMR kaufen — schon ab ein paar Franken möglich.</li>\n",
            "<li><b>Auszahlen:</b> Auf der Börse «Auszahlen / Withdraw» wählen und die unten\n",
            "stehende Monero-Adresse einfügen (am besten kopieren, nicht abschreiben).</li>\n",
            "<li><b>Fertig:</b> Nach dem Eingang ist die Spende wirksam. Eine Bestätigung,\n",
            "Quittung oder Registrierung braucht es nicht — und gibt es bewusst auch nicht.</li>\n",
            "</ol>\n",
            "<p class=\"hint\">Tipp: Monero hat Gebühren von wenigen Rappen und ist meist\n",
            "innert Minuten da. Wenn eine Börse Monero nicht anbietet, ist sie für diesen\n",
            "Zweck die falsche.</p>\n",
            "\n",
            "<h2>Wohin fliesst das Geld?</h2>\n",
            "<p>Klar benannt, ohne Werbezettel:</p>\n",
            "<ul>\n",
            "<li><b>Infrastruktur:</b> Server, Domain, Strom und Bandbreite für den Betrieb\n",
            "von {domain}.</li>\n",
            "<li><b>Entwicklung, Wartung, Weiterentwicklung:</b> Code schreiben und\n",
            "aktuell halten, neue Abstimmungsarten anpassen, Fehler beheben — das ist der\n",
            "grösste Posten. Der laufende Datenabgleich mit parlament.ch passiert dagegen\n",
            "automatisiert.</li>\n",
            "<li><b>Reserven:</b> Rücklage für schlechte Monate, grössere Anpassungen oder\n",
            "neue Vorlagen, die wir übernehmen wollen.</li>\n",
            "</ul>\n",
            "<p>Hinter dieser Website steht Elio Bacchetta. Was reinkommt, fliesst direkt in\n",
            "den Betrieb — abzüglich dessen, was Strom und Provider kosten.</p>\n",
            "\n",
            "<h2>Was nach einer Spende passiert — und was nicht</h2>\n",
            "<p>Du bekommst <b>keine</b> E-Mail-Bestätigung, <b>keinen</b> Namen auf einer\n",
            "Spenderliste und <b>keine</b> Möglichkeit, uns mitzuteilen, dass du gespendet\n",
            "hast. Das ist Absicht: Anonymität funktioniert nur, wenn wir gar keine Daten\n",
            "dazu sammeln. Unsere Buchhaltung ist ein Zähler in der Wallet — mehr nicht.</p>\n",
            "<p>Wenn du uns trotzdem etwas zur Spende sagen willst (z.B. «weiter so» oder\n",
            "ein Thema, das dir fehlt): nutze <a href=\"{u_feedback}\">das Feedback-Formular</a> —\n",
            "die Nachricht und die Spende bleiben voneinander getrennt.</p>\n",
            "\n",
            "<h2>Monero-Adresse</h2>\n",
            "<p class=\"spende-qr\"><img src=\"/assets/spende-xmr.png\" width=\"240\" height=\"240\"\n",
            "   alt=\"QR-Code der Monero-Spendeadresse\"></p>\n",
            "<p><code class=\"spende-addr\" id=\"xmr\">{xmr}</code></p>\n",
            "<p><button type=\"button\" class=\"btn\" id=\"copy-xmr\">Adresse kopieren</button></p>\n",
            "<p class=\"hint\">Achtung beim manuellen Abschreibens: Die Adresse beginnt mit «8»\n",
            "und ist 95 Zeichen lang; nach dem Kopieren lieber den Anfang prüfen, als mühsam\n",
            "nachkorrigieren.</p>\n",
            "\n",
            "<p><a href=\"/\">← Zur Startseite</a> · <a href=\"/privacy\">Datenschutz</a></p>\n",
            "<script>\n",
            "document.getElementById('copy-xmr').addEventListener('click', function () {{\n",
            "  navigator.clipboard.writeText(document.getElementById('xmr').textContent.trim());\n",
            "  this.textContent = 'Kopiert ✓';\n",
            "}});\n",
            "</script>\n"
        ),
        domain = e(&cfg.domain),
        u_feedback = e(&url("feedback", &[])),
        xmr = e(xmr),
    );
    let ctx = PageCtx {
        title: "Spenden",
        desc: Some(desc),
        canonical: Some("/spenden".to_string()),
        ..Default::default()
    };
    PageOut { ctx, body }
}

/// Generischer 404-Chrome (Port von `ei_404()` in index.php).
pub fn not_found() -> PageOut {
    let body = concat!(
        "<h1>404 — Seite nicht gefunden</h1><p>Diese Seite existiert nicht. ",
        "<a href=\"/\">Zur Startseite</a></p>"
    )
    .to_string();
    let ctx = PageCtx {
        title: "Seite nicht gefunden",
        noindex: true,
        canonical: None,
        ..Default::default()
    };
    PageOut { ctx, body }
}
