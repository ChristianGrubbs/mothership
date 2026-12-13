<?php

namespace Mothership\DAM\Http\Controllers\Asset;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mothership\DAM\Models\Asset;
use Mothership\DAM\Services\AssetAvailability;
use Mothership\DAM\Traits\AssetAccessControl;

/** The Properties tab's Availability panel (P2 S3): state and window, for editors. */
class AssetAvailabilityController
{
    use AssetAccessControl;

    public function update(Request $request, int $asset, AssetAvailability $availability): JsonResponse
    {
        $model = $this->editable($asset);

        return response()->json([
            'message'      => trans('dam::app.admin.dam.asset.availability.saved'),
            'availability' => $availability->set(asset: $model, data: AssetAvailability::validate($request, $model)),
        ]);
    }

    /** A stale menu must never release a file now archived or awaiting guest review. */
    public function approve(int $asset, AssetAvailability $availability): JsonResponse
    {
        return DB::transaction(function () use ($asset, $availability) {
            $model = $this->editable($asset, lock: true);
            abort_unless($model->availability === Asset::AVAILABILITY_DRAFT, 409, trans('dam::app.admin.explorer.context.draft-changed'));

            return response()->json([
                'message'      => trans('dam::app.admin.dam.asset.availability.saved'),
                'availability' => $availability->set(asset: $model, data: ['availability' => Asset::AVAILABILITY_AVAILABLE]),
            ]);
        });
    }

    private function editable(int $asset, bool $lock = false): Asset
    {
        abort_unless(bouncer()->hasPermission('dam.asset.update'), 403, trans('dam::app.admin.permissions.unauthorized'));
        $model = $lock ? Asset::query()->whereKey($asset)->lockForUpdate()->first() : $this->damVisibleAssetOrFail($asset);
        if ($lock) {
            abort_unless($model && $this->damCanAccessAsset($model->id), 404);
        }
        abort_unless($this->damCanEditAsset($model->id), 403, trans('dam::app.admin.permissions.unauthorized'));

        return $model;
    }
}
