<?php

namespace App\Providers;

use App\Mail\GmailScriptTransport;
use App\Models\Message;
use App\Models\Transaction;
use App\Models\VipRequest;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;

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
        Paginator::useBootstrapFive();

        Mail::extend('brevo', function () {
            return (new BrevoTransportFactory)->create(
                new Dsn('brevo+api', 'default', (string) config('services.brevo.key'))
            );
        });

        Mail::extend('gmail_script', function (array $config = []) {
            return new GmailScriptTransport(
                (string) ($config['url'] ?? env('GMAIL_SCRIPT_URL', '')),
                (string) ($config['secret'] ?? env('GMAIL_SCRIPT_SECRET', '')),
                (string) config('mail.from.name', 'BIG BOSS'),
            );
        });

        // Badges du menu admin : demandes à traiter et messages non lus.
        View::composer('admin.layout', function ($view) {
            $view->with('navCounts', [
                'transactions' => Transaction::query()->whereIn('status', ['pending', 'processing'])->count(),
                'messages' => Message::query()->where('sender', 'user')->where('is_read', false)->count(),
                'vip' => VipRequest::query()->usable()->count(),
            ]);
        });
    }
}
