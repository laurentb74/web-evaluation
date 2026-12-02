<?php
declare(strict_types=1);

/**
 * Fonctions de normalisation Unicode et parseurs d'import CSV / JSON.
 */

/**
 * Normalisation stricte des réponses texte (utilisée à l'import ET à la correction) :
 * - Conversion en minuscules UTF-8
 * - Suppression des accents et signes diacritiques (Normalizer::FORM_D + \p{Mn})
 * - Suppression des espaces superflus (début/fin + réduction des suites \s+ à 1 espace)
 *
 * Exemple : " Le    mônde " -> "le monde"
 */
function normalizeTextAnswer(string $input): string
{
    // 1. Unifier tous les blancs Unicode (espaces, tabulations, insécables) en espace simple
    $normalized = preg_replace('/\s+/u', ' ', $input);
    if ($normalized === null) {
        $normalized = $input;
    }
    $normalized = trim($normalized);

    // 2. Passage en minuscules UTF-8
    $normalized = mb_strtolower($normalized, 'UTF-8');

    // 3. Décomposition canonique NFD et retrait des marques diacritiques combinées (\p{Mn})
    if (class_exists('Normalizer')) {
        $decomposed = Normalizer::normalize($normalized, Normalizer::FORM_D);
        if ($decomposed !== false) {
            $stripped = preg_replace('/\p{Mn}+/u', '', $decomposed);
            if ($stripped !== null) {
                $normalized = $stripped;
            }
        }
    } else {
        // Repli défensif si l'extension intl n'était pas chargée hors Docker
        $normalized = strtr($normalized, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a',
            'ç' => 'c',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'ì' => 'i', 'í' => 'i',
            'ñ' => 'n',
            'ô' => 'o', 'ö' => 'o', 'ò' => 'o', 'ó' => 'o', 'õ' => 'o',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u',
            'ý' => 'y', 'ÿ' => 'y',
        ]);
    }

    // 4. Nettoyage final idempotent des espaces
    $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;
    return trim($normalized);
}

/**
 * Normalise un nom ou prénom pour détecter les doubles soumissions (casse, accents, espaces).
 */
function normalizeIdentityPart(string $value): string
{
    return normalizeTextAnswer($value);
}

/**
 * Nettoie un code de session saisi par le formateur ou l'élève.
 */
function sanitizeSessionCode(string $code): string
{
    $upper = strtoupper(trim($code));
    return preg_replace('/[^A-Z0-9_-]/', '', $upper) ?? '';
}

/**
 * Génère un code de session unique, lisible et facile à saisir au clavier.
 */
function generateUniqueSessionCode(PDO $pdo): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $len = strlen($alphabet);
    $stmt = $pdo->prepare('SELECT 1 FROM sessions WHERE code = :code LIMIT 1');

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $suffix = '';
        for ($i = 0; $i < 6; $i++) {
            $suffix .= $alphabet[random_int(0, $len - 1)];
        }
        $code = 'EVAL-' . $suffix;
        $stmt->execute([':code' => $code]);
        if ($stmt->fetchColumn() === false) {
            return $code;
        }
    }

    return 'EVAL-' . strtoupper(bin2hex(random_bytes(4)));
}

/**
 * S'assure que le contenu importé est en UTF-8 valide sans BOM.
 */
function normalizeImportedEncoding(string $rawContent): string
{
    // Retirer un éventuel BOM UTF-8
    if (str_starts_with($rawContent, "\xEF\xBB\xBF")) {
        $rawContent = substr($rawContent, 3);
    }

    if (!mb_check_encoding($rawContent, 'UTF-8')) {
        // Repli courant pour les exports Excel Windows-1252 / ISO-8859-1
        $converted = @mb_convert_encoding($rawContent, 'UTF-8', 'Windows-1252');
        if (is_string($converted)) {
            $rawContent = $converted;
        }
    }

    return $rawContent;
}

/**
 * Parse un nombre de points (accepte "." ou "," en séparateur décimal).
 */
function parseQuestionPoints(string|int|float|null $rawPoints, string $contextLabel): float
{
    if ($rawPoints === null || trim((string) $rawPoints) === '') {
        return 1.0;
    }
    $clean = str_replace(',', '.', trim((string) $rawPoints));
    if (!is_numeric($clean)) {
        throw new InvalidArgumentException("{$contextLabel} : barème « {$rawPoints} » invalide.");
    }
    $points = (float) $clean;
    if ($points <= 0 || $points > 1000) {
        throw new InvalidArgumentException("{$contextLabel} : les points doivent être compris entre 0,01 et 1000.");
    }
    return round($points, 2);
}

/**
 * Valide et normalise une question individuelle issue d'un CSV ou d'un JSON.
 *
 * @return array{position:int,type:string,prompt:string,options:array<int,string>,correct:mixed,points:float}
 */
function buildValidatedQuestion(
    int $position,
    string $rawType,
    string $rawPrompt,
    array|string|null $rawOptions,
    mixed $rawCorrect,
    string|int|float|null $rawPoints,
    string $contextLabel
): array {
    $type = strtolower(trim($rawType));
    if (!in_array($type, ['single', 'multiple', 'text'], true)) {
        throw new InvalidArgumentException("{$contextLabel} : type « {$rawType} » non supporté (attendu : single, multiple ou text).");
    }

    $prompt = trim($rawPrompt);
    if ($prompt === '') {
        throw new InvalidArgumentException("{$contextLabel} : l'intitulé de la question est vide.");
    }

    $points = parseQuestionPoints($rawPoints, $contextLabel);

    if ($type === 'text') {
        $acceptedRaw = [];
        if (is_array($rawCorrect)) {
            foreach ($rawCorrect as $item) {
                $val = trim((string) $item);
                if ($val !== '') {
                    $acceptedRaw[] = $val;
                }
            }
        } else {
            foreach (explode('|', (string) $rawCorrect) as $item) {
                $val = trim($item);
                if ($val !== '') {
                    $acceptedRaw[] = $val;
                }
            }
        }

        if (count($acceptedRaw) === 0) {
            throw new InvalidArgumentException("{$contextLabel} : au moins une réponse texte attendue est requise.");
        }

        $normalizedList = [];
        foreach ($acceptedRaw as $variant) {
            $norm = normalizeTextAnswer($variant);
            if ($norm !== '' && !in_array($norm, $normalizedList, true)) {
                $normalizedList[] = $norm;
            }
        }

        if (count($normalizedList) === 0) {
            throw new InvalidArgumentException("{$contextLabel} : les réponses attendues ne peuvent pas être uniquement des espaces.");
        }

        return [
            'position' => $position,
            'type' => 'text',
            'prompt' => $prompt,
            'options' => [],
            'correct' => [
                'raw' => array_values(array_unique($acceptedRaw)),
                'normalized' => $normalizedList,
            ],
            'points' => $points,
        ];
    }

    // Cas QCM single ou multiple
    $options = [];
    if (is_array($rawOptions)) {
        foreach ($rawOptions as $opt) {
            $trimmed = trim((string) $opt);
            if ($trimmed !== '') {
                $options[] = $trimmed;
            }
        }
    } else {
        foreach (explode('|', (string) $rawOptions) as $opt) {
            $trimmed = trim($opt);
            if ($trimmed !== '') {
                $options[] = $trimmed;
            }
        }
    }

    $optCount = count($options);
    if ($optCount < 2) {
        throw new InvalidArgumentException("{$contextLabel} : une question « {$type} » doit comporter au moins 2 propositions séparées par « | ».");
    }

    $indices = [];
    if (is_array($rawCorrect)) {
        foreach ($rawCorrect as $idxVal) {
            $strVal = trim((string) $idxVal);
            if ($strVal === '' || !ctype_digit($strVal)) {
                throw new InvalidArgumentException("{$contextLabel} : index de réponse « {$strVal} » invalide (entier >= 1 attendu).");
            }
            $indices[] = (int) $strVal;
        }
    } else {
        $parts = preg_split('/[|,]/', trim((string) $rawCorrect)) ?: [];
        foreach ($parts as $part) {
            $strVal = trim($part);
            if ($strVal === '') {
                continue;
            }
            if (!ctype_digit($strVal)) {
                throw new InvalidArgumentException("{$contextLabel} : index de réponse « {$strVal} » invalide (entier >= 1 attendu).");
            }
            $indices[] = (int) $strVal;
        }
    }

    $indices = array_values(array_unique($indices));
    sort($indices, SORT_NUMERIC);

    if (count($indices) === 0) {
        throw new InvalidArgumentException("{$contextLabel} : aucune bonne réponse indiquée.");
    }

    foreach ($indices as $idx) {
        if ($idx < 1 || $idx > $optCount) {
            throw new InvalidArgumentException("{$contextLabel} : le numéro de réponse {$idx} est hors limites (1 à {$optCount}).");
        }
    }

    if ($type === 'single' && count($indices) !== 1) {
        throw new InvalidArgumentException("{$contextLabel} : une question « single » doit avoir exactement 1 numéro de réponse attendue.");
    }

    return [
        'position' => $position,
        'type' => $type,
        'prompt' => $prompt,
        'options' => $options,
        'correct' => $indices,
        'points' => $points,
    ];
}

/**
 * Parse un fichier CSV (; UTF-8) : type;question;options;correct;points
 *
 * @return array<int, array{position:int,type:string,prompt:string,options:array<int,string>,correct:mixed,points:float}>
 */
function parseCsvQuestions(string $rawContent): array
{
    $content = normalizeImportedEncoding($rawContent);
    $stream = fopen('php://temp', 'r+');
    if ($stream === false) {
        throw new RuntimeException('Impossible d\'ouvrir le flux temporaire CSV.');
    }

    fwrite($stream, $content);
    rewind($stream);

    $questions = [];
    $lineNo = 0;
    $headerChecked = false;
    $colMap = ['type' => 0, 'question' => 1, 'options' => 2, 'correct' => 3, 'points' => 4];

    while (($row = fgetcsv($stream, 0, ';', '"', '')) !== false) {
        $lineNo++;
        // Ignorer les lignes totalement vides
        if ($row === [null] || (count($row) === 1 && trim((string) $row[0]) === '')) {
            continue;
        }

        // Détection et mappage de la ligne d'en-tête
        if (!$headerChecked) {
            $headerChecked = true;
            $firstCol = strtolower(trim((string) ($row[0] ?? '')));
            if (in_array($firstCol, ['type', 'question_type', 'categorie'], true)) {
                if (count($row) < 4) {
                    fclose($stream);
                    throw new InvalidArgumentException('Le fichier CSV doit utiliser le point-virgule (;) comme séparateur (colonnes : type;question;options;correct;points).');
                }
                $normalizedHeaders = array_map(static fn($h) => strtolower(trim((string) $h)), $row);
                $idxType = array_search('type', $normalizedHeaders, true);
                $idxQuestion = array_search('question', $normalizedHeaders, true);
                if ($idxQuestion === false) {
                    $idxQuestion = array_search('prompt', $normalizedHeaders, true);
                }
                if ($idxQuestion === false) {
                    $idxQuestion = array_search('intitule', $normalizedHeaders, true);
                }
                $idxOptions = array_search('options', $normalizedHeaders, true);
                $idxCorrect = array_search('correct', $normalizedHeaders, true);
                if ($idxCorrect === false) {
                    $idxCorrect = array_search('reponse', $normalizedHeaders, true);
                }
                $idxPoints = array_search('points', $normalizedHeaders, true);
                if ($idxPoints === false) {
                    $idxPoints = array_search('bareme', $normalizedHeaders, true);
                }

                if ($idxType !== false && $idxQuestion !== false && $idxOptions !== false && $idxCorrect !== false) {
                    $colMap = [
                        'type' => $idxType,
                        'question' => $idxQuestion,
                        'options' => $idxOptions,
                        'correct' => $idxCorrect,
                        'points' => $idxPoints !== false ? $idxPoints : 4,
                    ];
                }
                continue;
            }
        }

        if (count($row) < 4) {
            fclose($stream);
            throw new InvalidArgumentException("Ligne {$lineNo} : au moins 4 colonnes séparées par « ; » sont attendues (type;question;options;correct;points).");
        }

        $position = count($questions) + 1;
        $questions[] = buildValidatedQuestion(
            $position,
            (string) ($row[$colMap['type']] ?? ''),
            (string) ($row[$colMap['question']] ?? ''),
            (string) ($row[$colMap['options']] ?? ''),
            (string) ($row[$colMap['correct']] ?? ''),
            $row[$colMap['points']] ?? null,
            "CSV ligne {$lineNo}"
        );
    }

    fclose($stream);

    if (count($questions) === 0) {
        throw new InvalidArgumentException('Aucune question valide trouvée dans le fichier CSV.');
    }

    return $questions;
}

/**
 * Parse un fichier JSON contenant un tableau de questions ou {"questions": [...]}.
 *
 * @return array<int, array{position:int,type:string,prompt:string,options:array<int,string>,correct:mixed,points:float}>
 */
function parseJsonQuestions(string $rawContent): array
{
    $content = normalizeImportedEncoding($rawContent);
    $decoded = json_decode($content, true);
    if (!is_array($decoded)) {
        throw new InvalidArgumentException('Le fichier JSON est invalide : ' . json_last_error_msg());
    }

    $items = array_is_list($decoded) ? $decoded : ($decoded['questions'] ?? null);
    if (!is_array($items) || count($items) === 0) {
        throw new InvalidArgumentException('Le JSON doit contenir une liste non vide de questions ou une clé "questions".');
    }

    $questions = [];
    foreach ($items as $idx => $item) {
        if (!is_array($item)) {
            throw new InvalidArgumentException('Question JSON #' . ($idx + 1) . ' : objet attendu.');
        }
        $position = count($questions) + 1;
        $prompt = (string) ($item['question'] ?? ($item['prompt'] ?? ''));
        $questions[] = buildValidatedQuestion(
            $position,
            (string) ($item['type'] ?? ''),
            $prompt,
            $item['options'] ?? [],
            $item['correct'] ?? null,
            $item['points'] ?? null,
            'JSON question #' . ($idx + 1)
        );
    }

    return $questions;
}

/**
 * Point d'entrée unifié d'import CSV ou JSON selon l'extension du fichier envoyé.
 *
 * @return array<int, array{position:int,type:string,prompt:string,options:array<int,string>,correct:mixed,points:float}>
 */
function parseQuestionsFile(string $rawContent, string $filename): array
{
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if ($ext === 'json') {
        return parseJsonQuestions($rawContent);
    }
    if ($ext === 'csv' || $ext === 'txt') {
        return parseCsvQuestions($rawContent);
    }
    throw new InvalidArgumentException('Format de fichier non supporté. Utilisez un fichier .csv (séparateur ;) ou .json.');
}
