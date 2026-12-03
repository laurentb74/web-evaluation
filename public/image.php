<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/normalize.php';

$sessionCode = sanitizeSessionCode((string) ($_GET['session'] ?? ''));
$rawFile = (string) ($_GET['file'] ?? '');

if ($sessionCode === '' || $rawFile === '') {
    http_response_code(400);
    exit('Paramètres manquants.');
}

$safeFile = basename(str_replace('\\', '/', $rawFile));
if ($safeFile === '' || $safeFile === '.' || $safeFile === '..' || $safeFile !== $rawFile) {
    http_response_code(400);
    exit('Nom de fichier invalide.');
}

$ext = strtolower(pathinfo($safeFile, PATHINFO_EXTENSION));
$mimeMap = [
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
    'gif' => 'image/gif',
    'webp' => 'image/webp',
];

if (!isset($mimeMap[$ext])) {
    http_response_code(403);
    exit('Type de fichier non autorisé.');
}

$fullPath = IMAGES_DIR . '/' . $sessionCode . '/' . $safeFile;
if (!is_file($fullPath) || !is_readable($fullPath)) {
    http_response_code(404);
    exit('Image introuvable.');
}

header('Content-Type: ' . $mimeMap[$ext]);
header('Content-Length: ' . (string) filesize($fullPath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=86400');
readfile($fullPath);
exit;
