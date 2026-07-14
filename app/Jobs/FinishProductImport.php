<?php

namespace App\Jobs;

use App\Models\ProductImportJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

class FinishProductImport implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $importJobId
    ) {}

    public function handle(): void
    {
        $importJob = ProductImportJob::find($this->importJobId);

        if (! $importJob) {
            return;
        }

        // Jangan ubah status jika sudah failed dari chunk sebelumnya
        if ($importJob->status === 'failed') {
            return;
        }

        // Jika selama import ada error row, status akhir dibuat failed
        if (! empty($importJob->error_message)) {
            $importJob->update([
                'status'     => 'failed',
                'updated_at' => now(),
            ]);

            return;
        }

        $importJob->update([
            'status'     => 'completed',
            'updated_at' => now(),
        ]);
    }

    public function failed(Throwable $e): void
    {
        ProductImportJob::where('uid', $this->importJobId)->update([
            'status'        => 'failed',
            'error_message' => Str::limit($e->getMessage(), 1000),
            'updated_at'    => now(),
        ]);
    }
}