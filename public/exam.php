<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/db.php';
require_once dirname(__DIR__) . '/src/normalize.php';
require_once dirname(__DIR__) . '/src/grading.php';

startAppSession();
$pdo = getDb();

$sessionCode = sanitizeSessionCode((string) ($_GET['session'] ?? ($_POST['session'] ?? '')));
$session = null;
if ($sessionCode !== '') {
    $stmt = $pdo->prepare('SELECT * FROM sessions WHERE code = :code LIMIT 1');
    $stmt->execute([':code' => $sessionCode]);
    $row = $stmt->fetch();
    if ($row !== false) {
        $session = $row;
    }
}

$pageError = '';
$attempt = null;

// Récupère un éventuel jeton de tentative stocké dans la session PHP ou le cookie dédié
function getStoredAttemptKey(string $code): string
{
    $sessKey = $_SESSION['attempt_keys'][$code] ?? '';
    if (is_string($sessKey) && $sessKey !== '') {
        return $sessKey;
    }
    $cookieName = 'eval_attempt_' . preg_replace('/[^A-Za-z0-9_]/', '_', $code);
    $cookieVal = $_COOKIE[$cookieName] ?? '';
    return is_string($cookieVal) ? trim($cookieVal) : '';
}

function storeAttemptKey(string $code, string $studentKey): void
{
    $_SESSION['attempt_keys'][$code] = $studentKey;
    $cookieName = 'eval_attempt_' . preg_replace('/[^A-Za-z0-9_]/', '_', $code);
    setcookie($cookieName, $studentKey, [
        'expires' => time() + 43200, // 12 heures pour survivre à une fermeture accidentelle du navigateur mobile
        'path' => '/',
        'secure' => isHttpsRequest(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

if ($session !== null) {
    $storedKey = getStoredAttemptKey($session['code']);
    if ($storedKey !== '') {
        $aStmt = $pdo->prepare(
            'SELECT * FROM attempts WHERE session_id = :sid AND student_key = :skey LIMIT 1'
        );
        $aStmt->execute([':sid' => (int) $session['id'], ':skey' => $storedKey]);
        $existingAttempt = $aStmt->fetch();
        if ($existingAttempt !== false) {
            $attempt = $existingAttempt;
        }
    }

    // Traitement du formulaire d'identification Nom + Prénom
    if ($attempt === null && $_SERVER['REQUEST_METHOD'] === 'POST' && (int) $session['is_active'] === 1) {
        $lastName = trim((string) ($_POST['last_name'] ?? ''));
        $firstName = trim((string) ($_POST['first_name'] ?? ''));

        if ($lastName === '' || $firstName === '') {
            $pageError = 'Veuillez saisir obligatoirement votre Nom et votre Prénom.';
        } elseif (mb_strlen($lastName, 'UTF-8') > 80 || mb_strlen($firstName, 'UTF-8') > 80) {
            $pageError = 'Le nom et le prénom ne doivent pas dépasser 80 caractères.';
        } else {
            $identityHash = normalizeIdentityPart($lastName) . '|' . normalizeIdentityPart($firstName);
            if ($identityHash === '|') {
                $pageError = 'Nom et prénom invalides.';
            } else {
                $checkStmt = $pdo->prepare(
                    'SELECT * FROM attempts WHERE session_id = :sid AND identity_hash = :ihash LIMIT 1'
                );
                $checkStmt->execute([
                    ':sid' => (int) $session['id'],
                    ':ihash' => $identityHash,
                ]);
                $dup = $checkStmt->fetch();

                if ($dup !== false) {
                    if ($dup['status'] === 'submitted') {
                        $pageError = 'Une copie a déjà été soumise au nom de ' . $firstName . ' ' . $lastName . ' pour cette session. Double soumission impossible.';
                    } else {
                        // Une tentative en cours existe déjà sans ce cookie : bloquer l'usurpation depuis un autre appareil
                        // (le formateur peut supprimer une copie incomplète si l'élève doit changer de téléphone)
                        $pageError = 'Une évaluation est déjà ouverte à ce nom sur un autre navigateur/appareil. Si vous devez reprendre, demandez au formateur de réinitialiser votre tentative.';
                    }
                } else {
                    // Création immédiate de la tentative en base (anti-contournement par F5)
                    $qStmt = $pdo->prepare(
                        'SELECT id, type, options_json FROM questions WHERE session_id = :sid ORDER BY position ASC'
                    );
                    $qStmt->execute([':sid' => (int) $session['id']]);
                    $qRows = $qStmt->fetchAll();

                    $questionOrder = array_map(static fn($r) => (int) $r['id'], $qRows);
                    if ((int) $session['shuffle_questions'] === 1 && count($questionOrder) > 1) {
                        shuffle($questionOrder);
                    }

                    $optionOrders = [];
                    foreach ($qRows as $qr) {
                        if ($qr['type'] === 'single' || $qr['type'] === 'multiple') {
                            $opts = json_decode((string) $qr['options_json'], true);
                            $cnt = is_array($opts) ? count($opts) : 0;
                            if ($cnt > 0) {
                                $indices = range(1, $cnt);
                                if ((int) $session['shuffle_options'] === 1 && $cnt > 1) {
                                    shuffle($indices);
                                }
                                $optionOrders[(string) $qr['id']] = $indices;
                            }
                        }
                    }

                    $studentKey = bin2hex(random_bytes(16));
                    $startedAtMs = nowMs();
                    $ins = $pdo->prepare(
                        "INSERT INTO attempts (session_id, student_key, identity_hash, last_name, first_name, question_order_json, option_orders_json, status, started_at, started_at_ms)
                         VALUES (:sid, :skey, :ihash, :lname, :fname, :qorder, :oorder, 'in_progress', :started, :started_ms)"
                    );
                    $ins->execute([
                        ':sid' => (int) $session['id'],
                        ':skey' => $studentKey,
                        ':ihash' => $identityHash,
                        ':lname' => $lastName,
                        ':fname' => $firstName,
                        ':qorder' => json_encode($questionOrder),
                        ':oorder' => json_encode($optionOrders),
                        ':started' => nowIso(),
                        ':started_ms' => $startedAtMs,
                    ]);

                    storeAttemptKey($session['code'], $studentKey);

                    // Recharger la tentative créée (Post/Redirect/Get)
                    header('Location: /exam.php?session=' . rawurlencode($session['code']));
                    exit;
                }
            }
        }
    }
}

// Préparer les questions si tentative en cours
$orderedQuestions = [];
$optionOrders = [];
$initialFlaggedQids = [];

if ($session !== null && $attempt !== null && $attempt['status'] === 'in_progress') {
    // Si l'élève a rechargé la page alors qu'une sortie d'onglet était ouverte > grace_ms, on la clôture/qualifie
    finalizeUnclosedLeaveEvents($pdo, (int) $attempt['id'], $session, nowMs());

    $qStmt = $pdo->prepare('SELECT id, position, type, prompt, options_json, image_filename, time_limit_sec FROM questions WHERE session_id = :sid');
    $qStmt->execute([':sid' => (int) $session['id']]);
    $allQuestions = $qStmt->fetchAll();

    $byId = [];
    foreach ($allQuestions as $q) {
        $byId[(int) $q['id']] = $q;
    }

    $qOrder = json_decode((string) $attempt['question_order_json'], true);
    if (is_array($qOrder)) {
        foreach ($qOrder as $qid) {
            if (isset($byId[(int) $qid])) {
                $orderedQuestions[] = $byId[(int) $qid];
            }
        }
    }
    if (count($orderedQuestions) === 0) {
        $orderedQuestions = array_values($byId);
    }

    $decodedOptOrders = json_decode((string) $attempt['option_orders_json'], true);
    if (is_array($decodedOptOrders)) {
        $optionOrders = $decodedOptOrders;
    }

    $fStmt = $pdo->prepare(
        'SELECT DISTINCT question_id FROM focus_events WHERE attempt_id = :aid AND is_flagged = 1 AND question_id IS NOT NULL'
    );
    $fStmt->execute([':aid' => (int) $attempt['id']]);
    $initialFlaggedQids = array_map('intval', $fStmt->fetchAll(PDO::FETCH_COLUMN));
}

$penaltyMode = $session !== null ? (string) $session['penalty_mode'] : 'question_zero';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= $session ? e($session['title']) . ' — site WEB d\'éval' : 'Évaluation — site WEB d\'éval' ?></title>
  <link rel="stylesheet" href="/assets/style.css?v=<?= (int) @filemtime(__DIR__ . '/assets/style.css') ?>">
</head>
<body>
<?php if ($session === null): ?>
  <header class="app-header">
    <div class="brand">
      <span class="brand-badge" aria-hidden="true">É</span>
      <span>site WEB d'éval</span>
    </div>
  </header>
  <main class="container" style="margin-top: 24px;">
    <section class="card">
      <h1 class="card-title">Session introuvable</h1>
      <p class="alert alert-danger">
        <?= $sessionCode === '' ? 'Aucun code de session indiqué.' : 'Le code de session « ' . e($sessionCode) . ' » n\'existe pas ou a été supprimé.' ?>
      </p>
      <a class="btn btn-primary" href="/index.php">Saisir un autre code</a>
    </section>
  </main>

<?php elseif ($attempt !== null && $attempt['status'] === 'submitted'): ?>
  <header class="app-header">
    <div class="brand">
      <span class="brand-badge" aria-hidden="true">É</span>
      <span><?= e($session['title']) ?></span>
    </div>
  </header>
  <main class="container" style="margin-top: 24px;">
    <section class="card" style="text-align: center; padding: 32px 22px;">
      <div class="badge badge-green" style="font-size: 0.95rem; padding: 6px 14px; margin-bottom: 14px;">Copie enregistrée</div>
      <h1 class="card-title">Merci <?= e($attempt['first_name'] . ' ' . $attempt['last_name']) ?></h1>
      <p class="muted">
        Votre évaluation pour la session <strong><?= e($session['title']) ?></strong> a bien été transmise et enregistrée le <?= e($attempt['submitted_at']) ?>.
      </p>
      <p class="muted" style="margin-top: 14px;">
        Vous pouvez maintenant fermer cette page.
      </p>
    </section>
  </main>

<?php elseif ((int) $session['is_active'] !== 1 && $attempt === null): ?>
  <header class="app-header">
    <div class="brand">
      <span class="brand-badge" aria-hidden="true">É</span>
      <span><?= e($session['title']) ?></span>
    </div>
  </header>
  <main class="container" style="margin-top: 24px;">
    <section class="card">
      <h1 class="card-title">Session clôturée</h1>
      <p class="alert alert-warning">
        Cette session d'évaluation (<strong><?= e($session['code']) ?></strong>) est actuellement fermée par le formateur.
      </p>
      <a class="btn btn-secondary" href="/index.php">Retour à l'accueil</a>
    </section>
  </main>

<?php elseif ($attempt === null): ?>
  <header class="app-header">
    <div class="brand">
      <span class="brand-badge" aria-hidden="true">É</span>
      <span>site WEB d'éval</span>
    </div>
    <span class="badge badge-blue"><?= e($session['code']) ?></span>
  </header>
  <main class="container" style="margin-top: 20px;">
    <section class="card">
      <h1 class="card-title"><?= e($session['title']) ?></h1>
      <p class="muted">Renseignez votre identité pour démarrer l'évaluation.</p>

      <?php if ($penaltyMode === 'question_zero'): ?>
        <div class="alert alert-info">
          <strong>Consigne anti-triche :</strong> restez sur cette page pendant toute l'épreuve. Tout changement d'onglet ou sortie d'application sur une question entraîne automatiquement <strong>0 point</strong> sur la question concernée.
        </div>
      <?php elseif ($penaltyMode === 'log_only'): ?>
        <div class="alert alert-info">
          <strong>Information :</strong> les changements d'onglet et pertes de focus sont détectés et transmis au formateur dans le bilan de session.
        </div>
      <?php endif; ?>

      <?php if ($session['global_time_limit_sec'] !== null && (int) $session['global_time_limit_sec'] > 0): ?>
        <?php
          $gSec = (int) $session['global_time_limit_sec'];
          $gMin = intdiv($gSec, 60);
          $gRem = $gSec % 60;
          $gLabel = $gMin > 0 ? ($gRem > 0 ? "{$gMin} min {$gRem} s" : "{$gMin} min") : "{$gSec} s";
        ?>
        <div class="alert alert-info">
          <strong>Durée limitée :</strong> vous disposez de <strong><?= e($gLabel) ?></strong> pour réaliser l'ensemble de l'évaluation.
        </div>
      <?php endif; ?>

      <?php if ($pageError !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= e($pageError) ?></div>
      <?php endif; ?>

      <form method="post" action="/exam.php?session=<?= e(rawurlencode($session['code'])) ?>">
        <div class="form-group">
          <label class="form-label" for="last_name">Nom *</label>
          <input class="input" type="text" id="last_name" name="last_name" required maxlength="80" autocomplete="family-name" value="<?= e($_POST['last_name'] ?? '') ?>">
        </div>
        <div class="form-group">
          <label class="form-label" for="first_name">Prénom *</label>
          <input class="input" type="text" id="first_name" name="first_name" required maxlength="80" autocomplete="given-name" value="<?= e($_POST['first_name'] ?? '') ?>">
        </div>
        <button class="btn btn-primary btn-block" type="submit">Commencer l'évaluation</button>
      </form>

      <p class="form-hint" style="margin-top: 14px;">
        Vos nom, prénom et réponses sont enregistrés uniquement pour la correction de cette évaluation.
      </p>
    </section>
  </main>

<?php else: ?>
  <!-- Interface active de passage d'évaluation (1 question par écran) -->
  <div id="exam-topbar" class="exam-topbar">
    <div class="exam-topbar-inner">
      <div class="exam-meta-row">
        <strong><?= e($attempt['first_name'] . ' ' . $attempt['last_name']) ?></strong>
        <div class="exam-badges-row">
          <?php if ($session['global_time_limit_sec'] !== null && (int) $session['global_time_limit_sec'] > 0): ?>
            <span id="global-timer-badge" class="badge badge-blue timer-badge" aria-live="polite">--:--</span>
          <?php endif; ?>
          <span id="progress-text" class="badge badge-blue">Question 1 / <?= count($orderedQuestions) ?></span>
        </div>
      </div>
      <div class="progress-track" aria-hidden="true">
        <div id="progress-fill" class="progress-fill"></div>
      </div>
    </div>
  </div>

  <main class="container" style="margin-top: 14px;">
    <div id="cheat-alert-banner" class="alert alert-warning hidden" role="status"></div>

    <div id="quiz-screen">
      <div class="question-dots" aria-label="Navigation entre les questions">
        <?php foreach ($orderedQuestions as $idx => $q): ?>
          <button type="button" class="q-dot" data-index="<?= $idx ?>"><?= $idx + 1 ?></button>
        <?php endforeach; ?>
      </div>

      <form id="exam-form" onsubmit="return false;">
        <?php foreach ($orderedQuestions as $idx => $q): ?>
          <?php
            $qid = (int) $q['id'];
            $qType = (string) $q['type'];
            $options = json_decode((string) $q['options_json'], true);
            if (!is_array($options)) {
                $options = [];
            }
            $orderForQ = $optionOrders[(string) $qid] ?? range(1, count($options));
            $qTimeLimit = $q['time_limit_sec'] !== null ? (int) $q['time_limit_sec'] : 0;
            $qImage = isset($q['image_filename']) && $q['image_filename'] !== null ? (string) $q['image_filename'] : '';
          ?>
          <section
            class="card question-card<?= $idx === 0 ? ' is-active' : '' ?>"
            data-question-id="<?= $qid ?>"
            data-question-type="<?= e($qType) ?>"
            data-time-limit-sec="<?= $qTimeLimit ?>"
          >
            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
              <span class="badge badge-gray">Question <?= $idx + 1 ?> sur <?= count($orderedQuestions) ?></span>
              <div style="display:flex; align-items:center; gap:8px;">
                <?php if ($qTimeLimit > 0): ?>
                  <span class="badge badge-blue timer-badge question-timer-badge" data-qid="<?= $qid ?>" aria-live="polite">--:--</span>
                <?php endif; ?>
                <span class="muted" style="font-size:0.84rem;">
                  <?= $qType === 'single' ? '1 réponse attendue' : ($qType === 'multiple' ? 'Plusieurs réponses possibles' : 'Réponse texte') ?>
                </span>
              </div>
            </div>

            <div class="question-prompt no-select"><?= e($q['prompt']) ?></div>

            <?php if ($qImage !== ''): ?>
              <div class="question-image-wrap">
                <img
                  src="/image.php?session=<?= e(rawurlencode($session['code'])) ?>&amp;file=<?= e(rawurlencode($qImage)) ?>"
                  alt="Illustration de la question <?= $idx + 1 ?>"
                  class="question-image-thumb"
                  loading="lazy"
                >
                <span class="question-image-hint">Cliquez sur l'image pour l'agrandir</span>
              </div>
            <?php endif; ?>

            <?php if ($qType === 'single' || $qType === 'multiple'): ?>
              <div class="option-list no-select">
                <?php foreach ($orderForQ as $origIdx): ?>
                  <?php
                    $optText = $options[$origIdx - 1] ?? null;
                    if ($optText === null) {
                        continue;
                    }
                    $inputType = $qType === 'single' ? 'radio' : 'checkbox';
                    $inputName = $qType === 'single' ? 'q_' . $qid : 'q_' . $qid . '[]';
                  ?>
                  <label class="option-item">
                    <input type="<?= $inputType ?>" name="<?= e($inputName) ?>" value="<?= (int) $origIdx ?>">
                    <span><?= e($optText) ?></span>
                  </label>
                <?php endforeach; ?>
              </div>
            <?php else: ?>
              <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="text_q_<?= $qid ?>">Votre réponse</label>
                <input
                  class="input"
                  type="text"
                  id="text_q_<?= $qid ?>"
                  name="q_<?= $qid ?>"
                  autocomplete="off"
                  autocorrect="off"
                  spellcheck="false"
                  placeholder="Saisissez votre réponse ici..."
                >
              </div>
            <?php endif; ?>
          </section>
        <?php endforeach; ?>

        <div id="submit-error" class="alert alert-danger hidden" role="alert"></div>

        <div class="exam-nav-actions">
          <button type="button" id="btn-prev" class="btn btn-secondary">Précédent</button>
          <button type="button" id="btn-next" class="btn btn-primary">Suivant</button>
          <button type="button" id="btn-submit" class="btn btn-success hidden">Envoyer ma copie</button>
        </div>
      </form>
    </div>

    <!-- Écran affiché immédiatement après envoi (confirmation simple sans note ni correction) -->
    <section id="confirmation-screen" class="card hidden" style="text-align: center; padding: 32px 22px;">
      <div class="badge badge-green" style="font-size: 0.95rem; padding: 6px 14px; margin-bottom: 14px;">Copie enregistrée</div>
      <h1 class="card-title">Merci <?= e($attempt['first_name'] . ' ' . $attempt['last_name']) ?></h1>
      <p class="muted">
        Votre évaluation pour la session <strong><?= e($session['title']) ?></strong> a bien été envoyée le <span id="confirmation-time"></span>.
      </p>
      <p id="confirmation-reason" class="muted hidden" style="margin-top: 8px;"></p>
      <p class="muted" style="margin-top: 14px;">
        Vous pouvez maintenant fermer cette page.
      </p>
    </section>
  </main>

  <div id="image-lightbox" class="image-lightbox hidden" role="dialog" aria-modal="true" aria-label="Image agrandie">
    <img id="image-lightbox-img" src="" alt="Illustration agrandie">
    <span class="image-lightbox-hint">Cliquez sur l'image pour réduire et revenir à la question</span>
  </div>

  <?php
    $questionTimeLimits = [];
    foreach ($orderedQuestions as $q) {
        if ($q['time_limit_sec'] !== null && (int) $q['time_limit_sec'] > 0) {
            $questionTimeLimits[(string) $q['id']] = (int) $q['time_limit_sec'];
        }
    }
    $attemptStartedMs = (int) ($attempt['started_at_ms'] ?? 0);
    if ($attemptStartedMs <= 0) {
        $parsedStart = strtotime((string) $attempt['started_at']);
        $attemptStartedMs = $parsedStart !== false ? $parsedStart * 1000 : nowMs();
    }
  ?>
  <script id="exam-config" type="application/json"><?= json_encode([
      'sessionCode' => $session['code'],
      'studentKey' => $attempt['student_key'],
      'penaltyMode' => $penaltyMode,
      'graceMs' => (int) $session['grace_ms'],
      'questionIds' => array_map(static fn($q) => (int) $q['id'], $orderedQuestions),
      'initialFlaggedQuestionIds' => $initialFlaggedQids,
      'globalTimeLimitSec' => $session['global_time_limit_sec'] !== null ? (int) $session['global_time_limit_sec'] : null,
      'startedAtMs' => $attemptStartedMs,
      'serverNowMs' => nowMs(),
      'questionTimeLimits' => $questionTimeLimits,
      'logUrl' => '/api/log_event.php',
      'submitUrl' => '/api/submit_exam.php',
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
  <script src="/assets/exam.js?v=<?= (int) @filemtime(__DIR__ . '/assets/exam.js') ?>" defer></script>
<?php endif; ?>
</body>
</html>
