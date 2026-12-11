# Shared favorites

Favorites (the star on an asset) belong to one admin: `dam_asset_favorites(admin_id, dam_asset_id)`. An agent's API key
signs in as its own admin, so `GET library/assets?filter_favorites=1` lists the key's favorites, never a person's.
`GET /api/v1/rest/library/favorites?admin_id=<owner>` lets one named key read one named person's favorites.

## The two locks

1. **Key permission.** The route needs `api.dam.library.favorites` ("Shared favorites" in the key's permission tree,
   under Library listing). A key with `permission_type` `all` holds every scope, this one included.
2. **Server setting.** `MOTHERSHIP_FAVORITES_READERS` lists `reader:owner` admin-id pairs, comma-separated, for
   example `MOTHERSHIP_FAVORITES_READERS=5:4`: admin 5 (the key's admin) may read admin 4's favorites. Empty, the
   default, lets nobody read anyone else's. A malformed pair is ignored.

A key that lacks the permission, a key whose admin is not a listed reader, and an `admin_id` that is not that reader's
listed owner all get the same `403 {"error": "This action is unauthorized"}`, whoever `admin_id` is. The pair must
also name the admin whose access the listing uses: if anything on the request resolves another admin as the viewer,
the answer is the same 403. The REST routes start no web session, so today that is a guard against a future change,
not something a browser cookie can trigger. Signed out, the route answers 401. The reader's key must be active and not
revoked, as for every API route.

Order: the route's scope is checked first (403), then `admin_id` must be a positive integer (422), then the reader pair
and viewer (403), then the listing's own parameters (422 or 404).

## What the reader sees

- The Library listing's filters and sorts apply: `search`, `media_type`, `scope`/`directory_id`/`include_subfolders`,
  `include_unavailable`, the `filter_*` drawer filters, `filter_labels[]`, `filter_orientation`, `sort_by`,
  `sort_order`, `page`, `per_page` (1–250). `label_id`, `section_id` and `filter_favorites` answer 422, even when empty.
- Access stays the reader's. Only files the reader's admin may list now are listed or counted, so a favorite in a
  folder the reader cannot open stays hidden. The reader learns which of its visible assets the owner starred, and
  nothing else.
- `meta.organization` is `{"type": "favorites", "admin_id": <owner>}`.
- `filter_favorites=1` on `library/assets`, the web Library and every other viewer are unchanged: each still sees
  their own favorites.

## Agent call

With the agent key's credentials (Keychain `mothership-agent-api`), through the `mothership` CLI:

```bash
mothership api GET library/favorites --query admin_id=<owner> --query per_page=250
```

Add `--query search=...`, `--query media_type=images` and so on to narrow it. `library_search` has no favorites
argument.

## Turning it on and off

Set the pair in the deployment's `app.env` and restart the app containers (`stack.sh up`). To turn it off, remove the
line or empty it and restart. Nothing is stored: the setting is read on every request.

## Logs

With `DAM_ORGANIZATION_LOGGING` on, these go to `storage/logs/dam-organization.jsonl`:

- `favorites.shared_read` after a listing succeeds, with `reader_id`, `owner_id` and `total`.
- `favorites.shared_refused` (level `warning`) when the pair check refuses, with `reader_id`, `owner_id` and
  `same_viewer` (false when the listing's viewer is not the key's admin).

A missing sign-in (401) and a key without the permission (403 from the route's scope) are answered before the pair
check, and no 422 is logged.
