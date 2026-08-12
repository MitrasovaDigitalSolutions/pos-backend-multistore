<?php

namespace App\Imports;

use App\Models\Product;
use App\Models\ProductImportJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\Importable;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Throwable;

class ProductImport implements ToModel, WithHeadingRow, WithChunkReading, ShouldQueue
{
    use Importable;

    /**
     * Jumlah percobaan ulang jika job gagal
     */
    public $tries = 1;

    /**
     * Jika chunk gagal, jangan lanjutkan chain
     */
    public $stopOnFailure = true;

    /**
     * Cache status untuk menghindari query berulang
     */
    private ?string $cachedStatus = null;
    private int $statusCheckCounter = 0;

    public function __construct(
        protected string $importJobId
    ) {}

    public function model(array $row)
    {
        // Cek status setiap 50 row untuk performa
        $this->statusCheckCounter++;
        if ($this->statusCheckCounter % 50 === 0 || $this->cachedStatus === null) {
            $importJob = ProductImportJob::find($this->importJobId);
            $this->cachedStatus = $importJob?->status;
            
            Log::info('ProductImport: Status check', [
                'import_job_id' => $this->importJobId,
                'status' => $this->cachedStatus,
                'counter' => $this->statusCheckCounter,
            ]);
        }

        // Jika status sudah failed, skip processing
        if ($this->cachedStatus === 'failed') {
            Log::info('ProductImport: Skipping row due to failed status', [
                'import_job_id' => $this->importJobId,
            ]);
            return null;
        }

        $barcode = isset($row['barcode']) ? trim((string) $row['barcode']) : null;
        $namaExcel = isset($row['nama_produk']) ? trim((string) $row['nama_produk']) : (isset($row['nama']) ? trim((string) $row['nama']) : null);

        // Skip row jika nama kosong
        if (empty($namaExcel)) {
            if ($this->cachedStatus !== 'failed') {
                $this->incrementProgress(imported: 0, skipped: 1);
            }
            return null;
        }

        $namaExcelNormalized = strtolower($namaExcel);

        try {
            // 1. Cari produk berdasarkan barcode
            $existingProduct = null;

            if (! empty($barcode)) {
                $existingProduct = Product::where('barcode', $barcode)->first();
            }

            // 2. Jika tidak ditemukan dengan barcode, cari berdasarkan nama case-insensitive
            if (! $existingProduct) {
                $existingProduct = Product::whereRaw('LOWER(nama) = ?', [$namaExcelNormalized])->first();
            }

            // 3. Jika ditemukan, update produk
            if ($existingProduct) {
                $existingProduct->update([
                    'category_uid' => $row['category_uid'] ?? $existingProduct->category_uid,
                    'brand_uid'    => $row['brand_uid'] ?? $existingProduct->brand_uid,
                    'nama'         => $namaExcel,
                    'merek'        => $row['merek'] ?? $existingProduct->merek,
                    'stok'         => (int) ($row['stok'] ?? 0),
                    'harga_jual'   => (float) ($row['harga_jual'] ?? 0),
                    'harga_beli'   => (float) ($row['harga_beli'] ?? 0),
                    'harga_grosir' => !empty($row['harga_grosir']) ? (int) $row['harga_grosir'] : $existingProduct->harga_grosir,
                    'min_qty_grosir' => !empty($row['min_qty_grosir']) ? (int) $row['min_qty_grosir'] : $existingProduct->min_qty_grosir,
                    'margin'       => (float) ($row['margin'] ?? 0),
                    'status'       => (string) ($row['status'] ?? 'active'),
                    'image_path'   => $row['image_url'] ?? $existingProduct->image_path,
                    'is_jasa'      => isset($row['jenis']) ? ($row['jenis'] === 'Jasa' ? true : ($row['jenis'] === 'Produk' ? false : $existingProduct->is_jasa)) : $existingProduct->is_jasa,
                    'barcode'      => $existingProduct->barcode,
                ]);

                if ($this->cachedStatus !== 'failed') {
                    $this->incrementProgress(imported: 1, skipped: 0);
                }
                return null;
            }

            // 4. Jika tidak ditemukan, buat produk baru
            if (empty($barcode)) {
                $barcode = Product::generateUniqueBarcode();
            }

            Product::create([
                'category_uid' => $row['category_uid'] ?? null,
                'brand_uid'    => $row['brand_uid'] ?? null,
                'nama'         => $namaExcel,
                'merek'        => $row['merek'] ?? null,
                'stok'         => (int) ($row['stok'] ?? 0),
                'harga_jual'   => (float) ($row['harga_jual'] ?? 0),
                'harga_beli'   => (float) ($row['harga_beli'] ?? 0),
                'harga_grosir' => !empty($row['harga_grosir']) ? (int) $row['harga_grosir'] : null,
                'min_qty_grosir' => !empty($row['min_qty_grosir']) ? (int) $row['min_qty_grosir'] : null,
                'margin'       => (float) ($row['margin'] ?? 0),
                'status'       => (string) ($row['status'] ?? 'active'),
                'image_path'   => $row['image_url'] ?? null,
                'is_jasa'      => ($row['jenis'] ?? '') === 'Jasa' ? true : false,
                'barcode'      => $barcode,
            ]);

            if ($this->cachedStatus !== 'failed') {
                $this->incrementProgress(imported: 1, skipped: 0);
            }
            return null;
        } catch (Throwable $e) {
            Log::error('Import Product row failed', [
                'import_job_id' => $this->importJobId,
                'row'           => $row,
                'error'         => $e->getMessage(),
                'trace'         => $e->getTraceAsString(),
            ]);

            // Mark import sebagai failed agar chunk lain berhenti
            $this->markAsFailed($e);

            // JANGAN throw exception karena tidak akan trigger failed() method
            // Biarkan chunk selesai, tapi row berikutnya akan di-skip karena status failed
            return null;
        }
    }

    private function incrementProgress(int $imported, int $skipped): void
    {
        // Jangan update status jika sudah failed
        DB::table('product_import_jobs')
            ->where('uid', $this->importJobId)
            ->whereNotIn('status', ['failed'])
            ->update([
                'processed_rows' => DB::raw('processed_rows + 1'),
                'imported_rows'  => DB::raw('imported_rows + ' . $imported),
                'skipped_rows'   => DB::raw('skipped_rows + ' . $skipped),
                'status'         => 'processing',
                'updated_at'     => now(),
            ]);
    }

    private function markAsFailed(Throwable $e): void
    {
        Log::error('ProductImport: Marking import as failed', [
            'import_job_id' => $this->importJobId,
            'error' => $e->getMessage(),
        ]);

        // Gunakan DB::unprepared untuk bypass transaction
        // Laravel Excel membungkus chunk dalam transaction yang bisa rollback
        try {
            // Commit current transaction first
            DB::commit();
            
            // Update dengan connection baru
            DB::table('product_import_jobs')
                ->where('uid', $this->importJobId)
                ->update([
                    'status'        => 'failed',
                    'error_message' => Str::limit(
                        'Import gagal pada salah satu baris. Error: ' . $e->getMessage(),
                        1000
                    ),
                    'updated_at' => now(),
                ]);
            
            // Start new transaction untuk sisa processing
            DB::beginTransaction();

            Log::error('ProductImport: Successfully marked as failed', [
                'import_job_id' => $this->importJobId,
            ]);
        } catch (Throwable $ex) {
            Log::error('ProductImport: Failed to mark as failed', [
                'import_job_id' => $this->importJobId,
                'error' => $ex->getMessage(),
            ]);
        }

        // Update cache agar row berikutnya langsung skip
        $this->cachedStatus = 'failed';
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function failed(Throwable $e): void
    {
        Log::error('ProductImport: failed() method called', [
            'import_job_id' => $this->importJobId,
            'error'         => $e->getMessage(),
            'trace'         => $e->getTraceAsString(),
        ]);

        // Update status ke failed dan simpan error message
        $updated = ProductImportJob::where('uid', $this->importJobId)
            ->whereNotIn('status', ['failed']) // Jangan overwrite jika sudah failed
            ->update([
                'status'        => 'failed',
                'error_message' => Str::limit('Import gagal: ' . $e->getMessage(), 1000),
                'updated_at'    => now(),
            ]);

        Log::error('ProductImport: failed() update result', [
            'import_job_id' => $this->importJobId,
            'rows_updated' => $updated,
        ]);
    }
}