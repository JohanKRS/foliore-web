<?php
/**
 * @var string $language
 * @var string $theme
 * @var string $darkBackground "standard" or "darker"
 * @var string $stamp changes with every update of the assets
 * @var string $importMap JSON
 * @var string $nonce
 * @var string $page "app", or "reader" for index.php?read=<book>
 */
if (!defined('FOLIORE_ROOT')) {
    http_response_code(404);
    exit;
}
use Foliore\Shell;

$v = rawurlencode($stamp);
?><!doctype html>
<html lang="<?= Shell::e($language) ?>" data-theme="<?= Shell::e($theme) ?>" data-dark="<?= Shell::e($darkBackground) ?>" data-assets="<?= Shell::e($stamp) ?>" data-page="<?= Shell::e($page) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#F8F3EA" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="<?= $darkBackground === 'darker' ? '#0B0C0B' : '#111411' ?>" media="(prefers-color-scheme: dark)">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>Foliore</title>
<link rel="icon" href="assets/img/icon-32.png?v=<?= $v ?>" sizes="32x32" type="image/png">
<link rel="icon" href="assets/img/icon-192.png?v=<?= $v ?>" sizes="192x192" type="image/png">
<link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png?v=<?= $v ?>">
<link rel="stylesheet" href="assets/css/app.css?v=<?= $v ?>">
<script type="importmap" nonce="<?= Shell::e($nonce) ?>"><?= $importMap ?></script>
<script type="module" src="assets/js/main.js?v=<?= $v ?>"></script>
</head>
<body>
<div id="app" aria-live="polite">
  <div class="boot">
    <span class="wordmark">Foliore</span>
    <noscript><p>Foliore Web needs JavaScript. / O Foliore Web precisa de JavaScript.</p></noscript>
  </div>
</div>
</body>
</html>
