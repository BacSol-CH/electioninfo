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
use axum::routing::get;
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

enum ResolveErr {
    /// fertige Response (301-Redirect)
    Redir(Response),
    /// harte 404 — Chrome wird im Handler gezeichnet (ei_404-Port)
    NotFound,
}

/// Port von `pretty_resolve()` fuer die angebundenen Familien + Redirects.
/// Rueckgabe: (page, id) oder Aufloesungs-Fehler.
fn resolve(path: &str, query: &QParams) -> Result<(String, Option<String>), ResolveErr> {
    // Prod-Semantik (nginx try_files -> index.php): Dateiendungs-Pfade und
    // /index.php/fragmente sind nichts zu holen — echte 404 mit Chrome
    // (index.php `ei_404()`-Zweig, Regex '#\.(php|xml|txt|png|svg|css|js|ico|json)$#i').
    if path.starts_with("/index.php/") || has_asset_ext(path) {
        return Err(ResolveErr::NotFound);
    }
    // M13 Trailing-Slash: nur bekannte Routensegmente -> 301 ohne Slash.
    if path != "/" && path.ends_with('/') {
        let cut = path.trim_end_matches('/');
        let seg: Vec<&str> = cut.trim_start_matches('/').splitn(2, '/').collect();
        let known = seg.first().map(|s| chrome::pretty_route(s).is_some()).unwrap_or(false);
        if known && !cut.is_empty() {
            let qs = rebuild_query(query);
            return Err(ResolveErr::Redir(redirect(cut, &qs, true)));
        }
    }
    // /home -> / (dauerhaft)
    if path == "/home" {
        return Err(ResolveErr::Redir(redirect("/", "", true)));
    }
    // generisches Pretty-Match: ^/([a-z]+)(?:/([^/]+))?/?$
    let caps = simple_pretty(path);
    let (p, id) = match &caps {
        Some((p, id)) => (p.clone(), id.clone()),
        None => return Err(ResolveErr::NotFound),
    };
    if chrome::pretty_route(&p).is_none() {
        return Err(ResolveErr::NotFound); // 'unbekannt' -> Seiten-404 unten
    }
    Ok((p, id))
}

/// regex-Äquivalent zu `#^/([a-z]+)(?:/([^/]+))?/?$#` (Segment 2 optional).
fn simple_pretty(path: &str) -> Option<(String, Option<String>)> {
    if path == "/" {
        return Some(("home".to_string(), None));
    }
    let rest = path.strip_prefix('/')?;
    let (seg1, seg2) = match rest.find('/') {
        Some(i) => (&rest[..i], Some(&rest[i + 1..])),
        None => (rest, None),
    };
    if seg1.is_empty() || !seg1.chars().all(|c| c.is_ascii_lowercase()) {
        return None;
    }
    if let Some(s2) = seg2 {
        let s2 = s2.strip_suffix('/').unwrap_or(s2);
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

fn rebuild_query(q: &QParams) -> String {
    q.0.iter()
        .filter(|(k, _)| k.as_str() != "p")
        .map(|(k, v)| format!("{k}={}", urlencode(v)))
        .collect::<Vec<_>>()
        .join("&")
}

fn urlencode(s: &str) -> String {
    s.bytes()
        .map(|b| match b {
            b'A'..=b'Z' | b'a'..=b'z' | b'0'..=b'9' | b'-' | b'_' | b'.' | b'~' =>
                (b as char).to_string(),
            _ => format!("%{b:02X}"),
        })
        .collect()
}

/// index.php-Dateiendungs-Regex (case-insensitive): '#\\.(php|xml|txt|png|svg|css|js|ico|json)$#i'.
fn has_asset_ext(path: &str) -> bool {
    const EXT: [&str; 9] = ["php", "xml", "txt", "png", "svg", "css", "js", "ico", "json"];
    match path.rsplit_once('.') {
        Some((_, e)) => !e.is_empty() && EXT.contains(&e.to_ascii_lowercase().as_str()),
        None => false,
    }
}

fn redirect(target: &str, qs: &str, perm: bool) -> Response {
    let uri = if qs.is_empty() { target.to_string() } else { format!("{target}?{qs}") };
    let code = if perm { StatusCode::MOVED_PERMANENTLY } else { StatusCode::FOUND };
    let mut map = HeaderMap::new();
    map.insert(header::LOCATION, HeaderValue::from_str(&uri).unwrap());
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

    if method != axum::http::Method::GET && method != axum::http::Method::HEAD {
        return not_found_html(&state);
    }

    // --- Front-Controller-Auflösung (Port index.php) ---
    let (page, id): (String, Option<String>) = if path == "/index.php" {
        match query.0.get("p") {
            Some(p) => {
                // Legacy-301 auf Pretty-URL, wenn machbar
                if let Some(t) = legacy_target(p, &query) {
                    if t != "/index.php" {
                        return redirect(&t, "", true);
                    }
                }
                (p.clone(), None)
            }
            None => ("home".to_string(), None),
        }
    } else {
        match resolve(&path, &query) {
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
        .route("/", get(handle))
        .route("/{*rest}", get(handle))
        .with_state(state);
    let addr = std::net::SocketAddr::from(([127, 0, 0, 1], port));
    let listener = tokio::net::TcpListener::bind(addr).await.unwrap();
    eprintln!("eisrv listening on http://{addr}");
    axum::serve(listener, app).await.unwrap();
}
