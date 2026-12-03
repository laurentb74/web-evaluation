<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/**
 * Retourne la connexion PDO SQLite unique et initialise le schéma si nécessaire.
 */
function getDb(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (!is_dir(DATA_DIR)) {
        mkdir(DATA_DIR, 0775, true);
    }
    if (!is_dir(IMPORTS_DIR)) {
        mkdir(IMPORTS_DIR, 0775, true);
    }
    if (!is_dir(IMAGES_DIR)) {
        mkdir(IMAGES_DIR, 0775, true);
    }

    $pdo = new PDO(
        'sqlite:' . DB_PATH,
        null,
        null,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    // Paramètres essentiels pour accès concurrents de toute une classe sur smartphone
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');
    $pdo->exec('PRAGMA synchronous = NORMAL;');

    initSchema($pdo);

    return $pdo;
}

/**
 * Crée les tables et index SQLite de façon idempotente.
 */
function initSchema(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT NOT NULL UNIQUE,
            title TEXT NOT NULL,
            penalty_mode TEXT NOT NULL DEFAULT 'question_zero' CHECK (penalty_mode IN ('question_zero', 'log_only', 'none')),
            target_scale REAL NULL,
            grace_ms INTEGER NOT NULL DEFAULT 1000,
            shuffle_questions INTEGER NOT NULL DEFAULT 0,
            shuffle_options INTEGER NOT NULL DEFAULT 0,
            global_time_limit_sec INTEGER NULL DEFAULT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            source_filename TEXT NULL,
            created_at TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS questions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id INTEGER NOT NULL REFERENCES sessions(id) ON DELETE CASCADE,
            position INTEGER NOT NULL,
            type TEXT NOT NULL CHECK (type IN ('single', 'multiple', 'text')),
            prompt TEXT NOT NULL,
            options_json TEXT NOT NULL DEFAULT '[]',
            correct_json TEXT NOT NULL,
            points REAL NOT NULL DEFAULT 1.0,
            image_filename TEXT NULL DEFAULT NULL,
            time_limit_sec INTEGER NULL DEFAULT NULL
        );

        CREATE TABLE IF NOT EXISTS attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id INTEGER NOT NULL REFERENCES sessions(id) ON DELETE CASCADE,
            student_key TEXT NOT NULL UNIQUE,
            identity_hash TEXT NOT NULL,
            last_name TEXT NOT NULL,
            first_name TEXT NOT NULL,
            question_order_json TEXT NOT NULL,
            option_orders_json TEXT NOT NULL DEFAULT '{}',
            status TEXT NOT NULL DEFAULT 'in_progress' CHECK (status IN ('in_progress', 'submitted')),
            raw_score REAL NULL,
            raw_max_score REAL NULL,
            scaled_score REAL NULL,
            target_scale REAL NULL,
            focus_loss_count INTEGER NOT NULL DEFAULT 0,
            started_at TEXT NOT NULL,
            started_at_ms INTEGER NOT NULL DEFAULT 0,
            submitted_at TEXT NULL,
            UNIQUE (session_id, identity_hash)
        );

        CREATE TABLE IF NOT EXISTS focus_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            attempt_id INTEGER NOT NULL REFERENCES attempts(id) ON DELETE CASCADE,
            question_id INTEGER NULL REFERENCES questions(id) ON DELETE SET NULL,
            event_type TEXT NOT NULL,
            phase TEXT NOT NULL CHECK (phase IN ('leave', 'return')),
            client_ts_ms INTEGER NULL,
            server_ts_ms INTEGER NOT NULL,
            duration_ms INTEGER NULL,
            is_flagged INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS attempt_answers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            attempt_id INTEGER NOT NULL REFERENCES attempts(id) ON DELETE CASCADE,
            question_id INTEGER NOT NULL REFERENCES questions(id) ON DELETE CASCADE,
            answer_json TEXT NOT NULL,
            answer_display TEXT NOT NULL,
            is_correct_raw INTEGER NOT NULL DEFAULT 0,
            cheat_flagged INTEGER NOT NULL DEFAULT 0,
            cheat_details TEXT NOT NULL DEFAULT '',
            points_earned REAL NOT NULL DEFAULT 0.0,
            points_max REAL NOT NULL DEFAULT 0.0,
            UNIQUE (attempt_id, question_id)
        );

        CREATE INDEX IF NOT EXISTS idx_questions_session ON questions(session_id, position);
        CREATE INDEX IF NOT EXISTS idx_attempts_session ON attempts(session_id, status);
        CREATE INDEX IF NOT EXISTS idx_focus_attempt ON focus_events(attempt_id, question_id, is_flagged);
        CREATE INDEX IF NOT EXISTS idx_answers_attempt ON attempt_answers(attempt_id);
    SQL);

    // Migrations idempotentes pour bases SQLite existantes
    ensureColumnExists($pdo, 'sessions', 'global_time_limit_sec', 'INTEGER NULL DEFAULT NULL');
    ensureColumnExists($pdo, 'questions', 'image_filename', 'TEXT NULL DEFAULT NULL');
    ensureColumnExists($pdo, 'questions', 'time_limit_sec', 'INTEGER NULL DEFAULT NULL');
    ensureColumnExists($pdo, 'attempts', 'started_at_ms', 'INTEGER NOT NULL DEFAULT 0');
}

/**
 * Ajoute une colonne à une table SQLite existante si elle est absente.
 */
function ensureColumnExists(PDO $pdo, string $table, string $column, string $definition): void
{
    $stmt = $pdo->query("PRAGMA table_info({$table})");
    if ($stmt === false) {
        return;
    }
    foreach ($stmt->fetchAll() as $col) {
        if (($col['name'] ?? '') === $column) {
            return;
        }
    }
    $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
}
