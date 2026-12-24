# The `mothership` library server (MCP)

The Mothership is the asset library and system of record for finished creative work. Local creative tools (Blender, the
image and video generators, ArtCraft through its own relay, plain scripts) reach it through one MCP server, `mothership`,
with ten `library_*` tools. The server runs no engines and keeps no sessions: tools make files on the agent's machine, and
the library keeps them.

It replaced the hosted Craft MCP (`/mcp/craft`, the `craft_*` tools, upload links and the Craft worker) in November 2026.

## Running it

The tools exist twice on the server, with one implementation behind both:

- **stdio:** `php artisan mcp:start mothership`. It speaks MCP over stdin and stdout, has no web route and no sign-in,
  and every call acts as one admin account, named in `.env`. It runs where the app runs.
- **HTTPS:** `POST /api/v1/rest/library/tools/<tool>` (route names `admin.api.dam.library_tools.<tool>`), one route per
  tool, behind the REST API's OAuth and scope checks. Each call runs `LibraryTool::perform` and `LibraryOperations`
  exactly as the stdio server does, as the API key's own admin.

Agent sessions use the HTTPS routes through the local launcher, which Skill Scope registers as the stdio server
`mothership`, with `MOTHERSHIP_URL` set to the site's address in its environment:

```bash
/usr/bin/python3 -I -S <checkout>/tools/mcp-launcher/launcher.py
```

The checkout needs only `tools/mcp-launcher/` (a sparse checkout is enough). The machine needs no PHP, no SSH and no
container runtime: the stock `/usr/bin/python3` (3.9 or later) and the Keychain items below are all it uses.

The container path is retired. The launcher no longer runs `container exec ... php artisan mcp:start mothership` on the
Mac, and none of its settings remain. Never register the PHP command itself as a global MCP server either: a global server
runs one copy per open agent session, and at about 100 MB of PHP per copy that is more memory than the app's host has.

### The launcher

For a known asset ID, use `library_get_asset` and `library_list_stack` directly. Stack pages default to 50 files.
Set `limit: 250` to read up to 250 files in one call. Pass the returned `next_after_id` as `after_id` until the cursor is null.
Use `extension` and `name` to narrow a known stack before paging. For known folders, browse with `library_list_folders`
and scope `library_search` by `folder_id`.

With the CLI, `mothership show ASSET_ID` reads a known asset and `mothership stack ASSET_ID` lists its stack.
Use `mothership ls --folder FOLDER_ID --limit 250 --page 1` for a known folder. Add
`--param filter_file_name=NAME` for a filename substring without ranked text search. Page the folder until exhausted.
A filename filter lists asset names, so inspect the known stack to find its editable source or export names.
Keep broader duplicate discovery before saving new work. If piping results, keep the reader alive through the producer's
deadline and check both exit statuses.

`tools/mcp-launcher/launcher.py` and `bridge.py` use only the Python standard library.

- **No network until it is needed.** `initialize` and `tools/list` are answered from `tools_manifest.json`. The first
  `tools/call` loads `bridge.py`. After 15 idle seconds with every call answered, the launcher restarts itself in place to
  return to its idle size.
- **Idle cost.** One idle launcher holds 13.6 MB resident, 9.0 MB of it physical footprint, under `/usr/bin/python3`
  3.9.6 on Apple Silicon (14.0 MB and 6.7 MB under Python 3.15).
- **Sign-in.** The launcher signs in with the OAuth password grant at `/oauth/token`, using the agent API credentials in
  the Keychain. The token is kept in the Keychain until 60 seconds before it expires, and a refresh happens under a lock
  file in `MOTHERSHIP_MCP_STATE_DIR`, so concurrent sessions sign in once. A 401 signs in again once.
- **Retries.** A dropped connection, a 429, 502 or 504, and a 503 that is not the app's own refusal are tried up to three
  times in all, waiting for `Retry-After` (at most 30 seconds) or else 1 then 2 seconds. These tools are safe to retry:
  `library_save` and `library_vectorize` replay their `request_id`, and a repeated `library_move` changes nothing.
  `library_remove_stack_file` and `library_trash` are sent once (a 429 is still retried): when their answer is lost, the
  tool says the outcome is unconfirmed, so check the stack or the asset before calling again. Redirects are never followed.
- **Files in.** For `library_save` and `library_vectorize` with `local_path`, the launcher applies the server's rules for
  `local_path` on this machine, copies the file to a private snapshot, checks the original did not change while it was
  read, and sends the snapshot as the multipart field `file` with the arguments as the JSON field `arguments`. The file's
  own name also goes as the JSON field `upload` (`{"name": ...}`), because PHP keeps only the part of an upload's file
  name after its last `\`; so the saved name is the one the stdio server would use.
- **Answers cut short.** A 200 whose body breaks off is treated like a dropped connection and sent again, so a save that
  was applied answers with its replay instead of an error.
- **Files out.** For `library_fetch` and `library_vectorization` with `format`, the server checks access and the
  arguments, then answers with the file's bytes and the result in the `X-Library-Result` header (base64 JSON). The
  launcher then checks `dest_dir` on this machine, streams into a hidden partial file there, verifies size and sha256,
  and names the copy under the server's rules (below). A mismatch writes nothing.
- **Large files go up in parts.** A file over `MOTHERSHIP_MCP_CHUNKED_ABOVE_BYTES` (64 MiB) is too large for one
  request through the site's proxy (~100 MB body cap), so `library_save` sends it through the REST chunked upload
  ([chunked-upload.md](chunked-upload.md)), up to the app's upload limit (20 GiB):
  1. The launcher reads the file once for its sha256, then posts the arguments with the JSON field `upload` set to
     `{"name", "chunked": {"size", "sha256", "last_modified"}}` and no file (form-encoded).
  2. Until the save's upload is completed the server answers **202** `{"upload": status}`: the `request_id` names one
     chunk upload, opened on the first call and resumed on every later one. With `folder_id` it is a create-only upload
     of a new asset; with `stack_asset_id` it finishes as a new member of that stack (cover unchanged).
  3. The launcher sends each part the status does not list as received, straight from `local_path` (no snapshot), each
     with its own `X-Chunk-SHA256`, then completes the upload, and polls the same call while the site assembles it.
  4. Once completed, the published asset (or the new stack member) becomes this save: the same claim, record, title,
     tags, links and `replayed` as a save in one request. A retry with the same `request_id`, even from a new launcher
     process, resumes or replays it; a file that changes while it is sent is refused.

  The finalize job runs a one-request save's checks on the assembled file before it publishes anything: the bytes
  must be what the name's extension says (`CreativeHubSaver::contentMatches`), an MP4, MOV or M4V must be whole and
  hold its `moov` index, and the whole file must match the sent sha256. A refused file publishes nothing and adds no
  stack member; the next call with that `request_id` answers 422 with the reason. The upload's own forbidden-file
  check applies too. `library_vectorize` takes images up to 20 MiB and refuses a larger file before anything is sent.
  Fetches have no size limit. Any HTTPS client can save in parts the same way; see "Saving in parts from any client"
  below for the exact requests.
- **The tool list cannot drift unnoticed.** `tests/Feature/MothershipMcpLibraryTest.php` compares the manifest with the
  server's code. After a change to the tools, regenerate it in a full checkout with `launcher.py --write-manifest`, which
  runs that checkout's stdio server; `launcher.py --check-manifest` exits 1 when the two differ.

| Launcher setting | Meaning |
| --- | --- |
| `MOTHERSHIP_URL` | Required: the site's address, such as `https://library.example`. Without it every tool call is refused with a message naming this setting; `initialize` and `tools/list` still answer. |
| `MOTHERSHIP_MCP_MAX_FILE_BYTES` | The largest file `library_save` sends (default 20 GiB, the app's upload limit); a larger one is refused before anything is sent. |
| `MOTHERSHIP_MCP_CHUNKED_ABOVE_BYTES` | A file above this size is saved in parts (default 64 MiB). Keep it under the single-request limit (96 MiB). |
| `MOTHERSHIP_MCP_POLL_SECONDS` | How often a save in parts asks again while the site assembles the file (default 2). |
| `MOTHERSHIP_MCP_ASSEMBLY_SECONDS` | How long a save in parts waits for assembly before it returns, asking for a retry with the same `request_id` (default 3600). |
| `MOTHERSHIP_MCP_FETCH_DIR` | The folder copies go to when a call names no `dest_dir` (default `$TMPDIR/mothership-library`). |
| `MOTHERSHIP_MCP_IDLE_SECONDS` | Idle time before the launcher returns to its idle size (default 15). |
| `MOTHERSHIP_MCP_TIMEOUT_SECONDS` | How long one network read or write may stall before the attempt fails (default 120). |
| `MOTHERSHIP_MCP_STATE_DIR` | Where the token refresh lock lives (default `~/Library/Caches/mothership-mcp`). |
| `MOTHERSHIP_MCP_SECURITY_BIN` | The Keychain command (default `/usr/bin/security`). |
| `MOTHERSHIP_MCP_PHP` | The PHP binary `--write-manifest` and `--check-manifest` run (default `php`). Not used while serving. |
| `MOTHERSHIP_MCP_LAUNCHER_LOG` | `1` or `true` writes redacted JSONL: operation, outcome, HTTP status, size and timing, never a credential, token, path, name, title or byte content. `tool.queue` seconds measure waiting before execution; `tool.call` seconds measure service time. Both share an operation ID. Calls remain serialized. |
| `MOTHERSHIP_MCP_LAUNCHER_LOG_PATH` | Where that log goes (default `~/Library/Logs/mothership-mcp-launcher.jsonl`). |

### Saving in parts from any client

This is the launcher's large-file save written out for a client of its own, such as a phone app saving a multi-GB
video. Every request carries `Authorization: Bearer <access token>` and `Accept: application/json`; `$SITE` is the
site's address. The key needs `api.dam.assets.upload` (for `library_save` and the chunk routes), and its admin the
permissions under Tools: for a new asset `dam.asset.upload` and access to the folder; for a stack member
`dam.asset.files.store`, `dam.asset.edit` and edit access to the stack asset. Limits: one request body at most 96 MiB
(the site's PHP; about 100 MB through its proxy), a file at most `DAM_UPLOAD_MAX_FILE_BYTES` (20 GiB). The server
decides the part size (`chunk_size`, 32 MiB by default), so a client reads it from the status and never picks its own.

**1. Ask to save.** `POST $SITE/api/v1/rest/library/tools/save`, `Content-Type: application/x-www-form-urlencoded`
(or `multipart/form-data` with no file part), two form fields, each a JSON string:

- `arguments`: the tool arguments.
  - `local_path` (required, any absolute path; the server never opens it).
  - `request_id`: a UUID the client keeps for this file until it gets a 200, and reuses on every call and retry.
  - `producer`: `{"tool": "filmcraft-duo", "app": ..., "version": ...}`; `tool` is required.
  - Either `folder_id` (a new asset) or `stack_asset_id` (a new member of that asset's stack).
  - Optional, as for any save: `name` (overrides the file name; must carry an extension), `title` (new asset only),
    `design` (see "One design per stack"; required when the stack has a design recorded), `tags`, `provenance`,
    `notes`, `evidence`.
- `upload`: `{"name": "IMG_0412.MOV", "chunked": {"size": 4294967296, "sha256": "<64 hex>", "last_modified": 1788864000000}}`.
  `size` is in bytes (an integer above 0), `sha256` is of the whole file, `last_modified` is in milliseconds (an
  integer, 0 when unknown). The three must stay the same on every call for this `request_id`.

```bash
curl -sS "$SITE/api/v1/rest/library/tools/save" -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  --form-string 'arguments={"local_path": "/clip/IMG_0412.MOV", "stack_asset_id": 5599, "producer": {"tool": "filmcraft-duo"}, "request_id": "0b6f6a2e-4a4e-4d1a-9d55-3b8d1f2f7a10"}' \
  --form-string 'upload={"name": "IMG_0412.MOV", "chunked": {"size": 4294967296, "sha256": "<64 hex>", "last_modified": 1788864000000}}'
```

Until the upload is completed this answers **202** with `{"upload": status}`:

```json
{"upload": {"uuid": "7d1c…", "state": "receiving", "expected_bytes": 4294967296, "received_bytes": 0,
  "finalization_bytes": 0, "chunk_size": 33554432, "chunk_count": 128, "received_indices": [],
  "asset_id": null, "asset_file_id": null, "failure_code": null, "failure_reason": null,
  "expires_at": "2026-11-30T12:00:00.000000Z"}}
```

`state` is `receiving`, `queued` or `assembling` while the call answers 202. Asking again with the same arguments
reaches the same upload (the same `uuid`), so a client that lost its place asks again and reads `received_indices`.

**2. Send each missing part.** For each index from 0 to `chunk_count - 1` not in `received_indices`:
`PUT $SITE/api/v1/rest/assets/upload/chunks/{uuid}/{index}`, the raw bytes as the body.

- `Content-Type: application/octet-stream`.
- `Content-Range: bytes <start>-<end>/<size>`, where `start = index * chunk_size` and
  `end = min(start + chunk_size, size) - 1`.
- `X-Chunk-SHA256: <64 hex of this part's bytes>`.

It answers 200 with `{"success": true, "code": null, "message", "retryable": false, "upload": status}` (this status
also carries the chunk routes' `duplicate`, `similar`, `published_note` and `file_name`; a client may ignore them).
Sending a part again is safe: the same bytes answer 200 and are stored once. Refusals are `{"success": false, "code", "message", "retryable", "upload": null}`:

- 422 `invalid_chunk_range`, `invalid_chunk_length`, `invalid_chunk_checksum` or `chunk_checksum_mismatch`: the
  part did not arrive as described. Send it again.
- 409 `chunk_conflict`: other bytes are already stored at that index. The file changed; start a new save with a new
  `request_id`.
- 409 `upload_not_receiving` or `upload_expired`: ask to save again (step 1) to read the state.
- 507 with `retryable: true`: the part was not stored; send it again.

Parts may go in any order, one at a time or several at once.

**3. Complete.** `POST $SITE/api/v1/rest/assets/upload/chunks/{uuid}/complete` (no body) answers 202 once every
part is in, and queues assembly (200 when it is already completed). 422 `upload_incomplete` means a part is missing (step 1 lists which). Asking again
is harmless.

**4. Ask again until it is saved.** Repeat step 1 with the same fields, every few seconds. Assembly takes about as
long as copying and hashing the file once. While it runs the answer is 202 (`queued`, then `assembling`). Then:

- **200, a new asset**: `{"result": {...}}`, the same result as a save in one request:
  `asset_id`, `name`, `renamed_from` (when the folder already had that name), `title`, `design`, `folder_id`,
  `sha256`, `size`, `source_sha256`, `source_size`, `tags`, `derived_from`, `replayed`, `url`, `next`.
- **200, a stack member**: `{"result": {...}}` with `asset_id` (the stack asset), `file_id` (the new member),
  `name`, `renamed_from` (when the stack had another file of that name), `sha256`, `size`, `source_sha256`,
  `source_size`, `stack: true`, `cover_changed: false`, `design` (the stack's design as the save finished, null when
  none), `tags`, `derived_from`, `url`, `note`, `replayed`.
- `replayed` is `false` the first time and `true` on every later call with that `request_id`. A stack save replays
  the result it recorded, word for word, so one recorded before stacks had a design has no `design` field. A
  new-asset replay names the same asset and describes it as it is now, so its `title`, `design` and `tags` reflect
  later edits.
- **422** `{"error": "..."}`: the save is refused and nothing was published, for example
  `The upload failed (unplayable: IMG_0412.MOV cannot be played: it has no moov box, the index a finished render
  writes last.), so nothing was saved. Save again with a new request_id.` Codes in that sentence:
  `content_mismatch` (the bytes are not the extension's type), `unplayable` (an MP4/MOV/M4V cut short or without
  `moov`), `checksum_mismatch` (the assembled file is not the sent sha256) and `forbidden_file`. An upload nobody
  finished expires after `DAM_UPLOAD_STALE_HOURS` (12 by default): its parts are removed by the hourly
  `dam:uploads:expire`, and the `request_id` then answers 422 `The upload for this request_id was expired before it
  finished, …`. Start again with a new `request_id`.
- **409**: the `request_id` was already used for other bytes, another name or another destination; or it belongs to
  a save in parts into the stack that has not recorded its result and this call came in one request; or the stack has
  a design recorded and the save names a different one or none (the error says which).
- **403** `{"error": "This action is unauthorized"}`: the key lacks `api.dam.assets.upload`, or the admin lacks a
  permission above. **404** `{"error": "Not found."}`: the folder or stack asset is missing or hidden.

**Cancel** (optional): `DELETE $SITE/api/v1/rest/assets/upload/chunks/{uuid}` drops an unfinished upload and its
parts; that `request_id` then answers 422 (`cancelled`).

For a Project saved as a Stack (cover asset first, then its media and project file), save the cover as a new asset
with `folder_id`, then each other file with `stack_asset_id` set to the cover's `asset_id`, each under its own
`request_id`. A file small enough for one request may still be sent whole, as the multipart field `file`
(the launcher's "Files in"); both forms give the same result.

### Keychain items

Both are generic passwords whose account is the login user name.

| Item | Holds |
| --- | --- |
| `mothership-agent-api` | The agent API credentials, as JSON with `client_id`, `client_secret`, `username` and `password`: a password-grant client and the admin it signs in as, whose API key carries the scopes below. Written by the operator; the launcher only reads it. |
| `mothership-agent-api-token` | The current access token and its expiry. Written by the launcher. |

### API key scopes

Each route is checked against the scope of its REST twin, so an `all` key reaches every tool and a narrower key reaches
the tools its scopes name. A missing scope reads "This action is unauthorized" and names the tool.

| Tool | Scope |
| --- | --- |
| `library_search` | `api.dam.assets` |
| `library_get_asset` | `api.dam.assets.getById` |
| `library_list_stack` | `api.dam.assets.files.index` |
| `library_update` | `api.dam.assets.update` |
| `library_save` | `api.dam.assets.upload` |
| `library_fetch` | `api.dam.assets.download` |
| `library_list_folders` | `api.dam.directory` |
| `library_create_folder` | `api.dam.directory.create` |
| `library_vectorize` | `api.dam.vectorizations.create` |
| `library_vectorization` | `api.dam.vectorizations.show` |
| `library_set_cover` | `api.dam.assets.files.promote` |
| `library_remove_stack_file` | `api.dam.assets.files.destroy` |
| `library_move` | `api.dam.assets.move` |
| `library_trash` | `api.dam.assets.delete` |
| `library_restore` | `api.dam.trash.restore` |

The admin's own permissions and folder access apply on top, as listed under Tools.

### How HTTPS answers compare with stdio

The validation, the operations, the result JSON and the refusal sentences are the stdio server's own, so an agent reads
the same answer either way. The differences:

- Calls act as the API key's admin, not `MOTHERSHIP_MCP_USER_ID`.
- The launcher's settings, not the server's, decide the file size ceiling and the default fetch folder.
- `dest_dir` is on the agent's machine, so the server's rule that it lies outside The Mothership's `storage/` does not
  arise. It is checked after the server answers, as the stdio server checks access before the folder.
- An unknown tool name is answered by the launcher with the stdio server's words, without a network call.

### Server settings

These belong to the PHP server. The deployed stack caches its config when it starts, so a changed value needs a restart.

| Setting | Meaning |
| --- | --- |
| `MOTHERSHIP_MCP_USER_ID` | The admin account every stdio call acts as. Its own permissions and folder access apply, and assets it saves are created by it. Unset, 0 or an inactive account: every stdio tool refuses with a message that names this setting. HTTPS calls act as the API key's admin instead. |
| `MOTHERSHIP_MCP_MAX_FILE_BYTES` | The largest local file a stdio `library_save` publishes (default 2 GiB). |
| `MOTHERSHIP_MCP_FETCH_DIR` | Where a stdio `library_fetch` writes copies when a call names no `dest_dir` (default `<system temp>/mothership-library`). |
| `MOTHERSHIP_MCP_SEARCH_EXCLUDED_FOLDERS` | Folder ids (comma-separated) that `library_search` leaves out unless asked for by `folder_id`, such as QA output. |
| `MOTHERSHIP_MCP_LOGGING` | `true` writes redacted JSONL to `storage/logs/mothership-mcp.jsonl`: operation, outcome, reason code, size and counts only, never a path, name, title, tag, note or byte content. One `run_id` per server process. |

Whoever can start the stdio process on the server acts as that account, so name an account whose access fits the tools
that use it.

## Tools

Results are JSON (`structuredContent`, also as text). A refusal is an MCP tool error with a sentence the agent can act on.
A hidden asset or folder answers `Not found.` exactly like a missing one.

| Tool | Does | Needs |
| --- | --- | --- |
| `library_search` | Finds assets by file name, title or tag name (`query`, either case), and by `extension`, `kind` (`file_type`: image, video, audio, document, 3d ...), exact `tag`, `folder_id` and `producer`. Each asset carries `design`, the design recorded for its stack (null when none). Pages by `after_id`/`next_after_id`, `limit` up to 100. | `dam.asset`; the Library's listing rule |
| `library_list_folders` | Folders the account can open; `parent_id`, `name`, pages of 500. | folder access |
| `library_create_folder` | A subfolder under `parent_id`, as the Library's New folder makes it (the creator keeps access to it). An existing visible folder of that name (either case) under the same parent is returned with `created: false`. | `dam.directory.store`; access to the parent |
| `library_get_asset` | Title, file name, kind, size, sha256 and pixel size of the main file, folders, tags, stack size, `design` (the design recorded for its stack, null when none), `has_proxy`, and the producer, provenance and notes recorded by `library_save`. | `dam.asset`; the listing rule |
| `library_list_stack` | Returns the stack's `design` (null when none) and, for each file, `file_id`, `label`, `extension`, `size`, `sha256`, `is_cover` and `producer`. Filters by `extension` and `name`. Pages default to 50 files and accept `limit` from 1 to 250. | `dam.asset.download` and download access |
| `library_fetch` | Copies the main file, one stack file (`file_id`) or a video's 1080p web proxy (`proxy: true`) into `dest_dir`. Returns `path`, `sha256`, `size` and pixel size. | `dam.asset.download`; download access |
| `library_save` | Saves a local file (`local_path`) as a new asset in `folder_id`, or as a new member of `stack_asset_id`'s stack (cover unchanged). Records `producer`, `provenance`, `notes` and `evidence`; sets `title` (new asset only) and `tags` (on the new asset, or on the stack asset). `design` names the one area or view the file shows: with `folder_id` it is recorded for the new asset's stack, and with `stack_asset_id` it is checked against the stack's recorded design (see "One design per stack"). | new asset: `dam.asset.upload` and access to the folder; stack: `dam.asset.files.store`, `dam.asset.edit` and edit access; tags: `dam.asset.tag` |
| `library_update` | Changes `title`, records the stack's `design` (an empty string clears it), adds `tags_add`, removes `tags_remove` (recorded as a removal, so automatic tagging does not restore it). | title and design: `dam.asset.update`; tags: `dam.asset.tag`; edit access |
| `library_vectorize` | Converts a raster image to SVG and PDF through Image Vectorization: `asset_id` plus `format` files the chosen format onto that asset as an output file; `local_path` alone is a one-off filed nowhere. `request_id` (UUID, required) replays. Returns the queued conversion (`id`, `status`, `kind`, `charged`). Limits and allowance as in `docs/ops/image-vectorization.md`. | the Image Vectorization Home tool; filed: `dam.asset.edit`, `dam.asset.files` and edit access |
| `library_vectorization` | Reads a conversion the account started (`id`): status, `formats`, `output`. With `format` (svg or pdf) copies a completed result into `dest_dir` like `library_fetch`. | the Image Vectorization Home tool; the account's own conversion |
| `library_set_cover` | Makes one stack file (`file_id` from `library_list_stack`) the asset's cover, as the Files tab's Make cover does (`AttachmentLedger::promote`). The old cover stays in the stack and every `file_id` is kept. Returns `cover_file_id`, `previous_cover_file_id` and `changed` (false when it already was the cover). A file replaced by a newer revision since it was listed is refused (409). For a new image, save it into the stack with `library_save` first. | `dam.asset.edit` and `dam.asset.update`; edit access |
| `library_remove_stack_file` | Deletes one stack file for good, as the Files tab's remove does (`AttachmentLedger::remove`); it does not go to Trash. Refuses the cover (set another cover first) and files other records depend on (an earlier version, a generated output's source, a slot with older revisions). Returns `removed_file_id`, `files_left` and `permanent: true`. | `dam.asset.edit` and `dam.asset.files.destroy`; edit access |
| `library_move` | Moves one asset to `folder_id` through the REST move (the Library's own move and rename rule). | `dam.asset.moved`; access to both folders |
| `library_trash` | Sends one asset to Trash through the REST delete, restorable for 30 days; `force` trashes an asset others depend on. | `dam.asset.destroy`; the own-items delete rule |
| `library_restore` | Brings one asset back from Trash to its old folder (or the Library root), renaming it `name(1).ext` when the name was taken. | `dam.trash.restore`; edit access |

Saves and fetches never overwrite anything. `library_remove_stack_file` is the only tool that deletes for good; `library_trash` is undone by `library_restore` for 30 days. Permanent deletion of a whole asset (purging it from Trash) stays with the Library and the REST `DELETE trash/{id}`.

### One design per stack

A stack holds one design: one area or view of a project ("South front", "Logo lockup"), with its revisions and
variants. Another part of the same project is another asset. The design is a short name (up to 120 characters)
recorded on the stack's asset (`dam_assets.stack_design`, `Services/Stack/StackDesign`). It is not the stack key,
which groups several assets under one product or campaign.

- **Recording it.** `library_save` with `folder_id` and `design` records it on the new asset. `library_update` with
  `design` records or corrects it on an existing one, and an empty string clears it. A save into a stack never changes
  it. No existing stack was given a design: each has none until a tool records one.
- **Reading it.** `library_get_asset`, `library_list_stack`, `library_search` and the save and update results return it
  as `design`. Over REST, `GET assets/{id}` returns it as `data.asset.stack_design` and `GET assets/{asset}/files` as
  `data.design`.
- **The check.** Once a design is recorded, a save into that stack must name it: `library_save` with `stack_asset_id`
  and `design`, in one request or in parts, and the REST attach `POST assets/{asset}/files` with the form field
  `design`. Names match whatever their case, and spaces, hyphens and underscores count alike ("South front",
  `south-front`). A save that names a different design, or none, is refused with 409 before anything is stored, and for
  a save in parts before an upload is opened:

  > The stack of asset 412 holds the design "South front", and this save names the design "Plaza trees". A stack holds
  > one design, with its revisions and variants: save a different part of the project as a new asset, with its own
  > design. Nothing was saved.

  A save that names none reads "… and this save names no design. Pass design "South front" when this file is a
  revision or variant of that design. …". Leaving the argument out is therefore no way past the check.
- **No design recorded.** The stack takes files exactly as before. A save that names a design joins too; the design is
  not kept, and the result's `note` says so.
- **Asked once, when the save starts.** The check is a guard against misfiled saves, not an access rule: the account
  that may save may also correct the design. So a save is asked once, before its bytes move, and a design corrected
  with `library_update` while it is under way does not refuse it. For a save in parts that moment is the call that
  opens the upload: the later calls, which only report or finish that same file's upload, are not asked again, and
  another file under that `request_id` is a changed request (409). Until the save in parts records its result its
  `request_id` is its own: a call in one request under it is refused with 409 before anything is staged, whatever
  file or design it names, because attaching there would add a second member beside the one the upload stores.
  Finish the save in parts, or use a new `request_id`. The replay of a save that already finished answers its
  receipt in either transport, so it still answers after the stack's design was changed.
- **A new asset's design** is recorded when its save finishes, in the step that records its title, tags and library
  record. A save in parts whose last call never came leaves an asset with none of them; the same `request_id`
  finishes it.
- **After a refusal** nothing was saved and nothing is saved for you: save that file with a separate `library_save`
  call, with `folder_id`, its own `design` and a fresh `request_id`.
- **Not asked.** The Library's Files tab and the Creative Hub add files without naming a design. The check is for
  tools and scripts, which is where a whole project used to end up in one stack.

### Files in and out

- **Out (`library_fetch`).** The bytes stream from `ContentStore` into a hidden partial file in `dest_dir` and are checked
  against the stored sha256 before the copy gets its name. A mismatch writes nothing and is reported. The copy is the
  agent's own: changing it never changes the library. A file already at that name with the same bytes is reused
  (`reused: true`); any other file of that name is never overwritten, and the copy is named `name-2`, `name-3` and so on.
  The name is taken with an exclusive create before the copy moves in, so two fetches at once never replace each other.
  `dest_dir` must be absolute. On stdio it must also lie outside The Mothership's `storage/`, so no answer ever points
  into the blob store.
- **In (`library_save`).** `local_path` must be an absolute path to a regular, non-empty file within the size limit. It is
  copied to a private staging file first, so a tool still writing the original cannot change what is published. The
  bytes must be what the name says (`CreativeHubSaver::contentMatches`), and an MP4 or MOV must hold its `moov` index
  and end on a whole box (a render cut short is refused). `name` overrides the saved file name and must carry an
  extension. Publication goes through `CreativeHubSaver` (`saveNew` / `addToStack`), the same create-only path as the
  Library's Creative Hub: a name already in the folder or stack is saved under the next free one and reported as
  `renamed_from`.
- **Retries.** `request_id` (a UUID) is claimed in `dam_creative_hub_saves` per account. The same id with the same file
  and destination returns the first result (`replayed: true`); with other bytes or another destination it is refused.
  A retry changes nothing: title and tags are set only by the first save, so later edits stay, and a retry for an
  asset the account can no longer see answers `Not found.`

### The library record

`producer` (`tool`, optional `app` and `version`), `provenance` (`prompt`, `model`, `backend`, `generation_id`,
`reference_asset_ids`, `vault_note`, `source_url`), `notes` and `evidence` are stored as JSON in the request's
`dam_creative_hub_saves.evidence` column. `library_get_asset` returns them for the asset the save created, and
`library_search` filters on `producer`. A stack save also records a Creative Hub rendition naming the producer
(`creative-hub:<tool>[:<app>]`), which `library_list_stack` reports.

### Links to references

Each id in `provenance.reference_asset_ids` also becomes a `derived-from` relationship (ADR 0002) from the saved asset to
that reference; in stack mode the link starts from the stack's asset, as its tags do. The answer lists them as
`derived_from`, and the Relationships tab and `GET assets/{id}/relationships` show them on both ends.

- **Checked first.** Every id must be an asset the account's Library lists, and never the stack the file joins. A
  missing, hidden, trashed or merged id fails the whole save with the same error naming the id, before any bytes are
  stored. Naming references needs `dam.asset.relationships.store`, the permission the Relationships tab asks for.
- **Same transaction.** A new file's links are written in the transaction that records its library record, title and
  tags; a stack file's links in the transaction that attaches the member. A failure leaves none of them.
- **Never twice.** An existing `derived-from` link for the same pair is kept, not duplicated; a retry with the same
  `request_id` answers the links already there.
- Links are only ever added here. Removing one is a Relationships tab action. Saves made before this change carry their
  ids in the library record only; nothing back-fills links for them.

## Code

- `packages/Mothership/DAM/src/Mcp/MothershipServer.php`: the server and its instructions.
- `packages/Mothership/DAM/src/Mcp/LibraryTool.php`: each tool's input schema and validation rules, from one table, and
  `perform`, the rules both the stdio server and the HTTPS routes run.
- `packages/Mothership/DAM/src/Mcp/LibraryOperations.php`: the operations; `transfer` hands a copy-out to the HTTPS
  route as a `LibraryTransfer`.
- `packages/Mothership/DAM/src/Http/Controllers/API/Library/LibraryToolController.php` and
  `packages/Mothership/DAM/src/Routes/V1/library-tool-routes.php`: the HTTPS routes; their scopes are in
  `packages/Mothership/DAM/src/Config/api-acl.php`.
- `packages/Mothership/DAM/src/Providers/MothershipMcpServiceProvider.php`: `Mcp::local('mothership', ...)`.
- `config/mothership-mcp.php`; tests in `tests/Feature/MothershipMcpLibraryTest.php` and
  `packages/Mothership/DAM/tests/Feature/Api/LibraryToolApiTest.php`.
- `tools/mcp-launcher/`: the launcher (`launcher.py`, `bridge.py`), its manifest and its tests, which run it over real
  stdio against a local HTTP stand-in for the site (`tests/fake_mothership.py`).

The OAuth classes in `packages/Mothership/AdminApi` (`Mcp*`, [mcp-oauth.md](mcp-oauth.md)) stay registered but inactive:
`mcp-oauth.enabled` is `false` in `config/mcp-oauth.php`, so that OAuth surface is switched off. A remote mode for this
server (`/mcp` behind that OAuth) is a later phase of the plan.
