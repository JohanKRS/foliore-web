<?php
/**
 * The page a share link opens (see Foliore\Sharing\SharePage). It runs no script.
 *
 * @var string $language
 * @var \Foliore\Sharing\PageText $text
 * @var string $stamp changes with every update of the assets
 * @var bool $gone the link opens nothing
 * @var list<array{title: string, authors: string, size: string, file: string, fileName: string, cover: ?string}> $books
 * @var string $heading the book's title, or how many books
 * @var string $summary
 * @var string $expires
 * @var string $image the whole address of the picture a chat shows with the link
 */
if (!defined('FOLIORE_ROOT')) {
    http_response_code(404);
    exit;
}
use Foliore\Pwa;
use Foliore\Shell;

$v = rawurlencode($stamp);
$title = $gone ? $text->get('sharePage.goneTitle') : $heading;
$cover = static function (array $book) use ($text): string {
    if ($book['cover'] === null) {
        return '<span class="share-cover none" aria-hidden="true"><span class="icon icon-read"></span></span>';
    }
    return '<img class="share-cover" src="' . Shell::e($book['cover']) . '" alt="' . Shell::e($text->get('book.coverOf', ['title' => $book['title']])) . '">';
};
?><!doctype html>
<html lang="<?= Shell::e($language) ?>" data-theme="system" data-dark="standard">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="<?= Pwa::LIGHT ?>" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="<?= Pwa::DARK ?>" media="(prefers-color-scheme: dark)">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title><?= Shell::e($title) ?> · Foliore</title>
<meta property="og:site_name" content="Foliore">
<meta property="og:type" content="website">
<meta property="og:title" content="<?= Shell::e($title) ?>">
<?php if (!$gone) : ?>
<meta property="og:description" content="<?= Shell::e($summary) ?>">
<meta property="og:image" content="<?= Shell::e($image) ?>">
<meta name="twitter:card" content="summary">
<?php endif ?>
<link rel="icon" href="assets/img/icon-32.png?v=<?= $v ?>" sizes="32x32" type="image/png">
<link rel="icon" href="assets/img/icon-192.png?v=<?= $v ?>" sizes="192x192" type="image/png">
<link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png?v=<?= $v ?>">
<link rel="stylesheet" href="assets/css/app.css?v=<?= $v ?>">
</head>
<body>
<main class="share-page">
  <p class="share-brand">
    <img src="assets/img/icon-96.png?v=<?= $v ?>" alt="" width="30" height="30">
    <span>Foliore</span>
  </p>
  <div class="ornament" aria-hidden="true"><span></span></div>
<?php if ($gone) : ?>
  <div class="share-gone">
    <h1 class="share-title"><?= Shell::e($text->get('sharePage.goneTitle')) ?></h1>
    <p class="muted"><?= Shell::e($text->get('sharePage.goneBody')) ?></p>
  </div>
<?php elseif (count($books) === 1) : ?>
<?php $book = $books[0] ?>
  <article class="share-book">
    <?= $cover($book) ?>

    <h1 class="share-title"><?= Shell::e($book['title']) ?></h1>
    <p class="share-author"><?= Shell::e($book['authors']) ?></p>
    <p class="share-meta">EPUB · <?= Shell::e($book['size']) ?></p>
    <a class="button primary" href="<?= Shell::e($book['file']) ?>" download="<?= Shell::e($book['fileName']) ?>">
      <span class="icon icon-download" aria-hidden="true"></span><?= Shell::e($text->get('sharePage.download')) ?>
    </a>
  </article>
<?php else : ?>
  <h1 class="share-title many"><?= Shell::e($heading) ?></h1>
  <ul class="share-list">
<?php foreach ($books as $book) : ?>
    <li>
      <?= $cover($book) ?>

      <div class="share-text">
        <h2><?= Shell::e($book['title']) ?></h2>
        <p><?= Shell::e($book['authors']) ?></p>
        <p class="share-meta">EPUB · <?= Shell::e($book['size']) ?></p>
      </div>
      <a class="button small" href="<?= Shell::e($book['file']) ?>" download="<?= Shell::e($book['fileName']) ?>"
        aria-label="<?= Shell::e($text->get('sharePage.downloadBook', ['title' => $book['title']])) ?>">
        <span class="icon icon-download" aria-hidden="true"></span><?= Shell::e($text->get('sharePage.downloadShort')) ?>
      </a>
    </li>
<?php endforeach ?>
  </ul>
<?php endif ?>
<?php if (!$gone) : ?>
  <p class="share-note"><?= Shell::e($text->get('sharePage.hint')) ?> <?= Shell::e($expires) ?></p>
<?php endif ?>
</main>
</body>
</html>
