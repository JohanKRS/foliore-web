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
use Foliore\Version;

$v = rawurlencode($stamp);
?><!doctype html>
<html lang="<?= Shell::e($language) ?>" data-theme="<?= Shell::e($theme) ?>" data-dark="<?= Shell::e($darkBackground) ?>" data-assets="<?= Shell::e($stamp) ?>" data-version="<?= Shell::e(Version::VERSION) ?>" data-page="<?= Shell::e($page) ?>">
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
<link rel="preload" as="font" type="font/woff2" href="assets/fonts/cormorant-garamond-latin.woff2" crossorigin>
<?php /* Before any module is fetched or preloaded: a browser resolves the modules a preloaded one imports as it
   parses it, and an import map that comes after leaves those without the stamp (served from an old copy after an
   update). */ ?>
<script type="importmap" nonce="<?= Shell::e($nonce) ?>"><?= $importMap ?></script>
<link rel="modulepreload" href="assets/js/main.js?v=<?= $v ?>">
<link rel="modulepreload" href="assets/js/api.js?v=<?= $v ?>">
<link rel="modulepreload" href="assets/js/lib.js?v=<?= $v ?>">
<link rel="modulepreload" href="assets/js/i18n.js?v=<?= $v ?>">
<link rel="modulepreload" href="assets/vendor/preact/preact.module.js?v=<?= $v ?>">
<link rel="modulepreload" href="assets/vendor/preact/hooks.module.js?v=<?= $v ?>">
<link rel="modulepreload" href="assets/vendor/htm/htm.module.js?v=<?= $v ?>">
<?php if ($page === 'reader') : ?>
<link rel="modulepreload" href="assets/js/views/reader.js?v=<?= $v ?>">
<link rel="modulepreload" href="assets/js/offline.js?v=<?= $v ?>">
<?php else : ?>
<link rel="modulepreload" href="assets/js/books.js?v=<?= $v ?>">
<link rel="modulepreload" href="assets/js/offline.js?v=<?= $v ?>">
<?php endif ?>
<script type="module" src="assets/js/main.js?v=<?= $v ?>"></script>
</head>
<body>
<div id="app">
  <div class="boot">
    <span class="wordmark">Foliore</span>
    <noscript><p>Foliore Web needs JavaScript. / O Foliore Web precisa de JavaScript.</p></noscript>
  </div>
</div>
</body>
</html>
