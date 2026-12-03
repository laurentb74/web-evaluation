<?php
declare(strict_types=1);

/**
 * Bootstrap commun de l'application "site WEB d'éval".
 * Situé hors du répertoire public/ afin d'empêcher tout accès HTTP direct.
 */

define('APP_ROOT', dirname(__DIR__));
define('DATA_DIR', APP_ROOT . '/data');
define('IMPORTS_DIR', DATA_DIR . '/imports');
define('IMAGES_DIR', DATA_DIR . '/images');
define('DB_PATH', DATA_DIR . '/eval.sqlite');
define('DEFAULT_TRAINER_PASSWORD', 'ChangeMe-Formateur-2026!');

// Fuseau horaire configuré via Docker/.env (Europe/Paris par défaut)
$tz = getenv('TZ') ?: 'Europe/Paris';
if (@date_default_timezone_set($tz) === false) {
    date_default_timezone_set('Europe/Paris');
}

/**
 * Lit une variable d'environnement avec valeur par défaut.
 */
function envValue(string $key, string $default = ''): string
{
    $val = getenv($key);
    if ($val === false || $val === '') {
        return $_ENV[$key] ?? $default;
    }
    return (string) $val;
}

/**
 * Tolérance anti-rebond par défaut en millisecondes (1000 ms = 1 s).
 */
function defaultGraceMs(): int
{
    $raw = envValue('CHEAT_GRACE_MS', '1000');
    $ms = filter_var($raw, FILTER_VALIDATE_INT);
    if ($ms === false || $ms < 0) {
        return 1000;
    }
    return min($ms, 30000);
}

/**
 * Protection XSS systématique pour toute sortie HTML.
 */
function e(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Horodatage serveur lisible (YYYY-MM-DD HH:MM:SS).
 */
function nowIso(): string
{
    return (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
}

/**
 * Horodatage UNIX courant en millisecondes.
 */
function nowMs(): int
{
    return (int) round(microtime(true) * 1000);
}

/**
 * Détermine si la requête courante arrive en HTTPS (directement ou via reverse proxy).
 */
function isHttpsRequest(): bool
{
    $forwardedProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
    if ($forwardedProto !== '') {
        $first = strtolower(trim(explode(',', $forwardedProto)[0]));
        if ($first === 'https') {
            return true;
        }
    }
    $https = $_SERVER['HTTPS'] ?? '';
    if ($https !== '' && strtolower($https) !== 'off') {
        return true;
    }
    return ((string) ($_SERVER['SERVER_PORT'] ?? '')) === '443';
}

/**
 * Construit l'URL publique de base (compatible reverse proxy HTTPS / APP_PUBLIC_URL).
 */
function getBaseUrl(): string
{
    $forced = trim(envValue('APP_PUBLIC_URL', ''));
    if ($forced !== '') {
        return rtrim($forced, '/');
    }

    $proto = isHttpsRequest() ? 'https' : 'http';

    $rawHost = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? ($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost'));
    $firstHost = trim(explode(',', $rawHost)[0]);
    // Nettoyage strict contre l'injection d'en-tête Host
    $cleanHost = preg_replace('/[^a-zA-Z0-9.\-:\[\]]/', '', $firstHost) ?? 'localhost';
    if ($cleanHost === '') {
        $cleanHost = 'localhost';
    }

    return $proto . '://' . $cleanHost;
}

/**
 * Démarre la session PHP avec paramètres de sécurité adaptés au reverse proxy.
 */
function startAppSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $secure = isHttpsRequest();
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('EVAL_SESSID');
    session_start();
}

/**
 * Envoie une réponse JSON propre et termine le script.
 */
function jsonResponse(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Lit le corps JSON d'une requête POST (sendBeacon / fetch), avec repli sur $_POST.
 */
function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return is_array($_POST) ? $_POST : [];
}

/**
 * Formate proprement un nombre de points (supprime les décimales inutiles ex. 2.00 -> 2).
 */
function formatScore(float $val): string
{
    $formatted = number_format($val, 2, ',', '');
    $formatted = rtrim($formatted, '0');
    return rtrim($formatted, ',');
}
