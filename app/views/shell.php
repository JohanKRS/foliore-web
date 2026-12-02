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
use Foliore\Pwa;
use Foliore\Shell;

$v = rawurlencode($stamp);
?><!doctype html>
<html lang="<?= Shell::e($language) ?>" data-theme="<?= Shell::e($theme) ?>" data-dark="<?= Shell::e($darkBackground) ?>" data-assets="<?= Shell::e($stamp) ?>" data-page="<?= Shell::e($page) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<?php if ($android) : ?>
<meta name="theme-color" content="<?= Pwa::STATUS_BAR ?>" media="(display-mode: standalone)">
<?php endif ?>
<?php if ($theme === 'light' || $theme === 'dark') : ?>
<meta name="theme-color" content="<?= $theme === 'light' ? Pwa::LIGHT : ($darkBackground === 'darker' ? Pwa::DARKER : Pwa::DARK) ?>">
<?php else : ?>
<meta name="theme-color" content="<?= Pwa::LIGHT ?>" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="<?= $darkBackground === 'darker' ? Pwa::DARKER : Pwa::DARK ?>" media="(prefers-color-scheme: dark)">
<?php endif ?>
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Foliore">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>Foliore</title>
<link rel="icon" href="assets/img/icon-32.png?v=<?= $v ?>" sizes="32x32" type="image/png">
<link rel="icon" href="assets/img/icon-192.png?v=<?= $v ?>" sizes="192x192" type="image/png">
<link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png?v=<?= $v ?>">
<link rel="manifest" href="index.php?pwa=manifest" crossorigin="use-credentials">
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
