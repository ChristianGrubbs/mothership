<?php

declare(strict_types=1);

namespace Mothership\DAM\Processing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Mothership\DAM\Models\AssetFile;
use Mothership\DAM\Models\FileObject;
use Mothership\DAM\Processing\Recipes\WatermarkRecipe;
use Mothership\DAM\Services\Access\AccessContext;
use Mothership\DAM\Services\Access\AssetAccessDecision;
use Mothership\DAM\Services\ContentStore;
use Mothership\DAM\Services\DisplayedAspectRatio;
use Mothership\DAM\Services\Stack\StackMembers;
use Mothership\DAM\Support\BatchLog;
use Mothership\User\Models\Admin;

/** The job and the download recheck both pinned revisions. Nothing enters the publication pipeline. */
final class WatermarkDownloads
{
    public function __construct(
        private AssetAccessDecision $access,
        private StackMembers $members,
        private BatchService $batches,
        private DisplayedAspectRatio $ratios,
        private ContentStore $store,
        private MediaTools $tools,
        private WatermarkRecipe $recipe,
    ) {}

    public function source(Admin $admin, array $params): AssetFile
    {
        abort_unless($admin->status && BatchService::adminMay(admin: $admin, permission: 'dam.asset.process')
            && BatchService::adminMay(admin: $admin, permission: 'dam.asset.download'), 403);
        $asset = $this->access->for(
            context: AccessContext::forAdmin(admin: $admin, purpose: AccessContext::PURPOSE_DOWNLOAD),
            asset: (int) $params['asset_id'],
        )->allowedOrFail();
        $file = $this->members->findFile(asset: $asset, fileId: (int) $params['file_id']);
        abort_unless($file !== null, 404);
        $mime = (string) $file->fileObject->mime_type;
        abort_unless(str_starts_with($mime, 'video/') || $mime === 'application/mp4', 422);

        return $file->setRelation('asset', $asset);
    }

    public function ratio(AssetFile $source): ?string
    {
        return $this->ratios->describe(
            fileType: 'video', extension: (string) $source->extension(), technical: $source->fileObject->technical ?? [],
            metadata: $source->attachment->is_representative ? ($source->asset->meta_data ?? []) : [],
        )['ratio'] ?? null;
    }

    public function overlay(Admin $admin, int $assetId, ?int $fileId): AssetFile
    {
        $file = $this->batches->overlayRevision(requester: $admin, via: AccessContext::VIA_LIBRARY, assetId: $assetId);
        if (! $file->is_current || ! $file->fileObject || ($fileId !== null && (int) $file->id !== $fileId)) {
            throw ValidationException::withMessages(['overlay_asset_id' => [trans('dam::app.admin.batch.validation.overlay-unavailable')]]);
        }

        return $file;
    }

    public static function directory(string $id): string
    {
        return storage_path('app/dam-watermarks/'.$id);
    }

    public static function record(string $id, array $params, string $state): void
    {
        // Waiting for a video worker must not consume the render or download window.
        $expires = $state === 'queued' ? now()->addDay() : now()->addHour();
        Cache::put('watermark:'.$id, ['state' => $state, 'params' => $params], $expires);
        BatchLog::write(event: 'watermark.'.$state, ctx: ['download' => $id, 'file_id' => (int) $params['file_id']]);
    }

    public static function expire(): void
    {
        foreach (glob(self::directory('*'), GLOB_ONLYDIR) ?: [] as $directory) {
            // Leave active transcodes alone and also reclaim work left after a hard worker timeout.
            if (filemtime($directory) < now()->subHour()->timestamp && ! Cache::has('watermark:'.basename($directory))) {
                File::deleteDirectory($directory);
            }
        }
    }

    public function render(string $id, array $params): void
    {
        self::record(id: $id, params: $params, state: 'running');
        $admin = Admin::query()->findOrFail($params['admin_id']);
        $source = $this->source(admin: $admin, params: $params);
        $overlay = $this->overlay(admin: $admin, assetId: (int) $params['overlay_asset_id'], fileId: (int) $params['overlay_file_id']);
        $directory = self::directory($id);
        $videoObject = $source->fileObject;
        $overlayObject = $overlay->fileObject;
        abort_unless($videoObject instanceof FileObject && $overlayObject instanceof FileObject, 404);
        File::ensureDirectoryExists($directory, 0700);

        try {
            $input = $this->store->localPath(object: $videoObject, extension: $source->extension() ?: 'mp4', under: $directory, copy: true);
            $logo = $this->store->localPath(object: $overlayObject, extension: $overlay->extension() ?: 'png', under: $directory, copy: true);
            $this->recipe->run(new RecipeRun(
                input: $input->path, inputExtension: $source->extension() ?: 'mp4', fileType: 'video',
                params: $params, workdir: $directory, tools: $this->tools, overlay: $logo->path,
            ));
        } finally {
            if (isset($input)) {
                $input->release();
            }
            if (isset($logo)) {
                $logo->release();
            }
        }
        self::record(id: $id, params: $params, state: 'ready');
    }
}
