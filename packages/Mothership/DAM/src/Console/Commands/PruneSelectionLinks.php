<?php

namespace Mothership\DAM\Console\Commands;

use Illuminate\Console\Command;
use Mothership\DAM\Services\Collections\CollectionService;

class PruneSelectionLinks extends Command
{
    protected $signature = 'dam:selection-links:prune';

    protected $description = 'Remove expired temporary selection links and their unedited collections';

    public function handle(CollectionService $collections): int
    {
        $this->info('Expired selections removed: '.$collections->pruneSelections());

        return self::SUCCESS;
    }
}
