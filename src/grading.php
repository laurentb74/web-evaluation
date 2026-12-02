<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/normalize.php';

/**
 * Moteur d'anti-triche serveur et de correction sécurisée des copies.
 */

/**
 * Clôture et qualifie d'éventuelles sorties d'onglet restées ouvertes (ex. rechargement F5 ou fermeture).
 */
function finalizeUnclosedLeaveEvents(PDO $pdo, int $attemptId, array $session, int $referenceServerMs): void
{
    $stmt = $pdo->prepare(
        "SELECT id, server_ts_ms FROM focus_events
         WHERE attempt_id = :attempt_id AND phase = 'leave' AND duration_ms IS NULL
         ORDER BY id ASC"
    );
    $stmt->execute([':attempt_id' => $attemptId]);
    $openLeaves = $stmt->fetchAll();

    if (!$openLeaves) {
        return;
    }

    $graceMs = (int) ($session['grace_ms'] ?? 1000);
    $penaltyMode = (string) ($session['penalty_mode'] ?? 'question_zero');

    $update = $pdo->prepare(
        'UPDATE focus_events SET duration_ms = :duration_ms, is_flagged = :is_flagged WHERE id = :id'
    );

    foreach ($openLeaves as $leaf) {
        $elapsed = max(0, $referenceServerMs - (int) $leaf['server_ts_ms']);
        $flagged = ($penaltyMode !== 'none' && $elapsed >= $graceMs) ? 1 : 0;
        $update->execute([
            ':duration_ms' => $elapsed,
            ':is_flagged' => $flagged,
            ':id' => (int) $leaf['id'],
        ]);
    }
}

/**
 * Enregistre un événement de perte ou retour de focus envoyé par exam.js.
 *
 * @return array{recorded:bool,flagged:bool,total_flags:int}
 */
function recordFocusEvent(
    PDO $pdo,
    array $attempt,
    array $session,
    ?int $questionId,
    string $eventType,
    string $phase,
    ?int $clientTsMs,
    ?int $clientDurationMs
): array {
    $attemptId = (int) $attempt['id'];
    $nowServerMs = nowMs();
    $nowIso = nowIso();
    $graceMs = (int) ($session['grace_ms'] ?? 1000);
    $penaltyMode = (string) ($session['penalty_mode'] ?? 'question_zero');

    $allowedEvents = ['visibility_hidden', 'window_blur', 'visibility_visible', 'window_focus', 'pagehide'];
    if (!in_array($eventType, $allowedEvents, true)) {
        $eventType = $phase === 'leave' ? 'window_blur' : 'window_focus';
    }

    // Vérifier que la question appartient bien à la session de l'élève
    if ($questionId !== null) {
        $qCheck = $pdo->prepare('SELECT 1 FROM questions WHERE id = :qid AND session_id = :sid LIMIT 1');
        $qCheck->execute([':qid' => $questionId, ':sid' => (int) $session['id']]);
        if ($qCheck->fetchColumn() === false) {
            $questionId = null;
        }
    }

    $flaggedNow = false;

    $pdo->exec('BEGIN IMMEDIATE');
    $inTx = true;
    try {
        if ($phase === 'leave') {
            // S'il existe déjà un départ non refermé pour une ancienne bascule, on le qualifie
            finalizeUnclosedLeaveEvents($pdo, $attemptId, $session, $nowServerMs);

            $ins = $pdo->prepare(
                'INSERT INTO focus_events (attempt_id, question_id, event_type, phase, client_ts_ms, server_ts_ms, duration_ms, is_flagged, created_at)
                 VALUES (:attempt_id, :question_id, :event_type, :phase, :client_ts_ms, :server_ts_ms, NULL, 0, :created_at)'
            );
            $ins->execute([
                ':attempt_id' => $attemptId,
                ':question_id' => $questionId,
                ':event_type' => $eventType,
                ':phase' => 'leave',
                ':client_ts_ms' => $clientTsMs,
                ':server_ts_ms' => $nowServerMs,
                ':created_at' => $nowIso,
            ]);
        } else {
            // Recherche du dernier événement 'leave' non clôturé sur cette tentative
            $findLeave = $pdo->prepare(
                "SELECT id, question_id, client_ts_ms, server_ts_ms
                 FROM focus_events
                 WHERE attempt_id = :attempt_id AND phase = 'leave' AND duration_ms IS NULL
                 ORDER BY id DESC LIMIT 1"
            );
            $findLeave->execute([':attempt_id' => $attemptId]);
            $lastLeave = $findLeave->fetch();

            $durationMs = 0;
            if ($lastLeave !== false) {
                $serverDiff = max(0, $nowServerMs - (int) $lastLeave['server_ts_ms']);
                $clientDiff = null;
                if ($clientTsMs !== null && $lastLeave['client_ts_ms'] !== null) {
                    $clientDiff = max(0, $clientTsMs - (int) $lastLeave['client_ts_ms']);
                }
                if ($clientDurationMs !== null && $clientDurationMs >= 0) {
                    $durationMs = $clientDurationMs;
                } elseif ($clientDiff !== null) {
                    $durationMs = $clientDiff;
                } else {
                    $durationMs = $serverDiff;
                }

                // On garde la durée la plus fiable en cas de mise en veille JS sur mobile
                if ($serverDiff > $durationMs && $serverDiff - $durationMs > 500) {
                    $durationMs = $serverDiff;
                }

                $isFlagged = ($penaltyMode !== 'none' && $durationMs >= $graceMs) ? 1 : 0;
                $flaggedNow = ($isFlagged === 1);

                $upd = $pdo->prepare(
                    'UPDATE focus_events SET duration_ms = :duration_ms, is_flagged = :is_flagged WHERE id = :id'
                );
                $upd->execute([
                    ':duration_ms' => $durationMs,
                    ':is_flagged' => $isFlagged,
                    ':id' => (int) $lastLeave['id'],
                ]);

                if ($questionId === null && $lastLeave['question_id'] !== null) {
                    $questionId = (int) $lastLeave['question_id'];
                }
            }

            $insReturn = $pdo->prepare(
                'INSERT INTO focus_events (attempt_id, question_id, event_type, phase, client_ts_ms, server_ts_ms, duration_ms, is_flagged, created_at)
                 VALUES (:attempt_id, :question_id, :event_type, :phase, :client_ts_ms, :server_ts_ms, :duration_ms, 0, :created_at)'
            );
            $insReturn->execute([
                ':attempt_id' => $attemptId,
                ':question_id' => $questionId,
                ':event_type' => $eventType,
                ':phase' => 'return',
                ':client_ts_ms' => $clientTsMs,
                ':server_ts_ms' => $nowServerMs,
                ':duration_ms' => $durationMs,
                ':created_at' => $nowIso,
            ]);
        }

        // Mettre à jour le compteur total de pertes de focus qualifiées sur la tentative
        $countStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM focus_events WHERE attempt_id = :attempt_id AND is_flagged = 1'
        );
        $countStmt->execute([':attempt_id' => $attemptId]);
        $totalFlags = (int) $countStmt->fetchColumn();

        $updAttempt = $pdo->prepare(
            'UPDATE attempts SET focus_loss_count = :cnt WHERE id = :id'
        );
        $updAttempt->execute([
            ':cnt' => $totalFlags,
            ':id' => $attemptId,
        ]);

        $pdo->exec('COMMIT');
        $inTx = false;

        return [
            'recorded' => true,
            'flagged' => $flaggedNow,
            'total_flags' => $totalFlags,
        ];
    } catch (Throwable $e) {
        if ($inTx) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
            }
        }
        throw $e;
    }
}

/**
 * Corrige intégralement une copie côté serveur, applique l'anti-triche et verrouille la tentative.
 *
 * @param array<string|int, mixed> $submittedAnswers Map question_id => valeur soumise
 * @return array{already_submitted:bool,raw_score:float,raw_max_score:float,scaled_score:?float,target_scale:?float,focus_loss_count:int}
 */
function gradeAndSubmitAttempt(PDO $pdo, array $attempt, array $session, array $submittedAnswers): array
{
    $attemptId = (int) $attempt['id'];
    $sessionId = (int) $session['id'];
    $penaltyMode = (string) ($session['penalty_mode'] ?? 'question_zero');
    $targetScale = $session['target_scale'] !== null ? (float) $session['target_scale'] : null;

    $pdo->exec('BEGIN IMMEDIATE');
    $inTx = true;
    try {
        // Re-vérifier le statut sous verrou d'écriture SQLite pour éviter toute double soumission concurrente
        $lockStmt = $pdo->prepare('SELECT status, raw_score, raw_max_score, scaled_score, target_scale, focus_loss_count FROM attempts WHERE id = :id');
        $lockStmt->execute([':id' => $attemptId]);
        $freshAttempt = $lockStmt->fetch();

        if ($freshAttempt === false) {
            throw new RuntimeException('Tentative introuvable.');
        }

        if ($freshAttempt['status'] === 'submitted') {
            $pdo->exec('COMMIT');
            return [
                'already_submitted' => true,
                'raw_score' => (float) $freshAttempt['raw_score'],
                'raw_max_score' => (float) $freshAttempt['raw_max_score'],
                'scaled_score' => $freshAttempt['scaled_score'] !== null ? (float) $freshAttempt['scaled_score'] : null,
                'target_scale' => $freshAttempt['target_scale'] !== null ? (float) $freshAttempt['target_scale'] : null,
                'focus_loss_count' => (int) $freshAttempt['focus_loss_count'],
            ];
        }

        // Clôturer d'éventuels départs non refermés avant la correction
        finalizeUnclosedLeaveEvents($pdo, $attemptId, $session, nowMs());

        // Charger toutes les questions de la session dans l'ordre canonique
        $qStmt = $pdo->prepare('SELECT * FROM questions WHERE session_id = :sid ORDER BY position ASC');
        $qStmt->execute([':sid' => $sessionId]);
        $questions = $qStmt->fetchAll();

        // Charger les incidents anti-triche qualifiés groupés par question_id
        $fStmt = $pdo->prepare(
            'SELECT question_id, event_type, duration_ms, created_at
             FROM focus_events
             WHERE attempt_id = :attempt_id AND is_flagged = 1
             ORDER BY id ASC'
        );
        $fStmt->execute([':attempt_id' => $attemptId]);
        $flaggedRows = $fStmt->fetchAll();

        $flagsByQuestion = [];
        $totalFlaggedEvents = 0;
        foreach ($flaggedRows as $fRow) {
            $totalFlaggedEvents++;
            $qKey = $fRow['question_id'] !== null ? (int) $fRow['question_id'] : 0;
            $flagsByQuestion[$qKey][] = $fRow;
        }

        // Nettoyer d'éventuelles lignes partielles puis insérer les réponses notées
        $pdo->prepare('DELETE FROM attempt_answers WHERE attempt_id = :aid')->execute([':aid' => $attemptId]);
        $insertAns = $pdo->prepare(
            'INSERT INTO attempt_answers (attempt_id, question_id, answer_json, answer_display, is_correct_raw, cheat_flagged, cheat_details, points_earned, points_max)
             VALUES (:attempt_id, :question_id, :answer_json, :answer_display, :is_correct_raw, :cheat_flagged, :cheat_details, :points_earned, :points_max)'
        );

        $rawScore = 0.0;
        $rawMaxScore = 0.0;

        foreach ($questions as $q) {
            $qid = (int) $q['id'];
            $qType = (string) $q['type'];
            $qPoints = (float) $q['points'];
            $options = json_decode((string) $q['options_json'], true);
            if (!is_array($options)) {
                $options = [];
            }
            $correctData = json_decode((string) $q['correct_json'], true);
            $rawInput = $submittedAnswers[(string) $qid] ?? ($submittedAnswers[$qid] ?? null);

            $isCorrectRaw = 0;
            $answerJson = 'null';
            $answerDisplay = 'Aucune réponse';

            if ($qType === 'single') {
                $chosen = null;
                if ($rawInput !== null && $rawInput !== '' && is_scalar($rawInput)) {
                    $str = trim((string) $rawInput);
                    if (ctype_digit($str)) {
                        $idx = (int) $str;
                        if ($idx >= 1 && $idx <= count($options)) {
                            $chosen = $idx;
                        }
                    }
                }
                if ($chosen !== null) {
                    $answerJson = json_encode([$chosen], JSON_UNESCAPED_UNICODE);
                    $answerDisplay = (string) ($options[$chosen - 1] ?? ('Choix ' . $chosen));
                    $expected = (int) ($correctData[0] ?? -1);
                    if ($chosen === $expected) {
                        $isCorrectRaw = 1;
                    }
                } else {
                    $answerJson = '[]';
                }
            } elseif ($qType === 'multiple') {
                $chosenList = [];
                if (is_array($rawInput)) {
                    foreach ($rawInput as $val) {
                        if (is_scalar($val)) {
                            $str = trim((string) $val);
                            if (ctype_digit($str)) {
                                $idx = (int) $str;
                                if ($idx >= 1 && $idx <= count($options)) {
                                    $chosenList[] = $idx;
                                }
                            }
                        }
                    }
                }
                $chosenList = array_values(array_unique($chosenList));
                sort($chosenList, SORT_NUMERIC);

                if (count($chosenList) > 0) {
                    $answerJson = json_encode($chosenList, JSON_UNESCAPED_UNICODE);
                    $labels = [];
                    foreach ($chosenList as $idx) {
                        $labels[] = (string) ($options[$idx - 1] ?? ('Choix ' . $idx));
                    }
                    $answerDisplay = implode(' | ', $labels);

                    $expectedList = is_array($correctData) ? array_map('intval', $correctData) : [];
                    sort($expectedList, SORT_NUMERIC);
                    // Notation binaire tout ou rien
                    if ($chosenList === $expectedList) {
                        $isCorrectRaw = 1;
                    }
                } else {
                    $answerJson = '[]';
                }
            } else {
                // Type 'text' avec normalisation stricte (accents, casse, espaces)
                $textVal = is_scalar($rawInput) ? trim((string) $rawInput) : '';
                $answerJson = json_encode($textVal, JSON_UNESCAPED_UNICODE);
                $answerDisplay = $textVal !== '' ? $textVal : 'Aucune réponse';

                $normalizedStudent = normalizeTextAnswer($textVal);
                $expectedNormalized = is_array($correctData['normalized'] ?? null) ? $correctData['normalized'] : [];
                if ($normalizedStudent !== '' && in_array($normalizedStudent, $expectedNormalized, true)) {
                    $isCorrectRaw = 1;
                }
            }

            $qFlags = $flagsByQuestion[$qid] ?? [];
            $cheatFlagged = ($penaltyMode !== 'none' && count($qFlags) > 0) ? 1 : 0;

            $detailParts = [];
            foreach ($qFlags as $ev) {
                $durTxt = $ev['duration_ms'] !== null ? number_format(((int) $ev['duration_ms']) / 1000, 1, ',', '') . ' s' : 'non refermé';
                $timeOnly = substr((string) $ev['created_at'], 11, 8);
                $detailParts[] = "{$timeOnly} {$ev['event_type']} ({$durTxt})";
            }
            $cheatDetails = implode(' ; ', $detailParts);

            // Application de la règle anti-triche selon le mode configuré
            $pointsEarned = 0.0;
            if ($isCorrectRaw === 1) {
                if ($cheatFlagged === 1 && $penaltyMode === 'question_zero') {
                    $pointsEarned = 0.0;
                } else {
                    $pointsEarned = $qPoints;
                }
            }

            $rawScore += $pointsEarned;
            $rawMaxScore += $qPoints;

            $insertAns->execute([
                ':attempt_id' => $attemptId,
                ':question_id' => $qid,
                ':answer_json' => $answerJson,
                ':answer_display' => $answerDisplay,
                ':is_correct_raw' => $isCorrectRaw,
                ':cheat_flagged' => $cheatFlagged,
                ':cheat_details' => $cheatDetails,
                ':points_earned' => $pointsEarned,
                ':points_max' => $qPoints,
            ]);
        }

        $rawScore = round($rawScore, 2);
        $rawMaxScore = round($rawMaxScore, 2);
        $scaledScore = ($targetScale !== null && $rawMaxScore > 0)
            ? round(($rawScore / $rawMaxScore) * $targetScale, 2)
            : null;

        $upd = $pdo->prepare(
            "UPDATE attempts
             SET status = 'submitted',
                 raw_score = :raw_score,
                 raw_max_score = :raw_max_score,
                 scaled_score = :scaled_score,
                 target_scale = :target_scale,
                 focus_loss_count = :focus_loss_count,
                 submitted_at = :submitted_at
             WHERE id = :id"
        );
        $upd->execute([
            ':raw_score' => $rawScore,
            ':raw_max_score' => $rawMaxScore,
            ':scaled_score' => $scaledScore,
            ':target_scale' => $targetScale,
            ':focus_loss_count' => $totalFlaggedEvents,
            ':submitted_at' => nowIso(),
            ':id' => $attemptId,
        ]);

        $pdo->exec('COMMIT');
        $inTx = false;

        return [
            'already_submitted' => false,
            'raw_score' => $rawScore,
            'raw_max_score' => $rawMaxScore,
            'scaled_score' => $scaledScore,
            'target_scale' => $targetScale,
            'focus_loss_count' => $totalFlaggedEvents,
        ];
    } catch (Throwable $e) {
        if ($inTx) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
            }
        }
        throw $e;
    }
}
