<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Mothership\DAM\AiIndex\AiVocabulary;
use Mothership\DAM\Support\TagLog;

// Merge the reviewed shortlist into the original seed. No file, tag assignment or review decision changes.
return new class extends Migration
{
    public function up(): void
    {
        $summary = DB::transaction(function (): array {
            $table = 'dam_ai_vocabulary';
            $rows = DB::table($table)->lockForUpdate()->get()->keyBy('term');
            if ($rows->isEmpty()) {
                // Keep using the full configuration fallback.
                return ['fallback' => true];
            }
            $available = $rows->where('enabled', true)->count();
            $terms = config('ai-vocabulary.terms');
            $synonyms = config('ai-vocabulary.synonyms');
            $studio = config('ai-vocabulary.studio');
            $inactive = config('ai-vocabulary.inactive');
            $untouched = $rows->filter(fn ($row, $key) => $row->enabled && $row->label === ($terms[$key] ?? null)
                && $row->created_at === $row->updated_at && $row->maps_to_tag_id === null && $row->synonyms === null);
            $accepted = DB::table('dam_ai_tags')->where('status', 'accepted')->distinct()->pluck('term')->flip();
            $names = [];
            foreach (array_unique([...array_keys($studio), ...array_keys($synonyms), 'logo', 'automotive', 'illustration']) as $key) {
                $names[$key] = array_unique([$key, strtolower($terms[$key]), ...($synonyms[$key] ?? [])]);
            }

            // Only approved generic names can be mapped. Never import an arbitrary file's tags.
            $tags = DB::table('dam_tags')->whereIn(DB::raw('LOWER(name)'), array_unique(array_merge(...array_values($names))))
                ->orderBy('id')->get(['id', 'name'])->keyBy(fn ($tag) => strtolower($tag->name));
            $mapped = 0;
            $added = 0;
            $retired = 0;
            foreach ($untouched as $key => $row) {
                if (in_array($key, $inactive, true) && ! isset($accepted[$key]) && $available > 1) {
                    DB::table($table)->where('id', $row->id)->update(['enabled' => false, 'updated_at' => now()]);
                    $retired++;
                    $available--;
                }
            }

            foreach ($names as $key => $aliases) {
                $row = $rows->get($key);
                if ($row && ! $untouched->has($key)) {
                    continue;
                }
                if (! $row && (! isset($studio[$key]) || $available >= AiVocabulary::MAX_ENABLED)) {
                    continue;
                }
                $target = collect($aliases)->map(fn ($alias) => $tags->get($alias))->first(fn ($tag) => $tag !== null);
                $values = [
                    'synonyms'       => isset($synonyms[$key]) ? json_encode($synonyms[$key], JSON_THROW_ON_ERROR) : null,
                    'maps_to_tag_id' => $target?->id, 'updated_at' => now(),
                ];
                $mapped += (int) ($target !== null);
                if (! $row) {
                    DB::table($table)->insert([...$values, 'term' => $key, 'label' => $terms[$key], 'enabled' => true, 'created_at' => now()]);
                    $added++;
                    $available++;
                } elseif ($target || isset($synonyms[$key])) {
                    DB::table($table)->where('id', $row->id)->update($values);
                }
            }

            return compact('available', 'added', 'mapped', 'retired');
        });

        app(AiVocabulary::class)->flush();
        TagLog::write(event: 'vocabulary.refresh', ctx: $summary);
    }

    public function down(): void
    {
        // A term may already have been reviewed or edited. Restore the pre-release vocabulary
        // backup for a data rollback rather than deleting administrator-managed rows here.
    }
};
