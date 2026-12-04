<?php

declare(strict_types=1);

// Builds the Larena SitePack twice and checks: same bytes, every page, every internal link resolved, a tree with one
// root, the catalog digests and the package id as core's SitePackEnvelope computes them.

$root = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/larena-sitepack-test-' . bin2hex(random_bytes(4));
mkdir($dir);
$fail = static function (string $message) use ($dir): never {
    fwrite(STDERR, "FAIL: $message\n");
    array_map('unlink', glob($dir . '/*') ?: []);
    rmdir($dir);
    exit(1);
};
$build = static function (string $name) use ($root, $dir, $fail): array {
    $cmd = sprintf('%s %s --out=%s --published --created-at=2026-12-04T00:00:00Z --report=%s',
        escapeshellarg(PHP_BINARY), escapeshellarg($root . '/scripts/larena-sitepack.php'),
        escapeshellarg("$dir/$name.zip"), escapeshellarg("$dir/$name.json"));
    exec($cmd, $output, $code);
    $code === 0 || $fail("build exited $code");

    return json_decode((string) file_get_contents("$dir/$name.json"), true, 32, JSON_THROW_ON_ERROR);
};

$report = $build('a');
$build('b');
hash_file('sha256', "$dir/a.zip") === hash_file('sha256', "$dir/b.zip") || $fail('two builds differ');

$pages = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/content/ru', FilesystemIterator::SKIP_DOTS)) as $file) {
    $pages += str_ends_with($file->getFilename(), '.md') ? 1 : 0;
}
$report['records'] === $pages || $fail("records {$report['records']} != pages $pages");
$report['links_unresolved'] === [] || $fail('unresolved links: ' . json_encode($report['links_unresolved']));

$zip = new ZipArchive();
$zip->open("$dir/a.zip") === true || $fail('archive does not open');
$catalog = (string) $zip->getFromName('sitepack.catalog.json');
$manifest = json_decode((string) $zip->getFromName('sitepack.manifest.json'), true, 32, JSON_THROW_ON_ERROR);
$manifest['package']['id'] === 'larena-storage-' . hash('sha256', $catalog) || $fail('package id is not the catalog digest');
foreach (json_decode($catalog, true, 32, JSON_THROW_ON_ERROR)['artifacts'] as $entry) {
    $bytes = (string) $zip->getFromName($entry['path']);
    ('sha256:' . hash('sha256', $bytes)) === $entry['digest'] && strlen($bytes) === $entry['size'] || $fail("digest of {$entry['path']}");
}
$roots = 0;
$ids = [];
$records = array_filter(explode("\n", (string) $zip->getFromName('artifacts/storage/records/workbench.site_pages/part-000001.jsonl')));
foreach ($records as $line) {
    $ids[json_decode($line, true)['id']] = true;
}
foreach ($records as $line) {
    $record = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
    $roots += $record['relations'] === [] ? 1 : 0;
    foreach ($record['relations'] as $relation) {
        isset($ids[$relation['to']]) || $fail("parent of {$record['id']} is not in the pack");
    }
}
$roots === 1 || $fail("$roots roots");
$zip->close();
array_map('unlink', glob($dir . '/*') ?: []);
rmdir($dir);
echo "larena-sitepack: ok ({$report['records']} pages, {$report['links']} links)\n";
