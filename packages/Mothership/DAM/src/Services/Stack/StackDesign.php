<?php

declare(strict_types=1);

namespace Mothership\DAM\Services\Stack;

use Illuminate\Support\Facades\DB;
use Mothership\DAM\Models\Asset;
use Mothership\DAM\Services\RoleBuilder;

/**
 * A stack's design: a short name for the one area or view its files show ("South front", "Logo lockup"). A stack
 * holds one design, with its revisions and variants; another part of the same project is another asset.
 *
 * The name is recorded on the stack's asset (`dam_assets.stack_design`) when a tool creates it or sets it later, never
 * by a save into the stack. Once it is recorded, the tool saves into that stack (library_save with stack_asset_id,
 * and the REST attach) must name the same design: a different one, or none, is refused before anything is stored.
 * A stack with no design recorded takes files as it always has. The Library's own Files tab and the Creative Hub are
 * not asked: a person adding a file by hand names no design.
 *
 * It guards against misfiled saves; it is not an access rule, since the account that may save may also correct the
 * design. So a save is asked once, when it starts, and a design corrected while it is under way does not refuse it.
 *
 * It is not the stack key (`stack_key`, AssetStackService), which groups several assets under one product or campaign.
 */
final class StackDesign
{
    public const MAX = 120;

    /** The name as recorded: trimmed, inner runs of white space as one space; null when nothing is left. */
    public static function clean(?string $design): ?string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', (string) $design));

        return $clean === '' ? null : $clean;
    }

    /** Two names are the same design whatever their case and whether words are joined by spaces, hyphens or underscores. */
    public static function same(string $recorded, string $named): bool
    {
        $key = fn (string $name): string => trim((string) preg_replace('/[\s_\-]+/u', ' ', mb_strtolower($name)));

        return $key($recorded) === $key($named);
    }

    /**
     * Refuses (409) a tool save into a stack whose design is recorded when the save names a different design or none.
     * The words name both designs and where the file goes instead, so the caller can act on them without a lookup.
     */
    public function check(Asset $stack, ?string $named): void
    {
        $recorded = self::clean(design: $stack->stack_design);
        if ($recorded === null) {
            return;
        }
        $named = self::clean(design: $named);
        $holds = 'The stack of asset '.(int) $stack->id.' holds the design "'.$recorded.'"';
        $elsewhere = 'A stack holds one design, with its revisions and variants: save a different part of the project as a new asset, with its own design. Nothing was saved.';
        abort_if($named === null, 409, $holds.', and this save names no design. Pass design "'.$recorded.'" when this file is a revision or variant of that design. '.$elsewhere);
        abort_unless(self::same(recorded: $recorded, named: $named), 409, $holds.', and this save names the design "'.$named.'". '.$elsewhere);
    }

    /**
     * Records the design on the stack's asset, or clears it with null. Like any other detail of the file it is
     * own-only, asked of the row as stored under a lock.
     */
    public function set(Asset $asset, ?string $design): ?string
    {
        $design = self::clean(design: $design);

        DB::transaction(function () use ($asset, $design): void {
            $stored = Asset::query()->whereKey($asset->id)->lockForUpdate()->first() ?? $asset;
            if ($stored->stack_design !== $design) {
                app(RoleBuilder::class)->abortUnlessOwn(model: $stored);
                $stored->forceFill(['stack_design' => $design])->save();
            }
            $asset->forceFill(['stack_design' => $design])->syncOriginalAttributes(['stack_design']);
        });

        return $design;
    }
}
