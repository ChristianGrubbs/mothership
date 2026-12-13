<?php

declare(strict_types=1);

namespace Mothership\DAM\Services;

use Illuminate\Support\Facades\Storage;
use Mothership\DAM\Exceptions\ContentUnavailable;
use Mothership\DAM\Models\Directory;
use Mothership\DAM\Models\FileObject;
use Mothership\DAM\Support\DerivativeImages;
use Mothership\DAM\Support\RequestId;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use ZipArchive;

/** An authenticated image, never a document viewer executing code supplied by an archive. */
final class FigCraftPreview
{
    private const MAX_DOCUMENT = 3_500_000;

    private const MAX_THUMBNAIL = 1_048_576;

    private const MAX_PAGES = 6;

    public function __construct(private readonly ContentStore $store) {}

    public function response(FileObject $object): ?Response
    {
        if ($object->size > 1_073_741_824) {
            return null;
        }

        $disk = Storage::disk(Directory::getAssetDisk());
        $recipe = 'figcraft-v1-'.substr(hash('sha256', app()->getLocale()), 0, 8);
        $key = DerivativeImages::key($object->sha256, $recipe, 'svg');
        try {
            $svg = $disk->exists($key) ? $disk->get($key) : null;
            if (is_string($svg) && str_ends_with($svg, '</svg>')) {
                $this->store->ensureAvailable($object);
            } else {
                $unsupported = DerivativeImages::key($object->sha256, $recipe, 'none');
                if ($disk->exists($unsupported)) {
                    return null;
                }
                // localPath verifies the original and rejects short downloads before parsing.
                $file = $this->store->localPath(object: $object, extension: 'figcraft');
                try {
                    $svg = $this->read($file->path);
                } finally {
                    $file->release();
                }
                if ($svg === null) {
                    $disk->put($unsupported, 'unsupported');
                    $this->log(object: $object, outcome: 'unsupported');

                    return null;
                }
                $disk->put($key, $svg);
                $this->log(object: $object, outcome: str_contains($svg, 'data:image/png') ? 'thumbnail' : 'layout');
            }

            // Never redirect to an object store. Every copy, including a cached one, needs this CSP.
            return response($svg, 200, [
                'Content-Type'            => 'image/svg+xml',
                'X-Content-Type-Options'  => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; img-src data:; sandbox",
                'Cache-Control'           => 'private, no-cache',
            ])->setEtag(hash('sha256', $svg));
        } catch (ContentUnavailable $e) {
            throw $e;
        } catch (Throwable) {
            $this->log(object: $object, outcome: 'failed');

            return null;
        }
    }

    /** Only two root entries are read. No extraction, image references, linked fonts or scripts. */
    public function read(string $path): ?string
    {
        $zip = new ZipArchive;
        $opened = $zip->open($path, ZipArchive::RDONLY);
        if (in_array($opened, [ZipArchive::ER_NOZIP, ZipArchive::ER_INCONS, ZipArchive::ER_MULTIDISK], true)) {
            return null;
        }
        if ($opened !== true) {
            throw new RuntimeException('figcraft_open_failed');
        }
        try {
            $stat = $zip->statName('document.json');
            if (! $stat || $zip->numFiles > 20_000) {
                return null;
            }
            $large = $stat['size'] > self::MAX_DOCUMENT;
            $raw = $zip->getFromName('document.json', $large ? 256 : self::MAX_DOCUMENT);
            if (! is_string($raw) || strlen($raw) !== ($large ? 256 : $stat['size'])) {
                throw new RuntimeException('figcraft_document_read_failed');
            }
            $document = null;
            if ($large) {
                // Large native kits can have a 100 MB manifest. Read the version prefix only,
                // and allow only a separately verified bitmap for such a kit.
                if (! preg_match('/^\s*\{\s*"format"\s*:\s*"figcraft"\s*,\s*"version"\s*:\s*1\s*,/', $raw)) {
                    return null;
                }
            } else {
                if (substr_count($raw, ',') > 250_000 || substr_count($raw, '[') + substr_count($raw, '{') > 75_000) {
                    return null;
                }
                $document = json_decode($raw, false, 64);
                if (($document->format ?? null) !== 'figcraft' || ($document->version ?? null) !== 1
                    || ! is_array($document->pages ?? null) || ! is_object($document->nodes ?? null)) {
                    return null;
                }
            }
            $thumbnail = $this->thumbnail($zip);
            if ($thumbnail === null && empty($document->pages)) {
                return null;
            }

            return $this->overview(document: $document, thumbnail: $thumbnail);
        } finally {
            $zip->close();
        }
    }

    private function thumbnail(ZipArchive $zip): ?string
    {
        $info = $zip->statName('thumbnail.png');
        if (! $info || $info['size'] > self::MAX_THUMBNAIL) {
            return null;
        }
        $png = $zip->getFromName('thumbnail.png', self::MAX_THUMBNAIL);
        if (! is_string($png) || strlen($png) !== $info['size']) {
            throw new RuntimeException('figcraft_thumbnail_read_failed');
        }
        $dimensions = @getimagesizefromstring($png);
        if (! $dimensions || $dimensions[2] !== IMAGETYPE_PNG || max($dimensions[0], $dimensions[1]) > 1024) {
            return null;
        }
        $image = @imagecreatefromstring($png);
        if (! $image) {
            return null;
        }
        imagesavealpha($image, true);
        ob_start();
        try {
            return imagepng($image) ? base64_encode((string) ob_get_contents()) : null;
        } finally {
            ob_end_clean();
        }
    }

    private function overview(?object $document, ?string $thumbnail): string
    {
        $pages = $document->pages ?? [];
        $count = count($pages);
        $shown = min(self::MAX_PAGES, $count);
        $label = $thumbnail ? trans('dam::figcraft.thumbnail') : trans('dam::figcraft.layout');
        $title = self::text($label);
        $caption = $count ? self::text(trans('dam::figcraft.pages', ['shown' => $shown, 'total' => $count])) : '';
        $height = 88 + ($thumbnail ? 432 : 0) + $shown * ($thumbnail ? 40 : 246);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1000" height="'.$height.'" viewBox="0 0 1000 '.$height.'" font-family="system-ui,sans-serif" fill="#182437">'
            .'<rect width="100%" height="100%" fill="#f4f6f9"/><text x="32" y="46" font-size="24" font-weight="600">FigCraft · '.$title.'</text>'
            .'<text x="968" y="46" text-anchor="end" font-size="19">'.$caption.'</text>';
        $y = 76;
        if ($thumbnail) {
            $svg .= '<image x="28" y="70" width="944" height="408" href="data:image/png;base64,'.$thumbnail.'"/>';
            $y += 432;
        }
        foreach (array_slice($pages, 0, $shown) as $i => $pageId) {
            $page = is_int($pageId) ? ($document->nodes->{$pageId} ?? null) : null;
            $name = self::text($page->name ?? trans('dam::figcraft.page', ['number' => $i + 1]));
            $children = is_array($page->children ?? null) ? $page->children : [];
            $layers = self::text(trans('dam::figcraft.frames', ['count' => count($children)]));
            $svg .= '<text x="32" y="'.($y + 18).'" font-size="20">'.$name.'</text>'
                .'<text x="968" y="'.($y + 18).'" text-anchor="end" font-size="17" fill="#53647c">'.$layers.'</text>';
            if (! $thumbnail) {
                foreach (array_slice($children, 0, 4) as $index => $id) {
                    $node = is_int($id) ? ($document->nodes->{$id} ?? null) : null;
                    if (is_object($node)) {
                        $svg .= $this->frame(node: $node, nodes: $document->nodes, x: 32 + 238 * $index, y: $y + 34);
                    }
                }
            }
            $y += $thumbnail ? 40 : 246;
        }

        return $svg.'</svg>';
    }

    /** A labelled structural diagram of the first four frames. Coordinates are numbers, never archive markup. */
    private function frame(object $node, object $nodes, int $x, int $y): string
    {
        $w = max(1, self::number($node->width ?? 0));
        $h = max(1, self::number($node->height ?? 0));
        $svg = '<g transform="translate('.$x.' '.$y.')"><rect width="222" height="182" rx="10" fill="#fff"/>'
            .'<svg x="10" y="8" width="202" height="126" viewBox="0 0 '.$w.' '.$h.'"><rect width="100%" height="100%" fill="#e4eaf3"/>';
        foreach (array_slice(is_array($node->children ?? null) ? $node->children : [], 0, 40) as $id) {
            $child = is_int($id) ? ($nodes->{$id} ?? null) : null;
            if (! is_object($child) || ($child->visible ?? true) === false) {
                continue;
            }
            $left = self::number($child->transform[4] ?? 0);
            $top = self::number($child->transform[5] ?? 0);
            $width = max(0, self::number($child->width ?? 0));
            $height = max(0, self::number($child->height ?? 0));
            $svg .= '<rect x="'.$left.'" y="'.$top.'" width="'.$width.'" height="'.$height.'" fill="#6e93c9" fill-opacity=".46" stroke="#375f96" vector-effect="non-scaling-stroke"/>';
        }

        return $svg.'</svg><text x="10" y="153" font-size="15">'.self::text($node->name ?? '', 21).'</text>'
            .'<text x="10" y="172" font-size="13" fill="#53647c">'.$w.' × '.$h.'</text></g>';
    }

    private static function text(mixed $value, int $length = 46): string
    {
        $value = is_string($value) ? mb_strimwidth($value, 0, $length, '…') : '';

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) max(-100000, min(100000, (float) $value)) : 0;
    }

    private function log(FileObject $object, string $outcome): void
    {
        if (config('dam.figcraft_logging')) {
            $record = ['ts' => now()->toIso8601String(), 'run_id' => RequestId::current(), 'level' => 'debug',
                'event'     => 'figcraft.preview', 'loc' => self::class, 'ctx' => ['object_id' => (int) $object->id, 'outcome' => $outcome]];
            @file_put_contents(storage_path('logs/figcraft-preview.jsonl'), json_encode($record).PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    }
}
