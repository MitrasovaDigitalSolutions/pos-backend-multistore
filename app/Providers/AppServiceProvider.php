<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use Masbug\Flysystem\GoogleDriveAdapter;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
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

        if ($this->app->runningInConsole()) {
            \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\CommandStarting::class, function ($event) {
                if ($event->command === 'backup:run') {
                    try {
                        $appName = \App\Models\AppSetting::getValue(\App\Models\AppSetting::APP_NAME, 'Laravel');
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
            });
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
