<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/CreativeHubFixtures.php';

use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Mothership\AdminApi\Models\Apikey;
use Mothership\DAM\Jobs\FinalizeChunkUpload;
use Mothership\DAM\Mcp\LibraryTool;
use Mothership\DAM\Mcp\MothershipServer;
use Mothership\DAM\Models\Asset;
use Mothership\DAM\Models\ChunkUpload;
use Mothership\DAM\Models\Directory;
use Mothership\DAM\Services\ChunkUploadService;
use Mothership\DAM\Services\ContentStore;
use Mothership\DAM\Services\DirectoryPermissionService;
use Mothership\DAM\Vectorization\AgentVectorizations;
use Mothership\User\Models\Admin;

/*
 * The library tools over HTTPS for the local `mothership` launcher (LibraryToolController, docs/api/mothership-mcp.md):
 * LibraryTool's rules and LibraryOperations as the stdio server runs them, as the bearer key's own admin, behind the
 * scope of each tool's REST twin. The server never opens a path the caller names: a file to save comes with the call.
 */

const LIBRARY_REST_KEYS = [...HUB_MEMBER_KEYS, 'dam.asset.files.store', 'dam.asset.files.destroy', 'dam.asset.destroy', 'dam.trash', 'dam.trash.restore', 'dam.asset.edit', 'dam.asset.update', 'dam.asset.tag', 'dam.asset.relationships.store', 'dam.directory', 'dam.directory.store'];

/** Bearer headers for $admin's own API key: every scope, or only $permissions. */
function libraryToolHeaders(Admin $admin, string $permissionType = 'all', ?array $permissions = null): array
{
    test()->withoutMiddleware(ThrottleRequests::class);
    app('auth')->forgetGuards();
    $admin->forceFill(['password' => Hash::make('password')])->save();
    $client = (new ClientRepository)->createPasswordGrantClient('Client for testing the library tools', 'admins', confidential: true);
    $client->forceFill(['user_id' => $admin->id, 'owner_type' => Admin::class, 'owner_id' => $admin->id])->save();
    Apikey::factory()->create(['permission_type' => $permissionType, 'admin_id' => $admin->id, 'oauth_client_id' => $client->getKey(), 'permissions' => $permissions]);
    $credential = test()->postJson('/oauth/token', [
        'grant_type' => 'password', 'client_id' => $client->id, 'client_secret' => $client->plainSecret,
        'username'   => $admin->email, 'password' => 'password', 'scope' => '',
    ])->json('access_token');
    app('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$credential, 'Accept' => 'application/json'];
}

beforeEach(function () {
    Storage::fake(Directory::getAssetDisk());
    Queue::fake();
    $this->folder = hubFolder('Renders');
    $this->member = hubMember($this->folder, LIBRARY_REST_KEYS);
    $this->headers = libraryToolHeaders($this->member);
    $this->scratch = sys_get_temp_dir().'/mothership-rest-test-'.Str::random(10);
    File::ensureDirectoryExists($this->scratch.'/in');
    $this->png = function (string $name, int $size = 16): string {
        $path = $this->scratch.'/in/'.$name;
        // Held in a variable: the fake file's temp path disappears once the object is released.
        $image = UploadedFile::fake()->image('x.png', $size, $size);
        copy($image->getRealPath(), $path);

        return $path;
    };
    /** One tool call as the launcher sends it: JSON arguments, or multipart with the file at $upload. */
    $this->send = function (string $route, array $arguments = [], ?string $upload = null, ?array $headers = null): TestResponse {
        $request = $this->withHeaders($headers ?? $this->headers);
        if ($upload === null) {
            return $request->postJson(route($route), $arguments);
        }

        return $request->post(route($route), [
            'arguments' => json_encode($arguments),
            'upload'    => json_encode(['name' => basename($upload)]),
            'file'      => new UploadedFile($upload, basename($upload), null, null, true),
        ]);
    };
    $this->saveArguments = fn (string $path, array $extra = []): array => [
        'local_path' => $path, 'folder_id' => (int) $this->folder->id, 'producer' => ['tool' => 'blender'], 'request_id' => (string) Str::uuid(), ...$extra,
    ];
});

it('supports bounded stack limits and exact cursor continuation without changing the default', function () {
    $stack = hubAsset($this->folder);
    $id = (int) $stack->id;
    $route = 'admin.api.dam.library_tools.list_stack';
    $default = ($this->send)($route, ['asset_id' => $id])->assertOk()->json('result');
    expect($default['limit'])->toBe(50);
    $wide = ($this->send)($route, ['asset_id' => $id, 'limit' => 250])->assertOk()->json('result');
    expect($wide['limit'])->toBe(250)->and($wide['files'])->toBe($default['files']);
    $first = ($this->send)($route, ['asset_id' => $id, 'limit' => 1])->assertOk()->json('result');
    expect($first['files'])->toHaveCount(1);
    ($this->send)($route, ['asset_id' => $id, 'limit' => 0])->assertUnprocessable();
    ($this->send)($route, ['asset_id' => $id, 'limit' => 251])->assertUnprocessable();
    ($this->send)($route, ['asset_id' => $id, 'after_id' => $first['files'][0]['file_id']])
        ->assertOk()->assertJsonPath('result.files', [])->assertJsonPath('result.next_after_id', null);
});

afterEach(function () {
    File::deleteDirectory($this->scratch);
});

it('refuses a library tool without the scope of its REST twin, and runs it with that scope', function () {
    $path = ($this->png)('scoped.png');
    $arguments = ($this->saveArguments)($path);

    $reader = libraryToolHeaders(hubMember($this->folder, LIBRARY_REST_KEYS), 'custom', ['api.dam', 'api.dam.assets']);
    ($this->send)('admin.api.dam.library_tools.save', $arguments, $path, $reader)
        ->assertForbidden()
        ->assertExactJson(['error' => 'This action is unauthorized']);
    expect(Asset::query()->where('file_name', 'scoped.png')->exists())->toBeFalse();
    ($this->send)('admin.api.dam.library_tools.search', [], null, $reader)->assertOk()->assertJsonPath('result.assets', []);

    $uploader = libraryToolHeaders(hubMember($this->folder, LIBRARY_REST_KEYS), 'custom', ['api.dam', 'api.dam.assets', 'api.dam.assets.upload']);
    ($this->send)('admin.api.dam.library_tools.save', $arguments, $path, $uploader)
        ->assertOk()
        ->assertJsonPath('result.name', 'scoped.png')
        ->assertJsonPath('result.replayed', false);

    // Without a bearer: the headers set above persist on the test client until flushed.
    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->postJson(route('admin.api.dam.library_tools.search'), [], ['Accept' => 'application/json'])->assertUnauthorized();
});

it('sets a cover, removes a stack file, trashes and restores over REST behind each REST twin\'s scope', function () {
    $path = ($this->png)('cover.png');
    $asset = ($this->send)('admin.api.dam.library_tools.save', ($this->saveArguments)($path), $path)->assertOk()->json('result.asset_id');
    $second = ($this->png)('cover-v2.png', 24);
    $next = ($this->send)('admin.api.dam.library_tools.save', [...array_diff_key(($this->saveArguments)($second), ['folder_id' => 0]), 'stack_asset_id' => $asset], $second)->assertOk()->json('result.file_id');
    $old = collect(($this->send)('admin.api.dam.library_tools.list_stack', ['asset_id' => $asset])->json('result.files'))->firstWhere('is_cover', true)['file_id'];

    $viewer = libraryToolHeaders(hubMember($this->folder, LIBRARY_REST_KEYS), 'custom', ['api.dam', 'api.dam.assets']);
    ($this->send)('admin.api.dam.library_tools.set_cover', ['asset_id' => $asset, 'file_id' => $next], null, $viewer)->assertForbidden();
    ($this->send)('admin.api.dam.library_tools.remove_stack_file', ['asset_id' => $asset, 'file_id' => $old], null, $viewer)->assertForbidden();
    ($this->send)('admin.api.dam.library_tools.trash', ['asset_id' => $asset], null, $viewer)->assertForbidden();

    // The api guard keeps the last key's admin between test requests.
    app('auth')->forgetGuards();
    ($this->send)('admin.api.dam.library_tools.set_cover', ['asset_id' => $asset, 'file_id' => $next])->assertOk()->assertJsonPath('result.changed', true);
    ($this->send)('admin.api.dam.library_tools.remove_stack_file', ['asset_id' => $asset, 'file_id' => $old])->assertOk()->assertJsonPath('result.files_left', 1);
    ($this->send)('admin.api.dam.library_tools.remove_stack_file', ['asset_id' => $asset, 'file_id' => $next])->assertStatus(422);
    ($this->send)('admin.api.dam.library_tools.trash', ['asset_id' => $asset])->assertOk()->assertJsonPath('result.trashed', true);
    expect(Asset::query()->whereKey($asset)->exists())->toBeFalse();
    ($this->send)('admin.api.dam.library_tools.restore', ['asset_id' => $asset])->assertOk()->assertJsonPath('result.restored', true);
    expect(Asset::query()->whereKey($asset)->exists())->toBeTrue();
});

it('returns the first asset for a repeated request_id instead of saving a second', function () {
    $path = ($this->png)('hero-render.png');
    $reference = (int) hubAsset($this->folder)->id;
    $arguments = ($this->saveArguments)($path, [
        'title'      => 'Hero render', 'tags' => ['Lobby'],
        'producer'   => ['tool' => 'blender', 'version' => '4.4'],
        'provenance' => ['backend' => 'cycles', 'reference_asset_ids' => [$reference]],
    ]);

    $first = ($this->send)('admin.api.dam.library_tools.save', $arguments, $path)->assertOk()->json('result');
    $again = ($this->send)('admin.api.dam.library_tools.save', $arguments, $path)->assertOk()->json('result');

    expect($first['replayed'])->toBeFalse()
        ->and($first['name'])->toBe('hero-render.png')
        ->and($first['source_sha256'])->toBe(hash_file('sha256', $path))
        ->and($first['derived_from'])->toBe([$reference])
        ->and($again['replayed'])->toBeTrue()
        ->and($again['asset_id'])->toBe($first['asset_id'])
        ->and(Asset::query()->where('file_name', 'like', 'hero-render%')->count())->toBe(1)
        ->and(Asset::query()->whereKey($first['asset_id'])->value('created_by'))->toBe((int) $this->member->id);

    // The same request_id with other bytes is refused, never a second asset.
    $other = ($this->png)('other.png', 24);
    ($this->send)('admin.api.dam.library_tools.save', ['local_path' => $other] + $arguments, $other)->assertStatus(409);
    expect(Asset::query()->count())->toBe(2);

    $asset = ($this->send)('admin.api.dam.library_tools.get_asset', ['asset_id' => $first['asset_id']])->assertOk()->json('result');
    expect($asset['producer'])->toBe('blender')->and($asset['producer_version'])->toBe('4.4')->and($asset['sha256'])->toBe($first['sha256']);
});

it('names a saved file as the stdio server does, backslash and all', function () {
    // A backslash is a legal file name character here; PHP keeps only what follows it in an upload's own file name.
    $path = ($this->png)('draft\\hero.png');

    ($this->send)('admin.api.dam.library_tools.save', ($this->saveArguments)($path), $path)
        ->assertOk()
        ->assertJsonPath('result.name', 'draft hero.png');
});

it('never reads or writes a path the caller names', function () {
    $path = ($this->png)('on-the-server.png');
    ($this->send)('admin.api.dam.library_tools.save', ($this->saveArguments)($path))
        ->assertStatus(422)
        ->assertExactJson(['error' => 'Send the file at local_path with the call, as the multipart field file.']);
    ($this->send)('admin.api.dam.library_tools.vectorize', ['local_path' => $path, 'request_id' => (string) Str::uuid()])
        ->assertStatus(422)
        ->assertExactJson(['error' => 'Send the file at local_path with the call, as the multipart field file.']);
    ($this->send)('admin.api.dam.library_tools.search', [], $path)
        ->assertStatus(422)
        ->assertExactJson(['error' => 'Send a file only with local_path, to library_save or library_vectorize.']);
    expect(Asset::query()->where('file_name', 'on-the-server.png')->exists())->toBeFalse();

    // A fetch answers with the bytes; dest_dir is checked like any argument and never written.
    $saved = ($this->send)('admin.api.dam.library_tools.save', ($this->saveArguments)($path), $path)->assertOk()->json('result');
    $response = ($this->send)('admin.api.dam.library_tools.fetch', ['asset_id' => $saved['asset_id'], 'dest_dir' => $this->scratch.'/out'])->assertOk();
    $bytes = $response->streamedContent();
    $meta = json_decode(base64_decode((string) $response->headers->get('X-Library-Result')), true);
    expect(is_dir($this->scratch.'/out'))->toBeFalse()
        ->and($bytes)->toBe(file_get_contents($path))
        ->and($meta['sha256'])->toBe(hash('sha256', $bytes))
        ->and($meta['size'])->toBe(strlen($bytes))
        ->and($meta['name'])->toBe('on-the-server.png')
        ->and($meta['result']['path'])->toBeNull()
        ->and($meta['result']['reused'])->toBeNull()
        ->and($meta['result']['asset_id'])->toBe($saved['asset_id']);
    ($this->send)('admin.api.dam.library_tools.fetch', ['asset_id' => $saved['asset_id'], 'dest_dir' => ['not', 'a', 'path']])->assertStatus(422);
});

it('gives the stdio server\'s words for a refusal', function () {
    config(['mothership-mcp.user_id' => (int) $this->member->id]);
    $stdio = function (string $action, array $arguments): string {
        $response = MothershipServer::tool(new LibraryTool(action: $action), $arguments);
        $raw = (fn () => $this->response->toArray())->call($response);

        return (string) ($raw['result']['content'][0]['text'] ?? $raw['error']['message'] ?? '');
    };
    $hidden = hubAsset(hubFolder('Private'));
    app(DirectoryPermissionService::class)->flush();
    $cases = [
        ['save', ['folder_id' => (int) $this->folder->id], 422],
        // local_path with no file and no request_id: the field rules answer first, as on stdio, not the missing upload.
        ['save', ['local_path' => $this->scratch.'/in/absent.png', 'folder_id' => (int) $this->folder->id, 'producer' => ['tool' => 'blender']], 422],
        ['search', ['surprise'         => true], 422],
        ['get_asset', ['asset_id'      => (int) $hidden->id], 404],
        ['create_folder', ['parent_id' => (int) $this->folder->id, 'name' => 'a/b'], 422],
    ];

    foreach ($cases as [$action, $arguments, $status]) {
        $error = ($this->send)('admin.api.dam.library_tools.'.$action, $arguments)->assertStatus($status)->json('error');
        expect($error)->toBe($stdio($action, $arguments));
    }
});

it('keeps hidden folders and assets out of every library tool over REST', function () {
    $hidden = hubFolder('Private');
    $secret = hubAsset($hidden);
    app(DirectoryPermissionService::class)->flush();

    $found = ($this->send)('admin.api.dam.library_tools.search', ['query' => 'quadrants'])->assertOk()->json('result.assets');
    $folders = ($this->send)('admin.api.dam.library_tools.list_folders')->assertOk()->json('result.folders');
    expect(array_column($found, 'asset_id'))->not->toContain((int) $secret->id)
        ->and(array_column($folders, 'folder_id'))->not->toContain((int) $hidden->id)->toContain((int) $this->folder->id);
    ($this->send)('admin.api.dam.library_tools.list_stack', ['asset_id' => (int) $secret->id])->assertNotFound()->assertExactJson(['error' => 'Not found.']);
    ($this->send)('admin.api.dam.library_tools.fetch', ['asset_id' => (int) $secret->id])->assertNotFound()->assertExactJson(['error' => 'Not found.']);
});

it('answers another account\'s conversion like a missing one over REST', function () {
    $owner = Admin::factory()->create();
    $viewer = Admin::factory()->create();
    config(['vectorization.enabled' => true, 'vectorization.owner_admin_id' => (int) $owner->id, 'vectorization.api_id' => 'x', 'vectorization.api_secret' => 'y']);
    Storage::fake('private');
    $row = app(AgentVectorizations::class)->fromFile(actor: $owner, path: ($this->png)('logo.png', 24), requestId: (string) Str::uuid());
    $headers = libraryToolHeaders($viewer);

    ($this->send)('admin.api.dam.library_tools.vectorization', ['id' => (string) $row->id], null, $headers)->assertNotFound()->assertExactJson(['error' => 'Not found.']);
    ($this->send)('admin.api.dam.library_tools.vectorization', ['id' => (string) $row->id, 'format' => 'svg'], null, $headers)->assertNotFound()->assertExactJson(['error' => 'Not found.']);
    expect(DB::table('dam_vectorizations')->where('id', $row->id)->value('admin_id'))->toBe((int) $owner->id);
});

/*
 * Large files (docs/api/chunked-upload.md): the REST chunked upload, and a chunked library_save over it. Parts of 64
 * bytes here; the finalize job is run by hand (the queue is faked).
 */
function restChunkParts(string $uuid, string $bytes, int $chunkBytes, array $headers): void
{
    foreach (array_keys(str_split($bytes, $chunkBytes)) as $index) {
        restChunkPart($uuid, $bytes, $index, $chunkBytes, $headers)->assertOk()->assertJsonPath('success', true);
    }
}

/** One part, as a client sends it: the raw bytes with Content-Range and X-Chunk-SHA256 ($part replaces its bytes). */
function restChunkPart(string $uuid, string $bytes, int $index, int $chunkBytes, array $headers, ?string $part = null): TestResponse
{
    $start = $index * $chunkBytes;
    $chunk = $part ?? substr($bytes, $start, $chunkBytes);
    // call() sends only these server variables (no default headers), so the key goes here, and the guard is forgotten
    // so it resolves this key, not the last request's.
    app('auth')->forgetGuards();

    return test()->call('PUT', route('admin.api.dam.assets.chunk_upload.store', [$uuid, $index]), server: [
        'HTTP_AUTHORIZATION'  => $headers['Authorization'],
        'HTTP_ACCEPT'         => 'application/json',
        'CONTENT_TYPE'        => 'application/octet-stream',
        'HTTP_CONTENT_RANGE'  => sprintf('bytes %d-%d/%d', $start, $start + strlen($chunk) - 1, strlen($bytes)),
        'HTTP_X_CHUNK_SHA256' => hash('sha256', $chunk),
    ], content: $chunk);
}

function finalizeRestChunks(string $uuid): void
{
    $upload = ChunkUpload::query()->where('uuid', $uuid)->firstOrFail();
    (new FinalizeChunkUpload($upload->id))->handle(app(ChunkUploadService::class));
}

it('uploads a file in parts over REST and publishes it as an asset, behind the upload scope', function () {
    config(['dam.explorer.upload.chunk_bytes' => 64]);
    $bytes = (string) file_get_contents(($this->png)('parts.png', 32));
    $init = ['directory_id' => (int) $this->folder->id, 'original_name' => 'parts.png', 'size' => strlen($bytes), 'last_modified' => 1_788_864_000_000, 'fingerprint' => hash('sha256', $bytes)];

    $reader = libraryToolHeaders(hubMember($this->folder, LIBRARY_REST_KEYS), 'custom', ['api.dam', 'api.dam.assets']);
    $this->withHeaders($reader)->postJson(route('admin.api.dam.assets.chunk_upload.initialize'), $init)->assertForbidden();
    // The api guard keeps the user it resolved; forget it before calling with another key.
    app('auth')->forgetGuards();

    $upload = $this->withHeaders($this->headers)->postJson(route('admin.api.dam.assets.chunk_upload.initialize'), $init)
        ->assertCreated()->assertJsonPath('upload.state', 'receiving')->json('upload');
    expect($upload['chunk_size'])->toBe(64)->and($upload['chunk_count'])->toBe(intdiv(strlen($bytes) + 63, 64));
    restChunkParts($upload['uuid'], $bytes, 64, $this->headers);
    $this->withHeaders($this->headers)->postJson(route('admin.api.dam.assets.chunk_upload.complete', $upload['uuid']))->assertAccepted();
    finalizeRestChunks($upload['uuid']);

    $status = $this->withHeaders($this->headers)->getJson(route('admin.api.dam.assets.chunk_upload.status', $upload['uuid']))
        ->assertOk()->assertJsonPath('upload.state', 'completed')->json('upload');
    $asset = Asset::query()->findOrFail($status['asset_id']);
    expect($asset->file_name)->toBe('parts.png')
        ->and((int) $asset->created_by)->toBe((int) $this->member->id)
        ->and((string) app(ContentStore::class)->current($asset)->sha256)->toBe(hash('sha256', $bytes));

    // Another account's upload is not reachable with this key.
    $other = libraryToolHeaders(hubMember($this->folder, LIBRARY_REST_KEYS));
    app('auth')->forgetGuards();
    $this->withHeaders($other)->getJson(route('admin.api.dam.assets.chunk_upload.status', $upload['uuid']))->assertForbidden();
});

it('saves a large file through library_save in parts, then replays the request_id', function () {
    config(['dam.explorer.upload.chunk_bytes' => 64]);
    $path = ($this->png)('big-render.png', 32);
    $bytes = (string) file_get_contents($path);
    $arguments = ($this->saveArguments)($path, ['title' => 'Big render', 'tags' => ['Lobby'], 'producer' => ['tool' => 'blender', 'version' => '4.4']]);
    $chunked = ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'last_modified' => 1_788_864_000_000];
    $save = fn (array $meta = [], array $extra = []) => $this->withHeaders($this->headers)->post(route('admin.api.dam.library_tools.save'), [
        'arguments' => json_encode([...$arguments, ...$extra]),
        'upload'    => json_encode(['name' => 'big-render.png', 'chunked' => [...$chunked, ...$meta]]),
    ]);

    $pending = $save()->assertStatus(202)->assertJsonPath('upload.state', 'receiving')->json('upload');
    // Asking again before any part arrives reaches the same upload.
    expect($save()->assertStatus(202)->json('upload.uuid'))->toBe($pending['uuid']);
    restChunkParts($pending['uuid'], $bytes, 64, $this->headers);
    $this->withHeaders($this->headers)->postJson(route('admin.api.dam.assets.chunk_upload.complete', $pending['uuid']))->assertAccepted();
    $save()->assertStatus(202)->assertJsonPath('upload.state', 'queued');
    finalizeRestChunks($pending['uuid']);

    $first = $save()->assertOk()->json('result');
    expect($first)->toMatchArray(['name' => 'big-render.png', 'title' => 'Big render', 'sha256' => $chunked['sha256'], 'source_sha256' => $chunked['sha256'], 'size' => strlen($bytes), 'replayed' => false, 'tags' => ['Lobby']]);
    $again = $save()->assertOk()->json('result');
    expect($again['asset_id'])->toBe($first['asset_id'])->and($again['replayed'])->toBeTrue()
        ->and(Asset::query()->where('file_name', 'like', 'big-render%')->count())->toBe(1);
    $record = json_decode((string) DB::table('dam_creative_hub_saves')->where('request_id', strtolower($arguments['request_id']))->value('evidence'), true);
    expect($record)->toMatchArray(['producer' => 'blender', 'producer_version' => '4.4']);

    // The same request_id with other bytes is a different save.
    $save(['sha256' => str_repeat('a', 64)])->assertStatus(409);
});

/** A chunked library_save as a phone or the launcher sends it: form fields arguments and upload, and no file. */
function chunkedSave(array $headers, array $arguments, string $name, array $chunked): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withHeaders($headers)->post(route('admin.api.dam.library_tools.save'), [
        'arguments' => json_encode($arguments),
        'upload'    => json_encode(['name' => $name, 'chunked' => $chunked]),
    ]);
}

/** The whole parts flow of one pending save: send every part, complete, run the finalize job. */
function sendSaveParts(array $pending, string $bytes, array $headers): void
{
    restChunkParts($pending['uuid'], $bytes, (int) $pending['chunk_size'], $headers);
    test()->withHeaders($headers)->postJson(route('admin.api.dam.assets.chunk_upload.complete', $pending['uuid']))->assertAccepted();
    finalizeRestChunks($pending['uuid']);
}

/** An MP4 whose boxes are whole: ftyp and mdat, plus moov unless $moov is false (a render cut before its index). */
function restMp4(bool $moov = true): string
{
    $box = fn (string $type, string $body): string => pack('N', 8 + strlen($body)).$type.$body;

    return $box('ftyp', 'isom'.pack('N', 512).'isomiso2mp41').$box('mdat', str_repeat("\x01", 200)).($moov ? $box('moov', str_repeat("\x00", 40)) : '');
}

/** A one-pixel TIFF with an optional DNGVersion entry. libmagic reports both variants as TIFF. */
function restTiff(?string $dngVersionEntry = null, int $ifdOffset = 8): string
{
    $entryCount = $dngVersionEntry === null ? 9 : 10;
    $pixelOffset = $ifdOffset + 2 + $entryCount * 12 + 4;
    $bytes = 'II'.pack('vV', 42, $ifdOffset).str_repeat("\0", $ifdOffset - 8).pack('v', $entryCount);
    foreach ([256 => 1, 257 => 1, 258 => 8, 259 => 1, 262 => 1, 273 => $pixelOffset, 277 => 1, 278 => 1, 279 => 1] as $tag => $value) {
        $bytes .= pack('vvVV', $tag, $tag === 273 ? 4 : 3, 1, $value);
    }

    return $bytes.$dngVersionEntry.pack('V', 0)."\x7f";
}

$dngVersion = pack('vvV', 50706, 1, 4)."\x01\x06\x00\x00";

it('checks DNG bytes in library saves into a stack', function (bool $chunked, string $bytes, string $mime, int $expectedStatus) {
    $stack = hubAsset($this->folder);
    $members = fn (): int => DB::table('dam_asset_files')->where('dam_asset_id', $stack->id)->where('role', 'alternate')->count();
    $path = $this->scratch.'/in/capture.dng';
    file_put_contents($path, $bytes);
    expect((new finfo(FILEINFO_MIME_TYPE))->file($path))->toBe($mime);
    $sha256 = hash('sha256', $bytes);
    $arguments = ['local_path' => $path, 'stack_asset_id' => (int) $stack->id, 'producer' => ['tool' => 'lightcraft'], 'request_id' => (string) Str::uuid()];
    if ($chunked) {
        config(['dam.explorer.upload.chunk_bytes' => max(64, intdiv(strlen($bytes), 2))]);
        $metadata = ['size' => strlen($bytes), 'sha256' => $sha256, 'last_modified' => 0];
        $pending = chunkedSave($this->headers, $arguments, 'capture.dng', $metadata)->assertStatus(202)->json('upload');
        sendSaveParts($pending, $bytes, $this->headers);
        $saved = chunkedSave($this->headers, $arguments, 'capture.dng', $metadata);
    } else {
        $saved = ($this->send)('admin.api.dam.library_tools.save', $arguments, $path);
    }

    $saved->assertStatus($expectedStatus);
    if ($expectedStatus === 200) {
        $saved->assertJsonPath('result.asset_id', (int) $stack->id)->assertJsonPath('result.sha256', $sha256);
        $listed = ($this->send)('admin.api.dam.library_tools.list_stack', ['asset_id' => (int) $stack->id, 'extension' => 'dng'])
            ->assertOk()->json('result.files');
        expect($listed)->toHaveCount(1)
            ->and($listed[0])->toMatchArray(['file_id' => $saved->json('result.file_id'), 'extension' => 'dng', 'sha256' => $sha256]);
        expect($members())->toBe(1);
    } else {
        $message = $chunked ? 'The upload failed (content_mismatch:' : 'The bytes of capture.dng are not a .dng file';
        $saved->assertJsonPath('error', fn (string $error): bool => str_starts_with($error, $message));
        expect($members())->toBe(0);
    }
})->with(['single request' => false, 'in parts' => true])->with([
    'DNG reported as TIFF'         => [restTiff(dngVersionEntry: $dngVersion), 'image/tiff', 200],
    'IFD inside the header limit'  => [restTiff(dngVersionEntry: $dngVersion, ifdOffset: 65400), 'image/tiff', 200],
    'IFD outside the header limit' => [restTiff(dngVersionEntry: $dngVersion, ifdOffset: 65536), 'image/tiff', 422],
    'plain TIFF'                   => [restTiff(), 'image/tiff', 422],
    'malformed DNGVersion'         => [restTiff(pack('vvVV', 50706, 3, 1, 1)), 'image/tiff', 422],
    'truncated IFD'                => [substr(restTiff(dngVersionEntry: $dngVersion), 0, -5), 'image/tiff', 422],
    'plain text'                   => ['This file is not an image.', 'text/plain', 422],
]);

// Blender 3+ saves a .blend zstd-compressed by default, and finfo calls it application/zstd: the Blender header inside
// the wrapper decides it, so a save as Blender writes it is kept and a compressed non-blend is still refused.
it('checks compressed .blend bytes in library saves into a stack', function (bool $chunked, string $kind, string $mime, int $expectedStatus) {
    if (in_array($kind, ['blender 5.2 save', 'zstd text'], true) && trim((string) shell_exec('command -v zstd')) === '') {
        $this->markTestSkipped('the zstd CLI is not installed here');
    }
    $zstd = function (string $bytes): string {
        $plain = $this->scratch.'/in/plain.bin';
        file_put_contents($plain, $bytes);
        exec('zstd -qf -o '.escapeshellarg($plain.'.zst').' '.escapeshellarg($plain).' 2>&1', $output, $code);
        expect($code)->toBe(0);

        return (string) file_get_contents($plain.'.zst');
    };
    $bytes = match ($kind) {
        'blender 5.2 save' => (string) file_get_contents(__DIR__.'/../../Fixtures/blender/v0502_thumb_zstd.blend'),
        'gzip blend'       => gzencode(blendFixture()),
        'zstd text'        => $zstd('This file is not a Blender scene.'),
        'gzip text'        => gzencode('This file is not a Blender scene.'),
    };
    $stack = hubAsset($this->folder);
    $members = fn (): int => DB::table('dam_asset_files')->where('dam_asset_id', $stack->id)->where('role', 'alternate')->count();
    $path = $this->scratch.'/in/crate-lighting.blend';
    file_put_contents($path, $bytes);
    expect((new finfo(FILEINFO_MIME_TYPE))->file($path))->toBe($mime);
    $sha256 = hash('sha256', $bytes);
    $arguments = ['local_path' => $path, 'stack_asset_id' => (int) $stack->id, 'producer' => ['tool' => 'blender'], 'request_id' => (string) Str::uuid()];
    if ($chunked) {
        config(['dam.explorer.upload.chunk_bytes' => max(64, intdiv(strlen($bytes), 2))]);
        $metadata = ['size' => strlen($bytes), 'sha256' => $sha256, 'last_modified' => 0];
        $pending = chunkedSave($this->headers, $arguments, 'crate-lighting.blend', $metadata)->assertStatus(202)->json('upload');
        sendSaveParts($pending, $bytes, $this->headers);
        $saved = chunkedSave($this->headers, $arguments, 'crate-lighting.blend', $metadata);
    } else {
        $saved = ($this->send)('admin.api.dam.library_tools.save', $arguments, $path);
    }

    $saved->assertStatus($expectedStatus);
    if ($expectedStatus === 200) {
        $saved->assertJsonPath('result.asset_id', (int) $stack->id)->assertJsonPath('result.sha256', $sha256);
        $listed = ($this->send)('admin.api.dam.library_tools.list_stack', ['asset_id' => (int) $stack->id, 'extension' => 'blend'])
            ->assertOk()->json('result.files');
        expect($listed)->toHaveCount(1)
            ->and($listed[0])->toMatchArray(['file_id' => $saved->json('result.file_id'), 'extension' => 'blend', 'sha256' => $sha256]);
        expect($members())->toBe(1);
    } else {
        $message = $chunked ? 'The upload failed (content_mismatch:' : 'The bytes of crate-lighting.blend are not a .blend file';
        $saved->assertJsonPath('error', fn (string $error): bool => str_starts_with($error, $message));
        expect($members())->toBe(0);
    }
})->with(['single request' => false, 'in parts' => true])->with([
    'Blender 5.2 zstd save' => ['blender 5.2 save', 'application/zstd', 200],
    'gzip-compressed blend' => ['gzip blend', 'application/gzip', 200],
    'zstd-compressed text'  => ['zstd text', 'application/zstd', 422],
    'gzip-compressed text'  => ['gzip text', 'application/gzip', 422],
]);

it('asks the stack\'s design over REST before a save in one request or in parts stores anything', function () {
    config(['dam.explorer.upload.chunk_bytes' => 64]);
    $cover = ($this->send)('admin.api.dam.library_tools.save', ($this->saveArguments)(($this->png)('south-front.png'), ['design' => 'South front']), ($this->png)('south-front.png'))->assertOk()->json('result');
    expect($cover['design'])->toBe('South front');
    $stack = (int) $cover['asset_id'];
    $path = ($this->png)('plaza-trees.png', 32);
    $bytes = (string) file_get_contents($path);
    $arguments = fn (array $extra = []): array => ['local_path' => $path, 'stack_asset_id' => $stack, 'producer' => ['tool' => 'blender'], 'request_id' => (string) Str::uuid(), ...$extra];
    $chunked = ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'last_modified' => 1_788_864_000_000];
    $uploads = ChunkUpload::query()->count();

    ($this->send)('admin.api.dam.library_tools.save', $arguments(['design' => 'Plaza trees']), $path)->assertStatus(409)
        ->assertJsonPath('error', 'The stack of asset '.$stack.' holds the design "South front", and this save names the design "Plaza trees". A stack holds one design, with its revisions and variants: save a different part of the project as a new asset, with its own design. Nothing was saved.');
    expect(chunkedSave($this->headers, $arguments(['design' => 'Plaza trees']), 'plaza-trees.png', $chunked)->assertStatus(409)->json('error'))->toContain('this save names the design "Plaza trees"');
    expect(chunkedSave($this->headers, $arguments(), 'plaza-trees.png', $chunked)->assertStatus(409)->json('error'))->toContain('this save names no design');
    // Refused before an upload was opened, so no parts are ever sent for it.
    expect(ChunkUpload::query()->count())->toBe($uploads);

    // The stack's own design goes through in parts as before.
    $named = $arguments(['design' => 'south front']);
    $pending = chunkedSave($this->headers, $named, 'south-front-night.png', $chunked)->assertStatus(202)->json('upload');
    sendSaveParts($pending, $bytes, $this->headers);
    expect(chunkedSave($this->headers, $named, 'south-front-night.png', $chunked)->assertOk()->json('result'))->toMatchArray(['asset_id' => $stack, 'stack' => true, 'design' => 'South front', 'replayed' => false]);
    expect(($this->send)('admin.api.dam.library_tools.update', ['asset_id' => $stack, 'design' => 'Entrance'])->assertOk()->json('result.design'))->toBe('Entrance');
    expect(($this->send)('admin.api.dam.library_tools.get_asset', ['asset_id' => $stack])->assertOk()->json('result.design'))->toBe('Entrance');
});

it('asks a save in parts for the stack\'s design once, when its upload opens, so a design corrected on the way strands no file', function () {
    config(['dam.explorer.upload.chunk_bytes' => 64]);
    $cover = ($this->send)('admin.api.dam.library_tools.save', ($this->saveArguments)(($this->png)('south-front.png'), ['design' => 'South front']), ($this->png)('south-front.png'))->assertOk()->json('result');
    $stack = (int) $cover['asset_id'];
    $members = fn (): int => DB::table('dam_asset_files')->where('dam_asset_id', $stack)->count();
    $before = $members();
    $correct = fn (string $design) => ($this->send)('admin.api.dam.library_tools.update', ['asset_id' => $stack, 'design' => $design])->assertOk();
    $file = function (string $name, int $size, string $design) use ($stack): array {
        $bytes = (string) file_get_contents(($this->png)($name, $size));

        return [$name, $bytes, ['local_path' => $this->scratch.'/in/'.$name, 'stack_asset_id' => $stack, 'design' => $design, 'producer' => ['tool' => 'blender'], 'request_id' => (string) Str::uuid()],
            ['size'                          => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'last_modified' => 1_788_864_000_000]];
    };

    // Corrected after the upload opened and before its parts were assembled: the file the finalize job attaches is
    // this save, with its receipt, never a 409 that says nothing was saved.
    [$name, $bytes, $arguments, $chunked] = $file('south-front-dusk.png', 32, 'South front');
    $pending = chunkedSave($this->headers, $arguments, $name, $chunked)->assertStatus(202)->json('upload');
    $correct('South elevation');
    expect(chunkedSave($this->headers, $arguments, $name, $chunked)->assertStatus(202)->json('upload.uuid'))->toBe($pending['uuid']);
    sendSaveParts($pending, $bytes, $this->headers);
    $first = chunkedSave($this->headers, $arguments, $name, $chunked)->assertOk()->json('result');
    expect($first)->toMatchArray(['asset_id' => $stack, 'stack' => true, 'design' => 'South elevation', 'replayed' => false])
        ->and($members())->toBe($before + 1)
        ->and(DB::table('dam_creative_hub_saves')->where('request_id', strtolower($arguments['request_id']))->value('asset_file_id'))->toBe($first['file_id']);

    // Corrected after the file was attached and before the call that records its receipt: that call still records it.
    [$name, $bytes, $arguments, $chunked] = $file('south-front-rain.png', 40, 'South elevation');
    $pending = chunkedSave($this->headers, $arguments, $name, $chunked)->assertStatus(202)->json('upload');
    sendSaveParts($pending, $bytes, $this->headers);
    $correct('South front');
    $second = chunkedSave($this->headers, $arguments, $name, $chunked)->assertOk()->json('result');
    expect($second)->toMatchArray(['asset_id' => $stack, 'stack' => true, 'design' => 'South front', 'replayed' => false])
        ->and($members())->toBe($before + 2)
        ->and(chunkedSave($this->headers, $arguments, $name, $chunked)->assertOk()->json('result'))->toMatchArray(['file_id' => $second['file_id'], 'replayed' => true]);

    // Until a save in parts records its result its request_id is its own. Sent in one request under it, the same
    // file is refused before anything is staged (attaching would add a second member and take the receipt), and so
    // is another file, whatever design it names. The save in parts then records the member the finalize job attached.
    [$name, $bytes, $arguments, $chunked] = $file('south-front-fog.png', 44, 'South front');
    $pending = chunkedSave($this->headers, $arguments, $name, $chunked)->assertStatus(202)->json('upload');
    $inParts = 'This request_id belongs to a save in parts into this stack that has not recorded its result. Finish that save in parts with the same file, or use a new request_id for a new save. This call stored nothing.';
    $changed = 'This request_id was already used for a different file or destination. Use a new request_id for a new save.';
    foreach (['Plaza trees', 'South front'] as $design) {
        [$otherName, , $other, $otherChunked] = $file('plaza-trees.png', 56, $design);
        chunkedSave($this->headers, ['request_id' => $arguments['request_id']] + $other, $otherName, $otherChunked)->assertStatus(409)->assertJsonPath('error', $changed);
        ($this->send)('admin.api.dam.library_tools.save', ['request_id' => $arguments['request_id']] + $other, $other['local_path'])->assertStatus(409)->assertJsonPath('error', $inParts);
    }
    sendSaveParts($pending, $bytes, $this->headers);
    $correct('South elevation');
    ($this->send)('admin.api.dam.library_tools.save', $arguments, $arguments['local_path'])->assertStatus(409)->assertJsonPath('error', $inParts);
    expect($members())->toBe($before + 3)
        ->and(DB::table('dam_creative_hub_saves')->where('request_id', strtolower($arguments['request_id']))->exists())->toBeFalse();
    $third = chunkedSave($this->headers, $arguments, $name, $chunked)->assertOk()->json('result');
    expect($third)->toMatchArray(['asset_id' => $stack, 'stack' => true, 'design' => 'South elevation', 'replayed' => false])
        ->and($members())->toBe($before + 3);
    // Once recorded, the request_id replays its result in either transport.
    expect(($this->send)('admin.api.dam.library_tools.save', $arguments, $arguments['local_path'])->assertOk()->json('result'))->toMatchArray(['file_id' => $third['file_id'], 'replayed' => true])
        ->and($members())->toBe($before + 3);

    // A design cleared on the way leaves a receipt that states the stack as it is, not whether a check ran.
    [$name, $bytes, $arguments, $chunked] = $file('south-front-noon.png', 52, 'South elevation');
    $pending = chunkedSave($this->headers, $arguments, $name, $chunked)->assertStatus(202)->json('upload');
    $correct('');
    sendSaveParts($pending, $bytes, $this->headers);
    $cleared = chunkedSave($this->headers, $arguments, $name, $chunked)->assertOk()->json('result');
    expect($cleared['design'])->toBeNull()
        ->and($cleared['note'])->toContain('This stack has no design recorded, so the design this save named is not kept')->not->toContain('checked');
});

it('saves a large file into a stack through library_save in parts, resends a part safely, then replays the request_id', function () {
    config(['dam.explorer.upload.chunk_bytes' => 64]);
    $stack = hubAsset($this->folder);
    $path = ($this->png)('clip-poster.png', 32);
    $bytes = (string) file_get_contents($path);
    $arguments = ['local_path' => $path, 'stack_asset_id' => (int) $stack->id, 'producer' => ['tool' => 'filmcraft-duo', 'version' => '0.2'], 'tags' => ['Duo'], 'request_id' => (string) Str::uuid()];
    $chunked = ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'last_modified' => 1_788_864_000_000];
    $members = fn (): int => DB::table('dam_asset_files')->where('dam_asset_id', $stack->id)->count();
    $before = $members();

    $pending = chunkedSave($this->headers, $arguments, 'clip-poster.png', $chunked)->assertStatus(202)->assertJsonPath('upload.state', 'receiving')->json('upload');
    expect(chunkedSave($this->headers, $arguments, 'clip-poster.png', $chunked)->assertStatus(202)->json('upload.uuid'))->toBe($pending['uuid']);
    // A part sent twice is stored once; the same index with other bytes is refused.
    restChunkPart($pending['uuid'], $bytes, 0, 64, $this->headers)->assertOk();
    restChunkPart($pending['uuid'], $bytes, 0, 64, $this->headers)->assertOk();
    restChunkPart($pending['uuid'], $bytes, 0, 64, $this->headers, str_repeat('x', 64))->assertStatus(409)->assertJsonPath('code', 'chunk_conflict');
    expect(chunkedSave($this->headers, $arguments, 'clip-poster.png', $chunked)->assertStatus(202)->json('upload.received_indices'))->toBe([0]);
    sendSaveParts($pending, $bytes, $this->headers);

    $first = chunkedSave($this->headers, $arguments, 'clip-poster.png', $chunked)->assertOk()->json('result');
    expect($first)->toMatchArray(['asset_id' => (int) $stack->id, 'name' => 'clip-poster.png', 'stack' => true, 'cover_changed' => false, 'sha256' => $chunked['sha256'], 'source_sha256' => $chunked['sha256'], 'size' => strlen($bytes), 'tags' => ['Duo'], 'replayed' => false])
        ->and($first['file_id'])->toBeInt()
        ->and($members())->toBe($before + 1)
        ->and(DB::table('dam_asset_files')->where('id', $first['file_id'])->value('role'))->toBe('alternate');
    $again = chunkedSave($this->headers, $arguments, 'clip-poster.png', $chunked)->assertOk()->json('result');
    expect($again['replayed'])->toBeTrue()->and($again['file_id'])->toBe($first['file_id'])->and($members())->toBe($before + 1);
    $saved = DB::table('dam_creative_hub_saves')->where('request_id', strtolower($arguments['request_id']))->first();
    expect((int) $saved->asset_file_id)->toBe($first['file_id'])
        ->and(json_decode((string) $saved->evidence, true))->toMatchArray(['producer' => 'filmcraft-duo', 'producer_version' => '0.2']);

    // The stack lists the member with its producer, as after a one-request stack save.
    $listed = ($this->send)('admin.api.dam.library_tools.list_stack', ['asset_id' => (int) $stack->id])->assertOk()->json('result.files');
    expect(collect($listed)->firstWhere('file_id', $first['file_id']))->toMatchArray(['sha256' => $chunked['sha256'], 'producer' => 'filmcraft-duo']);

    // The same request_id for another stack, or for a new asset, is a different save.
    $elsewhere = hubAsset($this->folder);
    chunkedSave($this->headers, ['stack_asset_id' => (int) $elsewhere->id] + $arguments, 'clip-poster.png', $chunked)->assertStatus(409);
    $asNew = $arguments;
    unset($asNew['stack_asset_id']);
    chunkedSave($this->headers, $asNew + ['folder_id' => (int) $this->folder->id], 'clip-poster.png', $chunked)->assertStatus(409);
});

it('saves a whole MP4 in parts and refuses, before publishing, one cut short, one that is not its type, or one whose sha256 is wrong', function () {
    config(['dam.explorer.upload.chunk_bytes' => 64]);
    $save = function (string $name, string $bytes, ?string $sha256 = null, array $extra = []): TestResponse {
        // A stack save names stack_asset_id in place of folder_id.
        $destination = $extra === [] ? ['folder_id' => (int) $this->folder->id] : [];
        $arguments = ['local_path' => '/private/var/mobile/'.$name, ...$destination, 'producer' => ['tool' => 'filmcraft-duo'], 'request_id' => (string) Str::uuid(), ...$extra];
        $chunked = ['size' => strlen($bytes), 'sha256' => $sha256 ?? hash('sha256', $bytes), 'last_modified' => 0];
        $pending = chunkedSave($this->headers, $arguments, $name, $chunked)->assertStatus(202)->json('upload');
        sendSaveParts($pending, $bytes, $this->headers);

        return chunkedSave($this->headers, $arguments, $name, $chunked);
    };
    $assets = fn (): int => Asset::query()->count();

    $whole = $save('take-1.mp4', restMp4())->assertOk()->json('result');
    expect($whole['name'])->toBe('take-1.mp4')->and($whole['sha256'])->toBe(hash('sha256', restMp4()));
    $count = $assets();

    $save('take-2.mp4', restMp4(moov: false))->assertStatus(422)
        ->assertJsonPath('error', 'The upload failed (unplayable: take-2.mp4 cannot be played: it has no moov box, the index a finished render writes last.), so nothing was saved. Save again with a new request_id.');
    $save('notes.mp4', str_repeat("plain text, not a video\n", 12))->assertStatus(422)
        ->assertJsonPath('error', fn (string $error): bool => str_starts_with($error, 'The upload failed (content_mismatch: The bytes of notes.mp4 are not a .mp4 file'));
    $save('take-3.mp4', restMp4(), str_repeat('b', 64))->assertStatus(422)
        ->assertJsonPath('error', 'The upload failed (checksum_mismatch: The file put together from its parts does not match the sha256 that was sent.), so nothing was saved. Save again with a new request_id.');
    // Into a stack, a refused file adds no member either.
    $stack = hubAsset($this->folder);
    $save('take-4.mp4', restMp4(moov: false), null, ['stack_asset_id' => (int) $stack->id])->assertStatus(422);
    expect($assets())->toBe($count + 1)
        ->and(DB::table('dam_asset_files')->where('dam_asset_id', $stack->id)->where('role', 'alternate')->count())->toBe(0);
});

it('expires an abandoned save in parts and removes its parts, and the request_id then answers that', function () {
    config(['dam.explorer.upload.chunk_bytes' => 64]);
    $bytes = (string) file_get_contents(($this->png)('abandoned.png', 32));
    $arguments = ($this->saveArguments)($this->scratch.'/in/abandoned.png');
    $chunked = ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'last_modified' => 0];
    $pending = chunkedSave($this->headers, $arguments, 'abandoned.png', $chunked)->assertStatus(202)->json('upload');
    restChunkPart($pending['uuid'], $bytes, 0, 64, $this->headers)->assertOk();
    expect(DB::table('dam_chunk_upload_parts')->count())->toBe(1);

    $this->travel((int) config('dam.explorer.upload.stale_hours') + 1)->hours();
    $this->artisan('dam:uploads:expire')->assertSuccessful();

    expect(ChunkUpload::query()->where('uuid', $pending['uuid'])->value('state'))->toBe('expired')
        ->and(DB::table('dam_chunk_upload_parts')->count())->toBe(0);
    chunkedSave($this->headers, $arguments, 'abandoned.png', $chunked)->assertStatus(422)
        ->assertJsonPath('error', 'The upload for this request_id was expired before it finished, so nothing was saved. Save again with a new request_id.');
    expect(Asset::query()->where('file_name', 'abandoned.png')->exists())->toBeFalse();
});

it('refuses a save in parts, and its parts, to a key without the upload scope', function () {
    config(['dam.explorer.upload.chunk_bytes' => 64]);
    $stack = hubAsset($this->folder);
    $bytes = (string) file_get_contents(($this->png)('scoped-part.png', 32));
    $chunked = ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'last_modified' => 0];
    $arguments = ['local_path' => '/clip/scoped-part.png', 'stack_asset_id' => (int) $stack->id, 'producer' => ['tool' => 'filmcraft-duo'], 'request_id' => (string) Str::uuid()];
    $reader = libraryToolHeaders(hubMember($this->folder, LIBRARY_REST_KEYS), 'custom', ['api.dam', 'api.dam.assets']);

    chunkedSave($reader, $arguments, 'scoped-part.png', $chunked)->assertForbidden();
    expect(ChunkUpload::query()->count())->toBe(0);

    // Another key's upload: a reader cannot send its parts either.
    $pending = chunkedSave($this->headers, $arguments, 'scoped-part.png', $chunked)->assertStatus(202)->json('upload');
    restChunkPart($pending['uuid'], $bytes, 0, 64, $reader)->assertForbidden();
    expect(DB::table('dam_chunk_upload_parts')->count())->toBe(0);
});

it('refuses a chunked library_save that sends the file as well', function () {
    $path = ($this->png)('both.png');
    $bytes = (string) file_get_contents($path);
    $upload = json_encode(['name' => 'both.png', 'chunked' => ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'last_modified' => 0]]);

    $this->withHeaders($this->headers)->post(route('admin.api.dam.library_tools.save'), [
        'arguments' => json_encode(($this->saveArguments)($path)), 'upload' => $upload, 'file' => new UploadedFile($path, 'both.png', null, null, true),
    ])->assertStatus(422);
    expect(ChunkUpload::query()->count())->toBe(0);
});
