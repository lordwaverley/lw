<?php

declare(strict_types=1);

require_once __DIR__ . '/database.php';
const MEDIA_UPLOAD_DIRECTORY = __DIR__ . '/uploads/media';
const MEDIA_UPLOAD_PUBLIC_PATH = '/uploads/media';
const MEDIA_UPLOAD_EXTENSIONS = ['pdf', 'mp4', 'mov', 'm4v', 'webm', 'ogv'];
const COUNTRY_PROFILE_UPLOAD_EXTENSIONS = ['pdf'];
const GEOLOCATION_API_URL = 'https://api.ipgeolocation.io/ipgeo';
const GEOLOCATION_API_KEY = 'eb5a8f5077894c7696edd74e524fe362';

function ensureVisitorSessionStarted(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
}

function detectOriginCountry(): array
{
    $ipAddress = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($ipAddress === '') {
        return [];
    }

    $query = http_build_query([
        'apiKey' => GEOLOCATION_API_KEY,
        'ip' => $ipAddress,
        'lang' => 'en',
        'fields' => '*',
        'excludes' => '',
    ]);

    $responseBody = null;

    if (function_exists('curl_init')) {
        $handle = curl_init(GEOLOCATION_API_URL . '?' . $query);
        if ($handle !== false) {
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ]);

            $result = curl_exec($handle);
            if (is_string($result) && curl_errno($handle) === 0) {
                $responseBody = $result;
            }

            curl_close($handle);
        }
    }

    if ($responseBody === null) {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 5,
                'header' => "Accept: application/json\r\n",
            ],
        ]);

        $fallbackResponse = @file_get_contents(GEOLOCATION_API_URL . '?' . $query, false, $context);
        if (is_string($fallbackResponse)) {
            $responseBody = $fallbackResponse;
        }
    }

    if (!is_string($responseBody) || trim($responseBody) === '') {
        return [];
    }

    $decodedLocation = json_decode($responseBody, true);
    if (!is_array($decodedLocation)) {
        return [];
    }

    $countryCode = strtoupper(trim((string) ($decodedLocation['country_code2'] ?? '')));
    if ($countryCode === '') {
        return [];
    }

    return [
        'origin_country' => strtolower($countryCode),
        'origin_code' => $countryCode,
        'origin_name' => trim((string) ($decodedLocation['country_name'] ?? '')),
        'origin_languages' => trim((string) ($decodedLocation['languages'] ?? '')),
    ];
}

function detectOriginCountryOnce(): array
{
    ensureVisitorSessionStarted();

    if (!isset($_SESSION['origin_country']) || !is_string($_SESSION['origin_country']) || $_SESSION['origin_country'] === '') {
        $originData = detectOriginCountry();
        if ($originData !== []) {
            foreach ($originData as $key => $value) {
                $_SESSION[$key] = $value;
            }
        }
    }

    $originCountry = trim((string) ($_SESSION['origin_country'] ?? ''));
    if ($originCountry === '') {
        return [];
    }

    return [
        'origin_country' => strtolower($originCountry),
        'origin_code' => strtoupper(trim((string) ($_SESSION['origin_code'] ?? $originCountry))),
        'origin_name' => trim((string) ($_SESSION['origin_name'] ?? '')),
        'origin_languages' => trim((string) ($_SESSION['origin_languages'] ?? '')),
    ];
}

function loadContent(): array
{
    return loadDatabaseContent();
}

function saveContent(array $content): void
{
    saveDatabaseContent($content);
}

function getLanguages(array $content): array
{
    $languages = $content['languages'] ?? [];
    if (!is_array($languages)) {
        return [];
    }

    $normalized = [];
    foreach ($languages as $language) {
        if (!is_array($language)) {
            continue;
        }

        $code = normalizeLanguageCode((string) ($language['code'] ?? ''));
        if ($code === '') {
            continue;
        }

        $normalized[] = [
            'code' => $code,
            'label' => trim((string) ($language['label'] ?? strtoupper($code))),
            'dir' => (($language['dir'] ?? 'ltr') === 'rtl') ? 'rtl' : 'ltr',
            'show_on_dropdown' => !array_key_exists('show_on_dropdown', $language) || (bool) $language['show_on_dropdown'],
            'live_language' => !array_key_exists('live_language', $language) || (bool) $language['live_language'],
        ];
    }

    return $normalized;
}

function getLanguageMap(array $content): array
{
    $map = [];

    foreach (getLanguages($content) as $language) {
        if (!isset($language['code'])) {
            continue;
        }

        $map[$language['code']] = $language;
    }

    return $map;
}

function getLanguageAutonym(string $code, ?string $fallbackLabel = null): string
{
    static $autonyms = [
        'ar' => 'العربية',
        'de' => 'Deutsch',
        'en' => 'English',
        'es' => 'Español',
        'fa' => 'فارسی',
        'fr' => 'Français',
        'it' => 'Italiano',
        'ja' => '日本語',
        'ko' => '한국어',
        'pt' => 'Português',
        'ru' => 'Русский',
        'tr' => 'Türkçe',
        'uk' => 'Українська',
        'zh' => '中文',
    ];

    $normalizedCode = normalizeLanguageCode($code);
    if ($normalizedCode !== '' && isset($autonyms[$normalizedCode])) {
        return $autonyms[$normalizedCode];
    }

    $primaryCode = strtok($normalizedCode, '-');
    if ($primaryCode !== false && isset($autonyms[$primaryCode])) {
        return $autonyms[$primaryCode];
    }

    $label = trim((string) $fallbackLabel);
    return $label !== '' ? $label : strtoupper($normalizedCode);
}

function normalizeLanguageCode(string $code): string
{
    $code = strtolower(trim(str_replace('_', '-', $code)));
    return preg_replace('/[^a-z0-9-]+/', '', $code) ?? '';
}

function resolveBrowserLanguage(array $content, ?string $browserLanguageHeader): ?string
{
    if ($browserLanguageHeader === null || trim($browserLanguageHeader) === '') {
        return null;
    }

    $languages = getLiveLanguageMap($content);
    if ($languages === []) {
        return null;
    }

    foreach (explode(',', $browserLanguageHeader) as $entry) {
        $candidate = normalizeLanguageCode((string) preg_replace('/;.*$/', '', trim($entry)));
        if ($candidate === '') {
            continue;
        }

        if (isset($languages[$candidate])) {
            return $candidate;
        }

        $primary = strtok($candidate, '-');
        if ($primary !== false && isset($languages[$primary])) {
            return $primary;
        }
    }

    return null;
}

function resolveGeolocationLanguage(array $content, array $originData): ?string
{
    $languages = getLiveLanguageMap($content);
    if ($languages === []) {
        return null;
    }

    $originLanguages = trim((string) ($originData['origin_languages'] ?? ''));
    if ($originLanguages !== '') {
        foreach (explode(',', $originLanguages) as $entry) {
            $candidate = normalizeLanguageCode($entry);
            if ($candidate === '') {
                continue;
            }

            if (isset($languages[$candidate])) {
                return $candidate;
            }

            $primary = strtok($candidate, '-');
            if ($primary !== false && isset($languages[$primary])) {
                return $primary;
            }
        }
    }

    $countryCode = strtoupper(trim((string) ($originData['origin_code'] ?? '')));
    $countryToLanguage = [
        'BR' => 'pt',
        'PT' => 'pt',
        'AO' => 'pt',
        'MZ' => 'pt',
        'GW' => 'pt',
        'CV' => 'pt',
        'ST' => 'pt',
        'TL' => 'pt',
        'ES' => 'es',
        'MX' => 'es',
        'AR' => 'es',
        'CO' => 'es',
        'CL' => 'es',
        'PE' => 'es',
        'UY' => 'es',
        'PY' => 'es',
        'BO' => 'es',
        'VE' => 'es',
        'EC' => 'es',
        'GT' => 'es',
        'SV' => 'es',
        'HN' => 'es',
        'NI' => 'es',
        'CR' => 'es',
        'PA' => 'es',
        'DO' => 'es',
        'CU' => 'es',
        'GQ' => 'es',
        'FR' => 'fr',
        'BE' => 'fr',
        'MC' => 'fr',
        'SN' => 'fr',
        'CI' => 'fr',
        'CM' => 'fr',
        'DE' => 'de',
        'AT' => 'de',
        'CH' => 'de',
        'LI' => 'de',
        'IT' => 'it',
        'SM' => 'it',
        'VA' => 'it',
        'TR' => 'tr',
        'RU' => 'ru',
        'BY' => 'ru',
        'KZ' => 'ru',
        'KG' => 'ru',
        'UA' => 'uk',
        'AE' => 'ar',
        'SA' => 'ar',
        'QA' => 'ar',
        'KW' => 'ar',
        'OM' => 'ar',
        'BH' => 'ar',
        'JO' => 'ar',
        'EG' => 'ar',
        'DZ' => 'ar',
        'MA' => 'ar',
        'TN' => 'ar',
        'IQ' => 'ar',
        'LB' => 'ar',
        'SY' => 'ar',
        'YE' => 'ar',
        'IR' => 'fa',
        'AF' => 'fa',
        'CN' => 'zh',
        'TW' => 'zh',
        'HK' => 'zh',
        'MO' => 'zh',
        'JP' => 'ja',
        'KR' => 'ko',
    ];

    $mappedLanguage = $countryToLanguage[$countryCode] ?? null;
    if ($mappedLanguage !== null && isset($languages[$mappedLanguage])) {
        return $mappedLanguage;
    }

    return null;
}

function resolveLanguage(
    array $content,
    ?string $requestedCode,
    ?string $browserLanguageHeader = null,
    array $originData = []
): string
{
    $default = $content['defaultLanguage'] ?? 'en';
    $languages = getLanguageMap($content);
    $liveLanguages = getLiveLanguageMap($content);
    $requestedCode = $requestedCode !== null ? normalizeLanguageCode($requestedCode) : null;

    if ($requestedCode !== null && isset($liveLanguages[$requestedCode])) {
        return $requestedCode;
    }

    $browserLanguage = resolveBrowserLanguage($content, $browserLanguageHeader);
    if ($browserLanguage !== null) {
        return $browserLanguage;
    }

    $geolocationLanguage = resolveGeolocationLanguage($content, $originData);
    if ($geolocationLanguage !== null) {
        return $geolocationLanguage;
    }

    return isset($languages[$default]) ? $default : (array_key_first($languages) ?: 'en');
}

function resolveConfiguredLanguage(array $content, ?string $requestedCode): string
{
    $default = $content['defaultLanguage'] ?? 'en';
    $languages = getLanguageMap($content);
    $requestedCode = $requestedCode !== null ? normalizeLanguageCode($requestedCode) : null;

    if ($requestedCode !== null && isset($languages[$requestedCode])) {
        return $requestedCode;
    }

    return isset($languages[$default]) ? $default : (array_key_first($languages) ?: 'en');
}

function getLiveLanguageMap(array $content): array
{
    $map = [];

    foreach (getLanguages($content) as $language) {
        if (($language['live_language'] ?? true) !== true) {
            continue;
        }

        $map[$language['code']] = $language;
    }

    return $map;
}

function getDropdownLanguages(array $content): array
{
    $languages = [];

    foreach (getLanguages($content) as $language) {
        if (($language['show_on_dropdown'] ?? true) !== true) {
            continue;
        }

        $languages[] = $language;
    }

    return $languages;
}

function updateLanguage(array $content, string $languageCode, array $updates): array
{
    $languageCode = normalizeLanguageCode($languageCode);
    $languages = getLanguages($content);

    foreach ($languages as $index => $language) {
        if (($language['code'] ?? '') !== $languageCode) {
            continue;
        }

        $languages[$index] = [
            'code' => $languageCode,
            'label' => trim((string) ($updates['label'] ?? $language['label'] ?? strtoupper($languageCode))),
            'dir' => (($updates['dir'] ?? $language['dir'] ?? 'ltr') === 'rtl') ? 'rtl' : 'ltr',
            'show_on_dropdown' => array_key_exists('show_on_dropdown', $updates)
                ? (bool) $updates['show_on_dropdown']
                : (bool) ($language['show_on_dropdown'] ?? true),
            'live_language' => array_key_exists('live_language', $updates)
                ? (bool) $updates['live_language']
                : (bool) ($language['live_language'] ?? true),
        ];

        $content['languages'] = $languages;
        return $content;
    }

    return $content;
}

function getTranslation(array $content, string $languageCode): array
{
    return $content['translations'][$languageCode] ?? [];
}

function textValue(array $source, string $key, string $fallback = ''): string
{
    $value = $source[$key] ?? $fallback;
    return is_string($value) ? trim($value) : $fallback;
}

function translationTextValue(array $translation, array $defaultTranslation, string $key, string $fallback = ''): string
{
    $value = textValue($translation, $key, '');
    if ($value !== '') {
        return $value;
    }

    $defaultValue = textValue($defaultTranslation, $key, '');
    if ($defaultValue !== '') {
        return $defaultValue;
    }

    return $fallback;
}

function translationTopicList(array $translation, array $defaultTranslation): array
{
    $topics = topicList($translation);
    $hasTranslationTopic = false;

    foreach ($topics as $topic) {
        if ($topic !== '') {
            $hasTranslationTopic = true;
            break;
        }
    }

    if ($hasTranslationTopic) {
        return $topics;
    }

    return topicList($defaultTranslation);
}

function translationFeatureList(array $translation, array $defaultTranslation): array
{
    $translationFeatures = featureList($translation);
    $defaultFeatures = featureList($defaultTranslation);
    $max = max(count($translationFeatures), count($defaultFeatures), 1);
    $merged = [];

    for ($i = 0; $i < $max; $i++) {
        $translated = $translationFeatures[$i] ?? ['title' => '', 'text' => '', 'sort_order' => $i + 1];
        $default = $defaultFeatures[$i] ?? ['title' => '', 'text' => '', 'sort_order' => $i + 1];

        $title = trim((string) ($translated['title'] ?? ''));
        $text = trim((string) ($translated['text'] ?? ''));

        $merged[] = [
            'title' => $title !== '' ? $title : (string) ($default['title'] ?? ''),
            'text' => $text !== '' ? $text : (string) ($default['text'] ?? ''),
            'sort_order' => (int) ($translated['sort_order'] ?? $default['sort_order'] ?? ($i + 1)),
        ];
    }

    return $merged;
}

function listValue(array $source, string $key, int $size): array
{
    $values = $source[$key] ?? [];
    if (!is_array($values)) {
        $values = [];
    }

    $normalized = [];
    for ($i = 0; $i < $size; $i++) {
        $normalized[] = isset($values[$i]) && is_string($values[$i]) ? trim($values[$i]) : '';
    }

    return $normalized;
}

function topicList(array $source): array
{
    $topics = $source['topics'] ?? [];
    if (!is_array($topics)) {
        $topics = [];
    }

    $normalized = [];
    foreach ($topics as $topic) {
        if (!is_string($topic)) {
            continue;
        }

        $normalized[] = trim($topic);
    }

    if ($normalized === []) {
        $normalized[] = '';
    }

    return $normalized;
}

function featureList(array $source): array
{
    $features = $source['features'] ?? [];
    if (!is_array($features)) {
        $features = [];
    }

    $normalized = [];
    $count = max(1, count($features));
    for ($i = 0; $i < $count; $i++) {
        $feature = $features[$i] ?? [];
        $sortOrder = $i + 1;

        if (is_array($feature) && array_key_exists('sort_order', $feature)) {
            $candidate = filter_var($feature['sort_order'], FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0],
            ]);
            if ($candidate !== false) {
                $sortOrder = (int) $candidate;
            }
        }

        $normalized[] = [
            'title' => is_array($feature) && isset($feature['title']) && is_string($feature['title'])
                ? trim($feature['title'])
                : '',
            'text' => is_array($feature) && isset($feature['text']) && is_string($feature['text'])
                ? trim($feature['text'])
                : '',
            'sort_order' => $sortOrder,
        ];
    }

    usort($normalized, static function (array $left, array $right): int {
        $leftOrder = (int) ($left['sort_order'] ?? 0);
        $rightOrder = (int) ($right['sort_order'] ?? 0);

        if ($leftOrder === $rightOrder) {
            return 0;
        }

        return $leftOrder <=> $rightOrder;
    });

    return $normalized;
}

function mediaItemList(array $content): array
{
    $items = $content['media_items'] ?? [];
    if (!is_array($items)) {
        return [];
    }

    $normalized = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }

        $slug = isset($item['slug']) && is_string($item['slug']) ? trim($item['slug']) : '';
        $title = isset($item['title']) && is_string($item['title']) ? trim($item['title']) : '';
        if ($slug === '' || $title === '') {
            continue;
        }

        $sortOrder = filter_var($item['sort_order'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0],
        ]);

        $normalized[] = [
            'slug' => $slug,
            'title' => $title,
            'sort_order' => $sortOrder !== false ? (int) $sortOrder : count($normalized) + 1,
            'label' => isset($item['label']) && is_string($item['label']) ? trim($item['label']) : '',
            'link' => sanitizeMediaLink(isset($item['link']) && is_string($item['link']) ? $item['link'] : ''),
            'subtitle' => isset($item['subtitle']) && is_string($item['subtitle']) ? trim($item['subtitle']) : '',
            'excerpt' => isset($item['excerpt']) && is_string($item['excerpt']) ? trim($item['excerpt']) : '',
            'author' => isset($item['author']) && is_string($item['author']) ? trim($item['author']) : '',
            'published_on' => isset($item['published_on']) && is_string($item['published_on']) ? trim($item['published_on']) : '',
            'category' => isset($item['category']) && is_string($item['category']) ? trim($item['category']) : '',
            'body_html' => isset($item['body_html']) && is_string($item['body_html']) ? trim($item['body_html']) : '',
        ];
    }

    usort($normalized, static fn(array $left, array $right): int => $left['sort_order'] <=> $right['sort_order']);

    return $normalized;
}

function ensureMediaUploadDirectory(): void
{
    if (is_dir(MEDIA_UPLOAD_DIRECTORY)) {
        return;
    }

    if (!mkdir(MEDIA_UPLOAD_DIRECTORY, 0775, true) && !is_dir(MEDIA_UPLOAD_DIRECTORY)) {
        throw new RuntimeException('Unable to create the media upload folder.');
    }
}

function sanitizeUploadBaseName(string $value): string
{
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
    $value = trim($value, '-');

    return $value !== '' ? $value : 'media-file';
}

function uploadedMediaLinksByIndex(array $files, array $slugs = [], array $titles = []): array
{
    $entries = $files['media_asset'] ?? null;
    if (!is_array($entries) || !isset($entries['error']) || !is_array($entries['error'])) {
        return [];
    }

    ensureMediaUploadDirectory();

    $links = [];
    foreach ($entries['error'] as $index => $error) {
        $errorCode = (int) $error;
        if ($errorCode === UPLOAD_ERR_NO_FILE) {
            continue;
        }

        if ($errorCode !== UPLOAD_ERR_OK) {
            throw new RuntimeException('One of the media uploads could not be saved. Please try again.');
        }

        $tmpName = (string) ($entries['tmp_name'][$index] ?? '');
        $originalName = (string) ($entries['name'][$index] ?? '');
        if ($tmpName === '' || $originalName === '' || !is_uploaded_file($tmpName)) {
            throw new RuntimeException('One of the uploaded media files is invalid.');
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($extension, MEDIA_UPLOAD_EXTENSIONS, true)) {
            throw new RuntimeException('Only PDF and common video files can be uploaded for media items.');
        }

        $baseNameSource = (string) ($slugs[$index] ?? '');
        if (trim($baseNameSource) === '') {
            $baseNameSource = (string) ($titles[$index] ?? $originalName);
        }

        $fileName = sprintf(
            '%s-%s.%s',
            sanitizeUploadBaseName($baseNameSource),
            bin2hex(random_bytes(4)),
            $extension
        );

        $destination = MEDIA_UPLOAD_DIRECTORY . '/' . $fileName;
        if (!move_uploaded_file($tmpName, $destination)) {
            throw new RuntimeException('Unable to move one of the uploaded media files.');
        }

        $links[$index] = MEDIA_UPLOAD_PUBLIC_PATH . '/' . $fileName;
    }

    return $links;
}

function mediaItemBySlug(array $content, string $slug): ?array
{
    foreach (mediaItemList($content) as $item) {
        if ($item['slug'] === $slug) {
            return $item;
        }
    }

    return null;
}

function articleTableOfContents(string $html): array
{
    if ($html === '') {
        return [];
    }

    $matches = [];
    preg_match_all('/<h2[^>]*id="([^"]+)"[^>]*>(.*?)<\/h2>/is', $html, $matches, PREG_SET_ORDER);

    $items = [];
    foreach ($matches as $match) {
        $id = trim(html_entity_decode(strip_tags((string) ($match[1] ?? '')), ENT_QUOTES, 'UTF-8'));
        $label = trim(html_entity_decode(strip_tags((string) ($match[2] ?? '')), ENT_QUOTES, 'UTF-8'));
        if ($id === '' || $label === '') {
            continue;
        }

        $items[] = [
            'id' => $id,
            'label' => $label,
        ];
    }

    return $items;
}

function sanitizePostedMediaItems(array $posted, array $files = []): array
{
    $sortOrders = is_array($posted['media_sort_order'] ?? null) ? $posted['media_sort_order'] : [];
    $slugs = $posted['media_slug'] ?? [];
    $titles = $posted['media_title'] ?? [];
    $labels = $posted['media_label_item'] ?? [];
    $links = $posted['media_link'] ?? [];
    $subtitles = $posted['media_subtitle'] ?? [];
    $excerpts = $posted['media_excerpt'] ?? [];
    $authors = $posted['media_author'] ?? [];
    $dates = $posted['media_published_on'] ?? [];
    $categories = $posted['media_category'] ?? [];
    $bodies = $posted['media_body_html'] ?? [];

    $collections = [$slugs, $titles, $labels, $links, $subtitles, $excerpts, $authors, $dates, $categories, $bodies];
    foreach ($collections as &$collection) {
        if (!is_array($collection)) {
            $collection = [];
        }
    }
    unset($collection);

    $uploadedLinks = uploadedMediaLinksByIndex($files, $slugs, $titles);

    $count = max(
        count($slugs),
        count($titles),
        count($labels),
        count($links),
        count($subtitles),
        count($excerpts),
        count($authors),
        count($dates),
        count($categories),
        count($bodies)
    );

    $items = [];
    for ($i = 0; $i < $count; $i++) {
        $title = trim((string) ($titles[$i] ?? ''));
        $slug = trim((string) ($slugs[$i] ?? ''));
        $slug = $slug !== '' ? $slug : slugify($title);
        $body = trim((string) ($bodies[$i] ?? ''));

        if ($title === '' && $body === '') {
            continue;
        }

        if ($slug === '' || $title === '') {
            continue;
        }

        $items[] = [
            'slug' => $slug,
            'title' => $title,
            'sort_order' => $sortOrders[$i] ?? ($i + 1),
            'label' => trim((string) ($labels[$i] ?? '')),
            'link' => $uploadedLinks[$i] ?? sanitizeMediaLink((string) ($links[$i] ?? '')),
            'subtitle' => trim((string) ($subtitles[$i] ?? '')),
            'excerpt' => trim((string) ($excerpts[$i] ?? '')),
            'author' => trim((string) ($authors[$i] ?? '')),
            'published_on' => trim((string) ($dates[$i] ?? '')),
            'category' => trim((string) ($categories[$i] ?? '')),
            'body_html' => $body,
        ];
    }

    return mediaItemList(['media_items' => $items]);
}

function countryProfileList(array $content, string $collection = 'country_profiles'): array
{
    $profiles = $content[$collection] ?? [];
    if (!is_array($profiles)) {
        return [];
    }

    $normalized = [];
    foreach ($profiles as $profile) {
        if (!is_array($profile)) {
            continue;
        }

        $country = trim((string) ($profile['country'] ?? ''));
        if ($country === '') {
            continue;
        }

        $normalized[] = [
            'slug' => trim((string) ($profile['slug'] ?? slugify($country))),
            'country' => $country,
            'region' => trim((string) ($profile['region'] ?? '')),
            'sub_region' => trim((string) ($profile['sub_region'] ?? '')),
            'title' => trim((string) ($profile['title'] ?? '')),
            'summary' => trim((string) ($profile['summary'] ?? '')),
            'pdf_link' => sanitizeMediaLink((string) ($profile['pdf_link'] ?? '')),
        ];
    }

    usort($normalized, static fn (array $left, array $right): int => strcasecmp($left['country'], $right['country']));
    return $normalized;
}

function uploadedCountryProfileLinksByIndex(array $files, array $countries = [], string $prefix = 'country_profile'): array
{
    $entries = $files[$prefix . '_pdf'] ?? null;
    if (!is_array($entries) || !isset($entries['error']) || !is_array($entries['error'])) {
        return [];
    }

    ensureMediaUploadDirectory();
    $reportLabel = $prefix === 'gateway_guide' ? 'gateway guide' : 'country profile';
    $links = [];

    foreach ($entries['error'] as $index => $error) {
        $errorCode = (int) $error;
        if ($errorCode === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($errorCode !== UPLOAD_ERR_OK) {
            throw new RuntimeException('One of the ' . $reportLabel . ' uploads could not be saved. Please try again.');
        }

        $tmpName = (string) ($entries['tmp_name'][$index] ?? '');
        $originalName = (string) ($entries['name'][$index] ?? '');
        if ($tmpName === '' || $originalName === '' || !is_uploaded_file($tmpName)) {
            throw new RuntimeException('One of the ' . $reportLabel . ' uploads is invalid.');
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($extension, COUNTRY_PROFILE_UPLOAD_EXTENSIONS, true)) {
            throw new RuntimeException(ucfirst($reportLabel) . ' reports must be PDF files.');
        }

        $baseName = sanitizeUploadBaseName((string) ($countries[$index] ?? $originalName));
        $fileName = sprintf('%s-%s-%s.%s', $baseName, str_replace('_', '-', $prefix), bin2hex(random_bytes(4)), $extension);
        $destination = MEDIA_UPLOAD_DIRECTORY . '/' . $fileName;

        if (!move_uploaded_file($tmpName, $destination)) {
            throw new RuntimeException('Unable to move one of the ' . $reportLabel . ' PDF files.');
        }

        $links[$index] = MEDIA_UPLOAD_PUBLIC_PATH . '/' . $fileName;
    }

    return $links;
}

function sanitizePostedCountryProfiles(array $posted, array $files = [], string $prefix = 'country_profile'): array
{
    $countries = is_array($posted[$prefix . '_country'] ?? null) ? $posted[$prefix . '_country'] : [];
    $regions = is_array($posted[$prefix . '_region'] ?? null) ? $posted[$prefix . '_region'] : [];
    $subRegions = is_array($posted[$prefix . '_sub_region'] ?? null) ? $posted[$prefix . '_sub_region'] : [];
    $titles = is_array($posted[$prefix . '_title'] ?? null) ? $posted[$prefix . '_title'] : [];
    $summaries = is_array($posted[$prefix . '_summary'] ?? null) ? $posted[$prefix . '_summary'] : [];
    $links = is_array($posted[$prefix . '_pdf_link'] ?? null) ? $posted[$prefix . '_pdf_link'] : [];
    $uploadedLinks = uploadedCountryProfileLinksByIndex($files, $countries, $prefix);

    $count = max(count($countries), count($regions), count($subRegions), count($titles), count($summaries), count($links));
    $profiles = [];

    for ($i = 0; $i < $count; $i++) {
        $country = trim((string) ($countries[$i] ?? ''));
        if ($country === '') {
            continue;
        }

        $profiles[] = [
            'slug' => trim((string) ($posted[$prefix . '_slug'][$i] ?? '')) ?: slugify($country),
            'country' => $country,
            'region' => trim((string) ($regions[$i] ?? '')),
            'sub_region' => trim((string) ($subRegions[$i] ?? '')),
            'title' => trim((string) ($titles[$i] ?? '')),
            'summary' => trim((string) ($summaries[$i] ?? '')),
            'pdf_link' => $uploadedLinks[$i] ?? sanitizeMediaLink((string) ($links[$i] ?? '')),
        ];
    }

    return $profiles;
}

function slugify(string $value): string
{
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
    return trim($value, '-');
}

function sanitizeMediaLink(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }

    if (preg_match('#^(https?:)?//#i', $value) === 1) {
        return $value;
    }

    if ($value[0] === '/' || str_starts_with($value, './') || str_starts_with($value, '../')) {
        return $value;
    }

    return '';
}

function sanitizePostedTranslation(array $posted): array
{
    $translation = [
        'seo_title' => trim((string) ($posted['seo_title'] ?? '')),
        'seo_description' => trim((string) ($posted['seo_description'] ?? '')),
        'seo_keywords' => trim((string) ($posted['seo_keywords'] ?? '')),
        'nav_media' => trim((string) ($posted['nav_media'] ?? '')),
        'strapline' => trim((string) ($posted['strapline'] ?? '')),
        'title_line_1' => trim((string) ($posted['title_line_1'] ?? '')),
        'title_line_2' => trim((string) ($posted['title_line_2'] ?? '')),
        'subtitle' => trim((string) ($posted['subtitle'] ?? '')),
        'media_label' => trim((string) ($posted['media_label'] ?? '')),
        'media_heading' => trim((string) ($posted['media_heading'] ?? '')),
        'media_intro' => trim((string) ($posted['media_intro'] ?? '')),
        'media_empty' => trim((string) ($posted['media_empty'] ?? '')),
        'topics' => [],
        'hero_title' => trim((string) ($posted['hero_title'] ?? '')),
        'hero_text' => trim((string) ($posted['hero_text'] ?? '')),
        'features' => [],
        'contact_label' => trim((string) ($posted['contact_label'] ?? '')),
        'contact_email' => trim((string) ($posted['contact_email'] ?? '')),
        'contact_button' => trim((string) ($posted['contact_button'] ?? '')),
        'bio_heading' => trim((string) ($posted['bio_heading'] ?? '')),
        'bio_intro' => trim((string) ($posted['bio_intro'] ?? '')),
        'bio_body' => trim((string) ($posted['bio_body'] ?? '')),
        'bio_footer' => trim((string) ($posted['bio_footer'] ?? '')),
        'footer' => trim((string) ($posted['footer'] ?? '')),
    ];

    $topics = $posted['topics'] ?? [];
    if (!is_array($topics)) {
        $topics = [];
    }

    foreach ($topics as $topic) {
        $topic = trim((string) $topic);
        if ($topic === '') {
            continue;
        }

        $translation['topics'][] = $topic;
    }

    $titles = $posted['feature_title'] ?? [];
    $texts = $posted['feature_text'] ?? [];
    $sortOrders = $posted['feature_sort_order'] ?? [];
    if (!is_array($titles)) {
        $titles = [];
    }
    if (!is_array($texts)) {
        $texts = [];
    }
    if (!is_array($sortOrders)) {
        $sortOrders = [];
    }

    $featureCount = max(count($titles), count($texts), count($sortOrders), 1);
    for ($i = 0; $i < $featureCount; $i++) {
        $title = trim((string) ($titles[$i] ?? ''));
        $text = trim((string) ($texts[$i] ?? ''));
        $sortOrder = filter_var($sortOrders[$i] ?? ($i + 1), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0],
        ]);

        if ($title === '' && $text === '') {
            continue;
        }

        $translation['features'][] = [
            'title' => $title,
            'text' => $text,
            'sort_order' => $sortOrder !== false ? (int) $sortOrder : ($i + 1),
        ];
    }

    usort($translation['features'], static function (array $left, array $right): int {
        $leftOrder = (int) ($left['sort_order'] ?? 0);
        $rightOrder = (int) ($right['sort_order'] ?? 0);

        if ($leftOrder === $rightOrder) {
            return 0;
        }

        return $leftOrder <=> $rightOrder;
    });

    if ($translation['features'] === []) {
        $translation['features'][] = [
            'title' => '',
            'text' => '',
            'sort_order' => 1,
        ];
    }

    return $translation;
}
