//! eisrv — electioninfo.ch Rust-Port (issue #1, Logic-Phase Meilenstein 1).
//! Axum-Service, der die statische Seitefamilie /privacy + /spenden bedient:
//! Routing/Legacy-301/404-Chrome byte-genau wie der PHP-Front-Controller
//! (`web/index.php`), DB nur lesend (meta last_sync im Footer).

mod chrome;
mod config;
mod pages;

use axum::extract::{Request, State};
use axum::http::{header, HeaderMap, HeaderValue, StatusCode};
use axum::response::{Html, IntoResponse, Response};
use axum::routing::any;
use axum::Router;
use rusqlite::Connection;
use std::sync::{Arc, Mutex};

struct AppState {
    cfg: config::Config,
    db: Mutex<Connection>,
}

/// `q1("SELECT v FROM meta WHERE k='last_sync'")` — page() holt das pro
/// Request; hier pro Request neu gelesen (PHP-Semantik: kein Prozess-Cache).
fn last_sync(state: &AppState) -> Option<String> {
    let conn = state.db.lock().ok()?;
    let mut stmt = conn
        .prepare("SELECT v FROM meta WHERE k='last_sync'")
        .ok()?;
    stmt.query_row([], |r| r.get::<_, String>(0)).ok()
}

struct QParams(std::collections::BTreeMap<String, String>);

#[derive(Debug)]
enum ResolveErr {
    /// fertige Response (301-Redirect)
    Redir(Response),
    /// harte 404 — Chrome wird im Handler gezeichnet (ei_404-Port)
    NotFound,
}

/// Port von `pretty_resolve()` fuer die angebundenen Familien + Redirects.
/// Rueckgabe: (page, id) oder Aufloesungs-Fehler. `raw_qs` ist der rohe
/// QUERY_STRING — PHP uebernimmt ihn im M13-Zweig unangetastet (lib.php:510),
/// also auch hier nie re-konstruiert (Kein Sortieren, kein Param-Dropping,
/// kein Re-Encoding; das war CHANGES-Punkt 4 des Gatekeeper-Reviews).
fn resolve(path: &str, raw_qs: &str) -> Result<(String, Option<String>), ResolveErr> {
    // Prod-Semantik (nginx try_files -> index.php): Dateiendungs-Pfade und
    // /index.php/fragmente sind nichts zu holen — echte 404 mit Chrome
    // (index.php `ei_404()`-Zweig, Regex '#\.(php|xml|txt|png|svg|css|js|ico|json)$#i').
    if path.starts_with("/index.php/") || has_asset_ext(path) {
        return Err(ResolveErr::NotFound);
    }
    // pretty_resolve lib.php:488 — jeder Punkt im Pfad haertet 404
    // (CHANGES-Punkt 1: /privacy/a.b war bisher 200).
    if path.contains('.') {
        return Err(ResolveErr::NotFound);
    }
    if path == "/" {
        return Ok(("home".to_string(), None)); // index.php '/'-Zweig, kein Redirect
    }
    // M13 Trailing-Slash (lib.php:506-513): nur bekannte Routensegmente ->
    // 301 ohne Slash, Query roh erhalten.
    if path.ends_with('/') {
        let cut = path.trim_end_matches('/');
        let seg: Vec<&str> = cut.trim_start_matches('/').splitn(2, '/').collect();
        let known = seg.first().map(|s| chrome::pretty_route(s).is_some()).unwrap_or(false);
        if known && !cut.is_empty() {
            return Err(ResolveErr::Redir(redirect(cut, raw_qs, true)));
        }
    }
    // generisches Pretty-Match: ^/([a-z]+)(?:/([^/]+))?/?$
    let caps = simple_pretty(path);
    let (p, id) = match &caps {
        Some((p, id)) => (p.clone(), id.clone()),
        None => return Err(ResolveErr::NotFound),
    };
    // lib.php:516 — /home (und /home/, /home/x) -> 301 auf / (dauerhaft,
    // Query faellt wie in PHP). CHANGES-Punkt 2: /home/ lief bisher 404.
    if p == "home" {
        return Err(ResolveErr::Redir(redirect("/", "", true)));
    }
    if chrome::pretty_route(&p).is_none() {
        return Err(ResolveErr::NotFound); // 'unbekannt' -> Seiten-404 unten
    }
    Ok((p, id))
}

/// regex-Äquivalent zu `#^/([a-z]+)(?:/([^/]+))?/?$#` (Segment 2 optional,
/// ein optionaler trailing Slash wie im PHP-Pattern).
fn simple_pretty(path: &str) -> Option<(String, Option<String>)> {
    if path == "/" {
        return Some(("home".to_string(), None));
    }
    let rest0 = path.strip_prefix('/')?;
    let rest = rest0.strip_suffix('/').unwrap_or(rest0);
    let (seg1, seg2) = match rest.find('/') {
        Some(i) => (&rest[..i], Some(&rest[i + 1..])),
        None => (rest, None),
    };
    if seg1.is_empty() || !seg1.chars().all(|c| c.is_ascii_lowercase()) {
        return None;
    }
    if let Some(s2) = seg2 {
        if s2.is_empty() || s2.contains('/') {
            return None;
        }
        return Some((seg1.to_string(), Some(percent_decode(s2))));
    }
    Some((seg1.to_string(), None))
}

/// PHP rawurldecode (nur %XX; '+' bleibt '+', Pretty-Segmente waren nie form-encoded).
fn percent_decode(s: &str) -> String {
    let bytes = s.as_bytes();
    let mut out = Vec::with_capacity(bytes.len());
    let mut i = 0;
    while i < bytes.len() {
        if bytes[i] == b'%' && i + 2 < bytes.len() {
            if let Ok(b) = u8::from_str_radix(&s[i + 1..i + 3], 16) {
                out.push(b);
                i += 3;
                continue;
            }
        }
        out.push(bytes[i]);
        i += 1;
    }
    String::from_utf8_lossy(&out).into_owned()
}

/// index.php-Dateiendungs-Regex (case-insensitive): '#\\.(php|xml|txt|png|svg|css|js|ico|json)$#i'.
fn has_asset_ext(path: &str) -> bool {
    const EXT: [&str; 9] = ["php", "xml", "txt", "png", "svg", "css", "js", "ico", "json"];
    match path.rsplit_once('.') {
        Some((_, e)) => !e.is_empty() && EXT.contains(&e.to_ascii_lowercase().as_str()),
        None => false,
    }
}

/// CHANGES-Punkt 5: HeaderValue-Bau aus untrusted Input darf nie paniken.
/// Rohes Query enthaelt nach URI-Parsing keine Steuerzeichen; sollte ein
/// Request-Line-Byte trotzdem ungültig sein, wird die Query-Komponente
/// Prozent-kodiert nachgebaut statt den Worker zu crashen.
fn redirect(target: &str, qs: &str, perm: bool) -> Response {
    let code = if perm { StatusCode::MOVED_PERMANENTLY } else { StatusCode::FOUND };
    let build = |q: &str| -> Option<HeaderValue> {
        let uri = if q.is_empty() { target.to_string() } else { format!("{target}?{q}") };
        HeaderValue::from_str(&uri).ok()
    };
    let hv = build(qs).or_else(|| {
        let safe: String = qs
            .chars()
            .map(|c| if c.is_ascii_graphic() || c == ' ' { c } else { (b'.') as char })
            .collect();
        build(&safe)
    }).unwrap_or_else(|| HeaderValue::from_static("/"));
    let mut map = HeaderMap::new();
    map.insert(header::LOCATION, hv);
    (code, map).into_response()
}

/// index.php Legacy-Zweig: /index.php?p=X -> Pretty-301 (GET), /index.php
/// ohne p = Home.
fn legacy_target(p: &str, q: &QParams) -> Option<String> {
    if p == "home" || p == "index" {
        return Some("/".to_string());
    }
    let key = chrome::pretty_route(p)?;
    let _ = key; // Id-Key der Route; die Params stehen hier nur im Query
    let params: Vec<(&str, String)> = q
        .0
        .iter()
        .filter(|(k, _)| k.as_str() != "p")
        .map(|(k, v)| (k.as_str(), v.clone()))
        .collect();
    let pairs: Vec<(&str, &str)> = params.iter().map(|(k, v)| (*k, v.as_str())).collect();
    let t = chrome::url(p, &pairs);
    if t.starts_with("/index.php") {
        None
    } else {
        Some(t)
    }
}

async fn handle(State(state): State<Arc<AppState>>, req: Request) -> Response {
    let method = req.method().clone();
    let uri = req.uri().clone();
    let path = uri.path().to_string();
    let qs = uri.query().unwrap_or("").to_string();
    let query: QParams = serde_urlencoded_like(&qs);

    // CHANGES-Punkt 3: index.php gate NUR die Legacy-301-Kante an GET
    // (index.php:42, `$method === 'GET'`); Seitenrendern ist methodenagnostisch
    // (POST /privacy liefert wie PHP 200 — kein 405, kein 404).

    // --- Front-Controller-Auflösung (Port index.php) ---
    let (page, id): (String, Option<String>) = if path == "/index.php" {
        match query.0.get("p") {
            Some(p) if method == axum::http::Method::GET => {
                // Legacy-301 auf Pretty-URL, wenn machbar
                if let Some(t) = legacy_target(p, &query) {
                    if t != "/index.php" {
                        return redirect(&t, "", true);
                    }
                }
                (p.clone(), None)
            }
            Some(p) => (p.clone(), None),
            None => ("home".to_string(), None),
        }
    } else {
        match resolve(&path, &qs) {
            Ok(r) => r,
            Err(ResolveErr::Redir(resp)) => return resp,
            Err(ResolveErr::NotFound) => return not_found_html(&state),
        }
    };

    // eingebaute Familien: privacy/spenden (Meilenstein 1); unbekannte oder
    // noch nicht portierte Pretty-Routen -> echte 404 mit Chrome (ei_404).
    match page.as_str() {
        "privacy" => page_response(&state, pages::privacy(&state.cfg), &id, 200),
        "spenden" => page_response(&state, pages::spenden(&state.cfg), &id, 200),
        _ => not_found_html(&state),
    }
}

/// Minimaler Query-Parser (flach, BTreeMap = PHP-Insertionsreihenfolge-nahe;
/// fuer unsere Zwecke ausreichend deterministisch).
fn serde_urlencoded_like(qs: &str) -> QParams {
    let mut m = std::collections::BTreeMap::new();
    for pair in qs.split('&') {
        if pair.is_empty() {
            continue;
        }
        let (k, v) = pair.split_once('=').unwrap_or((pair, ""));
        m.insert(url_decode_form(k), url_decode_form(v));
    }
    QParams(m)
}

fn url_decode_form(s: &str) -> String {
    let replaced = s.replace('+', " ");
    percent_decode(&replaced)
}

fn page_response(
    state: &AppState,
    out: pages::PageOut,
    _id: &Option<String>,
    status: u16,
) -> Response {
    let sync = last_sync(state);
    let html = chrome::render_page(&state.cfg, &out.ctx, &out.body, status, sync.as_deref());
    let mut resp = Html(html).into_response();
    resp.headers_mut().insert(
        header::CONTENT_TYPE,
        HeaderValue::from_static("text/html; charset=utf-8"),
    );
    *resp.status_mut() = StatusCode::from_u16(status).unwrap();
    resp
}

fn not_found_html(state: &AppState) -> Response {
    let out = pages::not_found();
    let sync = last_sync(state);
    let html = chrome::render_page(&state.cfg, &out.ctx, &out.body, 404, sync.as_deref());
    let mut resp = Html(html).into_response();
    resp.headers_mut().insert(
        header::CONTENT_TYPE,
        HeaderValue::from_static("text/html; charset=utf-8"),
    );
    *resp.status_mut() = StatusCode::NOT_FOUND;
    resp
}

#[tokio::main]
async fn main() {
    let cfg = config::Config::from_env();
    let conn = Connection::open_with_flags(
        &cfg.db_path,
        rusqlite::OpenFlags::SQLITE_OPEN_READ_ONLY | rusqlite::OpenFlags::SQLITE_OPEN_NO_MUTEX,
    )
    .expect("DB oeffnen (read-only)");
    // wie db(): PRAGMA temp_store=MEMORY (fuer den read-only Pfad wirkungslos,
    // aber identische Sitzungskonfiguration wie die PHP-Seite)
    conn.execute_batch("PRAGMA temp_store=MEMORY;").ok();
    let port: u16 = std::env::var("EISRV_PORT").ok().and_then(|v| v.parse().ok()).unwrap_or(8099);
    let state = Arc::new(AppState { cfg, db: Mutex::new(conn) });
    let app = Router::new()
        .route("/", any(handle))
        .route("/{*rest}", any(handle))
        .with_state(state);
    let addr = std::net::SocketAddr::from(([127, 0, 0, 1], port));
    let listener = tokio::net::TcpListener::bind(addr).await.unwrap();
    eprintln!("eisrv listening on http://{addr}");
    axum::serve(listener, app).await.unwrap();
}

#[cfg(test)]
mod tests {
    use super::*;

    fn loc(resp: &Response) -> String {
        resp.headers()
            .get(header::LOCATION)
            .and_then(|v| v.to_str().ok())
            .unwrap_or("<kein Location>")
            .to_string()
    }

    #[test]
    fn dot_paths_hard_404() {
        // CHANGES 1: pretty_resolve lib.php:488 bailt auf jedem Punkt
        assert!(matches!(resolve("/privacy/a.b", ""), Err(ResolveErr::NotFound)));
        assert!(matches!(resolve("/spenden/x.php", ""), Err(ResolveErr::NotFound)));
        assert!(matches!(resolve("/index.php/fragmente.php", ""), Err(ResolveErr::NotFound)));
    }

    #[test]
    fn home_variants_all_301_to_root() {
        // CHANGES 2: /home, /home/, /home/x -> 301 '/' (lib.php:516)
        for p in ["/home", "/home/", "/home/x"] {
            match resolve(p, "z=1") {
                Err(ResolveErr::Redir(r)) => {
                    assert_eq!(r.status(), StatusCode::MOVED_PERMANENTLY, "{p}");
                    assert_eq!(loc(&r), "/", "{p}");
                }
                Err(ResolveErr::NotFound) => panic!("{p}: erwartet 301, kam 404"),
                Ok(_) => panic!("{p}: erwartet 301, kam 200"),
            }
        }
    }

    #[test]
    fn root_resolves_home_without_redirect() {
        // '/' ist im index.php-Flow kein pretty_resolve-Fall (200 Home)
        assert_eq!(resolve("/", "x=1").unwrap().0, "home");
    }

    #[test]
    fn m13_trailing_slash_keeps_raw_query() {
        // CHANGES 4: PHP haendet den QUERY_STRING roh ab (lib.php:510) —
        // keine Sortierung, kein p-Dropping, kein '+' -> '%20', kein
        // dekodiertes '&' aus dem Schluessel.
        for (qs, want) in [
            ("a%26b=1", "/privacy?a%26b=1"),
            ("z=1&p=votes&a=2", "/privacy?z=1&p=votes&a=2"),
            ("x=a+b", "/spenden?x=a+b"),
            ("%0Ax=1", "/privacy?%0Ax=1"), // CHANGES 5: roh = gueltiger Header, kein Panic
        ] {
            let page = if want.starts_with("/spenden") { "/spenden/" } else { "/privacy/" };
            match resolve(page, qs) {
                Err(ResolveErr::Redir(r)) => assert_eq!(loc(&r), want, "qs={qs}"),
                _ => panic!("qs={qs}: erwartet 301"),
            }
        }
    }

    #[test]
    fn redirect_falls_back_instead_of_panicking() {
        // Verteidigungsebene: rohes Steuerzeichen im qs (post-URI-parse
        // nicht erreichbar, aber die alte Zeile 150 panikte genau hier)
        let r = redirect("/privacy", "\nx=1", true);
        assert_eq!(r.status(), StatusCode::MOVED_PERMANENTLY);
        assert!(!loc(&r).contains('\n'));
    }

    #[test]
    fn known_family_and_unknown_page() {
        assert_eq!(resolve("/privacy", "").unwrap().0, "privacy");
        assert_eq!(resolve("/spenden", "").unwrap().0, "spenden");
        assert!(matches!(resolve("/unbekannteseite", ""), Err(ResolveErr::NotFound)));
        assert!(matches!(resolve("/unbekannt/", ""), Err(ResolveErr::NotFound)));
    }
}
