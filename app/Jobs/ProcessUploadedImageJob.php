<?php

namespace App\Jobs;

use App\Services\ImageOptimizationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class ProcessUploadedImageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public readonly string $disk,
        public readonly string $relativePath,
        public readonly ?string $table = null,
        public readonly ?string $column = null,
        public readonly ?int $recordId = null,
    ) {}

    public function handle(ImageOptimizationService $optimizer): void
    {
        $result = $optimizer->optimizeDiskImage($this->disk, $this->relativePath);
        if ($result === null) {
            return;
        }

        if (
            $this->table !== null
            && $this->column !== null
            && $this->recordId !== null
            && $result['path'] !== $this->relativePath
        ) {
            DB::table($this->table)
                ->where('id', $this->recordId)
                ->update([$this->column => $result['path']]);
        }
    }
}
