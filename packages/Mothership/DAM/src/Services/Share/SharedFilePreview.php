<?php

namespace Mothership\DAM\Services\Share;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Mothership\DAM\Exceptions\ContentUnavailable;
use Mothership\DAM\Helpers\AssetHelper;
use Mothership\DAM\Models\Asset;
use Mothership\DAM\Models\AssetFile;
use Mothership\DAM\Models\Directory;
use Mothership\DAM\Models\FileObject;
use Mothership\DAM\Models\Share;
use Mothership\DAM\Services\ContentStore;
use Mothership\DAM\Services\DngPreviewService;
use Mothership\DAM\Services\HeifPreviewService;
use Mothership\DAM\Services\LargeRasterPreviewService;
use Mothership\DAM\Services\ModelFileThumbnailService;
use Mothership\DAM\Support\AdobeFormats;
use Mothership\DAM\Support\DerivativeImages;
use Mothership\DAM\Support\PdfPoster;
use Mothership\DAM\Support\PreviewKinds;
use Mothership\DAM\Support\StackFileThumbnail;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * A-contract 3 (2026-10-19): what a share link shows of one of its files (SharedFiles). Thumbnails and still previews
 * are sha-keyed derivatives of the file's own bytes, never a path read from meta_data, so a link can never be pointed at
 * another file. Video, audio and PDF previews are the original inline, and only while the link allows downloads. A
 * model or any other type has no preview (404); the page offers its download instead. No answer here is an attachment.
 */
final class SharedFilePreview
{
    /** Kinds whose preview is the original itself, so a preview-only link refuses it (403). */
    private const ORIGINAL_KINDS = ['video', 'audio', 'pdf'];

    /** PD8: the derivative recipes of a GIF's first-frame still (gifStill()), apart from the animated `thumbnail.gif` / `preview-1920.gif`. */
    private const GIF_STILL_THUMBNAIL = 'still-thumbnail';

    private const GIF_STILL_PREVIEW = 'still-preview-1920';

    /** Still kinds a screen-sized derivative is made for. */
    private const STILL_PREVIEWS = [StackFileThumbnail::KIND_RASTER, StackFileThumbnail::KIND_HEIF, StackFileThumbnail::KIND_DNG];

    public function __construct(
        private readonly ContentStore $contentStore,
        private readonly DngPreviewService $dngPreviewService,
        private readonly HeifPreviewService $heifPreviewService,
    ) {}

    /** 'image', 'video', 'audio', 'pdf', 'model', 'text' or 'other' (SharedFileRow.kind). */
    public static function kind(AssetFile $file, Asset $asset): string
    {
        $mime = self::mime($file);
        $still = StackFileThumbnail::kindOf($file, $asset);

        return match (true) {
            $still === PreviewKinds::FIGCRAFT                                                                 => 'other',
            $still === StackFileThumbnail::KIND_MODEL                                                         => 'model',
            $still !== null && $still !== StackFileThumbnail::KIND_PDF, $mime === 'image/svg+xml'             => 'image',
            str_starts_with($mime, 'video/')                                                                  => 'video',
            str_starts_with($mime, 'audio/')                                                                  => 'audio',
            $still === StackFileThumbnail::KIND_PDF, AdobeFormats::isPdfRenderable($file->extension(), $mime) => 'pdf',
            str_starts_with($mime, 'text/'), in_array($mime, ['application/json', 'application/xml'], true)   => 'text',
            default                                                                                           => 'other',
        };
    }

    /** What the page can show of the file (SharedFileRow.preview_kind): 'image', 'video', 'audio', 'pdf' or 'none'. */
    public static function previewKind(Share $share, AssetFile $file, Asset $asset): string
    {
        $kind = self::kind($file, $asset);

        if ($kind === 'image') {
            return self::mime($file) === 'image/svg+xml' || in_array(StackFileThumbnail::kindOf($file, $asset), self::STILL_PREVIEWS, true) ? 'image' : 'none';
        }

        return in_array($kind, self::ORIGINAL_KINDS, true) && $share->allowsDownload() && AssetHelper::isInlineSafeMime(self::mime($file))
            ? $kind
            : 'none';
    }

    /** The file's picture, or null (the caller answers 404) when it has none or its bytes are gone. */
    public function thumbnail(AssetFile $file, Asset $asset): ?Response
    {
        $object = $this->readable($file);

        if ($object === null) {
            return null;
        }

        try {
            if (self::mime($file) === 'image/svg+xml') {
                // An SVG is its own thumbnail; no copy is cached (as the share card does).
                return $this->contentStore->deliver(object: $object, filename: SharedFiles::fileName($file, $asset), disposition: HeaderUtils::DISPOSITION_INLINE, mimeType: 'image/svg+xml');
            }

            $still = StackFileThumbnail::kindOf($file, $asset);
            $extension = strtolower($file->extension());

            if (self::mime($file) === 'image/gif') {
                return $this->gifStill(object: $object, recipe: self::GIF_STILL_THUMBNAIL, maxSize: 300);
            }

            if (in_array($still, [StackFileThumbnail::KIND_RASTER, StackFileThumbnail::KIND_HEIF], true)) {
                return $this->derivative(object: $object, destination: DerivativeImages::shareStill((string) $object->sha256, 'thumbnail', $extension), sourceExtension: $extension, maxSize: 300);
            }

            $path = match (true) {
                $still === PreviewKinds::FIGCRAFT                                                                       => null,
                $still === StackFileThumbnail::KIND_DNG                                                                 => $this->dngPreviewService->ensureForObject(object: $object, thumbnail: true, budgetSeconds: 10),
                $still === StackFileThumbnail::KIND_MODEL                                                               => ModelFileThumbnailService::path((string) $object->sha256, (int) $file->dam_asset_id),
                in_array($still, [StackFileThumbnail::KIND_IMAGE, StackFileThumbnail::KIND_TIFF], true)                 => $this->libraryPicture((string) $object->sha256),
                $still === StackFileThumbnail::KIND_PDF, AdobeFormats::isPdfRenderable($extension, $object->mime_type)  => PdfPoster::ensure($object),
                default                                                                                                 => DerivativeImages::poster((string) $object->sha256),
            };

            return $path !== null && Storage::disk(Directory::getAssetDisk())->exists($path) ? $this->storedFile($path) : null;
        } catch (\Throwable $e) {
            Log::warning('DAM share file thumbnail failed: '.$e->getMessage(), ['asset_file' => (int) $file->id]);

            return null;
        }
    }

    /** The file shown in the page, or 403/404 per the policy above. */
    public function preview(Share $share, AssetFile $file, Asset $asset): Response
    {
        $kind = self::kind($file, $asset);
        $previewKind = self::previewKind($share, $file, $asset);

        if ($previewKind === 'none') {
            abort_if(in_array($kind, self::ORIGINAL_KINDS, true) && ! $share->allowsDownload(), 403);
            abort(404);
        }

        $object = $this->readable($file);
        abort_if($object === null, 404);

        if ($previewKind !== 'image' || self::mime($file) === 'image/svg+xml') {
            // previewKind() admitted only an inline-safe type, so ContentStore keeps the inline disposition.
            return $this->contentStore->deliver(object: $object, filename: SharedFiles::fileName($file, $asset), disposition: HeaderUtils::DISPOSITION_INLINE, mimeType: self::mime($file));
        }

        try {
            $response = $this->stillPreview(object: $object, file: $file, asset: $asset);
        } catch (\Throwable $e) {
            Log::warning('DAM share file preview failed: '.$e->getMessage(), ['asset_file' => (int) $file->id]);
            $response = null;
        }

        abort_if($response === null, 404);

        return $response;
    }

    /**
     * A cached derivative of an image blob, made on first request and keyed by the blob's sha (moved from
     * SharedViewerController). Never wider than the source: a public route never upscales a small image.
     */
    public function derivative(FileObject $object, string $destination, string $sourceExtension, int $maxSize): Response
    {
        $disk = Directory::getAssetDisk();

        if (Storage::disk($disk)->exists($destination)) {
            return $this->storedFile($destination);
        }

        if ($made = $this->decodedStill(object: $object, destination: $destination, sourceExtension: $sourceExtension, maxSize: $maxSize)) {
            return $made;
        }

        // A share link's own GIF copy keeps its animation (PD8), made by libvips in its own process so the frames
        // never count against this worker's memory_limit.
        $format = DerivativeImages::formatOf($destination);
        if ($format === 'gif' && ($animated = $this->animatedGif(object: $object, destination: $destination, maxSize: $maxSize)) !== null) {
            return $animated;
        }

        // Without libvips a GIF is read whole and decoded in this worker; past GD_SOURCE_BYTES the caller's placeholder answers.
        if ($format === 'gif' && (int) $object->size > self::GD_SOURCE_BYTES) {
            throw new \RuntimeException('GIF too large to read in PHP without libvips.');
        }

        $stream = $this->contentStore->open($object);

        try {
            $bytes = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        // Every frame is decoded in GD only for a GIF copy small enough to hold (libvips unavailable); otherwise the first
        // frame alone. The admin grid thumbnail of a GIF is a WebP still. Decoding every frame of a large animated GIF in
        // GD runs the worker out of memory (production's bundled GD counts each frame against memory_limit).
        // Even the first frame of a GIF is held whole by GD before it is resized: past GD_STILL_BYTES the caller's placeholder
        // answers instead.
        if ($format === 'gif' && ! self::gifStillFitsGd($bytes)) {
            throw new \RuntimeException('GIF canvas too large to decode in PHP without libvips.');
        }

        $animate = $format === 'gif' && self::gifFitsGd($bytes);

        try {
            $image = (new ImageManager(new Driver, decodeAnimation: $animate))->decode($bytes);
        } catch (\Throwable $e) {
            if (! $animate) {
                throw $e;
            }

            // Intervention's GIF splitter refuses frames that carry no graphic control extension; the first frame still decodes.
            Log::info('DAM share GIF: GD could not decode every frame; serving the first.', ['file_object' => $object->id, 'error' => $e->getMessage()]);
            $animate = false;
            $image = (new ImageManager(new Driver, decodeAnimation: false))->decode($bytes);
        }

        // A GIF copy is bounded on both sides, as `vips thumbnail` bounds it; other share stills keep their width-only bound.
        $image = $format === 'gif' ? $image->scaleDown(width: $maxSize, height: $maxSize) : $image->scaleDown(width: $maxSize);
        $imageData = DerivativeImages::encodeFor($image, $format);

        // A one-frame stand-in for an animated GIF copy is served but never cached under the animated key, so the next
        // request tries libvips again instead of keeping the still for good.
        if ($format !== 'gif' || $animate) {
            Storage::disk($disk)->put($destination, $imageData);
        }

        return response($imageData, 200)->header('Content-Type', DerivativeImages::contentType($format));
    }

    /** GD holds about five bytes a pixel per frame; above this the animation is not decoded in PHP. */
    private const GD_ANIMATION_BYTES = 64 * 1024 * 1024;

    /** Above this even one frame (five bytes a pixel) is not decoded in PHP: half the 512 MB worker. */
    private const GD_STILL_BYTES = 256 * 1024 * 1024;

    /** Above this a GIF source is not read into PHP for the GD fallback, leaving the worker room for its decoded canvas. */
    private const GD_SOURCE_BYTES = 128 * 1024 * 1024;

    /**
     * An animated GIF copy at most `$maxSize` on its long side, made by `vips thumbnail` with every frame (`[n=-1]`), or
     * null when libvips is missing or fails (the caller then decodes in GD, bounded by gifFitsGd(), and caches only an
     * animated result).
     */
    private function animatedGif(FileObject $object, string $destination, int $maxSize): ?Response
    {
        $local = null;
        $output = tempnam(sys_get_temp_dir(), 'dam_share_gif_');
        $made = $output.'.gif';
        $handedOff = false;

        try {
            $local = $this->contentStore->localPath($object, 'gif');
            $result = Process::timeout(120)->run(['vips', 'thumbnail', $local->path.'[n=-1]', $made, (string) $maxSize, '--height', (string) $maxSize, '--size', 'down']);

            $info = is_file($made) ? @getimagesize($made) : false;

            if (! $result->successful() || ! is_array($info) || $info['mime'] !== 'image/gif') {
                Log::info('DAM share GIF: libvips could not make the animated copy.', ['file_object' => $object->id, 'error' => trim($result->errorOutput())]);

                return null;
            }

            // Every frame is kept, so the copy is streamed to storage and served from there, never read into this worker.
            if (self::publish(localPath: $made, destination: $destination)) {
                return $this->storedFile($destination, 'image/gif');
            }

            // Storage refused the copy: this request still gets it, sent from the temporary file (deleted once sent), and
            // the next request tries again.
            Log::info('DAM share GIF: the animated copy could not be cached.', ['file_object' => $object->id]);
            $response = (new BinaryFileResponse($made, 200, ['Content-Type' => 'image/gif']))->deleteFileAfterSend();
            $handedOff = true;

            return $response;
        } catch (\Throwable $e) {
            Log::info('DAM share GIF: libvips could not make the animated copy.', ['file_object' => $object->id, 'error' => $e->getMessage()]);

            return null;
        } finally {
            $local?->release();
            @unlink($output);

            if (! $handedOff) {
                @unlink($made);
            }
        }
    }

    /**
     * Streams a local file to `$destination` through a pending key, as LargeRasterPreviewService does, so a reader never
     * sees a partial copy. True once the destination exists. The pending key is removed whatever happens.
     */
    private static function publish(string $localPath, string $destination): bool
    {
        $storage = Storage::disk(Directory::getAssetDisk());
        $pending = $destination.'.pending.'.Str::random(12);
        $handle = fopen($localPath, 'rb');

        if (! is_resource($handle)) {
            return false;
        }

        try {
            try {
                $staged = $storage->put($pending, $handle);
            } finally {
                fclose($handle);
            }

            if (! $staged) {
                return false;
            }

            if ($storage->exists($destination) || $storage->move($pending, $destination)) {
                return true;
            }

            // Another request may have published the same copy first.
            return self::publishedBy(destination: $destination);
        } catch (\Throwable) {
            return self::publishedBy(destination: $destination);
        } finally {
            try {
                $storage->delete($pending);
            } catch (\Throwable) {
                // Best effort: a leftover pending key is never served.
            }
        }
    }

    /** Whether `$destination` exists; a storage error counts as no, so the caller sends its own copy. */
    private static function publishedBy(string $destination): bool
    {
        try {
            return Storage::disk(Directory::getAssetDisk())->exists($destination);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether GD can hold every frame of these GIF bytes: width × height × frames × 5 bytes within GD_ANIMATION_BYTES.
     * Frames are image descriptors found by walking the GIF's blocks; a file that cannot be walked to its trailer is
     * treated as not fitting, so a doubtful file gets a still.
     */
    private static function gifFitsGd(string $bytes): bool
    {
        $size = @getimagesizefromstring($bytes);
        if (! is_array($size) || (int) $size[0] < 1 || (int) $size[1] < 1) {
            return false;
        }

        $maxFrames = intdiv(self::GD_ANIMATION_BYTES, (int) $size[0] * (int) $size[1] * 5);
        $frames = self::gifFrameCount(bytes: $bytes, stopAfter: $maxFrames);

        return $frames !== null && $frames >= 1 && $frames <= $maxFrames;
    }

    /** Whether GD can hold one frame of these GIF bytes: the canvas at five bytes a pixel within GD_STILL_BYTES. */
    private static function gifStillFitsGd(string $bytes): bool
    {
        $size = @getimagesizefromstring($bytes);

        return is_array($size) && (int) $size[0] * (int) $size[1] * 5 <= self::GD_STILL_BYTES;
    }

    /**
     * The image descriptors in a GIF, read block by block from the header to the trailer. Counting stops once it passes
     * `$stopAfter`. Null when the bytes are not a GIF or end before the trailer.
     */
    private static function gifFrameCount(string $bytes, int $stopAfter): ?int
    {
        $length = strlen($bytes);
        if ($length < 13 || ! in_array(substr($bytes, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            return null;
        }

        $colorTable = static fn (int $flags): int => ($flags & 0x80) !== 0 ? 3 * (2 << ($flags & 0x07)) : 0;
        $position = 13 + $colorTable(ord($bytes[10]));
        $frames = 0;

        while ($position < $length) {
            switch (ord($bytes[$position])) {
                case 0x3B:
                    return $frames;
                case 0x21:
                    $position += 2;
                    break;
                case 0x2C:
                    if (++$frames > $stopAfter) {
                        return $frames;
                    }
                    if ($position + 10 >= $length) {
                        return null;
                    }
                    $position += 10 + $colorTable(ord($bytes[$position + 9])) + 1;
                    break;
                default:
                    return null;
            }

            // Data sub-blocks: a length byte, that many bytes, until a zero length.
            while (true) {
                if ($position >= $length) {
                    return null;
                }
                $blockSize = ord($bytes[$position]);
                $position += 1 + $blockSize;
                if ($blockSize === 0) {
                    break;
                }
            }
        }

        return null;
    }

    /** WebP for a HEIF or a main TIFF. Stack TIFFs only use an existing picture in thumbnail(). */
    public function decodedStill(FileObject $object, string $destination, string $sourceExtension, int $maxSize): ?Response
    {
        $kind = StackFileThumbnail::kind($object->mime_type, 'file.'.$sourceExtension);
        if (! in_array($kind, [StackFileThumbnail::KIND_HEIF, StackFileThumbnail::KIND_TIFF], true)) {
            return null;
        }

        if (Storage::disk(Directory::getAssetDisk())->exists($destination)) {
            return $this->storedFile($destination, 'image/webp');
        }

        $local = $this->contentStore->localPath($object, $sourceExtension);

        try {
            $made = $kind === StackFileThumbnail::KIND_TIFF ? app(LargeRasterPreviewService::class)->generateIfNeeded(
                disk: Directory::getAssetDisk(), sourcePath: (string) $object->path,
                destinationPath: $destination, maxSize: $maxSize, localSource: $local->path,
            ) : $this->heifPreviewService->generateIfHeif(
                disk: Directory::getAssetDisk(),
                localSource: $local->path,
                destinationPath: $destination,
                maxSize: $maxSize,
            );
        } finally {
            $local->release();
        }

        return $made ? $this->storedFile($destination, 'image/webp') : null;
    }

    /**
     * A TIFF, PSD or other image GD cannot decode: the poster, else the WebP thumbnail the library already made
     * (StackFileThumbnail's order), or null. Its bytes are never loaded or decoded here.
     */
    private function libraryPicture(string $sha256): ?string
    {
        foreach ([DerivativeImages::poster($sha256), DerivativeImages::thumbnail($sha256, 'webp')] as $path) {
            if (Storage::disk(Directory::getAssetDisk())->exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /** A derivative already on the asset disk (moved from SharedViewerController::fileResponse()). */
    public function storedFile(string $path, ?string $mimeType = null): Response
    {
        $disk = Directory::getAssetDisk();

        if ($disk === Directory::ASSETS_DISK_AWS) {
            return $this->contentStore->deliverStoredFile(disk: $disk, path: $path, mimeType: $mimeType);
        }

        $headers = AssetHelper::assetResponseHeaders();

        // A custom thumbnail declares its type when it is stored; everything else is sniffed as before.
        if ($mimeType !== null) {
            $headers['Content-Type'] = $mimeType;
        }

        return response()->file(Storage::disk($disk)->path($path), $headers);
    }

    private function stillPreview(FileObject $object, AssetFile $file, Asset $asset): ?Response
    {
        if (StackFileThumbnail::kindOf($file, $asset) === StackFileThumbnail::KIND_DNG) {
            $path = $this->dngPreviewService->ensureForObject(object: $object, thumbnail: false, budgetSeconds: 10);

            return $path === null ? null : $this->storedFile($path)->setCache(['private' => true, 'max_age' => 0, 'must_revalidate' => true]);
        }

        if (self::mime($file) === 'image/gif') {
            return $this->gifStill(object: $object, recipe: self::GIF_STILL_PREVIEW, maxSize: 1920);
        }

        $extension = strtolower($file->extension());

        return $this->derivative(object: $object, destination: DerivativeImages::shareStill((string) $object->sha256, 'preview-1920', $extension), sourceExtension: $extension, maxSize: 1920);
    }

    /**
     * PD8 for a link's main file on a preview-only link: the first-frame still of the original (screen size), never the
     * animated bytes. Delivered by the share's default preview route and thumbnail route.
     */
    public function gifPreviewStill(FileObject $object): Response
    {
        return $this->gifStill(object: $object, recipe: self::GIF_STILL_PREVIEW, maxSize: 1920);
    }

    /** gifPreviewStill() at thumbnail size. */
    public function gifThumbnailStill(FileObject $object): Response
    {
        return $this->gifStill(object: $object, recipe: self::GIF_STILL_THUMBNAIL, maxSize: 300);
    }

    /**
     * PD8: a GIF's first frame as a still, never wider than the source. WebP, because it is ADR 0009's format for
     * generated rasters and keeps a GIF's transparency at a fraction of PNG's size. It is cached under its own recipe,
     * never the GIF's `thumbnail.gif` / `preview-1920.gif`, since derivative() serves whatever sits there and other
     * code caches an animated copy at that path.
     */
    private function gifStill(FileObject $object, string $recipe, int $maxSize): Response
    {
        $disk = Directory::getAssetDisk();
        $destination = DerivativeImages::key((string) $object->sha256, $recipe, 'webp');

        if (Storage::disk($disk)->exists($destination)) {
            return $this->storedFile(path: $destination, mimeType: 'image/webp');
        }

        $stream = $this->contentStore->open($object);

        try {
            $bytes = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        $image = (new ImageManager(new Driver, decodeAnimation: false))->decode($bytes)->scaleDown(width: $maxSize);
        $imageData = (string) $image->encode(new WebpEncoder);

        Storage::disk($disk)->put($destination, $imageData);

        return response($imageData, 200)->header('Content-Type', 'image/webp');
    }

    /** The file's blob checked like every read (own locator, present, recorded size), or null when it is gone. */
    private function readable(AssetFile $file): ?FileObject
    {
        $object = $file->fileObject;

        if (! $object instanceof FileObject) {
            return null;
        }

        try {
            return $this->contentStore->ensureAvailable($object);
        } catch (ContentUnavailable) {
            return null;
        }
    }

    private static function mime(AssetFile $file): string
    {
        return strtolower(trim(explode(';', (string) $file->fileObject?->mime_type)[0]));
    }
}
