<?php
declare(strict_types=1);
require_once __DIR__ . '/content-manager.php';

function insightDocument(string $slug): ?array
{
    $statement = contentDatabase()->prepare('SELECT * FROM lw_insight_documents WHERE slug = ?');
    $statement->execute([$slug]);
    $row = $statement->fetch();
    if (!$row) { return null; }
    $document = json_decode($row['content_json'], true, 512, JSON_THROW_ON_ERROR);
    $document['published_at'] = $row['published_at'];
    $document['updated_at'] = $row['updated_at'];
    return $document;
}

function insightDocumentIndex(): array
{
    return contentDatabase()->query('SELECT slug,country_slug,collection,title,updated_at FROM lw_insight_documents ORDER BY country_slug,collection')->fetchAll();
}

// Recover an extracted report without reimporting or overwriting other countries.
function insightImportCandidate(string $countrySlug, string $collection): array
{
    $table = match ($collection) {
        'country-overview' => 'lw_country_profiles',
        'gateway-guide' => 'lw_gateway_guides',
        default => throw new RuntimeException('Unknown report collection.'),
    };
    $statement = contentDatabase()->prepare('SELECT pdf_link FROM ' . $table . ' WHERE slug = ?');
    $statement->execute([$countrySlug]);
    $profile = $statement->fetch();
    if (!$profile) { throw new RuntimeException('Country profile not found. Save the profile before importing HTML.'); }
    foreach (['documents.json', '20261011_gateway_documents.json'] as $manifest) {
        $path = __DIR__ . '/database/insights/' . $manifest;
        if (!is_file($path)) { continue; }
        $documents = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        foreach ($documents as $document) {
            if ($document['country_slug'] !== $countrySlug || $document['collection'] !== $collection) { continue; }
            $link = $profile['pdf_link'];
            if (!preg_match('~^/uploads/media/[a-z0-9.-]+\.pdf$~D', $link)) { continue; }
            $pdf = __DIR__ . $link;
            if (!is_file($pdf) || hash_file('sha256', $pdf) !== $document['source_sha256']) { continue; }
            if (trim($document['full_text']) === '') { continue; }
            $document['pdf_link'] = $link;
            return $document;
        }
    }
    throw new RuntimeException('No extracted HTML report matches the current PDF. The current PDF must be converted before HTML editing is available.');
}

function importMissingInsightDocument(string $countrySlug, string $collection, string $version): string
{
    $db = contentDatabase();
    $db->beginTransaction();
    try {
        $db->exec('UPDATE lw_state SET revision = revision WHERE id = 1');
        $statement = $db->prepare('SELECT slug FROM lw_insight_documents WHERE country_slug = ? AND collection = ?');
        $statement->execute([$countrySlug, $collection]);
        $existing = $statement->fetch();
        if ($existing) {
            $db->commit();
            return $existing['slug'];
        }
        $document = insightImportCandidate($countrySlug, $collection);
        if (!hash_equals(insightEditVersion($document), $version)) {
            throw new RuntimeException('The report changed. Reload the preview before importing.');
        }
        $now = gmdate('c');
        $insert = $db->prepare('INSERT INTO lw_insight_documents (slug,country_slug,collection,title,pdf_link,source_sha256,content_json,published_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?)');
        $insert->execute([$document['slug'], $countrySlug, $collection, $document['title'], $document['pdf_link'], $document['source_sha256'], databaseJson($document), $now, $now]);
        $db->prepare('INSERT INTO lw_insight_history (id,saved_at,documents_json) VALUES (?,?,?)')->execute([bin2hex(random_bytes(16)), $now, '[]']);
        $db->commit();
        return $document['slug'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

function insightEscape(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function insightBaseUrl(): string { return 'https://www.lordwaverley.com'; }

function insightParagraphs(string $text): array
{
    $sentences = preg_split('/(?<=[.!?])\s+(?=[A-Z])/', $text) ?: [$text];
    return array_map(static fn(array $group): string => implode(' ', $group), array_chunk($sentences, 3));
}

function insightHeading(array $document, string $heading): string
{
    if ($document['collection'] === 'country-overview') {
        if (str_contains($heading, 'AT A GLANCE')) { return 'Key economic indicators'; }
        if (preg_match('/^1\.\s*INVESTMENT/', $heading)) { return 'Is ' . $document['country'] . ' a good place to invest' . ($document['document_year'] ? ' in ' . $document['document_year'] : '') . '?'; }
        if (preg_match('/^2\.\s*TRADE/', $heading)) { return 'Regional and trade position'; }
        if (preg_match('/^9\.\s*NEW INVESTMENT/', $heading)) { return 'Opportunities by sector and project'; }
        if ($heading === 'SUMMARY ASSESSMENT') { return 'Outlook and overall assessment'; }
    }
    $text = ucwords(strtolower($heading));
    return str_replace(['Fdi','Gdp','Sme','Ipp','Ppp'], ['FDI','GDP','SME','IPP','PPP'], $text);
}

function insightBodyHtml(array $document): string
{
    if (isset($document['body_html'])) { return sanitizeInsightHtml($document['body_html']); }
    ob_start();
    ?>
<section class="glance" id="at-a-glance"><h2>At a glance</h2><ul><?php foreach ($document['at_a_glance'] as $point): ?><li><?= insightEscape($point) ?></li><?php endforeach ?></ul></section>
<?php if (!empty($document['risk_extracts'])): ?><section><h2>Key risks</h2><?php foreach ($document['risk_extracts'] as $risk): ?><p><?= insightEscape($risk) ?></p><?php endforeach ?></section><?php endif ?>
<?php foreach ($document['blocks'] as $i=>$block): ?>
<?php if ($block['type'] === 'heading'): ?><h2 id="section-<?= $i ?>"><?= insightEscape(insightHeading($document, $block['text'])) ?></h2>
<?php elseif ($block['type'] === 'paragraph'): ?><?php foreach (insightParagraphs($block['text']) as $paragraph): ?><p><?= insightEscape($paragraph) ?></p><?php endforeach ?>
<?php elseif ($block['type'] === 'table'): ?><div class="table-scroll"><table><thead><tr><?php foreach ($block['headers'] as $header): ?><th scope="col"><?= insightEscape($header) ?></th><?php endforeach ?></tr></thead><tbody><?php foreach ($block['rows'] as $row): ?><tr><?php foreach ($row as $cell): ?><td><?= insightEscape($cell) ?></td><?php endforeach ?></tr><?php endforeach ?></tbody></table></div><p class="source-note">Source: <?= insightEscape($document['country']) ?> <?= $document['collection'] === 'gateway-guide' ? 'Waverley Gateway Guide' : 'investment assessment' ?>, PDF page <?= (int)$block['page'] ?><?= $document['source_date'] ? ' · '.insightEscape($document['source_date']) : '' ?>. Figures and dates are reproduced from the source document.</p>
<?php endif ?><?php endforeach ?>

<?php $faqs = insightDocumentFaqs($document); ?>
<?php if ($faqs): ?><section><h2>Questions investors ask</h2><?php foreach ($faqs as $faq): ?><h3><?= insightEscape($faq['question']) ?></h3><p><?= insightEscape($faq['answer']) ?></p><?php endforeach ?></section><?php endif ?>

    <?php return (string) ob_get_clean();
}

// Rebuild allowed elements and attributes rather than trusting pasted HTML.
function sanitizeInsightHtml(string $html): string
{
    if (!class_exists(DOMDocument::class)) { throw new RuntimeException('HTML editing requires the PHP DOM extension.'); }
    $dom = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    try { $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NONET); }
    finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    $allowed = ['p','br','h2','h3','h4','strong','b','em','i','u','s','ul','ol','li','blockquote','a','table','thead','tbody','tfoot','tr','th','td','div','section','span','hr','sub','sup'];
    $blocked = ['script','style','iframe','object','embed','svg','math','form','input','button','textarea','select','template'];
    $heading = 0;
    $walk = function (DOMNode $node) use (&$walk, &$heading, $allowed, $blocked): string {
        if ($node instanceof DOMText) { return insightEscape($node->textContent); }
        if (!($node instanceof DOMElement)) { return ''; }
        $tag = strtolower($node->tagName);
        if (in_array($tag, $blocked, true)) { return ''; }
        $attributes = '';
        if ($tag === 'h2') { $attributes .= ' id="section-' . $heading++ . '"'; }
        if ($tag === 'section' && $node->getAttribute('id') === 'at-a-glance') { $attributes .= ' id="at-a-glance"'; }
        $classes = array_intersect(explode(' ', $node->getAttribute('class')), ['glance','table-scroll','source-note']);
        if ($classes) { $attributes .= ' class="' . insightEscape(implode(' ', $classes)) . '"'; }
        if ($tag === 'a') {
            $href = trim($node->getAttribute('href'));
            if (!preg_match('/[\x00-\x20\x7f\\\\]/', $href) && preg_match('~^(?:https?://|mailto:|/(?!/)|#)~i', $href)) {
                $attributes .= ' href="' . insightEscape($href) . '"';
            }
        }
        if ($tag === 'th' || $tag === 'td') {
            foreach (['colspan','rowspan'] as $attribute) {
                $value = $node->getAttribute($attribute);
                if (ctype_digit($value) && (int)$value > 0 && (int)$value <= 100) { $attributes .= ' ' . $attribute . '="' . (int)$value . '"'; }
            }
            if ($tag === 'th') { $attributes .= ' scope="col"'; }
        }
        $inner = '';
        foreach ($node->childNodes as $child) { $inner .= $walk($child); }
        if (!in_array($tag, $allowed, true)) { return $inner; }
        if (in_array($tag, ['br','hr'], true)) { return '<' . $tag . '>'; }
        return '<' . $tag . $attributes . '>' . $inner . '</' . $tag . '>';
    };
    $result = '';
    foreach ($dom->getElementsByTagName('body')->item(0)->childNodes as $node) { $result .= $walk($node); }
    return $result;
}

function insightHtmlHeadings(string $html): array
{
    preg_match_all('~<h2\b[^>]*>(.*?)</h2>~is', sanitizeInsightHtml($html), $matches);
    return array_map(static fn(string $heading): string => html_entity_decode(strip_tags($heading), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches[1]);
}

function insightEditVersion(array $document): string
{
    unset($document['published_at'], $document['updated_at']);
    return hash('sha256', databaseJson($document));
}

function saveInsightHtml(string $slug, string $html, string $version): void
{
    if (strlen($html) > 2000000) { throw new RuntimeException('The HTML document is too large. Nothing was saved.'); }
    $html = sanitizeInsightHtml($html);
    if (trim(strip_tags($html)) === '') { throw new RuntimeException('Please enter some document content before saving.'); }
    $db = contentDatabase();
    $db->beginTransaction();
    try {
        // Share the importer lock so an import cannot overwrite a concurrent edit.
        $db->exec('UPDATE lw_state SET revision = revision WHERE id = 1');
        $statement = $db->prepare('SELECT * FROM lw_insight_documents WHERE slug = ?');
        $statement->execute([$slug]); $row = $statement->fetch();
        if (!$row) { throw new RuntimeException('The document could not be found.'); }
        $document = json_decode($row['content_json'], true, 512, JSON_THROW_ON_ERROR);
        if (!hash_equals(insightEditVersion($document), $version)) {
            throw new RuntimeException('Another session changed this document. Copy your edits, then reload the page before saving.');
        }
        if (($document['body_html'] ?? null) !== $html) {
            $now = gmdate('c');
            $history = $db->prepare('INSERT INTO lw_insight_history (id,saved_at,documents_json) VALUES (?,?,?)');
            $history->execute([bin2hex(random_bytes(16)), $now, databaseJson([$row])]);
            $document['body_html'] = $html;
            $update = $db->prepare('UPDATE lw_insight_documents SET content_json = ?, updated_at = ? WHERE slug = ?');
            $update->execute([databaseJson($document), $now, $slug]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

function insightDocumentFaqs(array $document): array
{
    $faqs = [];
    foreach ($document['blocks'] as $block) {
        if ($block['type'] !== 'table' || count($block['headers']) !== 2) { continue; }
        foreach ($block['rows'] as $row) {
            $label = strtolower(trim($row[0])); $country = $document['country'];
            $question = match ($label) {
                'capital' => 'What is the capital of ' . $country . '?',
                'currency' => 'What currency does ' . $country . ' use?',
                'inflation' => 'What does this assessment report about inflation in ' . $country . '?',
                'real gdp growth', 'gdp growth' => 'What growth outlook does this assessment give for ' . $country . '?',
                default => null,
            };
            if ($question !== null && trim($row[1]) !== '') { $faqs[] = ['question'=>$question, 'answer'=>$row[1]]; }
        }
    }
    return $faqs;
}
