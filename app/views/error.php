<?php
/**
 * @var string $message
 * @var string $version
 */
if (!defined('FOLIORE_ROOT')) {
    http_response_code(404);
    exit;
}
use Foliore\Shell;

?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="robots" content="noindex, nofollow">
<title>Foliore</title>
<link rel="stylesheet" href="assets/css/app.css?v=<?= rawurlencode($version) ?>">
</head>
<body>
<main class="center-page">
  <section class="card narrow">
    <h1 class="wordmark">Foliore</h1>
    <p><?= Shell::e($message) ?></p>
  </section>
</main>
</body>
</html>
