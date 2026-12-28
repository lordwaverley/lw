<?php

declare(strict_types=1);

require_once __DIR__ . '/content-manager.php';
require_once __DIR__ . '/site-navigation.php';

ensureVisitorSessionStarted();
$content = loadContent();
$originData = detectOriginCountryOnce();
$requestedLanguage = isset($_GET['lang']) ? (string) $_GET['lang'] : ((string) ($_COOKIE['preferred_lang'] ?? ''));
if (isset($_GET['lang'])) {
    setcookie('preferred_lang', normalizeLanguageCode((string) $_GET['lang']), time() + (86400 * 365), '/');
}
$languageCode = resolveLanguage(
    $content,
    $requestedLanguage !== '' ? $requestedLanguage : null,
    $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null,
    $originData
);
$languages = getDropdownLanguages($content);
$languageMap = getLanguageMap($content);
$defaultTranslation = getTranslation($content, (string) ($content['defaultLanguage'] ?? 'en'));
$translation = getTranslation($content, $languageCode);
$direction = $languageMap[$languageCode]['dir'] ?? 'ltr';
$mediaItems = mediaItemList($content);
$requestedSlug = isset($_GET['slug']) ? trim((string) $_GET['slug']) : '';
$selectedItem = $requestedSlug !== '' ? mediaItemBySlug($content, $requestedSlug) : null;
$tableOfContents = $selectedItem !== null ? articleTableOfContents($selectedItem['body_html']) : [];
$currentMediaLabel = $selectedItem['title'] ?? translationTextValue($translation, $defaultTranslation, 'nav_media', 'Media');

function mediaUrl(string $languageCode, string $slug = ''): string
{
    $query = [];
    if ($languageCode !== '') {
        $query['lang'] = $languageCode;
    }
    if ($slug !== '') {
        $query['slug'] = $slug;
    }

    return $query === [] ? 'media.php' : 'media.php?' . http_build_query($query);
}

function mediaItemHref(string $languageCode, array $item): string
{
    $link = isset($item['link']) && is_string($item['link']) ? trim($item['link']) : '';
    if ($link !== '') {
        return $link;
    }

    return mediaUrl($languageCode, (string) ($item['slug'] ?? ''));
}

function mediaItemIsExternal(array $item): bool
{
    return isset($item['link']) && is_string($item['link']) && trim($item['link']) !== '';
}
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($languageCode, ENT_QUOTES, 'UTF-8') ?>" dir="<?= htmlspecialchars($direction, ENT_QUOTES, 'UTF-8') ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($selectedItem['title'] ?? translationTextValue($translation, $defaultTranslation, 'media_heading', 'Media'), ENT_QUOTES, 'UTF-8') ?></title>
  <style>
    :root {
      --navy: #0b1728;
      --gold: #b99a57;
      --gold-soft: #d4bd88;
      --cream: #f7f5ef;
      --paper: #fcfbf7;
      --text: #27313d;
      --muted: #68727e;
      --border: #e4e1d9;
      --soft: #f1efe9;
      --forest: #17362d;
      --container: min(1180px, calc(100% - 40px));
      --font-display: Georgia, "Times New Roman", serif;
      --font-body: "Avenir Next", "Segoe UI", sans-serif;
    }

    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: var(--font-body);
      background:
        radial-gradient(circle at top right, rgba(185, 154, 87, 0.14), transparent 24%),
        linear-gradient(180deg, #f5f1e8 0%, var(--cream) 100%);
      color: var(--text);
    }

    a { color: inherit; text-decoration: none; }

    .container {
      width: var(--container);
      margin: 0 auto;
    }

    header.site-header {
      position: sticky;
      top: 0;
      z-index: 30;
      backdrop-filter: blur(12px);
      background: rgba(252, 251, 247, 0.92);
      border-bottom: 1px solid rgba(23, 54, 45, 0.08);
    }

    .nav {
      min-height: 78px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 20px;
    }

    .brand {
      font-family: var(--font-display);
      font-size: 1.15rem;
      font-weight: 700;
      letter-spacing: 0.08em;
      color: var(--forest);
      text-transform: uppercase;
    }

    .nav-links,
    .nav-controls {
      display: flex;
      align-items: center;
      gap: 12px;
      flex-wrap: wrap;
    }

    .nav-links a {
      padding: 10px 14px;
      border-radius: 999px;
      color: var(--forest);
      font-size: 0.92rem;
      font-weight: 700;
    }

    .nav-dropdown {
      position: relative;
    }

    .nav-dropdown-toggle {
      display: inline-flex;
      align-items: center;
      gap: 10px;
      padding: 8px 10px 8px 14px;
      border: 0;
      border-radius: 999px;
      background: rgba(185, 154, 87, 0.14);
      color: var(--forest);
      font: 700 0.96rem var(--font-body);
      letter-spacing: 0.03em;
      text-transform: none;
      cursor: pointer;
    }

    .nav-dropdown-toggle span:first-child {
      max-width: 240px;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }

    .nav-dropdown-toggle span:last-child {
      font-size: 0.72rem;
      transition: transform 180ms ease;
    }

    .nav-dropdown.is-open .nav-dropdown-toggle span:last-child,
    .nav-dropdown:hover .nav-dropdown-toggle span:last-child {
      transform: rotate(180deg);
    }

    .nav-dropdown-menu {
      position: absolute;
      top: calc(100% + 10px);
      left: 0;
      min-width: 300px;
      max-width: min(460px, 85vw);
      padding: 12px;
      border: 1px solid rgba(23, 54, 45, 0.12);
      border-radius: 22px;
      background: rgba(251, 250, 247, 0.98);
      box-shadow: 0 28px 80px rgba(21, 34, 29, 0.12);
      display: none;
      flex-direction: column;
      gap: 8px;
    }

    [dir="rtl"] .nav-dropdown-menu {
      left: auto;
      right: 0;
    }

    .nav-dropdown.is-open .nav-dropdown-menu,
    .nav-dropdown:hover .nav-dropdown-menu {
      display: flex;
    }

    .nav-dropdown-item {
      display: block;
      padding: 12px 14px;
      border-radius: 16px;
      background: rgba(255, 255, 255, 0.84);
      border: 1px solid rgba(23, 54, 45, 0.08);
    }

    .nav-dropdown-item.is-current {
      background: rgba(185, 154, 87, 0.14);
      border-color: rgba(185, 154, 87, 0.26);
    }

    .nav-dropdown-item strong {
      display: block;
      font: 700 0.76rem var(--font-body);
      color: var(--forest);
      margin-bottom: 4px;
      line-height: 1.45;
      text-transform: none;
      letter-spacing: normal;
    }

    .nav-dropdown-item span {
      display: block;
      font-size: 0.68rem;
      line-height: 1.5;
      color: var(--muted);
      text-transform: none;
      letter-spacing: normal;
    }

    [dir="rtl"] .nav-dropdown-toggle,
    [dir="rtl"] .nav-dropdown-item strong,
    [dir="rtl"] .nav-dropdown-item span {
      letter-spacing: normal;
    }

    .lang-select {
      border: 1px solid rgba(23, 54, 45, 0.16);
      background: rgba(255, 255, 255, 0.92);
      color: var(--forest);
      padding: 10px 14px;
      font: inherit;
      border-radius: 999px;
    }

    .media-index {
      padding: 60px 0 100px;
    }

    .media-head {
      max-width: 780px;
      margin-bottom: 42px;
    }

    .media-label {
      margin: 0 0 18px;
      text-transform: uppercase;
      letter-spacing: 0.22em;
      font-size: 0.78rem;
      font-weight: 800;
      color: var(--gold);
    }

    .media-head h1 {
      margin: 0 0 18px;
      font-family: var(--font-display);
      font-size: clamp(2.8rem, 5vw, 5.2rem);
      line-height: 0.94;
      font-weight: 500;
      letter-spacing: -0.04em;
      color: var(--navy);
    }

    .media-head p {
      margin: 0;
      color: var(--muted);
      font-size: 1.08rem;
      line-height: 1.8;
    }

    .media-grid {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 22px;
    }

    .media-card {
      padding: 28px;
      background: rgba(255, 255, 255, 0.84);
      border: 1px solid rgba(23, 54, 45, 0.1);
      box-shadow: 0 20px 56px rgba(23, 54, 45, 0.08);
    }

    .media-card-label {
      margin: 0 0 14px;
      font-size: 0.72rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.18em;
      color: var(--gold);
    }

    .media-card h2 {
      margin: 0 0 14px;
      font-family: var(--font-display);
      font-size: clamp(2rem, 3vw, 3rem);
      line-height: 1.02;
      font-weight: 500;
      color: var(--navy);
    }

    .media-card p {
      margin: 0 0 18px;
      color: var(--muted);
      line-height: 1.8;
    }

    .media-meta {
      display: flex;
      gap: 16px;
      flex-wrap: wrap;
      margin-bottom: 20px;
      color: var(--muted);
      font-size: 0.88rem;
      font-weight: 700;
    }

    .media-link {
      display: inline-flex;
      align-items: center;
      padding: 11px 18px;
      border-radius: 999px;
      background: linear-gradient(135deg, #d3b56f, #b99a57);
      color: #17362d;
      font-weight: 800;
      letter-spacing: 0.06em;
      text-transform: uppercase;
      font-size: 0.8rem;
    }

    .article-hero {
      position: relative;
      background: linear-gradient(135deg, rgba(7, 17, 31, 0.98), rgba(16, 34, 55, 0.96));
      color: #fff;
      padding: 105px 25px 95px;
      overflow: hidden;
    }

    .article-hero::before,
    .article-hero::after {
      content: "";
      position: absolute;
      border: 1px solid rgba(184, 154, 90, 0.16);
      border-radius: 50%;
    }

    .article-hero::before { width: 520px; height: 520px; right: -160px; top: -190px; }
    .article-hero::after { width: 360px; height: 360px; right: -60px; top: -110px; }

    .hero-inner {
      max-width: 1120px;
      margin: auto;
      position: relative;
      z-index: 2;
    }

    .publication-label {
      display: inline-flex;
      gap: 12px;
      color: var(--gold-soft);
      font: 700 12px var(--font-body);
      letter-spacing: 2.5px;
      text-transform: uppercase;
      margin-bottom: 30px;
    }

    .publication-label::before {
      content: "";
      width: 38px;
      height: 1px;
      background: var(--gold);
      align-self: center;
    }

    .article-hero h1 {
      max-width: 900px;
      font-family: var(--font-display);
      font-size: clamp(48px, 7vw, 86px);
      line-height: 1.02;
      font-weight: 400;
      letter-spacing: -2px;
      margin: 0 0 30px;
    }

    .hero-subtitle {
      max-width: 760px;
      font-size: 21px;
      line-height: 1.6;
      color: #d6dce3;
      margin-bottom: 40px;
    }

    .article-meta {
      display: flex;
      flex-wrap: wrap;
      gap: 30px;
      color: #aeb8c3;
      font: 13px var(--font-body);
    }

    .article-meta strong { color: #fff; }

    .article-layout {
      max-width: 1180px;
      margin: auto;
      padding: 75px 25px 110px;
      display: grid;
      grid-template-columns: 210px minmax(0, 790px);
      gap: 80px;
      justify-content: center;
    }

    .sidebar-inner {
      position: sticky;
      top: 110px;
    }

    .sidebar-title {
      font: 700 11px var(--font-body);
      letter-spacing: 2px;
      text-transform: uppercase;
      color: var(--muted);
      margin-bottom: 20px;
    }

    .contents {
      border-left: 1px solid var(--border);
      padding-left: 18px;
    }

    .contents a {
      display: block;
      color: var(--muted);
      text-decoration: none;
      font: 13px/1.5 var(--font-body);
      margin-bottom: 14px;
    }

    .article-content p {
      font: 18px/1.85 var(--font-display);
      margin: 0 0 27px;
    }

    .article-content .lead {
      font-size: 24px;
      line-height: 1.65;
      color: #182333;
      margin-bottom: 42px;
    }

    .article-content h2 {
      position: relative;
      font-size: 34px;
      line-height: 1.2;
      font-weight: 400;
      color: var(--navy);
      margin: 75px 0 30px;
      padding-top: 25px;
      font-family: var(--font-display);
    }

    .article-content h2::before {
      content: "";
      position: absolute;
      left: 0;
      top: 0;
      width: 45px;
      height: 2px;
      background: var(--gold);
    }

    .article-content h3 {
      font: 23px/1.4 var(--font-display);
      color: var(--navy);
      margin: 45px 0 20px;
    }

    .pullquote {
      margin: 55px 0;
      padding: 38px 42px;
      border-left: 4px solid var(--gold);
      background: #fff;
      box-shadow: 0 12px 35px rgba(11, 23, 40, 0.06);
    }

    .pullquote p {
      font-size: 27px !important;
      line-height: 1.5;
      color: var(--navy);
      margin: 0 !important;
      font-style: italic;
    }

    .pullquote span {
      display: block;
      margin-top: 18px;
      font: 700 11px var(--font-body);
      letter-spacing: 1.8px;
      text-transform: uppercase;
      color: var(--gold);
    }

    .article-closing {
      margin-top: 75px;
      padding: 45px;
      background: var(--soft);
      border-top: 1px solid var(--border);
      border-bottom: 1px solid var(--border);
    }

    .article-closing p {
      font-size: 21px;
      color: var(--navy);
      margin: 0;
    }

    .article-footer {
      background: var(--navy);
      color: #fff;
      padding: 55px 25px;
    }

    .footer-inner {
      max-width: 790px;
      margin: auto;
      text-align: center;
    }

    .footer-brand {
      font: 13px var(--font-body);
      letter-spacing: 3px;
      text-transform: uppercase;
      color: var(--gold-soft);
      margin-bottom: 12px;
    }

    .footer-email {
      color: #aeb8c3;
      font: 13px var(--font-body);
    }

    @media (max-width: 980px) {
      .nav {
        flex-direction: column;
        align-items: flex-start;
        padding: 16px 0;
      }

      .nav-controls {
        width: 100%;
        justify-content: space-between;
      }

      .nav-dropdown-menu {
        left: auto;
        right: 0;
      }

      .media-grid {
        grid-template-columns: 1fr;
      }

      .article-layout {
        grid-template-columns: 1fr;
        gap: 35px;
      }

      .article-sidebar {
        display: none;
      }

      .article-content {
        max-width: 790px;
        margin: auto;
      }
    }

    @media (max-width: 600px) {
      .nav-controls {
        flex-direction: column;
        align-items: stretch;
      }

      .nav-dropdown,
      .nav-dropdown-menu {
        width: 100%;
      }

      .nav-dropdown-toggle {
        justify-content: space-between;
      }

      .nav-dropdown-menu {
        position: static;
        min-width: 0;
        max-width: none;
        margin-top: 8px;
      }

      .article-hero {
        padding: 75px 22px 65px;
      }

      .article-hero h1 {
        font-size: 48px;
        letter-spacing: -1px;
      }

      .hero-subtitle {
        font-size: 18px;
      }

      .article-layout {
        padding: 50px 20px 80px;
      }

      .article-content p {
        font-size: 17px;
      }

      .article-content .lead {
        font-size: 21px;
      }

      .article-content h2 {
        font-size: 29px;
        margin-top: 60px;
      }

      .pullquote,
      .article-closing {
        padding: 28px 25px;
      }

      .pullquote p {
        font-size: 23px !important;
      }
    }
  </style>
  <link rel="stylesheet" href="/vendor/bootstrap/bootstrap-navigation.css?v=5.3.8">
<link rel="stylesheet" href="/site-navigation.css?v=20261015-bootstrap">
  <script src="/vendor/bootstrap/bootstrap.bundle.min.js?v=5.3.8" defer></script>
<script src="/site-navigation.js?v=20261015-bootstrap" defer></script>
</head>
<body>
  <?php renderSiteNavigation($content, $languageCode); ?>

  <?php if ($selectedItem === null): ?>
    <main class="media-index">
      <div class="container">
        <div class="media-head">
          <p class="media-label"><?= htmlspecialchars(translationTextValue($translation, $defaultTranslation, 'media_label', 'Media'), ENT_QUOTES, 'UTF-8') ?></p>
          <h1><?= htmlspecialchars(translationTextValue($translation, $defaultTranslation, 'media_heading', 'Articles & Speeches'), ENT_QUOTES, 'UTF-8') ?></h1>
          <p><?= htmlspecialchars(translationTextValue($translation, $defaultTranslation, 'media_intro', 'Strategic articles, speeches and commentary presented in a consistent editorial format for publication under Media.'), ENT_QUOTES, 'UTF-8') ?></p>
        </div>

        <?php if ($mediaItems === []): ?>
          <p><?= htmlspecialchars(translationTextValue($translation, $defaultTranslation, 'media_empty', 'No media items are available yet.'), ENT_QUOTES, 'UTF-8') ?></p>
        <?php else: ?>
          <div class="media-grid">
            <?php foreach ($mediaItems as $item): ?>
              <article class="media-card">
                <?php if ($item['label'] !== ''): ?>
                  <p class="media-card-label"><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <h2><?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?></h2>
                <div class="media-meta">
                  <?php if ($item['author'] !== ''): ?><span><?= htmlspecialchars($item['author'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                  <?php if ($item['published_on'] !== ''): ?><span><?= htmlspecialchars($item['published_on'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                  <?php if ($item['category'] !== ''): ?><span><?= htmlspecialchars($item['category'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                </div>
                <?php if ($item['excerpt'] !== ''): ?>
                  <p><?= htmlspecialchars($item['excerpt'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <a class="media-link" href="<?= htmlspecialchars(mediaItemHref($languageCode, $item), ENT_QUOTES, 'UTF-8') ?>"<?= mediaItemIsExternal($item) ? ' target="_blank" rel="noopener noreferrer"' : '' ?>><?= mediaItemIsExternal($item) ? 'Open link' : 'Open article' ?></a>
              </article>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </main>
  <?php else: ?>
    <header class="article-hero">
      <div class="hero-inner">
        <?php if ($selectedItem['label'] !== ''): ?>
          <div class="publication-label"><?= htmlspecialchars($selectedItem['label'], ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <h1><?= htmlspecialchars($selectedItem['title'], ENT_QUOTES, 'UTF-8') ?></h1>
        <?php if ($selectedItem['subtitle'] !== ''): ?>
          <div class="hero-subtitle"><?= htmlspecialchars($selectedItem['subtitle'], ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <div class="article-meta">
          <?php if ($selectedItem['author'] !== ''): ?><span><strong><?= htmlspecialchars($selectedItem['author'], ENT_QUOTES, 'UTF-8') ?></strong></span><?php endif; ?>
          <?php if ($selectedItem['published_on'] !== ''): ?><span><?= htmlspecialchars($selectedItem['published_on'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
          <?php if ($selectedItem['category'] !== ''): ?><span><?= htmlspecialchars($selectedItem['category'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
        </div>
      </div>
    </header>

    <main class="article-layout">
      <aside class="article-sidebar">
        <div class="sidebar-inner">
          <?php if ($tableOfContents !== []): ?>
            <div class="sidebar-title">In this article</div>
            <nav class="contents">
              <?php foreach ($tableOfContents as $tocItem): ?>
                <a href="#<?= htmlspecialchars($tocItem['id'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($tocItem['label'], ENT_QUOTES, 'UTF-8') ?></a>
              <?php endforeach; ?>
            </nav>
          <?php endif; ?>
        </div>
      </aside>

      <article class="article-content">
        <?= $selectedItem['body_html'] ?>
      </article>
    </main>

    <footer class="article-footer">
      <div class="footer-inner">
        <div class="footer-brand">Lord Waverley</div>
        <div class="footer-email"><?= htmlspecialchars(textValue($translation, 'contact_email', 'office@lordwaverley.com'), ENT_QUOTES, 'UTF-8') ?></div>
      </div>
    </footer>
  <?php endif; ?>

</body>
</html>
