//! Service-Konfiguration — alle Werte kommen aus der Umgebung, damit das-
//! selbe Binary gegen Prod-Pfade und gegen die Dev-Baumstruktur (Byte-Compare)
//! laufen kann. PHP-Seite: `web/lib.php` nutzt dieselben Env-Nahte
//! (`ELECTIONINFO_DB`, `EI_DB`, `EI_CACHE_DIR`), also ist die Kette identisch.

use std::path::PathBuf;

pub struct Config {
    /// Root des ausgelieferten Webaums (enthält `assets/`). PHP-Seitig ist das
    /// implizit `__DIR__` von `web/lib.php`; Rust braucht es explizit für
    /// `assets_ver()` (md5 über Pfad+mtime+size) und den noindex-Guard.
    pub web_root: PathBuf,
    /// SQLite-Pfad (read-only geöffnet).
    pub db_path: PathBuf,
    /// Kanonische Basis-URL ohne Trailing-Slash (`https://electioninfo.ch`).
    pub canonical_base: String,
    /// Hostname daraus (`electioninfo.ch`) — erscheint im Titel/og:text/Prosa.
    pub domain: String,
    /// Support-Mail wie in `web/pages/privacy.php`.
    pub mail: String,
}

fn env_or(key: &str, default: &str) -> String {
    match std::env::var(key) {
        Ok(v) if !v.is_empty() => v,
        _ => default.to_string(),
    }
}

impl Config {
    pub fn from_env() -> Self {
        let repo_root = env_or("EI_WEB_ROOT", "web");
        let web_root = PathBuf::from(&repo_root);
        // DB-Pfad: gleiche Naht wie PHP (`ei_db_path()`), Default relativ zum
        // Baum: <web_root>/../data/electioninfo.db
        let db_default = web_root
            .join("..")
            .join("data")
            .join("electioninfo.db");
        let db_path = PathBuf::from(env_or(
            "ELECTIONINFO_DB",
            db_default.to_str().unwrap_or("data/electioninfo.db"),
        ));
        let canonical_base = env_or("EI_CANONICAL_BASE", "https://electioninfo.ch");
        let domain = canonical_base
            .split("://")
            .nth(1)
            .unwrap_or("electioninfo.ch")
            .trim_end_matches('/')
            .to_string();
        let mail = env_or("EI_SUPPORT_MAIL", &format!("kontakt@{domain}"));
        Self { web_root, db_path, canonical_base, domain, mail }
    }

    /// Entspricht PHP `is_file(__DIR__ . '/../data/.ei_noindex')`.
    pub fn noindex_flag(&self) -> bool {
        self.web_root.join("..").join("data").join(".ei_noindex").is_file()
    }
}
