<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use Masbug\Flysystem\GoogleDriveAdapter;
use App\Models\AppSetting;
use App\Models\Asset;
use App\Models\AssetPenyusutan;
use App\Models\CashLedger;
use App\Models\ConsignmentPayment;
use App\Models\Expense;
use App\Models\MemberPayment;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\StockReceiving;
use App\Models\StoreRemittance;
use App\Models\SupplierPayment;
use App\Observers\ConsignmentPaymentObserver;
use App\Observers\GeneralLedgerObserver;
use App\Observers\MemberPaymentObserver;
use App\Observers\SupplierPaymentObserver;
use App\Services\LedgerPostingService;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // ponytail: singleton so the observer's instance is shared with app(LedgerPostingService::class),
        // letting clearCaches() (after a CoA-mapping change) actually flush the cached mappings.
        $this->app->singleton(LedgerPostingService::class);

        // Multi-preset domain bindings
        $this->app->bind(\App\Domain\Sales\Contracts\SaleExtension::class, function () {
            return match (\App\Support\AppProfile::type()) {
                \App\Support\AppProfile::TYPE_CONFECTIONERY => new \App\Domain\Sales\Extensions\ConfectionerySaleExtension(),
                \App\Support\AppProfile::TYPE_PHARMACY => new \App\Domain\Sales\Extensions\PharmacySaleExtension(),
                default => new \App\Domain\Sales\Extensions\RetailSaleExtension(),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        SupplierPayment::observe(SupplierPaymentObserver::class);
        ConsignmentPayment::observe(ConsignmentPaymentObserver::class);

        Sale::observe(GeneralLedgerObserver::class);
        Expense::observe(GeneralLedgerObserver::class);
        StockReceiving::observe(GeneralLedgerObserver::class);
        SupplierPayment::observe(GeneralLedgerObserver::class);
        ConsignmentPayment::observe(GeneralLedgerObserver::class);
        MemberPayment::observe(GeneralLedgerObserver::class);
        MemberPayment::observe(MemberPaymentObserver::class);
        PurchaseReturn::observe(GeneralLedgerObserver::class);
        CashLedger::observe(GeneralLedgerObserver::class);
        StockMovement::observe(GeneralLedgerObserver::class);
        Asset::observe(GeneralLedgerObserver::class);
        AssetPenyusutan::observe(GeneralLedgerObserver::class);
        StoreRemittance::observe(GeneralLedgerObserver::class);

        // Throttle login attempts per username + IP to mitigate brute force
        // and credential-stuffing attacks.
        RateLimiter::for('login', function (Request $request) {
            $key = strtolower((string) $request->input('username')) . '|' . $request->ip();

            return Limit::perMinute(10)->by($key)->response(function () {
                return response()->json([
                    'message' => 'Terlalu banyak percobaan login. Coba lagi dalam beberapa saat.',
                ], 429);
            });
        });

        if ($this->app->runningInConsole() && isset($_SERVER['argv']) && in_array('backup:run', $_SERVER['argv'])) {
            ini_set('memory_limit', '512M');
            try {
                $appName = AppSetting::getValue(AppSetting::APP_NAME, 'Laravel');
            } catch (\Exception $e) {
                $appName = 'Laravel';
            }
            
            // Ensure the folder name is safe for filesystems
            $safeAppName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $appName);
            config(['backup.backup.name' => $safeAppName]);

            // Pre-emptively create the directory on Google Drive to prevent the 
            // Flysystem V3 adapter from crashing when it tries to list a non-existent folder
            try {
                \Illuminate\Support\Facades\Storage::disk('google')->makeDirectory($safeAppName);
            } catch (\Exception $e) {
                // Ignore exceptions here, the backup command will handle failures if it really can't reach the disk
            }
        }

        Storage::extend('google', function($app, $config) {
            $client = new \Google_Client();
            $client->setClientId($config['clientId']);
            $client->setClientSecret($config['clientSecret']);
            $client->refreshToken($config['refreshToken']);
            
            $service = new \Google_Service_Drive($client);
            $options = [];
            if(isset($config['teamDriveId'])) {
                $options['teamDriveId'] = $config['teamDriveId'];
            }
            
            $adapter = new GoogleDriveAdapter($service, $config['folderId'] ?? '/', $options);
            return new \Illuminate\Filesystem\FilesystemAdapter(
                new Filesystem($adapter, $config),
                $adapter,
                $config
            );
        });
    }
}
