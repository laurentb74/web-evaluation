<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/normalize.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = sanitizeSessionCode((string) ($_POST['session_code'] ?? ''));
    if ($code === '') {
        $error = 'Veuillez saisir le code de la session fourni par votre formateur.';
    } else {
        header('Location: /exam.php?session=' . rawurlencode($code));
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>site WEB d'éval — Accès évaluation</title>
  <link rel="stylesheet" href="/assets/style.css">
</head>
<body>
  <header class="app-header">
    <div class="brand">
      <span class="brand-badge" aria-hidden="true">É</span>
      <span>site WEB d'éval</span>
    </div>
    <a class="btn btn-secondary btn-sm" href="/trainer/import.php">Espace formateur</a>
  </header>

  <main class="container" style="margin-top: 24px;">
    <section class="card">
      <h1 class="card-title">Rejoindre une évaluation</h1>
      <p class="muted">
        Scannez le QR code projeté par votre formateur avec l'appareil photo de votre smartphone, ou saisissez directement le code de session ci-dessous.
      </p>

      <?php if ($error !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
      <?php endif; ?>

      <form method="post" action="/index.php" style="margin-top: 18px;">
        <div class="form-group">
          <label class="form-label" for="session_code">Code de session</label>
          <input
            class="input"
            type="text"
            id="session_code"
            name="session_code"
            placeholder="Ex : EVAL-A7K9M2"
            autocomplete="off"
            autocapitalize="characters"
            required
          >
        </div>
        <button class="btn btn-primary btn-block" type="submit">Accéder à l'évaluation</button>
      </form>
    </section>

    <p class="footer-note">
      Évaluation en ligne auto-corrigée &bull;
      <a href="/trainer/import.php">Accès formateur (import / QR code / bilan)</a>
    </p>
  </main>
</body>
</html>
