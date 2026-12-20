<?php
/**
 * Migration 001 — Baseline: Schema-Stand 18.09.2026 (Haupt-HEAD).
 *
 * Das bestehende Schema (vote, business, popular_vote, popular_match, meta,
 * person, party, tmp_* …) ist gewachsen; diese Migration definiert es NICHT
 * neu, sie setzt nur den Marker user_version 0 -> 1 für DBs, die vor D12
 * angelegt wurden (auch die Prod-DB). Leere Folge = bewusste Struktur ohne
 * Schema-Änderung heute; jede zukünftige Änderung kommt als 002_..., 003_....
 *
 * Vorlage für zukünftige Migrationen: Datei gibt eine Closure zurück, die das
 * übergebene PDO mutiert; schema_migrate() wickelt sie in eine Transaktion
 * und zählt user_version hoch (bei Fehler Rollback, Marker bleibt unten).
 */
return function (PDO $pdo): void {
    // keine Schema-Änderung — reiner Marker-Setz-Schritt (siehe Header)
};
