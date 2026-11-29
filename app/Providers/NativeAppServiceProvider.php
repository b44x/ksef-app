<?php

namespace App\Providers;

use Native\Desktop\Contracts\ProvidesPhpIni;
use Native\Desktop\Facades\ChildProcess;
use Native\Desktop\Facades\Window;

/** Runs only in the desktop app: opens the window that shows the same application a browser would. */
class NativeAppServiceProvider implements ProvidesPhpIni
{
    public function boot(): void
    {
        Window::open()->title(config('app.name'))->width(1100)->height(800);

        // A desktop install has no queue worker or cron: the app starts them with itself and stops them when it closes.
        // Sending to KSeF, polling its verdict, synchronising purchase invoices, recurring invoices and the daily e-mail
        // all depend on them. "queue:work" ends when the worker has been idle for an hour and restarts with the app.
        ChildProcess::artisan(['queue:work', '--sleep=3', '--tries=3', '--max-time=3600'], 'queue-worker', persistent: true);
        ChildProcess::artisan('schedule:work', 'scheduler', persistent: true);
    }

    /**
     * @return array<string, string>
     */
    public function phpIni(): array
    {
        return [];
    }
}
