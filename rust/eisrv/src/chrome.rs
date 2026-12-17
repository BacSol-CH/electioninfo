//! Port von `web/lib.php` page() + url()/assets_ver()/e()/pv_date_de()-Helfer.
//! Byte-Treue ist das Acceptance-Kriterium (issue #1): jedes Leerzeichen und
//! jeder Zeilenumbruch dieses Moduls spiegelt die Live-Vorlage in
//! `web/lib.php` (Stand des Referenz-Checkouts). Aendere hier nur nach
//! identischer PHP-Aenderung — der Byte-Compare-Harness faengt Abweichungen.

use crate::config::Config;

/// PHP `htmlspecialchars($s, ENT_QUOTES)`: & < > " ' — Reihenfolge: & zuerst.
pub fn e(s: &str) -> String {
    let mut out = String::with_capacity(s.len());
    for c in s.chars() {
        match c {
            '&' => out.push_str("&amp;"),
            '<' => out.push_str("&lt;"),
            '>' => out.push_str("&gt;"),
            '"' => out.push_str("&quot;"),
            '\'' => out.push_str("&#039;"), // ENT_QUOTES -> &#039;
            _ => out.push(c),
        }
    }
    out
}

/// Pretty-Routen wie `pretty_routes()` in lib.php: Route -> Id-Key ('' = ohne).
/// Nur die im Rust-Service angebundenen Familien werden je gebraucht; die
/// Tabelle bleibt vollstaendig, damit url()/canonical-Umgebung identisch bleibt.
pub fn pretty_route(page: &str) -> Option<&'static str> {
    Some(match page {
        "votes" | "vote" | "politicians" | "politician" | "compare" | "deviations" => "id",
        "parties" | "partei" => "abbr",
        "party" => "f",
        "privacy" | "spenden" | "feedback" => "",
        _ => return None,
    })
}

/// PHP `rawurlencode`.
fn rawurlencode(s: &str) -> String {
    let mut out = String::new();
    for b in s.bytes() {
        match b {
            b'A'..=b'Z' | b'a'..=b'z' | b'0'..=b'9' | b'-' | b'_' | b'.' | b'~' => {
                out.push(b as char)
            }
            _ => out.push_str(&format!("%{b:02X}")),
        }
    }
    out
}

/// PHP `http_build_query` fuer unsere flachen String-Params (RFC1738: Space=+).
fn http_build_query(params: &[(&str, String)]) -> String {
    params
        .iter()
        .map(|(k, v)| format!("{}={}", rawurlencode(k).replace("%7E", "~"), urlencode_form(v)))
        .collect::<Vec<_>>()
        .join("&")
}

fn urlencode_form(s: &str) -> String {
    let mut out = String::new();
    for b in s.bytes() {
        match b {
            b'A'..=b'Z' | b'a'..=b'z' | b'0'..=b'9' | b'-' | b'_' | b'.' => out.push(b as char),
            b' ' => out.push('+'),
            b'~' => out.push('~'),
            _ => out.push_str(&format!("%{b:02X}")),
        }
    }
    out
}

/// Port von `url($page, $params)` — Params als geordnete Liste (PHP-Reihenfolge!).
pub fn url(page: &str, params: &[(&str, &str)]) -> String {
    if page == "home" || page == "index" {
        return "/".to_string();
    }
    if let Some(key) = pretty_route(page) {
        let owned: Vec<(&str, String)> =
            params.iter().map(|(k, v)| (*k, v.to_string())).collect();
        if key.is_empty() && owned.is_empty() {
            return format!("/{page}");
        }
        let has_id = owned.iter().any(|(k, _)| *k == key);
        if !key.is_empty() && !has_id {
            let qs = http_build_query(&owned);
            return format!("/{page}{}", if qs.is_empty() { String::new() } else { format!("?{qs}") });
        }
        if !key.is_empty() && has_id {
            if let Some((_, id)) = owned.iter().find(|(k, _)| *k == key) {
                if !id.contains('?') && !id.contains('&') {
                    let rest: Vec<(&str, String)> = owned
                        .iter()
                        .filter(|(k, _)| *k != key)
                        .map(|(k, v)| (*k, v.clone()))
                        .collect();
                    let qs = http_build_query(&rest);
                    return format!(
                        "/{page}/{}{}",
                        rawurlencode(id),
                        if qs.is_empty() { String::new() } else { format!("?{qs}") }
                    );
                }
            }
        }
    }
    let mut all: Vec<(&str, String)> = vec![("p", page.to_string())];
    all.extend(params.iter().map(|(k, v)| (*k, v.to_string())));
    format!("/index.php?{}", http_build_query(&all))
}

/// Port von `canonical_url()` fuer p mit optionalem Id-Wert (Query entfaellt,
/// kanonisiert wird NUR Pfad+Id — wie PHP: `$_GET[$key]` aus dem aufgeloessten
/// Request; Share-/Filter-Params bleiben draussen).
#[allow(dead_code)] // Meilenstein 2 (Home/Votes) haengt die Canonical-Links an
pub fn canonical_url(cfg: &Config, p: &str, id: Option<&str>) -> Option<String> {
    if p == "home" || p == "index" {
        return Some(format!("{}/", cfg.canonical_base));
    }
    let key = pretty_route(p)?;
    let mut path = format!("{}/{}", cfg.canonical_base, p);
    if !key.is_empty() {
        if let Some(id) = id {
            if !id.is_empty() && !id.contains('?') && !id.contains('&') {
                path.push('/');
                path.push_str(&rawurlencode(id));
            }
        }
    }
    Some(path)
}

/// Port von `assets_ver($file)`: md5(absPath + mtime_secs + size)[..6].
/// Der Pfadstring muss dem der PHP-Seite entsprechen (`__DIR__.'/assets/..'`),
/// deshalb laeuft der Harness mit identischem EI_WEB_ROOT auf beiden Seiten.
pub fn assets_ver(cfg: &Config, file: &str) -> String {
    let base = file.rsplit('/').next().unwrap_or(file);
    let f = cfg.web_root.join("assets").join(base);
    match std::fs::metadata(&f) {
        Ok(md) => {
            let mtime = md
                .modified()
                .ok()
                .and_then(|t| t.duration_since(std::time::UNIX_EPOCH).ok())
                .map(|d| d.as_secs())
                .unwrap_or(0);
            let seed = format!("{}{}{}", f.display(), mtime, md.len());
            let digest = md5::compute(seed.as_bytes());
            hex_lower(&digest.0[..3]) // substr(md5,0,6) = 6 Hex-Zeichen = 3 Bytes
        }
        Err(_) => "0".to_string(),
    }
}

fn hex_lower(bytes: &[u8]) -> String {
    bytes.iter().map(|b| format!("{b:02x}")).collect()
}

/// Port von `pv_date_de()`: ISO 'YYYY-MM-DD...' -> 'D. Monat YYYY'.
pub fn pv_date_de(iso: &str) -> String {
    let m: Vec<char> = iso.chars().collect();
    let ok = m.len() >= 10
        && m[0..4].iter().all(|c| c.is_ascii_digit())
        && m[4] == '-'
        && m[5..7].iter().all(|c| c.is_ascii_digit())
        && m[7] == '-'
        && m[8..10].iter().all(|c| c.is_ascii_digit());
    if !ok {
        return iso.to_string();
    }
    let mon: u32 = iso[5..7].parse().unwrap_or(0);
    let day: u32 = iso[8..10].parse().unwrap_or(0);
    const MON: [&str; 13] = ["", "Januar", "Februar", "Maerz-placeholder", "April", "Mai",
        "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"];
    let name = if mon == 3 { "März" } else { MON.get(mon as usize).copied().unwrap_or("") };
    format!("{}. {} {}", day, name, &iso[0..4])
}

/// `(new DateTime($sync))->setTimezone(Europe/Zurich)->format('H:i')` —
/// chrono-tz nutzt dieselbe IANA-Datenbank wie PHPs libxml2/timezonedb.
pub fn sync_time_zurich(iso: &str) -> Option<String> {
    let naive = chrono::NaiveDateTime::parse_from_str(iso.get(0..19)?, "%Y-%m-%dT%H:%M:%S").ok()?;
    let offset_secs: i32 = iso.get(19..).and_then(parse_offset)?;
    let utc = (naive - chrono::Duration::seconds(offset_secs as i64)).and_utc();
    let zrh: chrono::DateTime<chrono_tz::Tz> =
        utc.with_timezone(&chrono_tz::Europe::Zurich);
    Some(zrh.format("%H:%M").to_string())
}

fn parse_offset(rest: &str) -> Option<i32> {
    let sign = match rest.as_bytes().first()? {
        b'+' => 1,
        b'-' => -1,
        _ => return None,
    };
    let hh: i32 = rest.get(1..3)?.parse().ok()?;
    let mm: i32 = rest.get(4..6)?.parse().ok()?;
    Some(sign * (hh * 3600 + mm * 60))
}

/// request-lokale Seite-Flags (PHP `$GLOBALS` der aktuellen Seitenlogik).
#[derive(Default)]
pub struct PageCtx<'a> {
    pub title: &'a str,
    pub desc: Option<&'a str>,
    pub noindex: bool,
    /// bereits serialisierter JSON-LD-Block (seiten-seitig erzeugt) oder None
    pub jsonld: Option<&'a str>,
    pub script: Option<&'a str>,
    /// canonical-Pfad (ohne Base) oder None = kein Link; Some("") = Home '/'
    pub canonical: Option<String>,
}

/// Port von `page($title, $body)` — liefert das komplette HTML byte-genau.
/// `last_sync` kommt aus der meta-Zeile (q1 in page()).
pub fn render_page(cfg: &Config, ctx: &PageCtx, body: &str, status: u16, last_sync: Option<&str>) -> String {
    let noindex = cfg.noindex_flag() || ctx.noindex || status == 404;
    let d = ctx.desc.unwrap_or(
        "Namentliche Abstimmungen, Parteipositionen und Vergleich: Was das Schweizer Parlament wirklich entschieden hat.",
    );
    let domain = &cfg.domain;
    let canonical_tag = if status == 404 {
        String::new()
    } else {
        match &ctx.canonical {
            Some(path) => format!(
                "<link rel=\"canonical\" href=\"{}\">",
                e(&format!("{}{}", cfg.canonical_base, path))
            ),
            None => String::new(),
        }
    };
    let jsonld_block = match ctx.jsonld {
        Some(j) => format!("<script type=\"application/ld+json\">{j}</script>\n"),
        None => String::new(),
    };
    // PHP: `<?php if ($noindex): ?><meta ...><?php endif; ?>` + Newline vor
    // <title> wird vom endif geschluckt -> bei noindex steht der Meta-Tag auf
    // derselben Zeile wie das Title, sonst beginnt die Zeile mit <title>.
    let robots = if noindex {
        "<meta name=\"robots\" content=\"noindex,nofollow\">"
    } else {
        ""
    };
    let script_block = match ctx.script {
        Some(s) => format!(
            "<script src=\"/assets/{}?v={}\" defer></script>\n",
            e(s),
            e(&assets_ver(cfg, s))
        ),
        None => String::new(),
    };
    let sync_part = match last_sync {
        Some(v) if !v.is_empty() => {
            let time = sync_time_zurich(v).unwrap_or_default();
            format!(" · zuletzt aktualisiert {} {} Uhr", e(&pv_date_de(v)), e(&time))
        }
        _ => String::new(),
    };
    format!(
        concat!(
            "<!DOCTYPE html>\n",
            "<html lang=\"de\">\n",
            "<head>\n",
            "<meta charset=\"utf-8\">\n",
            "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n",
            "{robots}",
            "<title>{title_esc} · {domain}</title>\n",
            "<meta name=\"description\" content=\"{desc_esc}\">\n",
            "{jsonld_block}",
            "<meta property=\"og:title\" content=\"{title_esc} · {domain}\">\n",
            "<meta property=\"og:description\" content=\"{desc_esc}\">\n",
            "<meta property=\"og:type\" content=\"website\">\n",
            "<meta property=\"og:site_name\" content=\"{domain}\">\n",
            "<meta property=\"og:locale\" content=\"ch\">\n",
            "<meta property=\"og:image\" content=\"{base}/assets/og.png\">\n",
            "<meta property=\"og:image:width\" content=\"1200\">\n",
            "<meta property=\"og:image:height\" content=\"630\">\n",
            "<meta name=\"twitter:card\" content=\"summary_large_image\">\n",
            "<meta name=\"twitter:image\" content=\"{base}/assets/og.png\">\n",
            "{canonical_tag}<link rel=\"stylesheet\" href=\"/assets/style.css?v={style_ver}\">\n",
            "<link rel=\"icon\" type=\"image/svg+xml\" href=\"/assets/favicon.svg?v=2\">\n",
            "</head>\n",
            "<body>\n",
            "<div class=\"wip\"><b>Baustelle:</b> {domain} ist ein unabhängiges Projekt in Arbeit.\n",
            "<a href=\"{u_feedback}\">Feedback schreiben</a> — wir lesen es, bauen ein was hilft und löschen die Nachricht anschliessend.</div>\n",
            "<header class=\"top\">\n",
            "  <a class=\"brand\" href=\"/\"><img class=\"wappen\" src=\"/assets/wappen.svg\" alt=\"\" width=\"28\" height=\"28\"><span class=\"bname\">electioninfo<b>.ch</b></span></a>\n",
            "  <nav>\n",
            "    <!-- M-A: data-short = mobiles Kurz-Label (nur <480px via CSS ::before sichtbar);\n",
            "         Volltext bleibt DOM-Inhalt, aria-label/title tragen ihn weiter. -->\n",
            "    <a href=\"/votes\" data-short=\"Vorlagen\" title=\"Abstimmungen\" aria-label=\"Abstimmungen\">Abstimmungen</a>\n",
            "    <a href=\"/parties\">Parteien</a>\n",
            "    <a href=\"/politicians\" data-short=\"Politiker:innen\" title=\"Politikerinnen &amp; Politiker\" aria-label=\"Politikerinnen &amp; Politiker\">Politikerinnen &amp; Politiker</a>\n",
            "    <a class=\"cta\" href=\"{u_compare_fresh}\" data-short=\"Vergleich\">Vergleich starten</a>\n",
            "  </nav>\n",
            "</header>\n",
            "<main>{body}</main>\n",
            "{script_block}",
            "<footer class=\"bot\">\n",
            "  <p>Daten: <a href=\"https://www.parlament.ch\">parlament.ch</a> (offizielle Datenschnittstelle){sync_part}.\n",
            "  Dieses Projekt ist unabhängig und nicht offiziell. Betrieben von Elio Bacchetta (<a href=\"https://git.bacsol.ch/bacsol/electioninfo\">Quelltext</a>). ·\n",
            "  <a href=\"{u_feedback}\">Feedback</a> · <a href=\"/spenden\">Spenden</a> · <a href=\"/privacy\">Datenschutz</a></p>\n",
            "</footer>\n",
            "</body></html>"
        ),
        robots = robots,
        title_esc = e(ctx.title),
        domain = domain,
        desc_esc = e(d),
        jsonld_block = jsonld_block,
        base = e(&cfg.canonical_base),
        canonical_tag = canonical_tag,
        style_ver = e(&assets_ver(cfg, "style.css")),
        u_feedback = e(&url("feedback", &[])),
        u_compare_fresh = e(&url("compare", &[("fresh", "1")])),
        body = body,
        script_block = script_block,
        sync_part = sync_part,
    )
}
