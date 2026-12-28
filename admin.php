<?php

declare(strict_types=1);

session_start();

require __DIR__ . '/content-manager.php';
require __DIR__ . '/admin-config.php';
require __DIR__ . '/admin-request.php';
require_once __DIR__ . '/insight-manager.php';
$_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));

$content = loadContent();
$languages = getLanguages($content);
$languageMap = getLanguageMap($content);
$languageCode = resolveConfiguredLanguage($content, isset($_GET['lang']) ? (string) $_GET['lang'] : null);
$defaultTranslation = getTranslation($content, (string) ($content['defaultLanguage'] ?? 'en'));
$message = '';
$messageType = 'success';
$loginError = '';

function blankTranslation(): array
{
    return sanitizePostedTranslation([]);
}

function phpIniSizeToBytes(string $value): int
{
    $value = trim($value);
    if ($value === '') {
        return 0;
    }

    $unit = strtolower(substr($value, -1));
    $bytes = (float) $value;

    switch ($unit) {
        case 'g':
            $bytes *= 1024;
            // no break
        case 'm':
            $bytes *= 1024;
            // no break
        case 'k':
            $bytes *= 1024;
    }

    return (int) round($bytes);
}

function requestExceededPostMaxSize(): bool
{
    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength <= 0) {
        return false;
    }

    $maxPostSize = phpIniSizeToBytes((string) ini_get('post_max_size'));
    if ($maxPostSize <= 0 || $contentLength <= $maxPostSize) {
        return false;
    }

    return $_POST === [] && $_FILES === [];
}

if (isset($_GET['logout']) && $_GET['logout'] === '1') {
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php');
    exit;
}

if (isset($_POST['login_password'])) {
    if (hash_equals(ADMIN_PASSWORD, (string) $_POST['login_password'])) {
        session_regenerate_id(true);
        $_SESSION['admin_authenticated'] = true;
        header('Location: admin.php?lang=' . urlencode($languageCode));
        exit;
    }

    $loginError = 'Incorrect password.';
}

$isAuthenticated = ($_SESSION['admin_authenticated'] ?? false) === true;

if (!$isAuthenticated) {
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Lord Waverley Admin Login</title>
  <style>
    :root {
      --navy: #072347;
      --gold-strong: #f0ad00;
      --line: rgba(7, 35, 71, 0.14);
      --shadow: 0 20px 60px rgba(7, 35, 71, 0.16);
    }

    * {
      box-sizing: border-box;
    }

    body {
      margin: 0;
      min-height: 100vh;
      display: grid;
      place-items: center;
      font-family: "Avenir Next", "Segoe UI", sans-serif;
      background: linear-gradient(180deg, #efe2cb 0%, #f5efe8 24%, #dfe8f5 100%);
      color: #112339;
      padding: 24px;
    }

    .card {
      width: min(460px, 100%);
      background: rgba(255, 255, 255, 0.84);
      box-shadow: var(--shadow);
      overflow: hidden;
    }

    .card-header {
      padding: 28px 30px;
      background: linear-gradient(140deg, #041a37, #0d315f 65%, #2c5b8d);
      color: #fff;
    }

    .card-header h1 {
      margin: 0 0 8px;
      font-family: Didot, "Bodoni MT", "Times New Roman", serif;
      font-size: clamp(2rem, 4vw, 3rem);
      font-weight: 400;
      text-transform: uppercase;
    }

    .card-header p {
      margin: 0;
      color: rgba(255, 255, 255, 0.84);
      line-height: 1.5;
    }

    form {
      display: grid;
      gap: 14px;
      padding: 26px 30px 30px;
    }

    label {
      font-size: 0.86rem;
      font-weight: 700;
      color: var(--navy);
      text-transform: uppercase;
      letter-spacing: 0.08em;
    }

    input {
      width: 100%;
      border: 1px solid var(--line);
      padding: 12px 14px;
      font: inherit;
      background: #fff;
    }

    button {
      border: 0;
      padding: 14px 24px;
      font: inherit;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.12em;
      color: var(--navy);
      background: var(--gold-strong);
      cursor: pointer;
    }

    .error {
      padding: 12px 14px;
      background: rgba(180, 49, 49, 0.14);
      color: #7c1c1c;
      font-weight: 700;
    }
  </style>
</head>
<body>
  <div class="card">
    <div class="card-header">
      <h1>Lord Waverley</h1>
      <p>Admin access</p>
    </div>
    <form method="post" action="admin.php?lang=<?= urlencode($languageCode) ?>">
      <?php if ($loginError !== ''): ?>
        <div class="error"><?= htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>
      <label for="login_password">Password</label>
      <input id="login_password" name="login_password" type="password" required>
      <button type="submit">Enter</button>
    </form>
  </div>
</body>
</html>
    <?php
    exit;
}

$submissionError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !requestExceededPostMaxSize()) {
    try {
        $_POST = decodeAdminSubmission($_POST, $_SESSION['csrf_token']);
        $content['_revision'] = (int) $_POST['content_revision'];
    } catch (Throwable $exception) {
        $submissionError = 'The form could not be validated. Nothing was saved. Reload the page and try again.';
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($submissionError !== '') {
        $message = $submissionError;
        $messageType = 'error';
    } elseif (requestExceededPostMaxSize()) {
        $message = 'The upload was larger than the server allows, so nothing was saved. Please remove the file or increase the upload limit before trying again.';
        $messageType = 'error';
    } else {
        $action = isset($_POST['action']) ? (string) $_POST['action'] : 'save_translation';

        if ($action === 'create_language') {
            $newLanguageCode = normalizeLanguageCode((string) ($_POST['new_language_code'] ?? ''));
            $newLanguageLabel = trim((string) ($_POST['new_language_label'] ?? ''));
            $newLanguageDir = (string) ($_POST['new_language_dir'] ?? 'ltr');
            $newLanguageShowOnDropdown = isset($_POST['new_language_show_on_dropdown']);
            $newLanguageLive = isset($_POST['new_language_live_language']);
            $cloneLanguageCode = resolveConfiguredLanguage($content, isset($_POST['clone_language']) ? (string) $_POST['clone_language'] : null);

            if ($newLanguageCode === '' || $newLanguageLabel === '') {
                $message = 'Please enter both a language code and a language name.';
                $messageType = 'error';
            } elseif (!preg_match('/^[a-z0-9]{2,8}(?:-[a-z0-9]{2,8})*$/', $newLanguageCode)) {
                $message = 'Language codes should look like en, pt or pt-br.';
                $messageType = 'error';
            } elseif (isset($languageMap[$newLanguageCode])) {
                $message = 'That language code already exists.';
                $messageType = 'error';
            } else {
                $content['languages'][] = [
                    'code' => $newLanguageCode,
                    'label' => $newLanguageLabel,
                    'dir' => $newLanguageDir === 'rtl' ? 'rtl' : 'ltr',
                    'show_on_dropdown' => $newLanguageShowOnDropdown,
                    'live_language' => $newLanguageLive,
                ];
                $content['translations'][$newLanguageCode] = $content['translations'][$cloneLanguageCode] ?? blankTranslation();

                try {
                    saveContent($content);
                    header('Location: admin.php?lang=' . urlencode($newLanguageCode) . '&created=language');
                    exit;
                } catch (Throwable $exception) {
                    $message = 'Unable to create the new language.';
                    $messageType = 'error';
                }
            }
        } else {
            $postedCode = resolveConfiguredLanguage($content, isset($_POST['lang']) ? (string) $_POST['lang'] : null);
            $existingTranslation = getTranslation($content, $postedCode);
            try {
                $content['translations'][$postedCode] = array_replace($existingTranslation, sanitizePostedTranslation($_POST));
                $content = updateLanguage($content, $postedCode, [
                    'label' => trim((string) ($_POST['language_label'] ?? '')),
                    'dir' => (string) ($_POST['language_dir'] ?? 'ltr'),
                    'show_on_dropdown' => isset($_POST['show_on_dropdown']),
                    'live_language' => isset($_POST['live_language']),
                ]);
                $content['media_items'] = sanitizePostedMediaItems($_POST, $_FILES);
                $content['country_profiles'] = sanitizePostedCountryProfiles($_POST, $_FILES);
                $content['gateway_guides'] = sanitizePostedCountryProfiles($_POST, $_FILES, 'gateway_guide');
                saveContent($content);
                $message = 'Content saved successfully.';
                $languageCode = $postedCode;
            } catch (Throwable $exception) {
                $message = $exception->getMessage() !== '' ? $exception->getMessage() : 'Unable to save the database content.';
                $messageType = 'error';
            }
        }
    }
}

$content = loadContent();
$languages = getLanguages($content);
$languageMap = getLanguageMap($content);
$defaultTranslation = getTranslation($content, (string) $content['defaultLanguage']);

if (isset($_GET['created']) && $_GET['created'] === 'language' && $message === '') {
    $message = 'New language created successfully.';
}

$translation = getTranslation($content, $languageCode);
$currentLanguage = $languageMap[$languageCode] ?? [
    'code' => $languageCode,
    'label' => strtoupper($languageCode),
    'dir' => 'ltr',
    'show_on_dropdown' => true,
    'live_language' => true,
];
$direction = $currentLanguage['dir'] ?? 'ltr';
$mediaItems = mediaItemList($content);
$countryProfiles = countryProfileList($content);
$gatewayGuides = countryProfileList($content, 'gateway_guides');
$insightDocuments = [];
try {
    foreach (insightDocumentIndex() as $entry) {
        $insightDocuments[$entry['collection']][$entry['country_slug']] = $entry['slug'];
    }
} catch (PDOException $e) { /* Available after the insight documents migration. */ }
$regions = translationTopicList($translation, $defaultTranslation);
$serviceCards = translationFeatureList($translation, $defaultTranslation);

if ($mediaItems === []) {
    $mediaItems[] = [
        'slug' => '',
        'title' => '',
        'label' => '',
        'link' => '',
        'subtitle' => '',
        'excerpt' => '',
        'author' => '',
        'published_on' => '',
        'category' => '',
        'body_html' => '',
    ];
}

if ($countryProfiles === []) {
    $countryProfiles[] = [
        'slug' => '',
        'country' => '',
        'region' => '',
        'sub_region' => '',
        'title' => '',
        'summary' => '',
        'pdf_link' => '',
    ];
}
if ($gatewayGuides === []) {
    $gatewayGuides[] = [
        'slug' => '',
        'country' => '',
        'region' => '',
        'sub_region' => '',
        'title' => '',
        'summary' => '',
        'pdf_link' => '',
    ];
}
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($languageCode, ENT_QUOTES, 'UTF-8') ?>" dir="<?= htmlspecialchars($direction, ENT_QUOTES, 'UTF-8') ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Lord Waverley Admin</title>
  <style>
    :root {
      --navy: #072347;
      --navy-soft: #103768;
      --gold: #d89d1e;
      --gold-strong: #f0ad00;
      --ivory: #f8f1eb;
      --ink: #112339;
      --paper: #f6efe7;
      --line: rgba(7, 35, 71, 0.14);
      --shadow: 0 20px 60px rgba(7, 35, 71, 0.16);
    }

    * {
      box-sizing: border-box;
    }

    body {
      margin: 0;
      min-height: 100vh;
      font-family: "Avenir Next", "Segoe UI", sans-serif;
      color: var(--ink);
      background: linear-gradient(180deg, #efe2cb 0%, #f5efe8 24%, #dfe8f5 100%);
    }

    .shell {
      width: min(1120px, calc(100% - 24px));
      margin: 22px auto;
      background: rgba(255, 255, 255, 0.82);
      backdrop-filter: blur(8px);
      box-shadow: var(--shadow);
      border: 1px solid rgba(255, 255, 255, 0.7);
      overflow: hidden;
    }

    .header {
      padding: 28px 30px;
      background: linear-gradient(140deg, #041a37, #0d315f 65%, #2c5b8d);
      color: #fff;
    }

    .header h1 {
      margin: 0 0 8px;
      font-family: Didot, "Bodoni MT", "Times New Roman", serif;
      font-size: clamp(2rem, 4vw, 3.2rem);
      font-weight: 400;
      letter-spacing: 0.03em;
      text-transform: uppercase;
    }

    .header p {
      margin: 0;
      max-width: 68ch;
      color: rgba(255, 255, 255, 0.85);
      line-height: 1.55;
    }

    .toolbar {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 16px;
      padding: 16px 30px;
      border-bottom: 1px solid var(--line);
      background: rgba(248, 241, 235, 0.75);
    }

    .toolbar a {
      color: var(--navy);
      font-weight: 800;
      text-decoration: none;
    }

    .toolbar-links {
      display: flex;
      gap: 16px;
      flex-wrap: wrap;
    }

    .lang-tabs {
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
    }

    .lang-tabs a {
      padding: 10px 14px;
      border: 1px solid rgba(7, 35, 71, 0.12);
      background: #fff;
      color: var(--navy);
      font-size: 0.92rem;
      font-weight: 700;
      text-decoration: none;
    }

    .lang-tabs a.active {
      background: var(--gold-strong);
      border-color: var(--gold-strong);
    }

    .lang-create {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
      align-items: end;
      padding: 14px 30px 18px;
      border-bottom: 1px solid var(--line);
      background: rgba(255, 255, 255, 0.52);
    }

    .lang-create .field {
      min-width: 140px;
      flex: 1 1 180px;
    }

    .lang-create .field.compact {
      flex: 0 1 140px;
    }

    .lang-create .button-secondary {
      align-self: end;
      min-height: 47px;
    }

    .toggle-field {
      display: flex;
      align-items: center;
      gap: 10px;
      min-height: 47px;
      padding: 0 2px;
    }

    .toggle-field input[type="checkbox"] {
      width: 18px;
      height: 18px;
      margin: 0;
    }

    .toggle-field label {
      margin: 0;
      text-transform: none;
      letter-spacing: 0.02em;
      font-size: 0.95rem;
      color: var(--ink);
      cursor: pointer;
    }

    .notice {
      margin: 20px 30px 0;
      padding: 14px 16px;
      font-weight: 700;
    }

    .notice.success {
      background: rgba(67, 156, 101, 0.14);
      color: #1c5d2f;
    }

    .notice.error {
      background: rgba(180, 49, 49, 0.14);
      color: #7c1c1c;
    }

    form {
      padding: 24px 30px 34px;
    }

    .content-tabs {
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
      margin-bottom: 24px;
      padding-bottom: 16px;
      border-bottom: 1px solid var(--line);
    }

    .content-tab {
      border: 1px solid rgba(7, 35, 71, 0.14);
      padding: 10px 14px;
      font: inherit;
      font-size: 0.9rem;
      font-weight: 800;
      color: var(--navy);
      background: #fff;
      cursor: pointer;
    }

    .content-tab[aria-selected="true"] {
      color: #fff;
      border-color: var(--navy);
      background: var(--navy);
    }

    .content-panel[hidden] {
      display: none;
    }

    .content-panel > .section:first-child,
    .content-panel > .grid:first-child {
      margin-top: 0;
      padding-top: 0;
      border-top: 0;
    }

    .grid {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 18px 20px;
    }

    .field,
    .section {
      display: grid;
      gap: 8px;
    }

    .section {
      padding-top: 18px;
      margin-top: 18px;
      border-top: 1px solid var(--line);
    }

    .section-title {
      margin: 0;
      color: var(--navy);
      text-transform: uppercase;
      letter-spacing: 0.12em;
      font-size: 0.86rem;
    }

    label {
      font-size: 0.86rem;
      font-weight: 700;
      color: var(--navy-soft);
      text-transform: uppercase;
      letter-spacing: 0.08em;
    }

    input,
    textarea,
    select {
      width: 100%;
      border: 1px solid rgba(7, 35, 71, 0.12);
      padding: 12px 14px;
      font: inherit;
      color: var(--ink);
      background: rgba(255, 255, 255, 0.96);
    }

    textarea {
      min-height: 110px;
      resize: vertical;
      line-height: 1.5;
    }

    .full {
      grid-column: 1 / -1;
    }

    .actions {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 16px;
      margin-top: 28px;
      padding-top: 20px;
      border-top: 1px solid var(--line);
    }

    .help {
      margin: 0;
      color: #52657c;
      line-height: 1.5;
    }

    .save-button {
      border: 0;
      padding: 14px 24px;
      font: inherit;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.12em;
      color: var(--navy);
      background: var(--gold-strong);
      cursor: pointer;
    }

    .section-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      margin-bottom: 18px;
    }

    .section-header .section-title {
      margin: 0;
    }

    .service-list {
      display: grid;
      gap: 18px;
    }

    .service-card {
      padding: 18px;
      border: 1px solid var(--line);
      background: rgba(255, 255, 255, 0.64);
    }

    .service-card .grid {
      gap: 14px 20px;
    }

    .button-secondary {
      border: 1px solid rgba(7, 35, 71, 0.14);
      padding: 10px 16px;
      font: inherit;
      font-weight: 700;
      color: var(--navy);
      background: #fff;
      cursor: pointer;
    }

    .button-secondary.remove-service {
      justify-self: flex-start;
    }

    .media-card {
      padding: 18px;
      border: 1px solid var(--line);
      background: rgba(255, 255, 255, 0.64);
    }

    .simple-list {
      display: grid;
      gap: 14px;
    }

    .simple-item {
      display: grid;
      grid-template-columns: minmax(0, 1fr) auto;
      gap: 12px;
      align-items: end;
      padding: 16px 18px;
      border: 1px solid var(--line);
      background: rgba(255, 255, 255, 0.64);
    }

    @media (max-width: 900px) {
      .toolbar,
      .actions {
        flex-direction: column;
        align-items: flex-start;
      }

      .grid {
        grid-template-columns: 1fr;
      }

      .simple-item {
        grid-template-columns: 1fr;
      }

      .content-tabs {
        width: 100%;
      }
    }

    @media (max-width: 640px) {
      .shell {
        width: 100%;
        margin: 0;
      }

      .header,
      .toolbar,
      form {
        padding-left: 18px;
        padding-right: 18px;
      }
    }
  </style>
</head>
<body>
  <div class="shell">
    <header class="header">
      <h1>Lord Waverley</h1>
      <p>Content editor</p>
    </header>

    <div class="toolbar">
      <div class="lang-tabs">
        <?php foreach ($languages as $language): ?>
          <?php $code = (string) ($language['code'] ?? ''); ?>
          <a href="admin.php?lang=<?= urlencode($code) ?>" class="<?= $code === $languageCode ? 'active' : '' ?>">
            <?= htmlspecialchars((string) ($language['label'] ?? strtoupper($code)), ENT_QUOTES, 'UTF-8') ?>
          </a>
        <?php endforeach; ?>
      </div>
      <div class="toolbar-links">
        <a href="index.php?lang=<?= urlencode($languageCode) ?>">View site</a>
        <a href="admin.php?logout=1">Log out</a>
      </div>
    </div>

    <form class="lang-create" method="post" action="admin.php?lang=<?= urlencode($languageCode) ?>">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="content_revision" value="<?= (int) $content['_revision'] ?>">
      <input type="hidden" name="action" value="create_language">
      <div class="field">
        <label for="new_language_label">Add New Language</label>
        <input id="new_language_label" name="new_language_label" placeholder="Italian">
      </div>
      <div class="field compact">
        <label for="new_language_code">Code</label>
        <input id="new_language_code" name="new_language_code" placeholder="it">
      </div>
      <div class="field compact">
        <label for="new_language_dir">Direction</label>
        <select id="new_language_dir" name="new_language_dir">
          <option value="ltr">Left to right</option>
          <option value="rtl">Right to left</option>
        </select>
      </div>
      <div class="field">
        <label for="clone_language">Start From</label>
        <select id="clone_language" name="clone_language">
          <?php foreach ($languages as $language): ?>
            <?php $code = (string) ($language['code'] ?? ''); ?>
            <option value="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>" <?= $code === $languageCode ? 'selected' : '' ?>>
              <?= htmlspecialchars((string) ($language['label'] ?? strtoupper($code)), ENT_QUOTES, 'UTF-8') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="toggle-field">
        <input id="new_language_show_on_dropdown" name="new_language_show_on_dropdown" type="checkbox" checked>
        <label for="new_language_show_on_dropdown">Show on dropdown</label>
      </div>
      <div class="toggle-field">
        <input id="new_language_live_language" name="new_language_live_language" type="checkbox" checked>
        <label for="new_language_live_language">Live language</label>
      </div>
      <input type="hidden" name="form_complete" value="1">
      <button class="button-secondary" type="submit">Add language</button>
    </form>

    <?php if ($message !== ''): ?>
      <div class="notice <?= htmlspecialchars($messageType, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <form method="post" action="admin.php?lang=<?= urlencode($languageCode) ?>" enctype="multipart/form-data">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="content_revision" value="<?= (int) $content['_revision'] ?>">
      <input type="hidden" name="lang" value="<?= htmlspecialchars($languageCode, ENT_QUOTES, 'UTF-8') ?>">

      <div class="content-tabs" role="tablist" aria-label="Content sections">
        <button class="content-tab" type="button" role="tab" id="tab-general" aria-selected="true" aria-controls="panel-general" data-content-tab="general">General & SEO</button>
        <button class="content-tab" type="button" role="tab" id="tab-home" aria-selected="false" aria-controls="panel-home" data-content-tab="home">Home page</button>
        <button class="content-tab" type="button" role="tab" id="tab-services" aria-selected="false" aria-controls="panel-services" data-content-tab="services">Services</button>
        <button class="content-tab" type="button" role="tab" id="tab-profile" aria-selected="false" aria-controls="panel-profile" data-content-tab="profile">Biography & Contact</button>
        <button class="content-tab" type="button" role="tab" id="tab-country-profiles" aria-selected="false" aria-controls="panel-country-profiles" data-content-tab="country-profiles">Country Overview</button>
        <button class="content-tab" type="button" role="tab" id="tab-gateway-guides" aria-selected="false" aria-controls="panel-gateway-guides" data-content-tab="gateway-guides">Waverley Gateway Guide</button>
        <button class="content-tab" type="button" role="tab" id="tab-media" aria-selected="false" aria-controls="panel-media" data-content-tab="media">Media</button>
      </div>

      <div class="content-panel" id="panel-general" role="tabpanel" aria-labelledby="tab-general" data-content-panel="general">
      <div class="grid">
        <div class="field">
          <label for="language_label">Language Name</label>
          <input id="language_label" name="language_label" value="<?= htmlspecialchars((string) ($currentLanguage['label'] ?? strtoupper($languageCode)), ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="field">
          <label for="language_code">Language Code</label>
          <input id="language_code" value="<?= htmlspecialchars($languageCode, ENT_QUOTES, 'UTF-8') ?>" readonly>
        </div>

        <div class="field">
          <label for="language_dir">Direction</label>
          <select id="language_dir" name="language_dir">
            <option value="ltr" <?= ($currentLanguage['dir'] ?? 'ltr') === 'ltr' ? 'selected' : '' ?>>Left to right</option>
            <option value="rtl" <?= ($currentLanguage['dir'] ?? 'ltr') === 'rtl' ? 'selected' : '' ?>>Right to left</option>
          </select>
        </div>

        <div class="field">
          <label>Language Status</label>
          <div class="toggle-field">
            <input id="show_on_dropdown" name="show_on_dropdown" type="checkbox" <?= ($currentLanguage['show_on_dropdown'] ?? true) ? 'checked' : '' ?>>
            <label for="show_on_dropdown">Show on dropdown</label>
          </div>
          <div class="toggle-field">
            <input id="live_language" name="live_language" type="checkbox" <?= ($currentLanguage['live_language'] ?? true) ? 'checked' : '' ?>>
            <label for="live_language">Live language</label>
          </div>
        </div>

        <div class="field">
          <label for="seo_title">SEO Title</label>
          <input id="seo_title" name="seo_title" value="<?= htmlspecialchars(textValue($translation, 'seo_title'), ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="field">
          <label for="seo_keywords">Meta Keywords</label>
          <input id="seo_keywords" name="seo_keywords" value="<?= htmlspecialchars(textValue($translation, 'seo_keywords'), ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="field">
          <label for="nav_media">Menu Media</label>
          <input id="nav_media" name="nav_media" value="<?= htmlspecialchars(textValue($translation, 'nav_media'), ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="field full">
          <label for="seo_description">Meta Description</label>
          <textarea id="seo_description" name="seo_description"><?= htmlspecialchars(textValue($translation, 'seo_description'), ENT_QUOTES, 'UTF-8') ?></textarea>
        </div>

        <div class="field">
          <label for="strapline">Top Strapline</label>
          <input id="strapline" name="strapline" value="<?= htmlspecialchars(textValue($translation, 'strapline'), ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="field">
          <label for="title_line_1">Title Line 1</label>
          <input id="title_line_1" name="title_line_1" value="<?= htmlspecialchars(textValue($translation, 'title_line_1'), ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="field">
          <label for="title_line_2">Title Line 2</label>
          <input id="title_line_2" name="title_line_2" value="<?= htmlspecialchars(textValue($translation, 'title_line_2'), ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="field full">
          <label for="subtitle">Subtitle</label>
          <input id="subtitle" name="subtitle" value="<?= htmlspecialchars(textValue($translation, 'subtitle'), ENT_QUOTES, 'UTF-8') ?>">
        </div>

      </div>
      </div>

      <div class="content-panel" id="panel-home" role="tabpanel" aria-labelledby="tab-home" data-content-panel="home" hidden>
      <div class="section">
        <div class="section-header">
          <p class="section-title">Regions</p>
          <button class="button-secondary" type="button" id="add-region">Add new region</button>
        </div>
        <div class="simple-list" id="region-list">
          <?php foreach ($regions as $index => $topic): ?>
            <div class="simple-item" data-region-item>
              <div class="field">
                <label for="topic_<?= $index ?>">Region <?= $index + 1 ?></label>
                <input id="topic_<?= $index ?>" name="topics[]" value="<?= htmlspecialchars($topic, ENT_QUOTES, 'UTF-8') ?>">
              </div>
              <button class="button-secondary remove-region" type="button">Remove region</button>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      </div>

      <div class="content-panel" id="panel-country-profiles" role="tabpanel" aria-labelledby="tab-country-profiles" data-content-panel="country-profiles" hidden>
        <div class="section">
          <div class="section-header">
            <div>
              <p class="section-title">Country Overview</p>
              <p class="help">Manage the countries shown on the public landing page. Region and sub-region values automatically become filter options.</p>
            </div>
            <button class="button-secondary" type="button" id="add-country-profile">Add country profile</button>
          </div>
          <div class="service-list" id="country-profile-list">
            <?php foreach ($countryProfiles as $index => $profile): ?>
              <div class="media-card" data-country-profile-card>
                <input type="hidden" name="country_profile_slug[]" value="<?= htmlspecialchars($profile['slug'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="grid">
                  <div class="field">
                    <label for="country_profile_country_<?= $index ?>">Country</label>
                    <input id="country_profile_country_<?= $index ?>" name="country_profile_country[]" value="<?= htmlspecialchars($profile['country'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Uganda">
                  </div>
                  <div class="field">
                    <label for="country_profile_region_<?= $index ?>">Region</label>
                    <input id="country_profile_region_<?= $index ?>" name="country_profile_region[]" list="profile-region-options" value="<?= htmlspecialchars($profile['region'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Africa">
                  </div>
                  <div class="field">
                    <label for="country_profile_sub_region_<?= $index ?>">Sub-Region</label>
                    <input id="country_profile_sub_region_<?= $index ?>" name="country_profile_sub_region[]" list="profile-sub_region-options" value="<?= htmlspecialchars($profile['sub_region'], ENT_QUOTES, 'UTF-8') ?>" placeholder="East Africa">
                  </div>
                  <div class="field">
                    <label for="country_profile_title_<?= $index ?>">Profile Title</label>
                    <input id="country_profile_title_<?= $index ?>" name="country_profile_title[]" value="<?= htmlspecialchars($profile['title'], ENT_QUOTES, 'UTF-8') ?>" placeholder="National Economic & Foreign Investment Assessment">
                  </div>
                  <div class="field full">
                    <label for="country_profile_summary_<?= $index ?>">Short Description / Summary</label>
                    <textarea id="country_profile_summary_<?= $index ?>" name="country_profile_summary[]"><?= htmlspecialchars($profile['summary'], ENT_QUOTES, 'UTF-8') ?></textarea>
                  </div>
                  <div class="field">
                    <label for="country_profile_pdf_link_<?= $index ?>">Existing or External PDF Link</label>
                    <input id="country_profile_pdf_link_<?= $index ?>" name="country_profile_pdf_link[]" value="<?= htmlspecialchars($profile['pdf_link'], ENT_QUOTES, 'UTF-8') ?>" placeholder="https://... or /uploads/media/report.pdf">
                  </div>
                  <div class="field">
                    <label for="country_profile_pdf_<?= $index ?>">Upload PDF Report</label>
                    <input id="country_profile_pdf_<?= $index ?>" name="country_profile_pdf[]" type="file" accept="application/pdf,.pdf">
                  </div>
                  <?php if (isset($insightDocuments['country-overview'][$profile['slug']])): ?>
                    <div class="field full"><a class="button-secondary" target="_blank" rel="noopener" href="admin-insight.php?slug=<?= urlencode($insightDocuments['country-overview'][$profile['slug']]) ?>">Edit HTML</a><p class="help">Edit the online document in a visual editor. Save any changes on this page before opening the editor.</p></div>
                  <?php else: ?>
                    <div class="field full"><a class="button-secondary" target="_blank" rel="noopener" href="admin-insight.php?country=<?= urlencode($profile['slug']) ?>&amp;collection=country-overview">Import HTML</a><p class="help">Import the report to enable HTML editing. Save any changes on this page before opening the editor.</p></div>
                  <?php endif ?>
                  <button class="button-secondary remove-country-profile" type="button">Remove country profile</button>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="content-panel" id="panel-gateway-guides" role="tabpanel" aria-labelledby="tab-gateway-guides" data-content-panel="gateway-guides" hidden>
        <div class="section">
          <div class="section-header">
            <div>
              <p class="section-title">Waverley Gateway Guide</p>
              <p class="help">Manage the files shown in Waverley Gateway Guide. Region and sub-region values automatically become filter options.</p>
            </div>
            <button class="button-secondary" type="button" id="add-gateway-guide">Add gateway guide</button>
          </div>
          <div class="service-list" id="gateway-guide-list">
            <?php foreach ($gatewayGuides as $index => $profile): ?>
              <div class="media-card" data-gateway-guide-card>
                <input type="hidden" name="gateway_guide_slug[]" value="<?= htmlspecialchars($profile['slug'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="grid">
                  <div class="field">
                    <label for="gateway_guide_country_<?= $index ?>">Country</label>
                    <input id="gateway_guide_country_<?= $index ?>" name="gateway_guide_country[]" value="<?= htmlspecialchars($profile['country'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Uganda">
                  </div>
                  <div class="field">
                    <label for="gateway_guide_region_<?= $index ?>">Region</label>
                    <input id="gateway_guide_region_<?= $index ?>" name="gateway_guide_region[]" list="profile-region-options" value="<?= htmlspecialchars($profile['region'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Africa">
                  </div>
                  <div class="field">
                    <label for="gateway_guide_sub_region_<?= $index ?>">Sub-Region</label>
                    <input id="gateway_guide_sub_region_<?= $index ?>" name="gateway_guide_sub_region[]" list="profile-sub_region-options" value="<?= htmlspecialchars($profile['sub_region'], ENT_QUOTES, 'UTF-8') ?>" placeholder="East Africa">
                  </div>
                  <div class="field">
                    <label for="gateway_guide_title_<?= $index ?>">Guide Title</label>
                    <input id="gateway_guide_title_<?= $index ?>" name="gateway_guide_title[]" value="<?= htmlspecialchars($profile['title'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Waverley Gateway Guide">
                  </div>
                  <div class="field full">
                    <label for="gateway_guide_summary_<?= $index ?>">Short Description / Summary</label>
                    <textarea id="gateway_guide_summary_<?= $index ?>" name="gateway_guide_summary[]"><?= htmlspecialchars($profile['summary'], ENT_QUOTES, 'UTF-8') ?></textarea>
                  </div>
                  <div class="field">
                    <label for="gateway_guide_pdf_link_<?= $index ?>">Existing or External PDF Link</label>
                    <input id="gateway_guide_pdf_link_<?= $index ?>" name="gateway_guide_pdf_link[]" value="<?= htmlspecialchars($profile['pdf_link'], ENT_QUOTES, 'UTF-8') ?>" placeholder="https://... or /uploads/media/report.pdf">
                  </div>
                  <div class="field">
                    <label for="gateway_guide_pdf_<?= $index ?>">Upload PDF Report</label>
                    <input id="gateway_guide_pdf_<?= $index ?>" name="gateway_guide_pdf[]" type="file" accept="application/pdf,.pdf">
                  </div>
                  <?php if (isset($insightDocuments['gateway-guide'][$profile['slug']])): ?>
                    <div class="field full"><a class="button-secondary" target="_blank" rel="noopener" href="admin-insight.php?slug=<?= urlencode($insightDocuments['gateway-guide'][$profile['slug']]) ?>">Edit HTML</a><p class="help">Edit the online document in a visual editor. Save any changes on this page before opening the editor.</p></div>
                  <?php else: ?>
                    <div class="field full"><a class="button-secondary" target="_blank" rel="noopener" href="admin-insight.php?country=<?= urlencode($profile['slug']) ?>&amp;collection=gateway-guide">Import HTML</a><p class="help">Import the report to enable HTML editing. Save any changes on this page before opening the editor.</p></div>
                  <?php endif ?>
                  <button class="button-secondary remove-gateway-guide" type="button">Remove gateway guide</button>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="content-panel" id="panel-media" role="tabpanel" aria-labelledby="tab-media" data-content-panel="media" hidden>
      <div class="section">
        <p class="section-title">Media Section</p>
        <div class="grid">
          <div class="field">
            <label for="media_label">Media Label</label>
            <input id="media_label" name="media_label" value="<?= htmlspecialchars(textValue($translation, 'media_label'), ENT_QUOTES, 'UTF-8') ?>">
          </div>
          <div class="field">
            <label for="media_heading">Media Heading</label>
            <input id="media_heading" name="media_heading" value="<?= htmlspecialchars(textValue($translation, 'media_heading'), ENT_QUOTES, 'UTF-8') ?>">
          </div>
          <div class="field full">
            <label for="media_intro">Media Intro</label>
            <textarea id="media_intro" name="media_intro"><?= htmlspecialchars(textValue($translation, 'media_intro'), ENT_QUOTES, 'UTF-8') ?></textarea>
          </div>
          <div class="field full">
            <label for="media_empty">Empty State Message</label>
            <input id="media_empty" name="media_empty" value="<?= htmlspecialchars(textValue($translation, 'media_empty'), ENT_QUOTES, 'UTF-8') ?>">
          </div>
        </div>
      </div>

      <div class="section">
        <div class="section-header">
          <p class="section-title">Media Articles & Speeches</p>
          <button class="button-secondary" type="button" id="add-media">Add article</button>
        </div>
        <p class="muted">Menu Order controls the order in Articles &amp; Speeches. Lower numbers appear first. Save changes to apply the order.</p>
        <div class="service-list" id="media-list">
          <?php foreach ($mediaItems as $index => $item): ?>
            <div class="media-card" data-media-card>
              <div class="grid">
                <div class="field">
                  <label for="media_sort_order_<?= $index ?>">Menu Order</label>
                  <input id="media_sort_order_<?= $index ?>" name="media_sort_order[]" type="number" min="0" step="1" value="<?= (int) ($item['sort_order'] ?? ($index + 1)) ?>">
                </div>
                <div class="field">
                  <label for="media_slug_<?= $index ?>">Slug</label>
                  <input id="media_slug_<?= $index ?>" name="media_slug[]" value="<?= htmlspecialchars($item['slug'], ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="field">
                  <label for="media_title_<?= $index ?>">Title</label>
                  <input id="media_title_<?= $index ?>" name="media_title[]" value="<?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="field">
                  <label for="media_label_item_<?= $index ?>">Top Label</label>
                  <input id="media_label_item_<?= $index ?>" name="media_label_item[]" value="<?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="field">
                  <label for="media_link_<?= $index ?>">External Link</label>
                  <input id="media_link_<?= $index ?>" name="media_link[]" value="<?= htmlspecialchars($item['link'] ?? '', ENT_QUOTES, 'UTF-8') ?>" placeholder="https://... or /files/document.pdf">
                </div>
                <div class="field">
                  <label for="media_asset_<?= $index ?>">Upload PDF or Video</label>
                  <input id="media_asset_<?= $index ?>" name="media_asset[]" type="file" accept=".pdf,video/*">
                </div>
                <div class="field">
                  <label for="media_category_<?= $index ?>">Category</label>
                  <input id="media_category_<?= $index ?>" name="media_category[]" value="<?= htmlspecialchars($item['category'], ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="field">
                  <label for="media_author_<?= $index ?>">Author</label>
                  <input id="media_author_<?= $index ?>" name="media_author[]" value="<?= htmlspecialchars($item['author'], ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="field">
                  <label for="media_published_on_<?= $index ?>">Published On</label>
                  <input id="media_published_on_<?= $index ?>" name="media_published_on[]" value="<?= htmlspecialchars($item['published_on'], ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="field full">
                  <label for="media_subtitle_<?= $index ?>">Subtitle</label>
                  <textarea id="media_subtitle_<?= $index ?>" name="media_subtitle[]"><?= htmlspecialchars($item['subtitle'], ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <div class="field full">
                  <label for="media_asset_note_<?= $index ?>">Direct Link Behavior</label>
                  <input id="media_asset_note_<?= $index ?>" value="If you upload a PDF or video, the Media menu will link directly to that file." readonly>
                </div>
                <div class="field full">
                  <label for="media_excerpt_<?= $index ?>">Excerpt</label>
                  <textarea id="media_excerpt_<?= $index ?>" name="media_excerpt[]"><?= htmlspecialchars($item['excerpt'], ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <div class="field full">
                  <label for="media_body_html_<?= $index ?>">Article HTML</label>
                  <textarea id="media_body_html_<?= $index ?>" name="media_body_html[]" style="min-height: 360px; font-family: Menlo, Consolas, monospace;"><?= htmlspecialchars($item['body_html'], ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <button class="button-secondary remove-media" type="button">Remove article</button>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      </div>

      <div class="content-panel" id="panel-home-hero" role="tabpanel" aria-labelledby="tab-home" data-content-panel="home" hidden>
      <div class="section">
        <p class="section-title">Hero</p>
        <div class="grid">
          <div class="field full">
            <label for="hero_title">Hero Title</label>
            <input id="hero_title" name="hero_title" value="<?= htmlspecialchars(textValue($translation, 'hero_title'), ENT_QUOTES, 'UTF-8') ?>">
          </div>
          <div class="field full">
            <label for="hero_text">Hero Text</label>
            <textarea id="hero_text" name="hero_text"><?= htmlspecialchars(textValue($translation, 'hero_text'), ENT_QUOTES, 'UTF-8') ?></textarea>
          </div>
        </div>
      </div>
      </div>

      <div class="content-panel" id="panel-services" role="tabpanel" aria-labelledby="tab-services" data-content-panel="services" hidden>
      <div class="section">
        <div class="section-header">
          <p class="section-title">Services</p>
          <button class="button-secondary" type="button" id="add-service">Add service</button>
        </div>
        <div class="service-list" id="service-list">
          <?php foreach ($serviceCards as $index => $feature): ?>
            <div class="service-card" data-service-card>
              <div class="grid">
                <div class="field">
                  <label for="feature_sort_order_<?= $index ?>">Service <?= $index + 1 ?> Sort Order</label>
                  <input id="feature_sort_order_<?= $index ?>" name="feature_sort_order[]" type="number" min="0" step="1" value="<?= htmlspecialchars((string) ($feature['sort_order'] ?? ($index + 1)), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="field">
                  <label for="feature_title_<?= $index ?>">Service <?= $index + 1 ?> Title</label>
                  <input id="feature_title_<?= $index ?>" name="feature_title[]" value="<?= htmlspecialchars($feature['title'], ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="field">
                  <label for="feature_text_<?= $index ?>">Service <?= $index + 1 ?> Text</label>
                  <textarea id="feature_text_<?= $index ?>" name="feature_text[]"><?= htmlspecialchars($feature['text'], ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <button class="button-secondary remove-service" type="button">Remove service</button>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      </div>

      <div class="content-panel" id="panel-profile" role="tabpanel" aria-labelledby="tab-profile" data-content-panel="profile" hidden>
      <div class="section">
        <p class="section-title">Contact</p>
        <div class="grid">
          <div class="field">
            <label for="contact_label">Contact Label</label>
            <input id="contact_label" name="contact_label" value="<?= htmlspecialchars(textValue($translation, 'contact_label'), ENT_QUOTES, 'UTF-8') ?>">
          </div>
          <div class="field">
            <label for="contact_email">Contact Email</label>
            <input id="contact_email" name="contact_email" value="<?= htmlspecialchars(textValue($translation, 'contact_email'), ENT_QUOTES, 'UTF-8') ?>">
          </div>
          <div class="field full">
            <label for="contact_button">Contact Button</label>
            <input id="contact_button" name="contact_button" value="<?= htmlspecialchars(textValue($translation, 'contact_button'), ENT_QUOTES, 'UTF-8') ?>">
          </div>
        </div>
      </div>

      <div class="section">
        <p class="section-title">Biography</p>
        <div class="grid">
          <div class="field full">
            <label for="bio_heading">Bio Heading</label>
            <input id="bio_heading" name="bio_heading" value="<?= htmlspecialchars(textValue($translation, 'bio_heading'), ENT_QUOTES, 'UTF-8') ?>">
          </div>
          <div class="field full">
            <label for="bio_intro">Bio Intro</label>
            <textarea id="bio_intro" name="bio_intro"><?= htmlspecialchars(textValue($translation, 'bio_intro'), ENT_QUOTES, 'UTF-8') ?></textarea>
          </div>
          <div class="field full">
            <label for="bio_body">Bio Body</label>
            <textarea id="bio_body" name="bio_body"><?= htmlspecialchars(textValue($translation, 'bio_body'), ENT_QUOTES, 'UTF-8') ?></textarea>
          </div>
          <div class="field full">
            <label for="bio_footer">Bio Footer</label>
            <textarea id="bio_footer" name="bio_footer"><?= htmlspecialchars(textValue($translation, 'bio_footer'), ENT_QUOTES, 'UTF-8') ?></textarea>
          </div>
          <div class="field full">
            <label for="footer">Footer</label>
            <input id="footer" name="footer" value="<?= htmlspecialchars(textValue($translation, 'footer'), ENT_QUOTES, 'UTF-8') ?>">
          </div>
        </div>
      </div>
      </div>

      <input type="hidden" name="form_complete" value="1">
      <div class="actions">
        <p class="help">Changes are saved to the database with version history. All content sections in this form are saved together.</p>
        <button class="save-button" type="submit">Save changes</button>
      </div>
    </form>
  </div>
  <template id="service-template">
    <div class="service-card" data-service-card>
      <div class="grid">
        <div class="field">
          <label data-service-sort-order></label>
          <input name="feature_sort_order[]" type="number" min="0" step="1">
        </div>
        <div class="field">
          <label data-service-title></label>
          <input name="feature_title[]">
        </div>
        <div class="field">
          <label data-service-text></label>
          <textarea name="feature_text[]"></textarea>
        </div>
        <button class="button-secondary remove-service" type="button">Remove service</button>
      </div>
    </div>
  </template>
  <template id="region-template">
    <div class="simple-item" data-region-item>
      <div class="field">
        <label data-region-label></label>
        <input name="topics[]">
      </div>
      <button class="button-secondary remove-region" type="button">Remove region</button>
    </div>
  </template>
  <template id="media-template">
    <div class="media-card" data-media-card>
      <div class="grid">
        <div class="field">
          <label data-media-label="sort_order"></label>
          <input name="media_sort_order[]" type="number" min="0" step="1">
        </div>
        <div class="field">
          <label data-media-label="slug"></label>
          <input name="media_slug[]">
        </div>
        <div class="field">
          <label data-media-label="title"></label>
          <input name="media_title[]">
        </div>
        <div class="field">
          <label data-media-label="top_label"></label>
          <input name="media_label_item[]">
        </div>
        <div class="field">
          <label data-media-label="link"></label>
          <input name="media_link[]" placeholder="https://... or /files/document.pdf">
        </div>
        <div class="field">
          <label data-media-label="asset"></label>
          <input name="media_asset[]" type="file" accept=".pdf,video/*">
        </div>
        <div class="field">
          <label data-media-label="category"></label>
          <input name="media_category[]">
        </div>
        <div class="field">
          <label data-media-label="author"></label>
          <input name="media_author[]">
        </div>
        <div class="field">
          <label data-media-label="published_on"></label>
          <input name="media_published_on[]">
        </div>
        <div class="field full">
          <label data-media-label="subtitle"></label>
          <textarea name="media_subtitle[]"></textarea>
        </div>
        <div class="field full">
          <label data-media-label="asset_note"></label>
          <input value="If you upload a PDF or video, the Media menu will link directly to that file." readonly>
        </div>
        <div class="field full">
          <label data-media-label="excerpt"></label>
          <textarea name="media_excerpt[]"></textarea>
        </div>
        <div class="field full">
          <label data-media-label="body_html"></label>
          <textarea name="media_body_html[]" style="min-height: 360px; font-family: Menlo, Consolas, monospace;"></textarea>
        </div>
        <button class="button-secondary remove-media" type="button">Remove article</button>
      </div>
    </div>
  </template>
  <?php foreach (['region', 'sub_region'] as $taxonomyField): ?>
    <datalist id="profile-<?= $taxonomyField ?>-options">
      <?php foreach (array_unique(array_column(array_merge($countryProfiles, $gatewayGuides), $taxonomyField)) as $value): ?>
        <option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>"></option>
      <?php endforeach; ?>
    </datalist>
  <?php endforeach; ?>
  <template id="country-profile-template">
    <div class="media-card" data-country-profile-card>
      <input type="hidden" name="country_profile_slug[]" value="">
      <div class="grid">
        <div class="field"><label data-country-profile-label="country">Country</label><input name="country_profile_country[]" placeholder="Uganda"></div>
        <div class="field"><label data-country-profile-label="region">Region</label><input name="country_profile_region[]" list="profile-region-options" placeholder="Africa"></div>
        <div class="field"><label data-country-profile-label="sub_region">Sub-Region</label><input name="country_profile_sub_region[]" list="profile-sub_region-options" placeholder="East Africa"></div>
        <div class="field"><label data-country-profile-label="title">Profile Title</label><input name="country_profile_title[]" value="National Economic & Foreign Investment Assessment"></div>
        <div class="field full"><label data-country-profile-label="summary">Short Description / Summary</label><textarea name="country_profile_summary[]"></textarea></div>
        <div class="field"><label data-country-profile-label="pdf_link">Existing or External PDF Link</label><input name="country_profile_pdf_link[]" placeholder="https://... or /uploads/media/report.pdf"></div>
        <div class="field"><label data-country-profile-label="pdf">Upload PDF Report</label><input name="country_profile_pdf[]" type="file" accept="application/pdf,.pdf"></div>
        <button class="button-secondary remove-country-profile" type="button">Remove country profile</button>
      </div>
    </div>
  </template>
  <template id="gateway-guide-template">
    <div class="media-card" data-gateway-guide-card>
      <input type="hidden" name="gateway_guide_slug[]" value="">
      <div class="grid">
        <div class="field"><label data-gateway-guide-label="country">Country</label><input name="gateway_guide_country[]" placeholder="Uganda"></div>
        <div class="field"><label data-gateway-guide-label="region">Region</label><input name="gateway_guide_region[]" list="profile-region-options" placeholder="Africa"></div>
        <div class="field"><label data-gateway-guide-label="sub_region">Sub-Region</label><input name="gateway_guide_sub_region[]" list="profile-sub_region-options" placeholder="East Africa"></div>
        <div class="field"><label data-gateway-guide-label="title">Guide Title</label><input name="gateway_guide_title[]" value="Waverley Gateway Guide"></div>
        <div class="field full"><label data-gateway-guide-label="summary">Short Description / Summary</label><textarea name="gateway_guide_summary[]"></textarea></div>
        <div class="field"><label data-gateway-guide-label="pdf_link">Existing or External PDF Link</label><input name="gateway_guide_pdf_link[]" placeholder="https://... or /uploads/media/report.pdf"></div>
        <div class="field"><label data-gateway-guide-label="pdf">Upload PDF Report</label><input name="gateway_guide_pdf[]" type="file" accept="application/pdf,.pdf"></div>
        <button class="button-secondary remove-gateway-guide" type="button">Remove gateway guide</button>
      </div>
    </div>
  </template>
  <script>
    const contentTabs = document.querySelectorAll('[data-content-tab]');
    const contentPanels = document.querySelectorAll('[data-content-panel]');

    function selectContentTab(tabName, updateHash = true) {
      const selectedTab = Array.from(contentTabs).find((tab) => tab.dataset.contentTab === tabName) ?? contentTabs[0];
      if (!selectedTab) {
        return;
      }

      const selectedName = selectedTab.dataset.contentTab;
      contentTabs.forEach((tab) => {
        tab.setAttribute('aria-selected', String(tab === selectedTab));
      });
      contentPanels.forEach((panel) => {
        panel.hidden = panel.dataset.contentPanel !== selectedName;
      });

      if (updateHash) {
        history.replaceState(null, '', `#${selectedName}`);
      }
    }

    contentTabs.forEach((tab) => {
      tab.addEventListener('click', () => selectContentTab(tab.dataset.contentTab));
    });

    const initialTab = window.location.hash.slice(1);
    selectContentTab(initialTab, false);

    const serviceList = document.getElementById('service-list');
    const serviceTemplate = document.getElementById('service-template');
    const addServiceButton = document.getElementById('add-service');
    const regionList = document.getElementById('region-list');
    const regionTemplate = document.getElementById('region-template');
    const addRegionButton = document.getElementById('add-region');
    const mediaList = document.getElementById('media-list');
    const mediaTemplate = document.getElementById('media-template');
    const addMediaButton = document.getElementById('add-media');
    const countryProfileList = document.getElementById('country-profile-list');
    const countryProfileTemplate = document.getElementById('country-profile-template');
    const addCountryProfileButton = document.getElementById('add-country-profile');
    const gatewayGuideList = document.getElementById('gateway-guide-list');
    const gatewayGuideTemplate = document.getElementById('gateway-guide-template');
    const addGatewayGuideButton = document.getElementById('add-gateway-guide');

    function refreshServiceLabels() {
      const cards = serviceList.querySelectorAll('[data-service-card]');

      cards.forEach((card, index) => {
        const sortOrderLabel = card.querySelector('label[data-service-sort-order]') ?? card.querySelector('label[for^="feature_sort_order_"]');
        const titleLabel = card.querySelector('label[data-service-title]') ?? card.querySelector('label[for^="feature_title_"]');
        const textLabel = card.querySelector('label[data-service-text]') ?? card.querySelector('label[for^="feature_text_"]');
        const sortOrderInput = card.querySelector('input[name="feature_sort_order[]"]');
        const titleInput = card.querySelector('input[name="feature_title[]"]');
        const textInput = card.querySelector('textarea[name="feature_text[]"]');
        const number = index + 1;

        if (sortOrderLabel) {
          sortOrderLabel.textContent = `Service ${number} Sort Order`;
          sortOrderLabel.setAttribute('for', `feature_sort_order_${index}`);
        }

        if (titleLabel) {
          titleLabel.textContent = `Service ${number} Title`;
          titleLabel.setAttribute('for', `feature_title_${index}`);
        }

        if (textLabel) {
          textLabel.textContent = `Service ${number} Text`;
          textLabel.setAttribute('for', `feature_text_${index}`);
        }

        if (sortOrderInput) {
          sortOrderInput.id = `feature_sort_order_${index}`;
          if (sortOrderInput.value === '') {
            sortOrderInput.value = String(number);
          }
        }

        if (titleInput) {
          titleInput.id = `feature_title_${index}`;
        }

        if (textInput) {
          textInput.id = `feature_text_${index}`;
        }
      });
    }

    function refreshMediaLabels() {
      const cards = mediaList.querySelectorAll('[data-media-card]');

      cards.forEach((card, index) => {
        const fields = {
          sort_order: ['Menu Order', 'input[name="media_sort_order[]"]', 'media_sort_order_'],
          slug: ['Slug', 'input[name="media_slug[]"]', 'media_slug_'],
          title: ['Title', 'input[name="media_title[]"]', 'media_title_'],
          top_label: ['Top Label', 'input[name="media_label_item[]"]', 'media_label_item_'],
          link: ['External Link', 'input[name="media_link[]"]', 'media_link_'],
          asset: ['Upload PDF or Video', 'input[name="media_asset[]"]', 'media_asset_'],
          category: ['Category', 'input[name="media_category[]"]', 'media_category_'],
          author: ['Author', 'input[name="media_author[]"]', 'media_author_'],
          published_on: ['Published On', 'input[name="media_published_on[]"]', 'media_published_on_'],
          subtitle: ['Subtitle', 'textarea[name="media_subtitle[]"]', 'media_subtitle_'],
          asset_note: ['Direct Link Behavior', 'input[readonly]', 'media_asset_note_'],
          excerpt: ['Excerpt', 'textarea[name="media_excerpt[]"]', 'media_excerpt_'],
          body_html: ['Article HTML', 'textarea[name="media_body_html[]"]', 'media_body_html_']
        };

        Object.entries(fields).forEach(([key, config]) => {
          const label = card.querySelector(`[data-media-label="${key}"]`) ?? card.querySelector(`label[for^="${config[2]}"]`);
          const input = card.querySelector(config[1]);
          if (label) {
            label.textContent = config[0];
            label.setAttribute('for', `${config[2]}${index}`);
          }
          if (input) {
            input.id = `${config[2]}${index}`;
            if (key === 'sort_order' && input.value === '') {
              const existingOrders = Array.from(cards, (existingCard) => Number(existingCard.querySelector('input[name="media_sort_order[]"]')?.value || 0));
              input.value = String(Math.max(0, ...existingOrders) + 1);
            }
          }
        });
      });
    }

    function refreshRegionLabels() {
      const items = regionList.querySelectorAll('[data-region-item]');

      items.forEach((item, index) => {
        const label = item.querySelector('label[data-region-label]') ?? item.querySelector('label[for^="topic_"]');
        const input = item.querySelector('input[name="topics[]"]');

        if (label) {
          label.textContent = `Region ${index + 1}`;
          label.setAttribute('for', `topic_${index}`);
        }

        if (input) {
          input.id = `topic_${index}`;
        }
      });
    }

    function refreshCountryProfileLabels() {
      const cards = countryProfileList.querySelectorAll('[data-country-profile-card]');
      const fields = {
        country: ['Country', 'input[name="country_profile_country[]"]'],
        region: ['Region', 'input[name="country_profile_region[]" list="profile-region-options"]'],
        sub_region: ['Sub-Region', 'input[name="country_profile_sub_region[]" list="profile-sub_region-options"]'],
        title: ['Profile Title', 'input[name="country_profile_title[]"]'],
        summary: ['Short Description / Summary', 'textarea[name="country_profile_summary[]"]'],
        pdf_link: ['Existing or External PDF Link', 'input[name="country_profile_pdf_link[]"]'],
        pdf: ['Upload PDF Report', 'input[name="country_profile_pdf[]"]']
      };

      cards.forEach((card, index) => {
        Object.entries(fields).forEach(([key, config]) => {
          const id = `country_profile_${key}_${index}`;
          const label = card.querySelector(`[data-country-profile-label="${key}"]`) ?? card.querySelector(`label[for^="country_profile_${key}_"]`);
          const input = card.querySelector(config[1]);
          if (label) {
            label.textContent = config[0];
            label.setAttribute('for', id);
          }
          if (input) {
            input.id = id;
          }
        });
      });
    }


    function refreshGatewayGuideLabels() {
      const cards = gatewayGuideList.querySelectorAll('[data-gateway-guide-card]');
      const fields = {
        country: ['Country', 'input[name="gateway_guide_country[]"]'],
        region: ['Region', 'input[name="gateway_guide_region[]" list="profile-region-options"]'],
        sub_region: ['Sub-Region', 'input[name="gateway_guide_sub_region[]" list="profile-sub_region-options"]'],
        title: ['Guide Title', 'input[name="gateway_guide_title[]"]'],
        summary: ['Short Description / Summary', 'textarea[name="gateway_guide_summary[]"]'],
        pdf_link: ['Existing or External PDF Link', 'input[name="gateway_guide_pdf_link[]"]'],
        pdf: ['Upload PDF Report', 'input[name="gateway_guide_pdf[]"]']
      };

      cards.forEach((card, index) => {
        Object.entries(fields).forEach(([key, config]) => {
          const id = `gateway_guide_${key}_${index}`;
          const label = card.querySelector(`[data-gateway-guide-label="${key}"]`) ?? card.querySelector(`label[for^="gateway_guide_${key}_"]`);
          const input = card.querySelector(config[1]);
          if (label) {
            label.textContent = config[0];
            label.setAttribute('for', id);
          }
          if (input) {
            input.id = id;
          }
        });
      });
    }

    addServiceButton.addEventListener('click', () => {
      const fragment = serviceTemplate.content.cloneNode(true);
      serviceList.appendChild(fragment);
      refreshServiceLabels();
    });

    addRegionButton.addEventListener('click', () => {
      const fragment = regionTemplate.content.cloneNode(true);
      regionList.appendChild(fragment);
      refreshRegionLabels();
    });

    addMediaButton.addEventListener('click', () => {
      const fragment = mediaTemplate.content.cloneNode(true);
      mediaList.appendChild(fragment);
      refreshMediaLabels();
    });

    addCountryProfileButton.addEventListener('click', () => {
      countryProfileList.appendChild(countryProfileTemplate.content.cloneNode(true));
      refreshCountryProfileLabels();
    });
    addGatewayGuideButton.addEventListener('click', () => {
      gatewayGuideList.appendChild(gatewayGuideTemplate.content.cloneNode(true));
      refreshGatewayGuideLabels();
    });

    serviceList.addEventListener('click', (event) => {
      const button = event.target.closest('.remove-service');
      if (!button) {
        return;
      }

      const cards = serviceList.querySelectorAll('[data-service-card]');
      if (cards.length === 1) {
        const card = cards[0];
        const sortOrderInput = card.querySelector('input[name="feature_sort_order[]"]');
        const titleInput = card.querySelector('input[name="feature_title[]"]');
        const textInput = card.querySelector('textarea[name="feature_text[]"]');
        if (sortOrderInput) {
          sortOrderInput.value = '1';
        }
        if (titleInput) {
          titleInput.value = '';
        }
        if (textInput) {
          textInput.value = '';
        }
        return;
      }

      button.closest('[data-service-card]')?.remove();
      refreshServiceLabels();
    });

    regionList.addEventListener('click', (event) => {
      const button = event.target.closest('.remove-region');
      if (!button) {
        return;
      }

      const items = regionList.querySelectorAll('[data-region-item]');
      if (items.length === 1) {
        const input = items[0].querySelector('input[name="topics[]"]');
        if (input) {
          input.value = '';
        }
        return;
      }

      button.closest('[data-region-item]')?.remove();
      refreshRegionLabels();
    });

    mediaList.addEventListener('click', (event) => {
      const button = event.target.closest('.remove-media');
      if (!button) {
        return;
      }

      const cards = mediaList.querySelectorAll('[data-media-card]');
      if (cards.length === 1) {
        cards[0].querySelectorAll('input, textarea').forEach((field) => {
          field.value = '';
        });
        return;
      }

      button.closest('[data-media-card]')?.remove();
      refreshMediaLabels();
    });

    countryProfileList.addEventListener('click', (event) => {
      const button = event.target.closest('.remove-country-profile');
      if (!button) {
        return;
      }

      const cards = countryProfileList.querySelectorAll('[data-country-profile-card]');
      if (cards.length === 1) {
        cards[0].querySelectorAll('input, textarea').forEach((field) => { field.value = ''; });
        return;
      }

      button.closest('[data-country-profile-card]')?.remove();
      refreshCountryProfileLabels();
    });

    gatewayGuideList.addEventListener('click', (event) => {
      const button = event.target.closest('.remove-gateway-guide');
      if (!button) {
        return;
      }

      const cards = gatewayGuideList.querySelectorAll('[data-gateway-guide-card]');
      if (cards.length === 1) {
        cards[0].querySelectorAll('input, textarea').forEach((field) => { field.value = ''; });
        return;
      }

      button.closest('[data-gateway-guide-card]')?.remove();
      refreshGatewayGuideLabels();
    });

    document.querySelectorAll('form').forEach((form) => {
      form.addEventListener('formdata', (event) => {
        const data = event.formData;
        const payload = Object.create(null);
        const entries = Array.from(data.entries());
        for (const [name, value] of entries) {
          if (value instanceof File) continue;
          if (name.endsWith('[]')) {
            const key = name.slice(0, -2);
            (payload[key] ??= []).push(value);
          } else {
            payload[name] = value;
          }
          data.delete(name);
        }
        const indexes = Object.create(null);
        for (const [name, value] of entries) {
          if (!(value instanceof File)) continue;
          data.delete(name);
          const index = indexes[name] ?? 0;
          indexes[name] = index + 1;
          if (value.name !== '') data.append(name.replace(/\[\]$/, `[${index}]`), value);
        }
        data.set('content_payload', JSON.stringify(payload));
      });
    });

    refreshServiceLabels();
    refreshRegionLabels();
    refreshMediaLabels();
    refreshCountryProfileLabels();
    refreshGatewayGuideLabels();
  </script>
</body>
</html>
