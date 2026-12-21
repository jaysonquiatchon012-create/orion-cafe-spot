<?php

namespace App\Providers;

use App\Mail\Transport\MailjetApiTransport;
use Illuminate\Mail\MailManager;
use Illuminate\Support\ServiceProvider;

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
        $this->app->make(MailManager::class)->extend('mailjet-api', function (array $config): MailjetApiTransport {
            return new MailjetApiTransport(
                (string) ($config['api_key'] ?? ''),
                (string) ($config['secret_key'] ?? ''),
                (int) ($config['timeout'] ?? 10),
            );
        });
    }
}
