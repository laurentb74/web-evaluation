<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';

requireTrainerAuth();
$pdo = getDb();

$sessionCode = sanitizeSessionCode((string) ($_GET['session'] ?? ''));
if ($sessionCode === '') {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Paramètre session manquant.';
    exit;
}

$sStmt = $pdo->prepare('SELECT * FROM sessions WHERE code = :code LIMIT 1');
$sStmt->execute([':code' => $sessionCode]);
$session = $sStmt->fetch();

if ($session === false) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Session introuvable.';
    exit;
}

/**
 * Protège les cellules texte contre l'injection de formules CSV dans Excel
 * tout en préservant les nombres négatifs légitimes (ex. "-5").
 */
function csvSafeCell(string $value): string
{
    if ($value === '') {
        return '';
    }
    if (preg_match('/^[=+@\t\r]/', $value) === 1 || preg_match('/^-[^0-9.,]/', $value) === 1) {
        return "'" . $value;
    }
    return $value;
}

$qStmt = $pdo->prepare(
    "SELECT
        a.id AS attempt_id,
        a.last_name,
        a.first_name,
        a.status,
        a.raw_score,
        a.raw_max_score,
        a.scaled_score,
        a.target_scale,
        a.focus_loss_count,
        a.submitted_at,
        q.position AS question_position,
        q.prompt AS question_prompt,
        q.points AS question_points,
        aa.id AS answer_row_id,
        aa.answer_display,
        aa.cheat_flagged,
        aa.cheat_details,
        aa.points_earned,
        aa.points_max,
        (SELECT COUNT(*) FROM focus_events fe
         WHERE fe.attempt_id = a.id AND fe.question_id = q.id AND fe.is_flagged = 1) AS live_cheat_count
     FROM attempts a
     INNER JOIN questions q ON q.session_id = a.session_id
     LEFT JOIN attempt_answers aa ON aa.attempt_id = a.id AND aa.question_id = q.id
     WHERE a.session_id = :sid
     ORDER BY a.last_name COLLATE NOCASE ASC, a.first_name COLLATE NOCASE ASC, a.id ASC, q.position ASC"
);
$qStmt->execute([':sid' => (int) $session['id']]);
$rows = $qStmt->fetchAll();

$safeFilename = 'bilan_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $session['code']) . '_' . date('Ymd_His') . '.csv';

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate');

$out = fopen('php://output', 'w');
if ($out === false) {
    exit;
}

// BOM UTF-8 indispensable pour une ouverture directe sans problème d'accents dans Microsoft Excel
fwrite($out, "\xEF\xBB\xBF");

fputcsv($out, [
    'Code session',
    'Titre évaluation',
    'Nom',
    'Prénom',
    'Statut copie',
    'Note obtenue (brut)',
    'Barème total copie (brut)',
    'Note ramenée (barème cible)',
    'Barème cible',
    'Total pertes de focus (copie)',
    'N° Question',
    'Intitulé de la question',
    'Réponse fournie par l\'élève',
    'Trace triche / perte de focus (question)',
    'Détails anti-triche',
    'Points marqués',
    'Barème question',
    'Date/heure de soumission',
], ';', '"', '');

foreach ($rows as $r) {
    $isSubmitted = ($r['status'] === 'submitted');
    $rawScoreStr = $isSubmitted && $r['raw_score'] !== null ? formatScore((float) $r['raw_score']) : '';
    $rawMaxStr = $isSubmitted && $r['raw_max_score'] !== null ? formatScore((float) $r['raw_max_score']) : '';
    $scaledStr = $isSubmitted && $r['scaled_score'] !== null ? formatScore((float) $r['scaled_score']) : '';
    $targetStr = $r['target_scale'] !== null ? formatScore((float) $r['target_scale']) : '';

    $isCheatFlagged = $r['answer_row_id'] !== null
        ? ((int) $r['cheat_flagged'] === 1)
        : ((int) $r['live_cheat_count'] > 0);
    $cheatFlagStr = $isCheatFlagged ? 'OUI' : 'NON';
    $pointsEarnedStr = $isSubmitted && $r['points_earned'] !== null ? formatScore((float) $r['points_earned']) : '';
    $pointsMaxStr = $r['points_max'] !== null ? formatScore((float) $r['points_max']) : formatScore((float) $r['question_points']);

    fputcsv($out, [
        csvSafeCell((string) $session['code']),
        csvSafeCell((string) $session['title']),
        csvSafeCell((string) $r['last_name']),
        csvSafeCell((string) $r['first_name']),
        $isSubmitted ? 'Soumise' : 'En cours (non soumise)',
        $rawScoreStr,
        $rawMaxStr,
        $scaledStr,
        $targetStr,
        (string) ((int) $r['focus_loss_count']),
        (string) ((int) $r['question_position']),
        csvSafeCell((string) $r['question_prompt']),
        csvSafeCell((string) ($r['answer_display'] ?? ($isSubmitted ? 'Aucune réponse' : 'Non soumise'))),
        $cheatFlagStr,
        csvSafeCell((string) ($r['cheat_details'] ?? '')),
        $pointsEarnedStr,
        $pointsMaxStr,
        (string) ($r['submitted_at'] ?? ''),
    ], ';', '"', '');
}

fclose($out);
exit;
