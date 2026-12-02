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
$answers = $payload['answers'] ?? [];

if ($studentKey === '' || $sessionCode === '') {
    jsonResponse(['ok' => false, 'error' => 'Identifiants de copie manquants.'], 400);
}
if (!is_array($answers)) {
    $answers = [];
}

$pdo = getDb();

$stmt = $pdo->prepare(
    'SELECT a.*, s.id AS s_id, s.code AS s_code, s.penalty_mode, s.target_scale, s.grace_ms, s.is_active
     FROM attempts a
     INNER JOIN sessions s ON s.id = a.session_id
     WHERE a.student_key = :skey AND s.code = :scode
     LIMIT 1'
);
$stmt->execute([':skey' => $studentKey, ':scode' => $sessionCode]);
$row = $stmt->fetch();

if ($row === false) {
    jsonResponse(['ok' => false, 'error' => 'Tentative introuvable pour cette session.'], 404);
}

$session = [
    'id' => (int) $row['s_id'],
    'code' => (string) $row['s_code'],
    'penalty_mode' => (string) $row['penalty_mode'],
    'target_scale' => $row['target_scale'],
    'grace_ms' => (int) $row['grace_ms'],
    'is_active' => (int) $row['is_active'],
];

if ($row['status'] === 'submitted') {
    jsonResponse([
        'ok' => true,
        'already_submitted' => true,
        'submitted_at' => $row['submitted_at'],
    ]);
}

$result = gradeAndSubmitAttempt($pdo, $row, $session, $answers);

// Note volontairement non renvoyée à l'élève (écran de confirmation simple uniquement)
jsonResponse([
    'ok' => true,
    'already_submitted' => $result['already_submitted'],
    'submitted_at' => nowIso(),
]);
