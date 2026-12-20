<?php
/**
 * Migration 002 — cmp_saved: dauerhafte Kurzlinks für gespeicherte Vergleiche (P22).
 *
 * Inhalt: pro gespeichertem Vergleich eine Zeile — token (kurzer Zufalls-
 * Crockford-Base32, nicht sequentiell) plus Payload {v:1, items:{Schlüssel=>Antwort}}.
 * Die Schlüssel sind IDENTITÄTEN (popular_nr/Geschäft+Kammer+Vorlage+Thema,
 * s. bin/savecmp.php), nie Vote-IDs oder Slot-Positionen — so re-ankert ein
 * gespeicherter Link, wenn der Korpus wächst oder Karten verschwinden.
 * payload_hash (sha256 des kanonischen Payloads, eindeutig) dient dem Dedup:
 * gleicher Inhalt -> derselbe Link.
 *
 * Idempotent: CREATE TABLE/INDEX IF NOT EXISTS — zweiter Lauf ist ein No-Op;
 * schema_migrate() zählt user_version pro Schritt und rollt bei Fehler zurück.
 */
return function (PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS cmp_saved (
        token TEXT PRIMARY KEY,
        payload TEXT NOT NULL,
        payload_hash TEXT NOT NULL,
        created_at TEXT NOT NULL,
        updated_at TEXT,
        hits INTEGER NOT NULL DEFAULT 0
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS cmp_saved_payload_idx ON cmp_saved(payload_hash)');
};
