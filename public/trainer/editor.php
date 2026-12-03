<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/zip_package.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';

requireTrainerAuth();
$pdo = getDb();
$csrf = getCsrfToken();

/**
 * Valide le tableau de questions envoyé par l'éditeur JS via buildValidatedQuestion().
 *
 * @return array<int, array<string, mixed>>
 */
function parseEditorPayloadQuestions(string $rawJson): array
{
    $decoded = json_decode($rawJson, true);
    if (!is_array($decoded) || count($decoded) === 0) {
        throw new InvalidArgumentException('Ajoutez au moins une question valide avant d\'exporter ou créer la session.');
    }

    $validated = [];
    foreach ($decoded as $idx => $item) {
        if (!is_array($item)) {
            throw new InvalidArgumentException('Question #' . ($idx + 1) . ' : format invalide.');
        }
        $validated[] = buildValidatedQuestion(
            $idx + 1,
            (string) ($item['type'] ?? 'single'),
            (string) ($item['question'] ?? ''),
            $item['options'] ?? [],
            $item['correct'] ?? null,
            $item['points'] ?? 1,
            'Question #' . ($idx + 1),
            $item['image'] ?? null,
            $item['time_limit'] ?? null
        );
    }

    return $validated;
}

/**
 * Collecte les images envoyées depuis l'éditeur (fichiers uploadés ou data URLs base64 issues d'un ZIP rechargé).
 *
 * @return array<string, array{name:string,bytes:string}>
 */
function collectEditorImages(): array
{
    $imagesMap = [];

    // 1. Images ré-encodées (issues d'un ZIP rechargé dans l'éditeur)
    $rawInline = (string) ($_POST['inline_images_json'] ?? '');
    if ($rawInline !== '') {
        $inline = json_decode($rawInline, true);
        if (is_array($inline)) {
            foreach ($inline as $name => $dataUrl) {
                if (!is_string($name) || !is_string($dataUrl)) {
                    continue;
                }
                $cleanName = basename(str_replace('\\', '/', $name));
                $ext = strtolower(pathinfo($cleanName, PATHINFO_EXTENSION));
                if (!in_array($ext, ALLOWED_IMAGE_EXTENSIONS, true)) {
                    continue;
                }
                if (preg_match('#^data:image/[a-zA-Z0-9+.-]+;base64,(.+)$#s', $dataUrl, $m)) {
                    $bytes = base64_decode($m[1], true);
                    if ($bytes !== false && @getimagesizefromstring($bytes) !== false) {
                        $imagesMap[strtolower($cleanName)] = [
                            'name' => $cleanName,
                            'bytes' => $bytes,
                        ];
                    }
                }
            }
        }
    }

    // 2. Fichiers images fraîchement sélectionnés dans l'éditeur
    if (isset($_FILES['images']) && is_array($_FILES['images']) && isset($_FILES['images']['name']) && is_array($_FILES['images']['name'])) {
        $count = count($_FILES['images']['name']);
        for ($i = 0; $i < $count; $i++) {
            $err = (int) ($_FILES['images']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $rawName = basename(str_replace('\\', '/', (string) ($_FILES['images']['name'][$i] ?? '')));
            if ($err !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException("Erreur lors de l'envoi de l'image « {$rawName} ».");
            }
            $ext = strtolower(pathinfo($rawName, PATHINFO_EXTENSION));
            if (!in_array($ext, ALLOWED_IMAGE_EXTENSIONS, true)) {
                throw new InvalidArgumentException("Image « {$rawName} » : format non supporté (jpg, jpeg, png, gif, webp).");
            }
            $tmpPath = (string) ($_FILES['images']['tmp_name'][$i] ?? '');
            $bytes = $tmpPath !== '' ? @file_get_contents($tmpPath) : false;
            if ($bytes === false || @getimagesizefromstring($bytes) === false) {
                throw new InvalidArgumentException("Le fichier « {$rawName} » n'est pas une image valide.");
            }
            $imagesMap[strtolower($rawName)] = [
                'name' => $rawName,
                'bytes' => $bytes,
            ];
        }
    }

    return $imagesMap;
}

function slugifyFilename(string $title, string $fallback = 'questionnaire'): string
{
    $norm = normalizeTextAnswer($title);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $norm) ?? '';
    $slug = trim($slug, '-');
    return $slug !== '' ? substr($slug, 0, 48) : $fallback;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    try {
        if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
            throw new InvalidArgumentException('Jeton de sécurité CSRF invalide. Rechargez la page.');
        }

        if ($action === 'parse_existing') {
            if (!isset($_FILES['source_file']) || !is_array($_FILES['source_file']) || $_FILES['source_file']['error'] !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('Veuillez sélectionner un fichier .csv, .json ou .zip valide.');
            }
            $origName = basename((string) $_FILES['source_file']['name']);
            $tmpPath = (string) $_FILES['source_file']['tmp_name'];
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

            $imagesOut = [];
            if ($ext === 'zip') {
                $pkg = extractZipPackage($tmpPath);
                $questions = $pkg['questions'];
                $globalSec = $pkg['global_time_limit_sec'];
                foreach ($pkg['images'] as $img) {
                    $imgExt = strtolower(pathinfo($img['name'], PATHINFO_EXTENSION));
                    $mime = $imgExt === 'jpg' ? 'jpeg' : $imgExt;
                    $imagesOut[$img['name']] = 'data:image/' . $mime . ';base64,' . base64_encode($img['bytes']);
                }
            } else {
                $rawContent = file_get_contents($tmpPath);
                if ($rawContent === false || trim($rawContent) === '') {
                    throw new InvalidArgumentException('Le fichier est vide ou illisible.');
                }
                $pkg = parseQuestionsPackage($rawContent, $origName);
                $questions = $pkg['questions'];
                $globalSec = $pkg['global_time_limit_sec'];
            }

            $editorQuestions = [];
            foreach ($questions as $q) {
                $type = $q['type'];
                if ($type === 'text') {
                    $correctVal = $q['correct']['raw'] ?? [];
                } else {
                    $correctVal = $q['correct'] ?? [];
                }
                $editorQuestions[] = [
                    'type' => $type,
                    'question' => $q['prompt'],
                    'options' => $q['options'],
                    'correct' => $correctVal,
                    'points' => $q['points'],
                    'image' => $q['image'] ?? '',
                    'time_limit' => $q['time_limit_sec'] ?? '',
                ];
            }

            jsonResponse([
                'ok' => true,
                'questions' => $editorQuestions,
                'global_time_limit_sec' => $globalSec,
                'images' => $imagesOut,
            ]);
        }

        if ($action === 'export_csv') {
            $questions = parseEditorPayloadQuestions((string) ($_POST['questions_json'] ?? ''));
            $csv = buildQuestionsCsv($questions);
            $slug = slugifyFilename((string) ($_POST['quiz_title'] ?? ''));

            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="questions_' . $slug . '.csv"');
            header('Cache-Control: no-store');
            echo $csv;
            exit;
        }

        if ($action === 'export_zip') {
            $questions = parseEditorPayloadQuestions((string) ($_POST['questions_json'] ?? ''));
            $imagesMap = collectEditorImages();

            $referencedImages = [];
            foreach ($questions as $idx => $q) {
                if ($q['image'] !== null) {
                    $lookup = strtolower((string) $q['image']);
                    if (!isset($imagesMap[$lookup])) {
                        throw new InvalidArgumentException(
                            'Question #' . ($idx + 1) . ' : l\'image « ' . $q['image'] . ' » est indiquée mais aucun fichier image correspondant n\'a été chargé.'
                        );
                    }
                    $questions[$idx]['image'] = $imagesMap[$lookup]['name'];
                    $referencedImages[$lookup] = $imagesMap[$lookup];
                }
            }

            $csv = buildQuestionsCsv($questions);
            $tmpZip = createAllInOneZipFile($csv, array_values($referencedImages), 'questions.csv');
            $slug = slugifyFilename((string) ($_POST['quiz_title'] ?? ''));

            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="kit_' . $slug . '.zip"');
            header('Content-Length: ' . (string) filesize($tmpZip));
            header('Cache-Control: no-store');
            readfile($tmpZip);
            @unlink($tmpZip);
            exit;
        }

        if ($action === 'create_session') {
            $questions = parseEditorPayloadQuestions((string) ($_POST['questions_json'] ?? ''));
            $imagesMap = collectEditorImages();
            $csv = buildQuestionsCsv($questions);

            $title = trim((string) ($_POST['title'] ?? ''));
            $rawCode = trim((string) ($_POST['code'] ?? ''));
            $penaltyMode = (string) ($_POST['penalty_mode'] ?? 'question_zero');
            $rawScale = str_replace(',', '.', trim((string) ($_POST['target_scale'] ?? '')));
            $rawGraceMs = trim((string) ($_POST['grace_ms'] ?? (string) defaultGraceMs()));
            $rawGlobalMin = str_replace(',', '.', trim((string) ($_POST['global_time_limit_min'] ?? '')));
            $shuffleQuestions = isset($_POST['shuffle_questions']) && $_POST['shuffle_questions'] === '1' ? 1 : 0;
            $shuffleOptions = isset($_POST['shuffle_options']) && $_POST['shuffle_options'] === '1' ? 1 : 0;

            $targetScale = null;
            if ($rawScale !== '') {
                if (!is_numeric($rawScale) || (float) $rawScale <= 0 || (float) $rawScale > 1000) {
                    throw new InvalidArgumentException('Le barème cible doit être un nombre positif (ex : 20).');
                }
                $targetScale = round((float) $rawScale, 2);
            }

            $graceMs = ctype_digit($rawGraceMs) ? (int) $rawGraceMs : defaultGraceMs();

            $globalTimeLimitSec = null;
            if ($rawGlobalMin !== '' && $rawGlobalMin !== '0') {
                if (!is_numeric($rawGlobalMin) || (float) $rawGlobalMin <= 0 || (float) $rawGlobalMin > 1440) {
                    throw new InvalidArgumentException('La durée globale doit être un nombre de minutes positif (max 1440 min).');
                }
                $globalTimeLimitSec = (int) round((float) $rawGlobalMin * 60);
            }

            $code = persistNewSession(
                $pdo,
                $title,
                $rawCode,
                $penaltyMode,
                $targetScale,
                $graceMs,
                $shuffleQuestions,
                $shuffleOptions,
                $globalTimeLimitSec,
                'editeur_qcm.csv',
                $csv,
                $questions,
                $imagesMap
            );

            jsonResponse([
                'ok' => true,
                'redirect' => '/trainer/import.php?session=' . rawurlencode($code) . '&msg=created',
            ]);
        }

        throw new InvalidArgumentException('Action non reconnue.');
    } catch (Throwable $e) {
        if (in_array($action, ['parse_existing', 'create_session', 'export_csv', 'export_zip'], true)) {
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 400);
        }
        http_response_code(400);
        exit(e($e->getMessage()));
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Éditeur de QCM — site WEB d'éval</title>
  <link rel="stylesheet" href="/assets/style.css">
</head>
<body>
  <header class="app-header">
    <div class="brand">
      <span class="brand-badge" aria-hidden="true">É</span>
      <span>site WEB d'éval — Éditeur de QCM</span>
    </div>
    <div class="actions-inline">
      <a class="btn btn-secondary btn-sm" href="/trainer/import.php">Sessions &amp; import</a>
      <a class="btn btn-secondary btn-sm" href="/index.php">Vue élève</a>
      <form method="post" action="/trainer/logout.php" style="margin:0;">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <button class="btn btn-secondary btn-sm" type="submit">Déconnexion</button>
      </form>
    </div>
  </header>

  <main class="container container-wide" style="margin-top: 18px; padding-bottom: 48px;">
    <div id="editor-alert" class="alert alert-danger" role="alert" style="display:none;"></div>
    <div id="editor-info" class="alert alert-success" role="status" style="display:none;"></div>

    <!-- Barre d'outils et métadonnées -->
    <section class="card" style="margin-bottom: 18px;">
      <div class="editor-toolbar">
        <div>
          <h1 class="card-title" style="margin-bottom: 4px;">Construire un questionnaire</h1>
          <p class="muted" style="margin:0;">Ajoutez vos questions une à une, joignez des images si besoin, puis téléchargez le CSV, le pack ZIP All-in-One ou créez directement la session.</p>
        </div>
        <div class="actions-inline">
          <label class="btn btn-secondary btn-sm" style="cursor:pointer;">
            Charger un fichier (.csv, .json, .zip)
            <input type="file" id="load-existing-file" accept=".csv,.json,.txt,.zip" hidden>
          </label>
          <button type="button" class="btn btn-secondary btn-sm" id="btn-reset-editor">Nouveau QCM</button>
        </div>
      </div>

      <div class="form-grid" style="margin-top: 16px;">
        <div class="form-group" style="margin-bottom: 0;">
          <label class="form-label" for="quiz-title">Titre du questionnaire (pour le nom de fichier / la session)</label>
          <input class="input" type="text" id="quiz-title" placeholder="Ex : Évaluation Tableur &amp; Culture numérique">
        </div>
        <div class="editor-stats" id="editor-stats">
          <span class="badge badge-blue" id="stat-count">0 question</span>
          <span class="badge badge-green" id="stat-points">0 pt</span>
          <span class="badge badge-gray" id="stat-time">Temps : sans limite</span>
        </div>
      </div>
    </section>

    <!-- Liste des questions -->
    <div id="questions-list" class="editor-questions-list"></div>

    <div style="margin: 16px 0 24px;">
      <button type="button" class="btn btn-secondary btn-block" id="btn-add-question">+ Ajouter une question</button>
    </div>

    <!-- Export et création directe de session -->
    <div class="grid-2">
      <section class="card">
        <h2 class="card-title">Télécharger &amp; archiver</h2>
        <p class="muted">Le <strong>CSV</strong> (<code>;</code> UTF-8) contient toutes les colonnes (<code>type;question;options;correct;points;image;time_limit</code>). Le <strong>ZIP All-in-One</strong> regroupe le CSV et toutes vos images associées dans un seul fichier prêt à être réimporté.</p>
        <div class="actions-inline" style="margin-top: 14px;">
          <button type="button" class="btn btn-secondary" id="btn-download-csv">Télécharger le CSV</button>
          <button type="button" class="btn btn-primary" id="btn-download-zip">Télécharger le ZIP All-in-One</button>
        </div>
      </section>

      <section class="card">
        <h2 class="card-title">Créer la session directement</h2>
        <p class="muted">Publiez immédiatement ce QCM sans passer par l'écran d'import.</p>
        <div class="form-grid" style="margin-top: 10px;">
          <div class="form-group">
            <label class="form-label" for="sess-code">Code session (optionnel)</label>
            <input class="input" type="text" id="sess-code" placeholder="Auto (ex : EVAL-A7K9M2)">
          </div>
          <div class="form-group">
            <label class="form-label" for="sess-scale">Barème cible (optionnel)</label>
            <input class="input" type="text" id="sess-scale" placeholder="Ex : 20">
          </div>
        </div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" for="sess-penalty">Mode anti-triche</label>
            <select class="select" id="sess-penalty">
              <option value="question_zero" selected>question_zero (0 pt sur question quittée)</option>
              <option value="log_only">log_only (tracer sans pénalité)</option>
              <option value="none">none (désactivé)</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label" for="sess-global-min">Durée globale (minutes, optionnel)</label>
            <input class="input" type="text" id="sess-global-min" placeholder="Vide = sans limite">
          </div>
        </div>
        <div class="form-group">
          <label class="checkbox-row">
            <input type="checkbox" id="sess-shuffle-q">
            <span>Mélanger l'ordre des questions</span>
          </label>
          <label class="checkbox-row">
            <input type="checkbox" id="sess-shuffle-o">
            <span>Mélanger l'ordre des choix QCM</span>
          </label>
        </div>
        <button type="button" class="btn btn-primary btn-block" id="btn-create-session">Créer la session et générer le QR code</button>
      </section>
    </div>
  </main>

  <script>
    window.EDITOR_CSRF = <?= json_encode($csrf, JSON_UNESCAPED_UNICODE) ?>;
    window.EDITOR_DEFAULT_GRACE_MS = <?= (int) defaultGraceMs() ?>;
  </script>
  <script src="/assets/editor.js"></script>
</body>
</html>
