<?php

namespace Normann\LocalDataBlurrer\Step;

use Normann\LocalDataBlurrer\Support\Db;
use Normann\LocalDataBlurrer\Support\Reporter;
use Normann\LocalDataBlurrer\Support\Resolver;
use League\Flysystem\Filesystem;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Flysystem\FlysystemAssetStore;
use SilverStripe\Assets\Folder;
use SilverStripe\Assets\Storage\AssetStore;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Injector\Injector;

/**
 * Replaces every real file in the asset store with a shared placeholder, while every File
 * record keeps its ID — so has_one / many_many relations, [image] / [file_link] shortcodes and
 * DMS references all keep working.
 *
 *   Uploads/Jane-Smith-CV.docx       ->  Uploads/normannlou.docx
 *   Budget/Budget-2027.xlsx (protected) ->  Budget/normannlou.xlsx
 *
 * 1. Physical files: everything in the public and protected stores is deleted (except the
 *    stores' own .htaccess / web.config and generated error pages), then one placeholder per
 *    folder + extension is written, e.g. Uploads/normannlou.pdf, Uploads/normannlou.jpg.
 * 2. Records: File / File_Live / File_Versions get Name = normannlou.<ext>, Title = normannlou,
 *    FileFilename = <same folder>/normannlou.<ext>, FileHash = hash of the placeholder.
 */
class AssetReplacer
{
    public function __construct(
        private Db $db,
        private Resolver $resolver,
        private Reporter $reporter,
        private array $config
    ) {
    }

    public function run(bool $dryRun): void
    {
        if (($this->config['mode'] ?? 'placeholder') !== 'placeholder') {
            $this->reporter->line('Assets left as they are (assets.mode is not "placeholder")');
            return;
        }
        $name = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($this->config['placeholder_name'] ?? 'placeholder')) ?: 'placeholder';
        $placeholderDir = $this->placeholderDir();
        if (!is_file($placeholderDir . '/placeholder')) {
            $this->reporter->warn("No placeholder files in $placeholderDir; files were not replaced");
            return;
        }

        $store = Injector::inst()->get(AssetStore::class);
        if (!$store instanceof FlysystemAssetStore) {
            $this->reporter->warn('Asset store is not a FlysystemAssetStore; files were not replaced');
            return;
        }
        $public = $store->getPublicFilesystem();
        $protected = $store->getProtectedFilesystem();

        $target = $this->resolver->resolveClass(File::class);
        if (!$target) {
            return;
        }
        $folderClasses = array_values(ClassInfo::subclassesFor(Folder::class));
        $notFolder = '"ClassName" NOT IN (' . implode(',', array_map([$this->db, 'quote'], $folderClasses)) . ')';

        // Placeholders needed: one per (folder, extension) used by any File record, draft/live/history
        $needed = [];
        $records = $this->db->count($target->base, $notFolder);
        foreach ($target->variants as $map) {
            $table = $map[$target->base];
            foreach ($this->db->values(
                'SELECT DISTINCT "FileFilename" FROM ' . Db::q($table)
                . " WHERE $notFolder AND \"FileFilename\" IS NOT NULL AND \"FileFilename\" <> ''"
            ) as $filename) {
                [$dir, $ext] = $this->split((string) $filename);
                $needed[$dir . "\0" . $ext] = [$dir, $ext];
            }
        }

        $publicFiles = $this->listFiles($public, true);
        $protectedFiles = $this->listFiles($protected, false);
        $this->reporter->line(sprintf(
            '%s %d public and %d protected files; %d File records renamed to %s.<ext>; %d placeholder files',
            $dryRun ? 'would replace' : 'replaced',
            count($publicFiles),
            count($protectedFiles),
            $records,
            $name,
            count($needed)
        ));
        $scrubLinks = (bool) ($this->config['scrub_asset_links'] ?? true);
        if ($dryRun) {
            if ($scrubLinks) {
                $this->reporter->line('would rewrite asset links in ' . $this->scrubAssetLinks($name, true) . ' content values');
            }
            return;
        }

        // 1. Remove every real file
        foreach ($publicFiles as $path) {
            $public->delete($path);
        }
        foreach ($protected->listContents('', false) as $item) {
            $path = $item->path();
            if (str_starts_with(basename($path), '.')) {
                continue;
            }
            $item->isDir() ? $protected->deleteDirectory($path) : $protected->delete($path);
        }

        // 2. Write placeholders (into the public store; protected/draft records resolve to them too)
        $hashes = [];
        foreach ($needed as [$dir, $ext]) {
            $content = $this->placeholderContent($placeholderDir, $ext);
            $public->write($dir . $name . ($ext === '' ? '' : '.' . $ext), $content);
            $hashes[$ext] = sha1($content);
        }

        // 3. Point every File record at its placeholder. MySQL applies SET clauses left to right,
        //    so FileFilename (which the others are derived from) is assigned last.
        $filename = '"FileFilename"';
        $base = "SUBSTRING_INDEX($filename, '/', -1)";
        $dirExpr = "LEFT($filename, CHAR_LENGTH($filename) - CHAR_LENGTH($base))";
        $extExpr = "IF(LOCATE('.', $base) > 0, LOWER(SUBSTRING_INDEX($base, '.', -1)), '')";
        $newName = 'CONCAT(' . $this->db->quote($name) . ", IF($extExpr = '', '', CONCAT('.', $extExpr)))";
        $hashCase = 'CASE ' . $extExpr;
        foreach ($hashes as $ext => $hash) {
            $hashCase .= ' WHEN ' . $this->db->quote($ext) . ' THEN ' . $this->db->quote($hash);
        }
        $hashCase .= ' ELSE "FileHash" END';

        // Records without a physical file only get a new Name/Title
        $nameExt = "IF(LOCATE('.', \"Name\") > 0, CONCAT('.', LOWER(SUBSTRING_INDEX(\"Name\", '.', -1))), '')";

        foreach ($target->variants as $suffix => $map) {
            $table = Db::q($map[$target->base]);
            $hasVariant = $this->db->column($map[$target->base], 'FileVariant');
            $this->db->exec(
                "UPDATE $table SET \"FileHash\" = $hashCase, \"Name\" = $newName, \"Title\" = " . $this->db->quote($name)
                . ($hasVariant ? ', "FileVariant" = NULL' : '')
                . ", \"FileFilename\" = CONCAT($dirExpr, $newName)"
                . " WHERE $notFolder AND \"FileFilename\" IS NOT NULL AND \"FileFilename\" <> ''"
            );
            $this->db->exec(
                "UPDATE $table SET \"Name\" = CONCAT(" . $this->db->quote($name) . ", $nameExt), \"Title\" = "
                . $this->db->quote($name) . " WHERE $notFolder AND (\"FileFilename\" IS NULL OR \"FileFilename\" = '')"
            );
        }

        if ($scrubLinks) {
            $this->reporter->line('rewrote asset links in ' . $this->scrubAssetLinks($name, false) . ' content values');
        }
    }

    /**
     * Rewrite links to asset files inside content (HTML, shortcodes, URLs in any text column of any
     * table), so old file names - which can themselves be personal, e.g. "Jane-Smith-CV.pdf" - don't
     * survive in page content:  /assets/Uploads/Jane-Smith-CV.pdf -> /assets/Uploads/normannlou.pdf
     * Shortcodes keep their id="..", so they keep pointing at the same File record.
     */
    private function scrubAssetLinks(string $name, bool $dryRun): int
    {
        $pattern = '#(?<![\w.-])((?:(?:https?:)?//[^/\s"\'<>]+)?/assets/(?:[^"\'\s\[\]<>?\#]*/)?)'
            . '([^/"\'\s\[\]<>?\#()]+)\.([A-Za-z0-9]{1,5})(?=[?\#"\'\s\[\]<>,)]|$)#i';
        $replace = fn (array $m) => $m[1] . $name . '.' . strtolower($m[3]);
        $changed = 0;
        foreach ($this->db->tables() as $table) {
            $pk = $this->db->column($table, 'ID');
            if (!$pk) {
                continue;
            }
            foreach ($this->db->columnInfo($table) as $info) {
                if (!in_array($info['type'], ['varchar', 'text', 'mediumtext', 'longtext'], true)) {
                    continue;
                }
                $col = Db::q($info['name']);
                $rows = $this->db->rows(
                    'SELECT ' . Db::q($pk) . " AS \"__pk\", $col AS \"__v\" FROM " . Db::q($table)
                    . " WHERE $col LIKE '%/assets/%'"
                );
                foreach ($rows as $row) {
                    $new = preg_replace_callback($pattern, $replace, (string) $row['__v']);
                    if ($new === null || $new === $row['__v']) {
                        continue;
                    }
                    $changed++;
                    if (!$dryRun) {
                        $this->db->exec(
                            'UPDATE ' . Db::q($table) . " SET $col = ? WHERE " . Db::q($pk) . ' = ?',
                            [$new, $row['__pk']]
                        );
                    }
                }
            }
        }
        return $changed;
    }

    /**
     * Directory of placeholder.<ext> files: the module's own set (the smallest valid file for every
     * extension Silverstripe allows by default), or a project's own set via assets.placeholder_dir
     * (relative to the project root).
     */
    private function placeholderDir(): string
    {
        $dir = (string) ($this->config['placeholder_dir'] ?? '');
        if ($dir === '') {
            return dirname(__DIR__, 2) . '/placeholders';
        }
        return str_starts_with($dir, '/') ? $dir : rtrim(BASE_PATH, '/') . '/' . $dir;
    }

    /**
     * Placeholder for an extension; extensions without one (e.g. proprietary archive formats)
     * get the extension-less text placeholder.
     */
    private function placeholderContent(string $dir, string $ext): string
    {
        $file = $dir . '/placeholder' . ($ext === '' ? '' : '.' . $ext);
        if ($ext !== '' && preg_match('/^[a-z0-9]+$/', $ext) && is_file($file)) {
            return (string) file_get_contents($file);
        }
        return (string) file_get_contents($dir . '/placeholder');
    }

    /**
     * @return array{0:string,1:string} [directory with trailing slash, lower-case extension]
     */
    private function split(string $filename): array
    {
        $dir = str_contains($filename, '/') ? substr($filename, 0, strrpos($filename, '/') + 1) : '';
        $base = basename($filename);
        $ext = str_contains($base, '.') ? strtolower(substr($base, strrpos($base, '.') + 1)) : '';
        return [$dir, $ext];
    }

    /**
     * Generated / system files in the public store that aren't uploads (assets.keep_paths globs).
     */
    private function isKept(string $path): bool
    {
        $keep = (array) ($this->config['keep_paths'] ?? ['web.config', 'error-*.html', '_tinymce/*', '_combinedfiles/*', '_graphql/*']);
        foreach ($keep as $pattern) {
            if (fnmatch((string) $pattern, $path)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return string[]
     */
    private function listFiles(Filesystem $filesystem, bool $isPublic): array
    {
        $files = [];
        foreach ($filesystem->listContents('', true) as $item) {
            if (!$item->isFile()) {
                continue;
            }
            $path = $item->path();
            // Skip dot-files/dirs (.htaccess, web.config's siblings, the .protected store inside public)
            if (preg_match('#(^|/)\.#', $path)) {
                continue;
            }
            if ($isPublic && $this->isKept($path)) {
                continue;
            }
            $files[] = $path;
        }
        return $files;
    }
}
