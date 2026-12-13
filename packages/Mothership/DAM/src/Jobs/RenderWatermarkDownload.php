<?php

declare(strict_types=1);

namespace Mothership\DAM\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\File;
use Mothership\DAM\Processing\WatermarkDownloads;
use Throwable;

final class RenderWatermarkDownload implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $timeout = ProcessBatchItem::TIMEOUT;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public string $id, public array $params)
    {
        $this->onConnection(ProcessBatchItem::connectionName())->onQueue((string) config('dam.batch.queue', 'video-preview'));
    }

    public function handle(WatermarkDownloads $downloads): void
    {
        $downloads->render(id: $this->id, params: $this->params);
    }

    public function failed(?Throwable $exception = null): void
    {
        WatermarkDownloads::record(id: $this->id, params: $this->params, state: 'failed');
        File::deleteDirectory(WatermarkDownloads::directory($this->id));
    }
}
