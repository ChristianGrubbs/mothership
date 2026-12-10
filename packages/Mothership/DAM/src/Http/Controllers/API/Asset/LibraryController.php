<?php

declare(strict_types=1);

namespace Mothership\DAM\Http\Controllers\API\Asset;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Mothership\DAM\Http\Controllers\API\Asset\Concerns\ServesOrganizationOverRest;
use Mothership\DAM\Http\Controllers\Organization\OrganizationController;
use Mothership\DAM\Services\Organization\SharedFavorites;
use Mothership\DAM\Support\OrganizationLog;

/**
 * P4 (REST parity): the Library listing with its filters and sorts (search, media type, folder scope, the filter
 * drawer, filter_labels with filter_labels_mode, filter_favorites, filter_orientation, label_id or section_id, and the
 * position and popularity sorts), through the access seam for the key's admin.
 */
class LibraryController extends OrganizationController
{
    use ServesOrganizationOverRest;

    public function assets(Request $request): JsonResponse
    {
        $params = $request->query();
        $container = array_filter([
            'label_id'   => $params['label_id'] ?? null,
            'section_id' => $params['section_id'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');
        validator($container, ['label_id' => 'nullable|integer|min:1', 'section_id' => 'nullable|integer|min:1|prohibits:label_id'])->validate();

        return $this->listing(request: $request, container: array_map('intval', $container));
    }

    /**
     * Another admin's favorites (docs/ops/shared-favorites.md): the listing's filters and sorts, narrowed to the
     * favorites of `admin_id`, still through the access seam for the key's admin. Two locks: api.scope has checked the
     * key's api.dam.library.favorites, and SharedFavorites must list this key's admin as a reader of `admin_id`.
     * Anything else answers the 403 api.scope gives, whoever `admin_id` is, so the answer says nothing about them.
     */
    public function favorites(Request $request, SharedFavorites $shared): JsonResponse
    {
        $ownerId = (int) validator($request->query(), ['admin_id' => 'required|integer|min:1'])->validate()['admin_id'];
        $readerId = $request->user('api')?->getKey();
        // The admin the pair names must be the one the listing scopes access for, or one admin would authorize the
        // read while another decided what it can see.
        $sameViewer = $readerId !== null && (int) $readerId === $this->viewerId();

        if (! $sameViewer || ! $shared->allows(readerId: (int) $readerId, ownerId: $ownerId)) {
            OrganizationLog::write(event: 'favorites.shared_refused', ctx: ['reader_id' => (int) $readerId, 'owner_id' => $ownerId, 'same_viewer' => $sameViewer], level: 'warning');

            return new JsonResponse(['error' => 'This action is unauthorized'], 403);
        }

        // A container or the viewer's own favorites would change what this listing means: refused even when empty.
        validator($request->query(), ['label_id' => 'missing', 'section_id' => 'missing', 'filter_favorites' => 'missing'])->validate();
        $response = $this->listing(request: $request, favoritesOf: $ownerId);
        OrganizationLog::write(event: 'favorites.shared_read', ctx: ['reader_id' => (int) $readerId, 'owner_id' => $ownerId, 'total' => (int) ($response->getData(true)['meta']['total'] ?? 0)]);

        return $response;
    }
}
