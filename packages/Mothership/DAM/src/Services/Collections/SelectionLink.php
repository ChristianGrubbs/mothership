<?php

declare(strict_types=1);

namespace Mothership\DAM\Services\Collections;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mothership\DAM\Models\Asset;
use Mothership\DAM\Models\AssetCollection;
use Mothership\DAM\Models\Share;
use Mothership\DAM\Services\Access\AccessContext;
use Mothership\User\Models\Admin;

/** Only the IDs reviewed together may enter this public collection. */
final class SelectionLink
{
    public function __construct(private CollectionService $collections) {}

    /** @param list<int> $ids */
    public function preview(Admin $actor, array $ids): array
    {
        $included = $this->eligible(actor: $actor, ids: $ids);
        $excluded = array_values(array_diff($ids, $included));
        $reviewId = null;

        if ($included !== []) {
            $reviewId = (string) Str::uuid();
            Cache::put($this->key(actor: $actor, reviewId: $reviewId), compact('included', 'excluded'), now()->addMinutes(10));
        }

        // Reveal no names, existence or reasons for an inaccessible ID.
        return ['review_id' => $reviewId, 'included' => $included, 'excluded' => $excluded];
    }

    public function publish(Admin $actor, string $reviewId, bool $allowDownload, bool $skipExcluded): Share
    {
        $key = $this->key(actor: $actor, reviewId: $reviewId);
        $changed = trans('dam::app.admin.explorer.context.review-changed');
        // Consume the review once, before any write. A lost response can never create a second link.
        $review = Cache::lock($key.':claim', 10)->get(function () use ($key, $changed, $skipExcluded) {
            $review = Cache::get($key);
            abort_unless($review && ($skipExcluded || ! $review['excluded']), 409, $changed);
            abort_unless(Cache::forget($key), 409, $changed);

            return $review;
        });
        abort_unless($review, 409, $changed);

        return DB::transaction(function () use ($actor, $review, $allowDownload, $changed) {
            $ids = $review['included'];
            Asset::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
            // Approval of an excluded draft never expands the reviewed set.
            abort_unless($this->eligible(actor: $actor, ids: $ids) === $ids, 409, $changed);
            $expires = CollectionService::linkExpiry(expiresAt: null, noExpiry: false, expiryDays: null);
            $name = trans('dam::app.admin.explorer.context.selection-name', ['date' => now()->toDateTimeString()]);
            $collection = $this->collections->create(actor: $actor, data: [
                'name' => $name, 'audience' => AssetCollection::AUDIENCE_PUBLIC, 'expires_at' => $expires,
            ]);
            $this->collections->addMembers(collection: $collection, actor: $actor, assetIds: $ids);
            $context = AccessContext::collectionLink(collectionId: $collection->id, purpose: AccessContext::PURPOSE_LIST);
            $served = $this->collections->servableMembers(collection: $collection, context: $context)->pluck('dam_assets.id')->all();
            abort_unless(array_map('intval', $served) === $ids, 409, $changed);

            $share = $this->collections->createLink(collection: $collection, actor: $actor,
                access: ['allow_download' => $allowDownload], expiresAt: $expires, name: $name);
            $collection->selection_prune_at = $expires;
            $collection->save();

            return $share;
        });
    }

    private function key(Admin $actor, string $reviewId): string
    {
        return 'dam:selection:'.$actor->id.':'.$reviewId;
    }

    /** @param list<int> $ids
     * @return list<int>
     */
    private function eligible(Admin $actor, array $ids): array
    {
        $available = Asset::query()->whereKey($ids)->availableNow()->whereNull('merged_into_id')->pluck('id')->flip();

        return array_values(array_filter($ids, fn (int $id) => $this->collections->redistributeRefusal(actor: $actor, assetId: $id) === null
            && $available->has($id)));
    }
}
