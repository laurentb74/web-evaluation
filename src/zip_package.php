<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/normalize.php';

const ALLOWED_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

/**
 * Construit un CSV UTF-8 (séparateur ;) à partir d'une liste de questions validées.
 *
 * @param array<int, array<string, mixed>> $questions
 */
function buildQuestionsCsv(array $questions): string
{
    $stream = fopen('php://temp', 'r+');
    if ($stream === false) {
        throw new RuntimeException('Impossible de créer le flux CSV.');
    }

    fputcsv($stream, ['type', 'question', 'options', 'correct', 'points', 'image', 'time_limit'], ';', '"', '');

    foreach ($questions as $q) {
        $type = (string) ($q['type'] ?? '');
        $prompt = (string) ($q['prompt'] ?? '');
        $options = $type === 'text' ? '' : implode('|', (array) ($q['options'] ?? []));

        if ($type === 'text') {
            $rawCorrect = $q['correct']['raw'] ?? [];
            $correctStr = implode('|', (array) $rawCorrect);
        } elseif ($type === 'single') {
            $indices = (array) ($q['correct'] ?? []);
            $correctStr = (string) ($indices[0] ?? '');
        } else {
            $correctStr = implode('|', (array) ($q['correct'] ?? []));
        }

        $ptsFloat = (float) ($q['points'] ?? 1.0);
        $ptsFormatted = rtrim(rtrim(number_format($ptsFloat, 2, ',', ''), '0'), ',');
        $image = (string) ($q['image'] ?? '');
        $timeLimit = ($q['time_limit_sec'] ?? null) !== null ? (string) $q['time_limit_sec'] : '';

        fputcsv($stream, [$type, $prompt, $options, $correctStr, $ptsFormatted, $image, $timeLimit], ';', '"', '');
    }

    rewind($stream);
    $csv = stream_get_contents($stream);
    fclose($stream);

    if ($csv === false) {
        throw new RuntimeException('Impossible de lire le flux CSV généré.');
    }

    return $csv;
}

/**
 * Extrait un pack ZIP All-in-One contenant un fichier CSV/JSON de questions et ses images.
 *
 * @return array{
 *   questions:array<int, array<string, mixed>>,
 *   global_time_limit_sec:?int,
 *   source_filename:string,
 *   raw_content:string,
 *   images:array<string, array{name:string,bytes:string}>
 * }
 */
function extractZipPackage(string $zipPath, int $maxEntries = 150, int $maxTotalBytes = 33554432): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('L\'extension PHP ZipArchive n\'est pas installée. Reconstruisez le conteneur Docker (docker compose up -d --build).');
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new InvalidArgumentException('Le fichier ZIP est invalide ou corrompu.');
    }

    try {
        if ($zip->numFiles === 0) {
            throw new InvalidArgumentException('L\'archive ZIP est vide.');
        }
        if ($zip->numFiles > $maxEntries) {
            throw new InvalidArgumentException("L'archive ZIP contient trop de fichiers (max {$maxEntries}).");
        }

        $totalBytes = 0;
        $questionCandidates = [];
        $images = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $entryName = str_replace('\\', '/', (string) $stat['name']);

            // Ignorer dossiers, métadonnées macOS et fichiers cachés
            if (str_ends_with($entryName, '/') || str_starts_with($entryName, '__MACOSX/') || str_contains($entryName, '/__MACOSX/')) {
                continue;
            }
            $base = basename($entryName);
            if ($base === '' || str_starts_with($base, '.')) {
                continue;
            }

            $size = (int) ($stat['size'] ?? 0);
            $totalBytes += max(0, $size);
            if ($totalBytes > $maxTotalBytes) {
                throw new InvalidArgumentException('L\'archive ZIP dépasse la taille maximale autorisée après décompression (32 Mo).');
            }

            $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
            if (in_array($ext, ['csv', 'json'], true)) {
                $content = $zip->getFromIndex($i);
                if ($content !== false) {
                    $questionCandidates[] = ['name' => $base, 'content' => $content];
                }
            } elseif (in_array($ext, ALLOWED_IMAGE_EXTENSIONS, true)) {
                $bytes = $zip->getFromIndex($i);
                if ($bytes === false || @getimagesizefromstring($bytes) === false) {
                    throw new InvalidArgumentException("Image « {$base} » dans le ZIP invalide ou corrompue.");
                }
                $images[strtolower($base)] = [
                    'name' => $base,
                    'bytes' => $bytes,
                ];
            }
        }
    } finally {
        $zip->close();
    }

    if (count($questionCandidates) === 0) {
        throw new InvalidArgumentException('Aucun fichier .csv ou .json trouvé dans l\'archive ZIP.');
    }
    if (count($questionCandidates) > 1) {
        throw new InvalidArgumentException('L\'archive ZIP contient plusieurs fichiers .csv/.json. Conservez-en un seul.');
    }

    $main = $questionCandidates[0];
    $package = parseQuestionsPackage($main['content'], $main['name']);

    return [
        'questions' => $package['questions'],
        'global_time_limit_sec' => $package['global_time_limit_sec'],
        'source_filename' => $main['name'],
        'raw_content' => $main['content'],
        'images' => $images,
    ];
}

/**
 * Crée un fichier ZIP temporaire contenant le CSV et les images associées.
 *
 * @param array<int, array{name:string,bytes:string}> $images
 */
function createAllInOneZipFile(string $csvContent, array $images, string $csvFilename = 'questions.csv'): string
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('L\'extension PHP ZipArchive n\'est pas installée. Reconstruisez le conteneur Docker (docker compose up -d --build).');
    }

    $tmpZip = tempnam(sys_get_temp_dir(), 'qcmzip_');
    if ($tmpZip === false) {
        throw new RuntimeException('Impossible de créer le fichier ZIP temporaire.');
    }

    $zip = new ZipArchive();
    if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($tmpZip);
        throw new RuntimeException('Impossible d\'ouvrir l\'archive ZIP en écriture.');
    }

    $zip->addFromString($csvFilename, $csvContent);
    foreach ($images as $img) {
        $zip->addFromString($img['name'], $img['bytes']);
    }
    $zip->close();

    return $tmpZip;
}

/**
 * Supprime le dossier d'images d'une session lors de la purge RGPD ou d'un échec.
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

/**
 * Enregistre une nouvelle session, ses questions, ses images et l'archive source.
 *
 * @param array<int, array<string, mixed>> $parsedQuestions
 * @param array<string, array{name:string,tmp?:string,bytes?:string}> $imagesMap
 */
function persistNewSession(
    PDO $pdo,
    string $title,
    string $rawCode,
    string $penaltyMode,
    ?float $targetScale,
    int $graceMs,
    int $shuffleQuestions,
    int $shuffleOptions,
    ?int $globalTimeLimitSec,
    string $sourceFilename,
    string $rawArchiveContent,
    array $parsedQuestions,
    array $imagesMap
): string {
    if ($title === '') {
        throw new InvalidArgumentException('Veuillez indiquer un titre pour la session d\'évaluation.');
    }
    if (!in_array($penaltyMode, ['question_zero', 'log_only', 'none'], true)) {
        $penaltyMode = 'question_zero';
    }

    $graceMs = max(0, min($graceMs, 30000));
    $code = $rawCode !== '' ? sanitizeSessionCode($rawCode) : generateUniqueSessionCode($pdo);
    if (strlen($code) < 3) {
        throw new InvalidArgumentException('Le code session doit contenir au moins 3 caractères alphanumériques.');
    }

    $dupCheck = $pdo->prepare('SELECT 1 FROM sessions WHERE code = :code LIMIT 1');
    $dupCheck->execute([':code' => $code]);
    if ($dupCheck->fetchColumn() !== false) {
        throw new InvalidArgumentException("Le code session « {$code} » existe déjà. Choisissez-en un autre ou laissez vide.");
    }

    // Vérifier que toutes les images référencées sont présentes
    foreach ($parsedQuestions as $idx => $q) {
        if ($q['image'] !== null) {
            $lookup = strtolower((string) $q['image']);
            if (!isset($imagesMap[$lookup])) {
                throw new InvalidArgumentException(
                    'Question #' . ($idx + 1) . ' : l\'image « ' . $q['image'] . ' » est référencée mais n\'a pas été fournie.'
                );
            }
            $parsedQuestions[$idx]['image'] = $imagesMap[$lookup]['name'];
        }
    }

    // Archivage du fichier source dans data/imports/
    $ext = strtolower(pathinfo($sourceFilename, PATHINFO_EXTENSION));
    $safeExt = preg_replace('/[^a-z0-9]/', '', $ext) ?: 'csv';
    $archiveName = $code . '_' . date('Ymd_His') . '.' . $safeExt;
    @file_put_contents(IMPORTS_DIR . '/' . $archiveName, $rawArchiveContent);

    // Stockage des images dans data/images/<CODE>/
    if (count($imagesMap) > 0) {
        $sessImgDir = IMAGES_DIR . '/' . $code;
        if (!is_dir($sessImgDir) && !mkdir($sessImgDir, 0775, true) && !is_dir($sessImgDir)) {
            throw new RuntimeException('Impossible de créer le répertoire des images de la session.');
        }
        foreach ($imagesMap as $imgInfo) {
            $dest = $sessImgDir . '/' . $imgInfo['name'];
            if (isset($imgInfo['bytes'])) {
                if (file_put_contents($dest, $imgInfo['bytes']) === false) {
                    deleteSessionImagesDir($code);
                    throw new RuntimeException('Impossible d\'enregistrer l\'image « ' . $imgInfo['name'] . ' ».');
                }
            } elseif (isset($imgInfo['tmp'])) {
                if (!move_uploaded_file($imgInfo['tmp'], $dest) && !copy($imgInfo['tmp'], $dest)) {
                    deleteSessionImagesDir($code);
                    throw new RuntimeException('Impossible d\'enregistrer l\'image « ' . $imgInfo['name'] . ' ».');
                }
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
            ':source_file' => $sourceFilename,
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

    return $code;
}
