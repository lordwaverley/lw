<?php
declare(strict_types=1);

function contentDatabase(): PDO
{
    static $db;
    if ($db instanceof PDO) { return $db; }
    $config = require __DIR__ . '/database-config.php';
    try {
        $db = new PDO($config['dsn'], $config['user'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $e) {
        error_log('LW database connection failed: ' . $e->getMessage());
        throw new RuntimeException('Database unavailable. Check the database configuration and migration.');
    }
    return $db;
}

function databaseJson($value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function loadDatabaseContent(): array
{
    $db = contentDatabase();
    $db->beginTransaction();
    try {
        $state = $db->query('SELECT revision, settings_json FROM lw_state WHERE id = 1')->fetch();
        if (!$state) { throw new RuntimeException('Database is empty. Import the migration SQL first.'); }
        $content = json_decode($state['settings_json'], true, 512, JSON_THROW_ON_ERROR);
        $content['_revision'] = (int) $state['revision'];
        $content['languages'] = [];
        $content['translations'] = [];
        foreach ($db->query('SELECT * FROM lw_languages ORDER BY sort_order') as $row) {
            $content['languages'][] = json_decode($row['data_json'], true, 512, JSON_THROW_ON_ERROR);
            $content['translations'][$row['code']] = json_decode($row['translation_json'], true, 512, JSON_THROW_ON_ERROR);
        }
        $content['media_items'] = [];
        foreach ($db->query('SELECT data_json FROM lw_media_items ORDER BY sort_order') as $row) {
            $content['media_items'][] = json_decode($row['data_json'], true, 512, JSON_THROW_ON_ERROR);
        }
        $content['country_profiles'] = $db->query('SELECT * FROM lw_country_profiles ORDER BY country')->fetchAll();
        $content['gateway_guides'] = $db->query('SELECT * FROM lw_gateway_guides ORDER BY country')->fetchAll();
        $db->commit();
        return $content;
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

function saveDatabaseContent(array $content): void
{
    // Validate guides before starting the atomic content save.
    $guideCountries = []; $guideSlugs = [];
    foreach ($content['gateway_guides'] ?? [] as $guide) {
        if (trim($guide['country']) === '' || trim($guide['region']) === '' || trim($guide['sub_region']) === '') {
            throw new RuntimeException('Every gateway guide requires a country, region and sub-region.');
        }
        $country = strtolower(trim($guide['country'])); $slug = strtolower(trim($guide['slug']));
        if ($slug === '' || isset($guideCountries[$country]) || isset($guideSlugs[$slug])) {
            throw new RuntimeException('Gateway guide countries and slugs must be unique.');
        }
        $guideCountries[$country] = true; $guideSlugs[$slug] = true;
    }
    $db = contentDatabase();
    $db->beginTransaction();
    try {
        $revision = (int) ($content['_revision'] ?? -1);
        $lock = $db->prepare('UPDATE lw_state SET revision = revision + 1 WHERE id = 1 AND revision = ?');
        $lock->execute([$revision]);
        if ($lock->rowCount() !== 1) {
            throw new RuntimeException('Another session changed the content. Reload this page before saving again.');
        }
        // Keep every committed version, including the original migration in revision 0.
        $history = $db->prepare('INSERT INTO lw_history (revision,saved_at,content_json) VALUES (?,?,?)');
        $snapshot = $content;
        unset($snapshot['_revision']);
        $history->execute([$revision + 1, gmdate('c'), databaseJson($snapshot)]);
        $settings = $snapshot;
        unset($settings['languages'], $settings['translations'], $settings['country_profiles'], $settings['gateway_guides'], $settings['media_items']);
        $db->prepare('UPDATE lw_state SET settings_json = ? WHERE id = 1')->execute([databaseJson($settings)]);
        $db->exec('DELETE FROM lw_languages');
        $insert = $db->prepare('INSERT INTO lw_languages (code,sort_order,data_json,translation_json) VALUES (?,?,?,?)');
        foreach ($content['languages'] as $index => $language) {
            $insert->execute([$language['code'], $index, databaseJson($language), databaseJson($content['translations'][$language['code']] ?? [])]);
        }
        $db->exec('DELETE FROM lw_country_profiles');
        $db->exec('DELETE FROM lw_gateway_guides');
        $db->exec('DELETE FROM lw_sub_regions');
        $db->exec('DELETE FROM lw_regions');
        $regions = []; $subRegions = [];
        $insertRegion = $db->prepare('INSERT INTO lw_regions (name) VALUES (?)');
        $insertSubRegion = $db->prepare('INSERT INTO lw_sub_regions (region,name) VALUES (?,?)');
        foreach (['country_profiles' => 'lw_country_profiles', 'gateway_guides' => 'lw_gateway_guides'] as $collection => $table) {
            $insertProfile = $db->prepare('INSERT INTO ' . $table . ' (slug,country,region,sub_region,title,summary,pdf_link) VALUES (?,?,?,?,?,?,?)');
            foreach ($content[$collection] ?? [] as $profile) {
                $region = trim($profile['region']); $sub = trim($profile['sub_region']);
                if ($region === '' || $sub === '') { throw new RuntimeException('Every country requires a region and sub-region.'); }
                if (!isset($regions[$region])) { $insertRegion->execute([$region]); $regions[$region] = true; }
                $key = databaseJson([$region, $sub]);
                if (!isset($subRegions[$key])) { $insertSubRegion->execute([$region, $sub]); $subRegions[$key] = true; }
                $insertProfile->execute([$profile['slug'], $profile['country'], $region, $sub, $profile['title'], $profile['summary'], $profile['pdf_link']]);
            }
        }
        $db->exec('DELETE FROM lw_media_items');
        $insert = $db->prepare('INSERT INTO lw_media_items (slug,sort_order,data_json) VALUES (?,?,?)');
        foreach ($content['media_items'] as $index => $item) { $insert->execute([$item['slug'], $index, databaseJson($item)]); }
        synchronizeInsightPdfLinks($db, $content);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        if ($e instanceof PDOException) {
            error_log('LW save failed: ' . $e->getMessage());
            throw new RuntimeException('Nothing was saved. Check for duplicate countries or article slugs and try again.');
        }
        throw $e;
    }
}

// Public HTML reports keep their own PDF link as well as the profile collection.
// Update both in the same transaction, retaining the separately edited HTML.
function synchronizeInsightPdfLinks(PDO $db, array $content): void
{
    $profiles = [
        'country-overview' => array_column($content['country_profiles'] ?? [], null, 'slug'),
        'gateway-guide' => array_column($content['gateway_guides'] ?? [], null, 'slug'),
    ];
    $rows = $db->query('SELECT * FROM lw_insight_documents')->fetchAll();
    $update = $db->prepare('UPDATE lw_insight_documents SET pdf_link = ?, content_json = ?, updated_at = ? WHERE slug = ?');
    $history = $db->prepare('INSERT INTO lw_insight_history (id,saved_at,documents_json) VALUES (?,?,?)');
    $now = gmdate('c');
    foreach ($rows as $row) {
        $profile = $profiles[$row['collection']][$row['country_slug']] ?? null;
        if ($profile === null) { continue; }
        $document = json_decode($row['content_json'], true, 512, JSON_THROW_ON_ERROR);
        $link = $profile['pdf_link'];
        if ($row['pdf_link'] === $link && ($document['pdf_link'] ?? '') === $link) { continue; }
        $history->execute([bin2hex(random_bytes(16)), $now, databaseJson([$row])]);
        $document['pdf_link'] = $link;
        $update->execute([$link, databaseJson($document), $now, $row['slug']]);
    }
}

function databaseCountryProfiles(string $country = '', string $region = '', string $subRegion = ''): array
{
    $clauses = []; $values = [];
    foreach (['country' => $country, 'region' => $region, 'sub_region' => $subRegion] as $field => $value) {
        if ($value !== '') { $clauses[] = $field . ' = ?'; $values[] = $value; }
    }
    $statement = contentDatabase()->prepare('SELECT * FROM lw_country_profiles' . ($clauses ? ' WHERE ' . implode(' AND ', $clauses) : '') . ' ORDER BY country');
    $statement->execute($values);
    return $statement->fetchAll();
}
