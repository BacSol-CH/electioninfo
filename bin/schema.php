<?php
/**
 * schema.php — D12: versioniertes DB-Schema via PRAGMA user_version.
 *
 * Bibliothek + CLI in einem (Muster wie bin/lib-reco.php): die Funktion wird
 * inkludiert, der CLI-Teil läuft nur bei direktem Aufruf.
 *
 * Mechanik:
 *  - user_version (SQLite-Header, keine Tabelle) ist der Schema-Marker.
 *  - bin/migrations/NNN_beschreibung.php liefert je eine up()-Closure zurück.
 *  - schema_migrate($pdo) wendet bei user_version < N sequentiell alle
 *    Migrationen N+1..max an und zählt user_version pro Schritt hoch.
 *    Idempotent: zweiter Aufruf auf gleicher/höherer Version ist ein No-Op.
 *  - Lücken/Duplikate in der Numerierung werfen — zukünftige Migrationen
 *    (D0 person_term, B4 accounts) müssen damit sicher stapelbar bleiben.
 *
 * HEUTE: v1 = Stand des bestehenden Schemas (001_baseline.php ist bewusst
 * leer; es setzt nur den Marker 0 -> 1).
 *
 * CLI:  php bin/schema.php [--db=PFAD] [--dry-run]
 *       --dry-run schreibt nichts und meldet pendinge Migrationen via Exit 1.
 */
declare(strict_types=1);

const SCHEMA_MIGRATIONS_DIR = __DIR__ . '/migrations';

/** @return array{from:int,to:int,applied:array<int>} Migrations-Bericht */
function schema_migrate(PDO $pdo, ?string $dir = null): array {
    $dir ??= SCHEMA_MIGRATIONS_DIR;
    $from = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    $files = glob("$dir/*.php") ?: [];
    sort($files, SORT_STRING);

    // Numerierung prüfen: exakt 1..N, eindeutig, Format NNN_name.php
    $versions = [];
    foreach ($files as $f) {
        if (!preg_match('/^(\d{3})_[A-Za-z0-9_-]+\.php$/', basename($f), $m))
            throw new RuntimeException('Migration ohne NNN_name.php-Muster: ' . basename($f));
        $v = (int)$m[1];
        if (in_array($v, $versions, true))
            throw new RuntimeException("doppelte Migration-Version $v: " . basename($f));
        $versions[] = $v;
    }
    foreach ($versions as $i => $v)
        if ($v !== $i + 1)
            throw new RuntimeException('Migrations-Lücke vor ' . basename($files[$i])
                . " (erwartet " . ($i + 1) . ", gefunden $v)");

    $applied = [];
    foreach ($files as $i => $f) {
        $v = $i + 1;
        if ($v <= $from) continue;
        $up = require $f;                       // Closure|callable, s. Vorlage unten
        if (!is_callable($up))
            throw new RuntimeException(basename($f) . ' gibt keine ausführbare up() zurück');
        $pdo->beginTransaction();
        try {
            $up($pdo);
            // user_version ist headerintern, aber transaktional — Rollback
            // nimmt also auch den Versionszähler zurück.
            $pdo->exec("PRAGMA user_version=$v");
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw new RuntimeException("Migration $v (" . basename($f) . ') fehlgeschlagen: '
                . $e->getMessage(), 0, $e);
        }
        $applied[] = $v;
    }
    return ['from' => $from,
            'to' => (int)$pdo->query('PRAGMA user_version')->fetchColumn(),
            'applied' => $applied];
}

// ---- CLI-Teil (nur bei direktem Aufruf) ------------------------------------
if (PHP_SAPI === 'cli' && isset($argv) && realpath($argv[0]) === realpath(__FILE__)) {
    $root = dirname(__DIR__);
    $db = getenv('ELECTIONINFO_DB') ?: "$root/data/electioninfo.db";
    $dry = in_array('--dry-run', $argv, true);
    foreach ($argv as $a)
        if (str_starts_with($a, '--db=')) $db = substr($a, 5);
    if (!is_file($db)) { fwrite(STDERR, "keine DB: $db\n"); exit(2); }
    $pdo = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $cur = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($dry) {
        $n = count(glob(SCHEMA_MIGRATIONS_DIR . '/*.php') ?: []);
        echo "user_version=$cur target=$n db=$db\n";
        exit($cur >= $n ? 0 : 1);
    }
    $r = schema_migrate($pdo);
    echo $r['applied'] === []
        ? "schema v{$r['to']} — kein Schritt nötig\n"
        : 'schema v' . $r['from'] . ' -> v' . $r['to']
          . ' (angewandt: ' . implode(', ', $r['applied']) . ")\n";
    exit(0);
}
