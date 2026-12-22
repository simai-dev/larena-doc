<?php

declare(strict_types=1);

/**
 * larena-doc → Larena: builds a storage SitePack archive of the site pages (structure `site.pages`, role
 * `site_node@v1`) from content/<locale>, for `php artisan larena:storage:sitepack:import`.
 *
 *   php scripts/larena-sitepack.php --out=larena-doc.sitepack.zip [--root-slug=docs] [--locale=ru]
 *       [--published] [--report=report.json]
 *
 * One page per Markdown file; a folder is a section page (its index.md, else an empty page titled by section.json);
 * the folder tree is the page tree (`site_tree_parent`); the text is one `larena.text` block of HTML (CommonMark +
 * GitHub tables), stored as written — Larena makes it safe when it shows it. Internal links `/a/b/` become
 * `/<root-slug>/a/b`; one that names no page is reported. Not carried (reported): tags, profile, translation_key
 * (it only seeds the record id, so a second build gives the same ids), lang.json, smart components, docara.json view
 * settings. The archive follows larena/storage StorageSitePackFormat, schema minor 2, and core SitePackEnvelope.
 */

require __DIR__ . '/../vendor/autoload.php';

use League\CommonMark\GithubFlavoredMarkdownConverter;

const STRUCTURE_ID = 'workbench.site_pages';
const RECORDS_PATH = 'artifacts/storage/records/workbench.site_pages/part-000001.jsonl';
const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
const TEXT_MAX_BYTES = 262144;

$options = getopt('', ['out:', 'root-slug::', 'locale::', 'published', 'report::', 'content::', 'created-at::']);
$out = $options['out'] ?? fwrite(STDERR, "--out=<file.sitepack.zip> is required\n") && exit(2);
$rootSlug = $options['root-slug'] ?? 'docs';
$locale = $options['locale'] ?? 'ru';
$published = array_key_exists('published', $options);
$contentDir = rtrim($options['content'] ?? dirname(__DIR__) . '/content', '/') . '/' . $locale;
$createdAt = $options['created-at'] ?? gmdate('Y-m-d\TH:i:s\Z');
if (!preg_match('/^[a-z0-9][a-z0-9-]{0,119}$/', $rootSlug) || !is_dir($contentDir)) {
    fwrite(STDERR, "Bad --root-slug or no content at $contentDir\n");
    exit(2);
}

$report = ['pages' => 0, 'sections' => 0, 'links' => 0, 'links_unresolved' => [], 'anchors_only' => 0,
    'anchors_kept' => 0, 'h1_to_seo_title' => 0, 'tables' => 0, 'table_rows' => 0, 'code_blocks' => 0,
    'inline_code' => 0, 'not_carried' => ['tags' => 0, 'profile' => 0, 'translation_key' => 0], 'files_left' => []];
$converter = new GithubFlavoredMarkdownConverter(['html_input' => 'escape', 'allow_unsafe_links' => false]);

/** @return array{0: array<string, mixed>, 1: string} */
function frontMatter(string $text): array
{
    if (!preg_match('/\A---\n(.*?)\n---\n?(.*)\z/s', $text, $m)) {
        return [[], $text];
    }
    $meta = [];
    foreach (explode("\n", $m[1]) as $line) {
        if (!preg_match('/^([a-z_]+):\s*(.*)$/', $line, $kv)) {
            continue;
        }
        $value = trim($kv[2]);
        if (preg_match('/^\[(.*)\]$/', $value, $list)) {
            $value = array_values(array_filter(array_map(static fn ($s) => trim($s, " \"'"), explode(',', $list[1])), 'strlen'));
        } else {
            $value = trim($value, "\"'");
        }
        $meta[$kv[1]] = $value;
    }

    return [$meta, $m[2]];
}

function jsonFile(string $path): array
{
    return is_file($path) ? json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR) : [];
}

function canon(mixed $v): mixed
{
    if (!is_array($v)) {
        return $v;
    }
    if (array_is_list($v)) {
        return array_map('canon', $v);
    }
    ksort($v, SORT_STRING);

    return array_map('canon', $v);
}

function recordId(string $key): string
{
    return 'record-' . substr(hash('sha256', 'larena-doc:' . $key), 0, 32);
}

// 1. The tree: one node per folder and per page file, path relative to content/<locale> without .md.
$nodes = [];
$addNode = static function (string $path, ?string $parent, string $slug, ?string $file, array $section) use (&$nodes): void {
    $nodes[$path] = ['path' => $path, 'parent' => $parent, 'slug' => $slug, 'file' => $file, 'section' => $section,
        'order' => null, 'children' => []];
    if ($parent !== null) {
        $nodes[$parent]['children'][] = $path;
    }
};
$walk = static function (string $dir, string $path, ?string $parent) use (&$walk, &$nodes, $addNode, $contentDir, $rootSlug, &$report): void {
    $section = jsonFile($dir . '/section.json');
    $addNode($path, $parent, $parent === null ? $rootSlug : basename($dir), is_file($dir . '/index.md') ? $dir . '/index.md' : null, $section);
    $nodes[$path]['order'] = $section['navigation']['order'] ?? null;
    $report['sections']++;
    $entries = scandir($dir);
    foreach ($entries as $entry) {
        $full = $dir . '/' . $entry;
        if ($entry[0] === '.') {
            continue;
        }
        if (is_dir($full)) {
            $walk($full, ltrim($path . '/' . $entry, '/'), $path);
        } elseif (str_ends_with($entry, '.md') && $entry !== 'index.md') {
            $name = substr($entry, 0, -3);
            $child = ltrim($path . '/' . $name, '/');
            $addNode($child, $path, $name, $full, []);
            $nodes[$child]['order'] = jsonFile($dir . '/' . $name . '.page.json')['navigation']['order'] ?? null;
        } elseif (!in_array($entry, ['section.json', 'index.md'], true) && !str_ends_with($entry, '.page.json')) {
            $report['files_left'][] = substr($full, strlen($contentDir) + 1);
        }
    }
};
$walk($contentDir, '', null);

// 2. Sibling order: the given order first, then the rest by name, step 10 after the largest.
foreach ($nodes as $path => $node) {
    $children = $node['children'];
    usort($children, static function ($a, $b) use ($nodes): int {
        $oa = $nodes[$a]['order'];
        $ob = $nodes[$b]['order'];
        if ($oa !== null && $ob !== null && $oa !== $ob) {
            return $oa <=> $ob;
        }
        if (($oa === null) !== ($ob === null)) {
            return $oa === null ? 1 : -1;
        }

        return strcmp($a, $b);
    });
    $max = 0;
    foreach ($children as $child) {
        $max = max($max, (int) ($nodes[$child]['order'] ?? 0));
    }
    foreach ($children as $child) {
        if ($nodes[$child]['order'] === null) {
            $max += 10;
            $nodes[$child]['order'] = $max;
        }
    }
    $nodes[$path]['children'] = $children;
}
$nodes['']['order'] = $nodes['']['order'] ?? 0;

$target = static fn (string $path): string => '/' . $rootSlug . ($path === '' ? '' : '/' . $path);

// 3. Pages.
$records = [];
foreach ($nodes as $path => $node) {
    $meta = [];
    $markdown = '';
    if ($node['file'] !== null) {
        [$meta, $markdown] = frontMatter((string) file_get_contents($node['file']));
    }
    $title = (string) ($meta['title'] ?? $node['section']['title'] ?? $node['slug']);
    $key = (string) ($meta['translation_key'] ?? 'path:' . $path);
    foreach (['tags', 'profile', 'translation_key'] as $field) {
        if (isset($meta[$field])) {
            $report['not_carried'][$field]++;
        }
    }
    $html = trim((string) $converter->convert($markdown));
    $h1 = null;
    if (preg_match('#\A<h1>(.*?)</h1>\s*#s', $html, $m)) {
        $h1 = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5);
        $html = substr($html, strlen($m[0]));
        $report['h1_to_seo_title']++;
    }
    $html = preg_replace_callback('#<a href="([^"]*)"#', static function ($m) use ($nodes, $target, $path, &$report): string {
        $href = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
        $report['links']++;
        if (str_starts_with($href, '#')) {
            $report['anchors_only']++;

            return $m[0];
        }
        if (!str_starts_with($href, '/') || str_starts_with($href, '//')) {
            return $m[0];
        }
        [$route, $anchor] = array_pad(explode('#', $href, 2), 2, null);
        $route = trim($route, '/');
        if (!isset($nodes[$route])) {
            $report['links_unresolved'][] = ['page' => $path, 'href' => $href];

            return $m[0];
        }
        if ($anchor !== null) {
            $report['anchors_kept']++;
        }

        return '<a href="' . htmlspecialchars($target($route) . ($anchor !== null ? '#' . $anchor : ''), ENT_QUOTES | ENT_HTML5) . '"';
    }, $html);
    $report['tables'] += substr_count($html, '<table>');
    $report['table_rows'] += substr_count($html, '<tr>');
    $report['code_blocks'] += substr_count($html, '<pre>');
    $report['inline_code'] += substr_count($html, '<code>') - substr_count($html, '<pre><code');
    if (strlen($html) > TEXT_MAX_BYTES) {
        fwrite(STDERR, "Page $path is over " . TEXT_MAX_BYTES . " bytes of HTML\n");
        exit(1);
    }

    $values = ['order_index' => (int) $node['order'], 'slug' => $node['slug'], 'target' => $target($path), 'title' => $title];
    if (($meta['description'] ?? '') !== '') {
        $values['description'] = (string) $meta['description'];
        $values['seo_description'] = mb_substr((string) $meta['description'], 0, 500);
    }
    if ($h1 !== null && $h1 !== $title) {
        $values['seo_title'] = mb_substr($h1, 0, 191);
    }
    if ($html !== '') {
        $values['content_mode'] = 'blocks';
        $values['blocks'] = [['type' => 'larena.text', 'params' => ['body' => $html], 'version' => 1]];
    }
    ksort($values);
    $id = recordId($key);
    $relations = [];
    if ($node['parent'] !== null) {
        $relations[] = ['relation_key' => 'site_tree_parent', 'kind' => 'tree_parent', 'to' => recordId(
            (string) (frontMatter(is_string($nodes[$node['parent']]['file']) ? (string) file_get_contents($nodes[$node['parent']]['file']) : '')[0]['translation_key'] ?? 'path:' . $node['parent'])
        ), 'order_index' => (int) $node['order'], 'depth' => substr_count($path, '/') + 2];
    }
    $hash = 'sha256:' . hash('sha256', json_encode(['localized' => new stdClass(), 'values' => canon($values)], JSON_FLAGS));
    $records[$id] = ['id' => $id, 'state' => 'active', 'owner_ref' => 'site.pages:' . ($path === '' ? $rootSlug : $rootSlug . '-' . str_replace('/', '-', $path)),
        'versions' => [['revision' => 1, 'current' => true, 'published_in' => $published ? [$locale] : [], 'schema_version' => 8,
            'values' => $values, 'localized' => new stdClass(), 'content_hash' => $hash]],
        'publication' => $published ? [['locale' => $locale, 'state' => 'published', 'revision' => 1, 'published_at' => $createdAt,
            'scheduled_revision' => null, 'scheduled_at' => null]] : [],
        'relations' => $relations];
}
ksort($records, SORT_STRING);
$report['records'] = count($records);
$report['pages'] = count(array_filter($nodes, static fn ($n) => $n['file'] !== null));

// 4. The archive.
$structure = json_decode((string) file_get_contents(__DIR__ . '/larena-sitepack/site-pages-structure.json'), true, 64, JSON_THROW_ON_ERROR);
$artifacts = [
    'artifacts/assets/index.jsonl' => ['assets.index', ''],
    RECORDS_PATH => ['storage.records.workbench.site_pages.part-000001',
        implode('', array_map(static fn ($r) => json_encode($r, JSON_FLAGS) . "\n", $records))],
    'artifacts/storage/references.jsonl' => ['storage.references', ''],
    'artifacts/storage/structures.jsonl' => ['storage.structures', json_encode($structure, JSON_FLAGS) . "\n"],
];
ksort($artifacts, SORT_STRING);
$entries = [];
foreach ($artifacts as $path => [$id, $bytes]) {
    $entries[] = ['digest' => 'sha256:' . hash('sha256', $bytes), 'id' => $id, 'lines' => substr_count($bytes, "\n"),
        'mediaType' => 'application/x-ndjson', 'path' => $path, 'size' => strlen($bytes)];
}
$catalog = json_encode(canon(['artifacts' => $entries]), JSON_FLAGS) . "\n";
$manifest = json_encode([
    'spec' => ['name' => 'sitepack', 'version' => '0.4.0'],
    'package' => ['id' => 'larena-storage-' . hash('sha256', $catalog)],
    'createdAt' => $createdAt,
    'profiles' => ['storage'],
    'artifacts' => array_column($entries, 'id'),
    'annotations' => ['schema' => 'larena.storage.sitepack', 'schema_version' => 1, 'adapter' => 'larena/storage', 'schema_minor' => 2,
        'includes' => ['history' => false, 'archived_records' => true],
        'source' => ['site_ref' => 'site:main', 'structure_ids' => [STRUCTURE_ID], 'exported_at' => $createdAt]],
], JSON_FLAGS) . "\n";

@unlink($out);
is_dir(dirname($out)) || mkdir(dirname($out), 0755, true);
$zip = new ZipArchive();
if ($zip->open($out, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    fwrite(STDERR, "Cannot write $out\n");
    exit(1);
}
foreach (array_merge(['sitepack.manifest.json' => $manifest, 'sitepack.catalog.json' => $catalog], array_map(static fn ($a) => $a[1], $artifacts)) as $path => $bytes) {
    $zip->addFromString($path, $bytes);
    $zip->setCompressionName($path, ZipArchive::CM_DEFLATE);
    $zip->setMtimeName($path, 315532800);
}
$zip->close();

$report['archive'] = basename($out);
$report['archive_sha256'] = hash_file('sha256', $out);
$json = json_encode($report, JSON_FLAGS | JSON_PRETTY_PRINT) . "\n";
isset($options['report']) ? file_put_contents($options['report'], $json) : print($json);
