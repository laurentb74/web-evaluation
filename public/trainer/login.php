<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';

startAppSession();

if (isTrainerAuthenticated()) {
    header('Location: /trainer/import.php');
    exit;
}

$next = (string) ($_GET['next'] ?? ($_POST['next'] ?? '/trainer/import.php'));
if (!str_starts_with($next, '/trainer/')) {
    $next = '/trainer/import.php';
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Jeton de sécurité expiré. Veuillez réessayer.';
    } else {
        $password = (string) ($_POST['password'] ?? '');
        $res = attemptTrainerLogin($password);
        if ($res['ok']) {
            header('Location: ' . $next);
            exit;
        }
        $error = (string) $res['error'];
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Connexion formateur — site WEB d'éval</title>
  <link rel="stylesheet" href="/assets/style.css">
</head>
<body>
  <header class="app-header">
    <div class="brand">
      <span class="brand-badge" aria-hidden="true">É</span>
      <span>site WEB d'éval — Espace formateur</span>
    </div>
    <a class="btn btn-secondary btn-sm" href="/index.php">Accueil élève</a>
  </header>

  <main class="container" style="margin-top: 28px;">
    <section class="card">
      <h1 class="card-title">Connexion formateur</h1>
      <p class="muted">
        Cet espace permet d'importer des sujets, de projeter le QR code d'évaluation et d'exporter les résultats.
      </p>

      <?php if (isDefaultTrainerPassword()): ?>
        <div class="alert alert-warning">
          <strong>Sécurité :</strong> le mot de passe par défaut est encore actif (<code>TRAINER_PASSWORD</code> dans <code>.env</code>). Pensez à le modifier avant mise en production.
        </div>
      <?php endif; ?>

      <?php if ($error !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
      <?php endif; ?>

      <form method="post" action="/trainer/login.php">
        <input type="hidden" name="csrf_token" value="<?= e(getCsrfToken()) ?>">
        <input type="hidden" name="next" value="<?= e($next) ?>">
        <div class="form-group">
          <label class="form-label" for="password">Mot de passe formateur</label>
          <input class="input" type="password" id="password" name="password" required autofocus autocomplete="current-password">
        </div>
        <button class="btn btn-primary btn-block" type="submit">Se connecter</button>
      </form>
    </section>
  </main>
</body>
</html>
