<?php

declare(strict_types=1);

use Larena\Core\SitePack\SitePackCatalogEntry;
use Larena\Core\SitePack\SitePackEnvelope;
use Larena\Core\SitePack\SitePackPaths;

/** Rewrites one artifact of a copy of an archive and signs the copy again (catalog digests, package id, manifest). */
function sitePackRewrite(string $archive, string $target, string $path, Closure $edit): void
{
    copy($archive, $target);
    $zip = new ZipArchive();
    $zip->open($target);
    $bytes = $edit((string) $zip->getFromName($path));
    $manifest = json_decode((string) $zip->getFromName(SitePackPaths::MANIFEST), true, 512, JSON_THROW_ON_ERROR);
    $catalog = json_decode((string) $zip->getFromName(SitePackPaths::CATALOG), true, 512, JSON_THROW_ON_ERROR);
    $entries = [];
    foreach ($catalog['artifacts'] as $row) {
        if ($row['path'] === $path) {
            $row['size'] = strlen($bytes);
            $row['digest'] = 'sha256:' . hash('sha256', $bytes);
            if (isset($row['lines'])) {
                $row['lines'] = substr_count($bytes, "\n");
            }
        }
        $entries[] = SitePackCatalogEntry::fromArray($row);
    }
    $annotations = $manifest['annotations'];
    $envelope = SitePackEnvelope::build(
        (string) preg_replace('/\Alarena-(.+)-[0-9a-f]{64}\z/D', '$1', (string) $manifest['package']['id']), (string) $manifest['createdAt'], $manifest['profiles'],
        (string) $annotations['schema'], (int) $annotations['schema_version'], $annotations, $entries);
    foreach ([$path => $bytes, SitePackPaths::MANIFEST => $envelope->manifestJson(), SitePackPaths::CATALOG => $envelope->catalogJson()] as $name => $content) {
        $zip->deleteName($name);
        $zip->addFromString($name, $content);
    }
    $zip->close();
}
