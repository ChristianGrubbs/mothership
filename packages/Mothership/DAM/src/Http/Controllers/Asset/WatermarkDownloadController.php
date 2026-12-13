<?php

declare(strict_types=1);

namespace Mothership\DAM\Http\Controllers\Asset;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Mothership\Admin\Http\Controllers\Controller;
use Mothership\DAM\Jobs\RenderWatermarkDownload;
use Mothership\DAM\Models\Asset;
use Mothership\DAM\Processing\WatermarkDownloads;
use Mothership\DAM\Processing\WatermarkPreferences;
use Mothership\DAM\Support\StackFileName;
use Mothership\User\Models\Admin;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class WatermarkDownloadController extends Controller
{
    private const SOURCE = ['asset_id' => 'required|integer|min:1', 'file_id' => 'required|integer|min:1'];

    public function __construct(private WatermarkDownloads $downloads, private WatermarkPreferences $preferences) {}

    public function options(Request $request): JsonResponse
    {
        $data = $request->validate(self::SOURCE + ['picked' => 'sometimes|integer|min:1']);
        $admin = $this->admin();
        $source = $this->downloads->source(admin: $admin, params: $data);
        $asset = $source->asset;
        abort_unless($asset instanceof Asset, 404);
        $video = $source->attachment->is_representative ? $asset->playbackSource() : $asset->stackMemberPlayback($source);

        return response()->json($this->preferences->options(
            admin: $admin, ratio: $this->downloads->ratio($source), picked: isset($data['picked']) ? (int) $data['picked'] : null,
        ) + ['video' => $video['url'] ?? null])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(self::SOURCE + [
            'action'           => 'required|in:layout,remove-image,remove-layout,download',
            'overlay_asset_id' => 'required|integer|min:1', 'overlay_file_id' => 'required|integer|min:1',
            'ratio'            => 'required_if:action,layout|nullable|string|max:40',
            'x'                => 'required|numeric|between:0,1', 'y' => 'required|numeric|between:0,1',
            'scale'            => 'required|numeric|between:0.05,1', 'opacity' => 'required|numeric|between:0.05,1',
        ]);
        $admin = $this->admin();
        $source = $this->downloads->source(admin: $admin, params: $data);
        $overlay = $this->downloads->overlay(admin: $admin, assetId: (int) $data['overlay_asset_id'], fileId: (int) $data['overlay_file_id']);
        $layout = in_array($data['action'], ['layout', 'remove-layout'], true);
        $ratio = $this->downloads->ratio($source);
        abort_if(($data['ratio'] ?? null) !== $ratio || ($layout && ! $ratio), 422);
        $params = [
            'overlay_asset_id' => (int) $overlay->dam_asset_id, 'overlay_file_id' => (int) $overlay->id, 'ratio' => $ratio,
            'x'                => round((float) $data['x'], 4), 'y' => round((float) $data['y'], 4),
            'scale'            => round((float) $data['scale'], 2), 'opacity' => round((float) $data['opacity'], 2),
        ];
        $this->preferences->update(adminId: (int) $admin->id, overlay: $overlay, action: $data['action'], layout: $params);
        if ($data['action'] !== 'download') {
            return response()->json($this->preferences->options(admin: $admin, ratio: $ratio, picked: null));
        }

        $params += ['admin_id' => (int) $admin->id, 'asset_id' => (int) $source->dam_asset_id, 'file_id' => (int) $source->id];
        $id = (string) Str::uuid();
        WatermarkDownloads::record(id: $id, params: $params, state: 'queued');
        RenderWatermarkDownload::dispatch(id: $id, params: $params);

        return response()->json(['url' => route('admin.dam.watermarks.show', $id)], 202);
    }

    public function show(Request $request, string $id): JsonResponse|BinaryFileResponse
    {
        $admin = $this->admin();
        $requestData = Cache::get('watermark:'.$id);
        $params = $requestData['params'] ?? [];
        abort_unless(($params['admin_id'] ?? null) === (int) $admin->id, 404);
        if (! $request->boolean('download')) {
            return response()->json(['state' => $requestData['state']])->header('Cache-Control', 'private, no-store');
        }

        $path = WatermarkDownloads::directory($id).'/output.mp4';
        abort_unless($requestData['state'] === 'ready' && is_file($path), 404);
        $source = $this->downloads->source(admin: $admin, params: $params);
        $this->downloads->overlay(admin: $admin, assetId: $params['overlay_asset_id'], fileId: $params['overlay_file_id']);
        $asset = $source->asset;
        abort_unless($asset instanceof Asset, 404);
        $name = pathinfo(StackFileName::fileName(file: $source, asset: $asset), PATHINFO_FILENAME).'-watermarked.mp4';

        return response()->download($path, $name, ['Content-Type' => 'video/mp4', 'Cache-Control' => 'private, no-store']);
    }

    private function admin(): Admin
    {
        /** @var Admin */
        return auth()->guard('admin')->user();
    }
}
