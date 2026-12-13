<?php

declare(strict_types=1);

namespace Mothership\DAM\Processing;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mothership\DAM\Models\AssetFile;
use Mothership\DAM\Services\Organization\LibraryPreferences;
use Mothership\User\Models\Admin;

/** Image revisions are reusable on every video. A saved placement only applies to its display ratio. */
final class WatermarkPreferences
{
    public const RECENT_IMAGES = 10;

    public const LAYOUTS_PER_RATIO = 10;

    public const TOTAL_LAYOUTS = 50;

    public function __construct(private WatermarkDownloads $downloads) {}

    public function options(Admin $admin, ?string $ratio, ?int $picked): array
    {
        $preferences = $this->read((int) $admin->id);
        $images = [];
        if ($picked !== null) {
            $images[$picked] = $this->image($this->downloads->overlay(admin: $admin, assetId: $picked, fileId: null));
        }

        foreach ($preferences['images'] as $assetId => $fileId) {
            if (isset($images[$assetId])) {
                continue;
            }
            try {
                $images[$assetId] = $this->image($this->downloads->overlay(admin: $admin, assetId: (int) $assetId, fileId: $fileId));
            } catch (ValidationException) {
                // A removed, replaced or no longer visible watermark is absent, including its saved layouts.
            }
        }

        $layouts = array_filter($preferences['layouts'], fn (array $layout) => $layout['ratio'] === $ratio
            && ($images[$layout['overlay_asset_id']]['file_id'] ?? null) === $layout['overlay_file_id']);

        return ['images' => array_values($images), 'layouts' => array_values($layouts), 'ratio' => $ratio];
    }

    public function update(int $adminId, AssetFile $overlay, string $action, array $layout): void
    {
        DB::transaction(function () use ($adminId, $overlay, $action, $layout): void {
            DB::table(LibraryPreferences::TABLE)->insertOrIgnore(['admin_id' => $adminId, 'created_at' => now(), 'updated_at' => now()]);
            $prefs = $this->read(adminId: $adminId, lock: true);
            // Remove replaced revisions in one query. A temporary permission change only hides a saved image.
            $current = AssetFile::query()->whereKey(array_values($prefs['images']))
                ->where('is_current', true)->where('role', AssetFile::ROLE_ORIGINAL)->pluck('id', 'dam_asset_id')->all();
            $prefs['images'] = array_intersect_assoc($prefs['images'], $current);
            $assetId = (int) $overlay->dam_asset_id;
            $fileId = (int) $overlay->id;
            if ($action === 'remove-image') {
                if (($prefs['images'][$assetId] ?? null) === $fileId) {
                    unset($prefs['images'][$assetId]);
                }
            } elseif ($action !== 'remove-layout') {
                $prefs['images'] = [$assetId => $fileId] + $prefs['images'];
            }
            // A repeat save of the same coordinates reuses that layout. Other placements survive.
            $key = hash('sha256', json_encode($layout, JSON_THROW_ON_ERROR));
            if ($action === 'layout') {
                $prefs['layouts'] = [$key => $layout] + $prefs['layouts'];
            } elseif ($action === 'remove-layout') {
                unset($prefs['layouts'][$key]);
            }
            $prefs['layouts'] = array_filter($prefs['layouts'], fn (array $item) => ($prefs['images'][$item['overlay_asset_id']] ?? null) === $item['overlay_file_id']);
            if ($action === 'layout') {
                $sameRatio = array_filter($prefs['layouts'], fn (array $item) => $item['ratio'] === $layout['ratio']);
                if (count($sameRatio) > self::LAYOUTS_PER_RATIO || count($prefs['layouts']) > self::TOTAL_LAYOUTS) {
                    throw ValidationException::withMessages(['layout' => [trans('dam::app.admin.batch.watermark.layout-limit', [
                        'ratio' => self::LAYOUTS_PER_RATIO, 'total' => self::TOTAL_LAYOUTS,
                    ])]]);
                }
            }
            // Keep every explicitly saved placement. Only the unsaved image history rolls over.
            $pinned = array_flip(array_column($prefs['layouts'], 'overlay_file_id'));
            $recent = 0;
            foreach ($prefs['images'] as $id => $revision) {
                if (! isset($pinned[$revision]) && ++$recent > self::RECENT_IMAGES) {
                    unset($prefs['images'][$id]);
                }
            }

            DB::table(LibraryPreferences::TABLE)->where('admin_id', $adminId)->update([
                'watermarks' => json_encode($prefs, JSON_THROW_ON_ERROR), 'updated_at' => now(),
            ]);
        });
    }

    private function image(AssetFile $file): array
    {
        return [
            'asset_id' => (int) $file->dam_asset_id, 'file_id' => (int) $file->id, 'name' => $file->asset->file_name,
            'url'      => route('admin.dam.file.asset-file', ['asset' => $file->dam_asset_id, 'assetFile' => $file->id]),
        ];
    }

    private function read(int $adminId, bool $lock = false): array
    {
        $json = DB::table(LibraryPreferences::TABLE)->where('admin_id', $adminId)
            ->when($lock, fn ($query) => $query->lockForUpdate())->value('watermarks');

        return json_decode((string) $json, true) ?? ['images' => [], 'layouts' => []];
    }
}
