<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('orders:release-expired')->everyMinute()->withoutOverlapping();
Schedule::command('tickets:release-expired')->everyMinute()->withoutOverlapping();
Schedule::command('accounts:prune-codes')->dailyAt('01:30')->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command('invoices:expire')->dailyAt('00:15')->timezone('Asia/Jakarta');
Schedule::command('finance:resolve-voting')->everyMinute()->withoutOverlapping();
Schedule::command('dues:generate')->dailyAt('00:20')->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command('dues:evaluate')->dailyAt('00:30')->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command('listings:expire')->dailyAt('00:10')->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command('partners:evaluate')->hourly()->withoutOverlapping();
Schedule::command('partners:response-metrics')->dailyAt('00:40')->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command('partners:evaluate-ratings')->dailyAt('01:40')->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command('media:prune')->dailyAt('01:00')->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command('events:purge-guest-data')->dailyAt('01:20')->timezone('Asia/Jakarta')->withoutOverlapping();
