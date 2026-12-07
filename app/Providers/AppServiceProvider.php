<?php

namespace App\Providers;

use Filament\Support\Facades\FilamentAsset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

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
        // Public open/click tracking endpoints: limit how many events one client can record.
        RateLimiter::for('tracking', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));

        $this->serveTinyMceFromCurrentHost();

        // Password rules used wherever users set passwords.
        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(12)->mixedCase()->numbers()
            : Password::min(8));
    }

    /**
     * The TinyEditor plugin (provider "vendor") registers TinyMCE with secure_asset(),
     * which always gives an https:// URL. On a site served over http that script fails
     * to load and every rich-text field stays hidden. Point it at asset() instead, so it
     * follows the scheme, host and folder of the current request.
     */
    private function serveTinyMceFromCurrentHost(): void
    {
        if (config('filament-tinyeditor.provider') !== 'vendor') {
            return;
        }

        foreach (FilamentAsset::getScripts(['amidesfahani/filament-tinyeditor']) as $script) {
            if ($script->getId() === 'tinymce') {
                (fn () => $this->path = asset('vendor/tinymce/tinymce.min.js'))->call($script);
            }
        }
    }
}
