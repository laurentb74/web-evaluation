<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/grading.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['ok' => false, 'error' => 'Méthode non autorisée.'], 405);
}

$payload = readJsonBody();
$studentKey = trim((string) ($payload['student_key'] ?? ''));
$sessionCode = sanitizeSessionCode((string) ($payload['session_code'] ?? ''));
$questionIdRaw = $payload['question_id'] ?? null;
$eventType = trim((string) ($payload['event_type'] ?? 'window_blur'));
$phase = trim((string) ($payload['phase'] ?? 'leave'));
$clientTsMs = isset($payload['client_ts_ms']) && is_numeric($payload['client_ts_ms']) ? (int) $payload['client_ts_ms'] : null;
$clientDurationMs = isset($payload['duration_ms']) && is_numeric($payload['duration_ms']) ? (int) $payload['duration_ms'] : null;

if ($studentKey === '' || $sessionCode === '') {
    jsonResponse(['ok' => false, 'error' => 'Identifiants manquants.'], 400);
}
if (!in_array($phase, ['leave', 'return'], true)) {
    jsonResponse(['ok' => false, 'error' => 'Phase invalide.'], 400);
}

$questionId = (is_numeric($questionIdRaw) && (int) $questionIdRaw > 0) ? (int) $questionIdRaw : null;

$pdo = getDb();

$stmt = $pdo->prepare(
    'SELECT a.*, s.id AS s_id, s.code AS s_code, s.penalty_mode, s.grace_ms, s.is_active
     FROM attempts a
     INNER JOIN sessions s ON s.id = a.session_id
     WHERE a.student_key = :skey AND s.code = :scode
     LIMIT 1'
);
$stmt->execute([':skey' => $studentKey, ':scode' => $sessionCode]);
$row = $stmt->fetch();

if ($row === false) {
    jsonResponse(['ok' => false, 'error' => 'Tentative introuvable.'], 404);
}

if ($row['status'] !== 'in_progress') {
    jsonResponse(['ok' => true, 'ignored' => true]);
}

$session = [
    'id' => (int) $row['s_id'],
    'code' => (string) $row['s_code'],
    'penalty_mode' => (string) $row['penalty_mode'],
    'grace_ms' => (int) $row['grace_ms'],
    'is_active' => (int) $row['is_active'],
];

$result = recordFocusEvent(
    $pdo,
    $row,
    $session,
    $questionId,
    $eventType,
    $phase,
    $clientTsMs,
    $clientDurationMs
);

jsonResponse([
    'ok' => true,
    'recorded' => $result['recorded'],
    'flagged' => $result['flagged'],
    'total_flags' => $result['total_flags'],
]);
