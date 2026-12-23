<?php

use App\Support\Ops\ScheduledJobs;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Daftar dan jadwalnya ada di satu tempat, lihat App\Support\Ops\ScheduledJobs.
ScheduledJobs::register();
