<?php
declare(strict_types=1);
require_once __DIR__ . '/content-manager.php';

function siteNavigationLanguage(array $content): string
{
    $requested = (string) ($_GET['lang'] ?? $_COOKIE['preferred_lang'] ?? '');
    return resolveLanguage($content, $requested !== '' ? $requested : null, $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null, []);
}

function renderSiteNavigation(array $content, string $languageCode): void
{
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $translation = getTranslation($content, $languageCode);
    $defaultTranslation = getTranslation($content, (string) ($content['defaultLanguage'] ?? 'en'));
    $mediaItems = mediaItemList($content);
    $languages = getDropdownLanguages($content);
    ?>
    <nav class="lw-site-menu navbar navbar-expand-md" aria-label="Main navigation">
      <button class="navbar-toggler lw-site-menu-trigger collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#lw-site-menu-panel" aria-controls="lw-site-menu-panel" aria-expanded="false" aria-label="Toggle navigation">
        <span class="navbar-toggler-icon" aria-hidden="true"></span><span>Menu</span>
      </button>
      <div class="collapse navbar-collapse lw-site-menu-panel" id="lw-site-menu-panel">
      <div class="lw-site-menu-links">
        <a class="lw-site-menu-link" href="/?lang=<?= urlencode($languageCode) ?>">Home</a>
        <a class="lw-site-menu-link" href="/country-insights.php?lang=<?= urlencode($languageCode) ?>">Country Insights</a>
        <a class="lw-site-menu-link" href="/country-insights.php?lang=<?= urlencode($languageCode) ?>&amp;section=gateway-guide">Gateway Guides</a>
        <?php if ($mediaItems !== []): ?>
          <details class="lw-site-menu-media">
            <summary><?= $escape(translationTextValue($translation, $defaultTranslation, 'nav_media', 'Articles & Speeches')) ?> <span aria-hidden="true">▾</span></summary>
            <div class="lw-site-menu-dropdown">
              <?php foreach ($mediaItems as $item): ?>
                <?php $link = trim((string) ($item['link'] ?? '')); if ($link === '') { $link = '/media.php?' . http_build_query(['lang' => $languageCode, 'slug' => (string) $item['slug']]); } ?>
                <a href="<?= $escape($link) ?>" target="_blank" rel="noopener noreferrer">
                  <strong><?= $escape((string) $item['title']) ?></strong>
                  <span><?= $escape((string) ($item['subtitle'] !== '' ? $item['subtitle'] : $item['excerpt'])) ?></span>
                </a>
              <?php endforeach; ?>
            </div>
          </details>
        <?php endif; ?>
      </div>
      <form class="lw-site-menu-language" method="get" action="">
        <?php foreach (['section','country','region','sub_region','slug','collection','q'] as $key): if (isset($_GET[$key]) && is_string($_GET[$key])): ?>
          <input type="hidden" name="<?= $key ?>" value="<?= $escape($_GET[$key]) ?>">
        <?php endif; endforeach; ?>
        <label for="site-menu-lang">Language</label>
        <select id="site-menu-lang" name="lang" onchange="this.form.submit()">
          <?php foreach ($languages as $language): $code = (string) ($language['code'] ?? ''); ?>
            <option value="<?= $escape($code) ?>" <?= $code === $languageCode ? 'selected' : '' ?>><?= $escape(getLanguageAutonym($code, (string) ($language['label'] ?? ''))) ?></option>
          <?php endforeach; ?>
        </select>
      </form>
        </div>
    </nav>
    <?php
}
