<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/**
 * Authentification de l'espace formateur (/trainer/*) et protection CSRF.
 */

function getTrainerPassword(): string
{
    return envValue('TRAINER_PASSWORD', DEFAULT_TRAINER_PASSWORD);
}

function isDefaultTrainerPassword(): bool
{
    return hash_equals(DEFAULT_TRAINER_PASSWORD, getTrainerPassword());
}

function isTrainerAuthenticated(): bool
{
    startAppSession();
    return ($_SESSION['trainer_auth'] ?? false) === true;
}

/**
 * Exige une session formateur authentifiée, sinon redirige vers /trainer/login.php.
 */
function requireTrainerAuth(): void
{
    if (isTrainerAuthenticated()) {
        return;
    }
    $next = $_SERVER['REQUEST_URI'] ?? '/trainer/import.php';
    // Sécuriser la redirection interne uniquement vers /trainer/
    if (!str_starts_with($next, '/trainer/')) {
        $next = '/trainer/import.php';
    }
    header('Location: /trainer/login.php?next=' . rawurlencode($next));
    exit;
}

/**
 * Vérifie le mot de passe formateur avec comparaison constante et limite anti-brute-force.
 *
 * @return array{ok:bool,error:?string}
 */
function attemptTrainerLogin(string $password): array
{
    startAppSession();
    $now = time();
    $blockedUntil = (int) ($_SESSION['trainer_lock_until'] ?? 0);
    if ($blockedUntil > $now) {
        $wait = $blockedUntil - $now;
        return [
            'ok' => false,
            'error' => "Trop de tentatives échouées. Réessayez dans {$wait} seconde(s).",
        ];
    }

    if (hash_equals(getTrainerPassword(), $password)) {
        session_regenerate_id(true);
        $_SESSION['trainer_auth'] = true;
        $_SESSION['trainer_failures'] = 0;
        unset($_SESSION['trainer_lock_until']);
        return ['ok' => true, 'error' => null];
    }

    $failures = (int) ($_SESSION['trainer_failures'] ?? 0) + 1;
    $_SESSION['trainer_failures'] = $failures;
    if ($failures >= 5) {
        $_SESSION['trainer_lock_until'] = $now + 60;
        $_SESSION['trainer_failures'] = 0;
        return [
            'ok' => false,
            'error' => 'Mot de passe incorrect. Accès temporairement bloqué 60 secondes.',
        ];
    }

    return [
        'ok' => false,
        'error' => 'Mot de passe formateur incorrect.',
    ];
}

function logoutTrainer(): void
{
    startAppSession();
    unset($_SESSION['trainer_auth']);
    session_regenerate_id(true);
}

/**
 * Génère ou retourne le jeton CSRF de la session courante.
 */
function getCsrfToken(): string
{
    startAppSession();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Valide un jeton CSRF envoyé en POST.
 */
function verifyCsrfToken(?string $token): bool
{
    startAppSession();
    $expected = $_SESSION['csrf_token'] ?? '';
    if (!is_string($expected) || $expected === '' || !is_string($token) || $token === '') {
        return false;
    }
    return hash_equals($expected, $token);
}
