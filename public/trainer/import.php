<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';

requireTrainerAuth();
$pdo = getDb();

$flashSuccess = '';
$flashError = '';

if (isset($_GET['msg']) && is_string($_GET['msg'])) {
    $msgMap = [
        'created' => 'Session créée et questions importées avec succès. Le QR code est prêt ci-contre.',
        'toggled' => 'Statut d\'ouverture de la session mis à jour.',
        'attempt_deleted' => 'La copie a été supprimée (l\'élève peut repasser l\'évaluation si la session est ouverte).',
        'session_purged' => 'Session et données élèves associées supprimées définitivement (purge RGPD).',
    ];
    $flashSuccess = $msgMap[$_GET['msg']] ?? '';
}

// Traitement des actions POST du formateur
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $flashError = 'Jeton de sécurité CSRF invalide. Rechargez la page et réessayez.';
    } else {
        $action = (string) ($_POST['action'] ?? 'create_session');

        if ($action === 'create_session') {
            $title = trim((string) ($_POST['title'] ?? ''));
            $rawCode = trim((string) ($_POST['code'] ?? ''));
            $penaltyMode = (string) ($_POST['penalty_mode'] ?? 'question_zero');
            $rawScale = str_replace(',', '.', trim((string) ($_POST['target_scale'] ?? '')));
            $rawGraceMs = trim((string) ($_POST['grace_ms'] ?? (string) defaultGraceMs()));
            $rawGlobalMin = str_replace(',', '.', trim((string) ($_POST['global_time_limit_min'] ?? '')));
            $shuffleQuestions = isset($_POST['shuffle_questions']) ? 1 : 0;
            $shuffleOptions = isset($_POST['shuffle_options']) ? 1 : 0;

            try {
                if ($title === '') {
                    throw new InvalidArgumentException('Veuillez indiquer un titre pour la session d\'évaluation.');
                }
                if (!in_array($penaltyMode, ['question_zero', 'log_only', 'none'], true)) {
                    $penaltyMode = 'question_zero';
                }

                $targetScale = null;
                if ($rawScale !== '') {
                    if (!is_numeric($rawScale) || (float) $rawScale <= 0 || (float) $rawScale > 1000) {
                        throw new InvalidArgumentException('Le barème cible doit être un nombre positif (ex : 20).');
                    }
                    $targetScale = round((float) $rawScale, 2);
                }

                $graceMs = ctype_digit($rawGraceMs) ? (int) $rawGraceMs : defaultGraceMs();
                $graceMs = max(0, min($graceMs, 30000));

                $formGlobalTimeSec = null;
                if ($rawGlobalMin !== '' && $rawGlobalMin !== '0') {
                    if (!is_numeric($rawGlobalMin) || (float) $rawGlobalMin <= 0 || (float) $rawGlobalMin > 1440) {
                        throw new InvalidArgumentException('La durée globale doit être un nombre de minutes positif (max 1440 min).');
                    }
                    $formGlobalTimeSec = (int) round((float) $rawGlobalMin * 60);
                }

                $code = $rawCode !== '' ? sanitizeSessionCode($rawCode) : generateUniqueSessionCode($pdo);
                if (strlen($code) < 3) {
                    throw new InvalidArgumentException('Le code session doit contenir au moins 3 caractères alphanumériques.');
                }

                $dupCheck = $pdo->prepare('SELECT 1 FROM sessions WHERE code = :code LIMIT 1');
                $dupCheck->execute([':code' => $code]);
                if ($dupCheck->fetchColumn() !== false) {
                    throw new InvalidArgumentException("Le code session « {$code} » existe déjà. Choisissez-en un autre ou laissez vide.");
                }

                if (!isset($_FILES['questions_file']) || !is_array($_FILES['questions_file']) || $_FILES['questions_file']['error'] !== UPLOAD_ERR_OK) {
                    throw new InvalidArgumentException('Veuillez sélectionner un fichier CSV (;) ou JSON valide à importer.');
                }

                $origFilename = basename((string) $_FILES['questions_file']['name']);
                $tmpPath = (string) $_FILES['questions_file']['tmp_name'];
                $rawContent = file_get_contents($tmpPath);
                if ($rawContent === false || trim($rawContent) === '') {
                    throw new InvalidArgumentException('Le fichier envoyé est vide ou illisible.');
                }

                $package = parseQuestionsPackage($rawContent, $origFilename);
                $parsedQuestions = $package['questions'];
                $globalTimeLimitSec = $formGlobalTimeSec ?? $package['global_time_limit_sec'];

                $uploadedImages = collectUploadedImages($_FILES['question_images'] ?? null);
                foreach ($parsedQuestions as $idx => $q) {
                    if ($q['image'] !== null) {
                        $lookup = strtolower($q['image']);
                        if (!isset($uploadedImages[$lookup])) {
                            throw new InvalidArgumentException(
                                'Question #' . ($idx + 1) . ' : l\'image « ' . $q['image'] . ' » est référencée dans le fichier mais n\'a pas été sélectionnée dans les images associées.'
                            );
                        }
                        $parsedQuestions[$idx]['image'] = $uploadedImages[$lookup]['name'];
                    }
                }

                // Archivage du fichier source dans data/imports/ pour traçabilité
                $ext = strtolower(pathinfo($origFilename, PATHINFO_EXTENSION));
                $archiveName = $code . '_' . date('Ymd_His') . '.' . preg_replace('/[^a-z0-9]/', '', $ext);
                @file_put_contents(IMPORTS_DIR . '/' . $archiveName, $rawContent);

                // Stockage des images associées dans data/images/<CODE>/
                if (count($uploadedImages) > 0) {
                    $sessImgDir = IMAGES_DIR . '/' . $code;
                    if (!is_dir($sessImgDir) && !mkdir($sessImgDir, 0775, true) && !is_dir($sessImgDir)) {
                        throw new RuntimeException('Impossible de créer le répertoire des images de la session.');
                    }
                    foreach ($uploadedImages as $imgInfo) {
                        $dest = $sessImgDir . '/' . $imgInfo['name'];
                        if (!move_uploaded_file($imgInfo['tmp'], $dest) && !copy($imgInfo['tmp'], $dest)) {
                            deleteSessionImagesDir($code);
                            throw new RuntimeException('Impossible d\'enregistrer l\'image « ' . $imgInfo['name'] . ' ».');
                        }
                    }
                }

                $pdo->exec('BEGIN IMMEDIATE');
                $inTx = true;
                try {
                    $insSess = $pdo->prepare(
                        'INSERT INTO sessions (code, title, penalty_mode, target_scale, grace_ms, shuffle_questions, shuffle_options, global_time_limit_sec, is_active, source_filename, created_at)
                         VALUES (:code, :title, :penalty_mode, :target_scale, :grace_ms, :shuffle_q, :shuffle_o, :global_time, 1, :source_file, :created_at)'
                    );
                    $insSess->execute([
                        ':code' => $code,
                        ':title' => $title,
                        ':penalty_mode' => $penaltyMode,
                        ':target_scale' => $targetScale,
                        ':grace_ms' => $graceMs,
                        ':shuffle_q' => $shuffleQuestions,
                        ':shuffle_o' => $shuffleOptions,
                        ':global_time' => $globalTimeLimitSec,
                        ':source_file' => $origFilename,
                        ':created_at' => nowIso(),
                    ]);
                    $sessionId = (int) $pdo->lastInsertId();

                    $insQ = $pdo->prepare(
                        'INSERT INTO questions (session_id, position, type, prompt, options_json, correct_json, points, image_filename, time_limit_sec)
                         VALUES (:sid, :pos, :type, :prompt, :opts, :correct, :pts, :img, :tlim)'
                    );
                    foreach ($parsedQuestions as $q) {
                        $insQ->execute([
                            ':sid' => $sessionId,
                            ':pos' => $q['position'],
                            ':type' => $q['type'],
                            ':prompt' => $q['prompt'],
                            ':opts' => json_encode($q['options'], JSON_UNESCAPED_UNICODE),
                            ':correct' => json_encode($q['correct'], JSON_UNESCAPED_UNICODE),
                            ':pts' => $q['points'],
                            ':img' => $q['image'],
                            ':tlim' => $q['time_limit_sec'],
                        ]);
                    }
                    $pdo->exec('COMMIT');
                    $inTx = false;
                } catch (Throwable $e) {
                    if ($inTx) {
                        try {
                            $pdo->exec('ROLLBACK');
                        } catch (Throwable) {
                        }
                    }
                    deleteSessionImagesDir($code);
                    throw $e;
                }

                header('Location: /trainer/import.php?session=' . rawurlencode($code) . '&msg=created');
                exit;
            } catch (Throwable $e) {
                $flashError = $e->getMessage();
            }
        } elseif ($action === 'toggle_session') {
            $sessCode = sanitizeSessionCode((string) ($_POST['session_code'] ?? ''));
            $stmt = $pdo->prepare('UPDATE sessions SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END WHERE code = :code');
            $stmt->execute([':code' => $sessCode]);
            header('Location: /trainer/import.php?session=' . rawurlencode($sessCode) . '&msg=toggled');
            exit;
        } elseif ($action === 'delete_attempt') {
            $sessCode = sanitizeSessionCode((string) ($_POST['session_code'] ?? ''));
            $attemptId = (int) ($_POST['attempt_id'] ?? 0);
            if ($attemptId > 0) {
                $del = $pdo->prepare('DELETE FROM attempts WHERE id = :aid');
                $del->execute([':aid' => $attemptId]);
            }
            header('Location: /trainer/import.php?session=' . rawurlencode($sessCode) . '&msg=attempt_deleted');
            exit;
        } elseif ($action === 'purge_session') {
            $sessCode = sanitizeSessionCode((string) ($_POST['session_code'] ?? ''));
            if ($sessCode !== '') {
                $del = $pdo->prepare('DELETE FROM sessions WHERE code = :code');
                $del->execute([':code' => $sessCode]);
                deleteSessionImagesDir($sessCode);
            }
            header('Location: /trainer/import.php?msg=session_purged');
            exit;
        }
    }
}

// Charger toutes les sessions avec compteurs agrégés
$sessions = $pdo->query(
    "SELECT s.*,
            (SELECT COUNT(*) FROM questions q WHERE q.session_id = s.id) AS question_count,
            (SELECT COALESCE(SUM(q.points), 0) FROM questions q WHERE q.session_id = s.id) AS total_points,
            (SELECT COUNT(*) FROM attempts a WHERE a.session_id = s.id AND a.status = 'submitted') AS submitted_count,
            (SELECT COUNT(*) FROM attempts a WHERE a.session_id = s.id AND a.status = 'in_progress') AS in_progress_count,
            (SELECT COALESCE(SUM(a.focus_loss_count), 0) FROM attempts a WHERE a.session_id = s.id) AS total_alerts
     FROM sessions s
     ORDER BY s.id DESC"
)->fetchAll();

// Sélectionner la session demandée ou la plus récente
$selectedCode = sanitizeSessionCode((string) ($_GET['session'] ?? ''));
$selectedSession = null;
foreach ($sessions as $s) {
    if ($selectedCode === '' || $s['code'] === $selectedCode) {
        $selectedSession = $s;
        break;
    }
}

$attempts = [];
if ($selectedSession !== null) {
    $aStmt = $pdo->prepare(
        'SELECT * FROM attempts WHERE session_id = :sid ORDER BY id DESC'
    );
    $aStmt->execute([':sid' => (int) $selectedSession['id']]);
    $attempts = $aStmt->fetchAll();
}

$examUrl = $selectedSession !== null
    ? getBaseUrl() . '/exam.php?session=' . rawurlencode($selectedSession['code'])
    : '';
$csrf = getCsrfToken();

function penaltyLabel(string $mode): string
{
    return match ($mode) {
        'question_zero' => '0 pt sur question quittée',
        'log_only' => 'Journalisation seule',
        'none' => 'Désactivé',
        default => $mode,
    };
}

function formatDurationLabel(?int $seconds): string
{
    if ($seconds === null || $seconds <= 0) {
        return 'Sans limite';
    }
    $mins = intdiv($seconds, 60);
    $secs = $seconds % 60;
    if ($mins > 0 && $secs > 0) {
        return $mins . ' min ' . $secs . ' s';
    }
    if ($mins > 0) {
        return $mins . ' min';
    }
    return $secs . ' s';
}

/**
 * Valide et indexe les images uploadées dans $_FILES['question_images'].
 *
 * @return array<string, array{name:string,tmp:string}>
 */
function collectUploadedImages(mixed $filesInput): array
{
    if (!is_array($filesInput) || !isset($filesInput['name']) || !is_array($filesInput['name'])) {
        return [];
    }

    $result = [];
    $count = count($filesInput['name']);
    for ($i = 0; $i < $count; $i++) {
        $err = (int) ($filesInput['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $rawName = basename(str_replace('\\', '/', (string) ($filesInput['name'][$i] ?? '')));
        if ($err !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException("Erreur lors du téléversement de l'image « {$rawName} » (code {$err}).");
        }
        $ext = strtolower(pathinfo($rawName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            throw new InvalidArgumentException("Image « {$rawName} » : format non supporté (jpg, jpeg, png, gif, webp).");
        }
        $tmpPath = (string) ($filesInput['tmp_name'][$i] ?? '');
        if ($tmpPath === '' || @getimagesize($tmpPath) === false) {
            throw new InvalidArgumentException("Le fichier « {$rawName} » n'est pas une image valide.");
        }
        $result[strtolower($rawName)] = [
            'name' => $rawName,
            'tmp' => $tmpPath,
        ];
    }

    return $result;
}

/**
 * Supprime le dossier d'images d'une session lors de la purge RGPD.
 */
function deleteSessionImagesDir(string $sessionCode): void
{
    if ($sessionCode === '') {
        return;
    }
    $dir = IMAGES_DIR . '/' . $sessionCode;
    if (!is_dir($dir)) {
        return;
    }
    $items = @scandir($dir);
    if (is_array($items)) {
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            @unlink($dir . '/' . $item);
        }
    }
    @rmdir($dir);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Espace formateur — site WEB d'éval</title>
  <link rel="stylesheet" href="/assets/style.css">
</head>
<body>
  <header class="app-header">
    <div class="brand">
      <span class="brand-badge" aria-hidden="true">É</span>
      <span>site WEB d'éval — Administration formateur</span>
    </div>
    <div class="actions-inline">
      <a class="btn btn-secondary btn-sm" href="/index.php">Vue élève</a>
      <form method="post" action="/trainer/logout.php" style="margin:0;">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <button class="btn btn-secondary btn-sm" type="submit">Déconnexion</button>
      </form>
    </div>
  </header>

  <main class="container container-wide" style="margin-top: 18px;">
    <?php if (isDefaultTrainerPassword()): ?>
      <div class="alert alert-warning no-print">
        <strong>Alerte sécurité :</strong> le mot de passe formateur par défaut (<code>TRAINER_PASSWORD</code>) est utilisé. Modifiez-le dans votre fichier <code>.env</code> et redémarrez le conteneur PHP.
      </div>
    <?php endif; ?>

    <?php if ($flashSuccess !== ''): ?>
      <div class="alert alert-success no-print" role="status"><?= e($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
      <div class="alert alert-danger no-print" role="alert"><?= e($flashError) ?></div>
    <?php endif; ?>

    <div class="grid-2">
      <!-- Formulaire création de session & import CSV/JSON -->
      <section class="card no-print">
        <h1 class="card-title">Nouvelle session &amp; import de questions</h1>
        <p class="muted">Importez un fichier <strong>CSV</strong> (séparateur <code>;</code>, UTF-8) ou <strong>JSON</strong> pour générer immédiatement le QR code d'évaluation.</p>

        <form method="post" action="/trainer/import.php" enctype="multipart/form-data" style="margin-top: 14px;">
          <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="create_session">

          <div class="form-group">
            <label class="form-label" for="title">Titre de l'évaluation *</label>
            <input class="input" type="text" id="title" name="title" required placeholder="Ex : Évaluation TIM — Tableur &amp; Culture numérique" value="<?= e($_POST['title'] ?? '') ?>">
          </div>

          <div class="form-grid">
            <div class="form-group">
              <label class="form-label" for="code">Code session (optionnel)</label>
              <input class="input" type="text" id="code" name="code" placeholder="Auto (ex : EVAL-A7K9M2)" value="<?= e($_POST['code'] ?? '') ?>">
              <span class="form-hint">Laissez vide pour génération automatique.</span>
            </div>

            <div class="form-group">
              <label class="form-label" for="target_scale">Barème cible (optionnel)</label>
              <input class="input" type="text" id="target_scale" name="target_scale" placeholder="Ex : 20 (vide = somme brute)" value="<?= e($_POST['target_scale'] ?? '') ?>">
              <span class="form-hint">Convertit la note globale (ex. sur /20) dans l'export.</span>
            </div>
          </div>

          <div class="form-grid">
            <div class="form-group">
              <label class="form-label" for="penalty_mode">Mode anti-triche</label>
              <select class="select" id="penalty_mode" name="penalty_mode">
                <option value="question_zero" <?= (($_POST['penalty_mode'] ?? 'question_zero') === 'question_zero') ? 'selected' : '' ?>>question_zero (0 pt sur question quittée)</option>
                <option value="log_only" <?= (($_POST['penalty_mode'] ?? '') === 'log_only') ? 'selected' : '' ?>>log_only (tracer sans retirer de points)</option>
                <option value="none" <?= (($_POST['penalty_mode'] ?? '') === 'none') ? 'selected' : '' ?>>none (désactivé)</option>
              </select>
            </div>

            <div class="form-group">
              <label class="form-label" for="grace_ms">Tolérance anti-rebond (ms)</label>
              <input class="input" type="number" id="grace_ms" name="grace_ms" min="0" max="30000" step="100" value="<?= e($_POST['grace_ms'] ?? (string) defaultGraceMs()) ?>">
              <span class="form-hint">1000 ms = 1 seconde de tolérance sur smartphone.</span>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label" for="global_time_limit_min">Durée globale du questionnaire (minutes, optionnel)</label>
            <input class="input" type="text" id="global_time_limit_min" name="global_time_limit_min" placeholder="Vide = sans limite de temps (ex : 15)" value="<?= e($_POST['global_time_limit_min'] ?? '') ?>">
            <span class="form-hint">Laissez vide pour aucune limite globale (ou définissez <code>time_limit</code> en secondes dans le JSON).</span>
          </div>

          <div class="form-group">
            <label class="checkbox-row">
              <input type="checkbox" name="shuffle_questions" value="1" <?= isset($_POST['shuffle_questions']) ? 'checked' : '' ?>>
              <span>Mélanger l'ordre des questions pour chaque élève</span>
            </label>
            <label class="checkbox-row">
              <input type="checkbox" name="shuffle_options" value="1" <?= isset($_POST['shuffle_options']) ? 'checked' : '' ?>>
              <span>Mélanger l'ordre des choix QCM pour chaque élève</span>
            </label>
          </div>

          <div class="form-group">
            <label class="form-label" for="questions_file">Fichier de questions (.csv ou .json) *</label>
            <input class="input" type="file" id="questions_file" name="questions_file" accept=".csv,.json,.txt" required style="padding-top: 9px;">
            <span class="form-hint">
              CSV attendu : <code>type;question;options;correct;points;image;time_limit</code> (colonnes <code>points</code>, <code>image</code> et <code>time_limit</code> en secondes optionnelles).
            </span>
          </div>

          <div class="form-group">
            <label class="form-label" for="question_images">Images associées aux questions (optionnel, sélection multiple)</label>
            <input class="input" type="file" id="question_images" name="question_images[]" multiple accept="image/jpeg,image/png,image/gif,image/webp,.jpg,.jpeg,.png,.gif,.webp" style="padding-top: 9px;">
            <span class="form-hint">
              Sélectionnez en même temps toutes les images référencées dans votre CSV/JSON (ex : <code>exemple.jpg</code>).
            </span>
          </div>

          <button class="btn btn-primary btn-block" type="submit">Créer la session et générer le QR code</button>
        </form>
      </section>

      <!-- Affichage et téléchargement du QR Code -->
      <section class="card print-qr-only">
        <?php if ($selectedSession !== null): ?>
          <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; margin-bottom:10px;">
            <div>
              <span class="badge <?= (int) $selectedSession['is_active'] === 1 ? 'badge-green' : 'badge-amber' ?>">
                <?= (int) $selectedSession['is_active'] === 1 ? 'Session ouverte' : 'Session clôturée' ?>
              </span>
              <h2 class="card-title" style="margin-top:6px;"><?= e($selectedSession['title']) ?></h2>
            </div>
            <span class="badge badge-blue" style="font-size:0.95rem;"><?= e($selectedSession['code']) ?></span>
          </div>

          <div class="qr-box">
            <canvas id="qr-canvas" aria-label="QR Code vers l'évaluation <?= e($selectedSession['code']) ?>"></canvas>
            <p style="margin: 12px 0 4px; font-weight: 700; font-size: 1.05rem;">
              Code session : <?= e($selectedSession['code']) ?>
            </p>
            <p class="muted" style="margin: 0; font-size: 0.85rem;">
              Scannez avec l'appareil photo de votre smartphone pour accéder à l'évaluation.
            </p>
            <div class="session-url-box no-print" id="session-url-text"><?= e($examUrl) ?></div>

            <div class="actions-inline no-print" style="justify-content:center; margin-top: 6px;">
              <button type="button" id="btn-copy-url" class="btn btn-secondary btn-sm">Copier le lien</button>
              <button type="button" id="btn-download-qr" class="btn btn-primary btn-sm">Télécharger PNG</button>
              <button type="button" onclick="window.print()" class="btn btn-secondary btn-sm">Imprimer</button>
              <a class="btn btn-success btn-sm" href="/trainer/export.php?session=<?= e(rawurlencode($selectedSession['code'])) ?>">Exporter CSV (Excel)</a>
            </div>
          </div>

          <p class="muted no-print" style="margin-top: 12px; font-size: 0.86rem;">
            <?= (int) $selectedSession['question_count'] ?> question(s) &bull;
            Barème brut : <?= e(formatScore((float) $selectedSession['total_points'])) ?> pts
            <?php if ($selectedSession['target_scale'] !== null): ?>
              (ramené sur /<?= e(formatScore((float) $selectedSession['target_scale'])) ?>)
            <?php endif; ?>
            &bull; Anti-triche : <?= e(penaltyLabel((string) $selectedSession['penalty_mode'])) ?>
            (tolérance <?= (int) $selectedSession['grace_ms'] ?> ms)
            &bull; Durée globale : <?= e(formatDurationLabel($selectedSession['global_time_limit_sec'] !== null ? (int) $selectedSession['global_time_limit_sec'] : null)) ?>
          </p>
        <?php else: ?>
          <h2 class="card-title">QR Code d'évaluation</h2>
          <div class="qr-box">
            <p class="muted">Aucune session créée pour le moment. Importez un fichier CSV ou JSON à gauche pour générer votre premier QR code.</p>
          </div>
        <?php endif; ?>
      </section>
    </div>

    <!-- Liste de toutes les sessions -->
    <section class="card no-print">
      <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
        <h2 class="card-title" style="margin:0;">Sessions d'évaluation (<?= count($sessions) ?>)</h2>
        <a class="btn btn-secondary btn-sm" href="/trainer/import.php<?= $selectedSession ? '?session=' . e(rawurlencode($selectedSession['code'])) : '' ?>">Actualiser</a>
      </div>

      <?php if (count($sessions) === 0): ?>
        <p class="muted">Aucune session enregistrée.</p>
      <?php else: ?>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Code</th>
                <th>Titre</th>
                <th>Questions / Barème</th>
                <th>Anti-triche</th>
                <th>Copies</th>
                <th>Statut</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($sessions as $s): ?>
                <?php $isSelected = $selectedSession !== null && $selectedSession['code'] === $s['code']; ?>
                <tr style="<?= $isSelected ? 'background:#f8fbff;' : '' ?>">
                  <td><strong><?= e($s['code']) ?></strong></td>
                  <td>
                    <?= e($s['title']) ?><br>
                    <span class="muted" style="font-size:0.8rem;">Créée le <?= e($s['created_at']) ?></span>
                  </td>
                  <td>
                    <?= (int) $s['question_count'] ?> Q / <?= e(formatScore((float) $s['total_points'])) ?> pts
                    <?php if ($s['target_scale'] !== null): ?>
                      <br><span class="muted" style="font-size:0.8rem;">Sur /<?= e(formatScore((float) $s['target_scale'])) ?></span>
                    <?php endif; ?>
                    <?php if ($s['global_time_limit_sec'] !== null): ?>
                      <br><span class="muted" style="font-size:0.8rem;">Chrono : <?= e(formatDurationLabel((int) $s['global_time_limit_sec'])) ?></span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?= e(penaltyLabel((string) $s['penalty_mode'])) ?><br>
                    <span class="muted" style="font-size:0.8rem;">Tolérance <?= (int) $s['grace_ms'] ?> ms</span>
                  </td>
                  <td>
                    <strong><?= (int) $s['submitted_count'] ?></strong> soumise(s)
                    <?php if ((int) $s['in_progress_count'] > 0): ?>
                      <br><span class="muted" style="font-size:0.8rem;"><?= (int) $s['in_progress_count'] ?> en cours</span>
                    <?php endif; ?>
                    <?php if ((int) $s['total_alerts'] > 0): ?>
                      <br><span class="badge badge-red"><?= (int) $s['total_alerts'] ?> alerte(s)</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if ((int) $s['is_active'] === 1): ?>
                      <span class="badge badge-green">Ouverte</span>
                    <?php else: ?>
                      <span class="badge badge-amber">Clôturée</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <div class="actions-inline">
                      <a class="btn btn-secondary btn-sm" href="/trainer/import.php?session=<?= e(rawurlencode($s['code'])) ?>">QR &amp; Copies</a>
                      <a class="btn btn-success btn-sm" href="/trainer/export.php?session=<?= e(rawurlencode($s['code'])) ?>">CSV</a>

                      <form method="post" action="/trainer/import.php" style="margin:0;">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="toggle_session">
                        <input type="hidden" name="session_code" value="<?= e($s['code']) ?>">
                        <button class="btn btn-secondary btn-sm" type="submit">
                          <?= (int) $s['is_active'] === 1 ? 'Clôturer' : 'Rouvrir' ?>
                        </button>
                      </form>

                      <form method="post" action="/trainer/import.php" style="margin:0;" onsubmit="return confirm('Purge RGPD : supprimer définitivement cette session et toutes les copies élèves associées ?');">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="purge_session">
                        <input type="hidden" name="session_code" value="<?= e($s['code']) ?>">
                        <button class="btn btn-danger btn-sm" type="submit">Purger</button>
                      </form>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

    <!-- Suivi en direct des copies pour la session sélectionnée -->
    <?php if ($selectedSession !== null): ?>
      <section class="card no-print">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
          <h2 class="card-title" style="margin:0;">
            Copies de la session <?= e($selectedSession['code']) ?> (<?= count($attempts) ?>)
          </h2>
          <a class="btn btn-success btn-sm" href="/trainer/export.php?session=<?= e(rawurlencode($selectedSession['code'])) ?>">Télécharger le bilan CSV complet</a>
        </div>

        <?php if (count($attempts) === 0): ?>
          <p class="muted">Aucun élève n'a encore démarré cette session.</p>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Élève</th>
                  <th>Statut</th>
                  <th>Note</th>
                  <th>Alertes focus</th>
                  <th>Horodatage</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($attempts as $a): ?>
                  <tr>
                    <td><strong><?= e($a['last_name'] . ' ' . $a['first_name']) ?></strong></td>
                    <td>
                      <?php if ($a['status'] === 'submitted'): ?>
                        <span class="badge badge-green">Soumise</span>
                      <?php else: ?>
                        <span class="badge badge-blue">En cours</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if ($a['status'] === 'submitted'): ?>
                        <strong><?= e(formatScore((float) $a['raw_score'])) ?> / <?= e(formatScore((float) $a['raw_max_score'])) ?></strong>
                        <?php if ($a['scaled_score'] !== null && $a['target_scale'] !== null): ?>
                          <span class="muted">(<?= e(formatScore((float) $a['scaled_score'])) ?> / <?= e(formatScore((float) $a['target_scale'])) ?>)</span>
                        <?php endif; ?>
                      <?php else: ?>
                        <span class="muted">—</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if ((int) $a['focus_loss_count'] > 0): ?>
                        <span class="badge badge-red"><?= (int) $a['focus_loss_count'] ?> alerte(s)</span>
                      <?php else: ?>
                        <span class="badge badge-gray">0</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <span class="muted" style="font-size:0.84rem;">
                        Début : <?= e($a['started_at']) ?>
                        <?php if ($a['submitted_at']): ?>
                          <br>Fin : <?= e($a['submitted_at']) ?>
                        <?php endif; ?>
                      </span>
                    </td>
                    <td>
                      <form method="post" action="/trainer/import.php" style="margin:0;" onsubmit="return confirm('Supprimer cette copie ? L\'élève pourra recommencer l\'évaluation.');">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="delete_attempt">
                        <input type="hidden" name="session_code" value="<?= e($selectedSession['code']) ?>">
                        <input type="hidden" name="attempt_id" value="<?= (int) $a['id'] ?>">
                        <button class="btn btn-danger btn-sm" type="submit">Supprimer</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>
  </main>

  <?php if ($selectedSession !== null): ?>
    <script src="/assets/qrcode.min.js"></script>
    <script>
      (function () {
        var examUrl = <?= json_encode($examUrl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        var sessionCode = <?= json_encode($selectedSession['code'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        var canvas = document.getElementById('qr-canvas');
        if (canvas && window.LocalQRCode) {
          try {
            window.LocalQRCode.renderToCanvas(canvas, examUrl, { size: 280, quietZone: 4 });
          } catch (err) {
            canvas.insertAdjacentHTML('afterend', '<p class="alert alert-danger">Erreur QR Code : ' + err.message + '</p>');
          }
        }

        var copyBtn = document.getElementById('btn-copy-url');
        if (copyBtn) {
          copyBtn.addEventListener('click', function () {
            if (navigator.clipboard && navigator.clipboard.writeText) {
              navigator.clipboard.writeText(examUrl).then(function () {
                copyBtn.textContent = 'Lien copié !';
                setTimeout(function () { copyBtn.textContent = 'Copier le lien'; }, 1800);
              });
            }
          });
        }

        var dlBtn = document.getElementById('btn-download-qr');
        if (dlBtn && canvas) {
          dlBtn.addEventListener('click', function () {
            var link = document.createElement('a');
            link.download = 'qrcode_' + sessionCode + '.png';
            link.href = canvas.toDataURL('image/png');
            link.click();
          });
        }
      })();
    </script>
  <?php endif; ?>
</body>
</html>
