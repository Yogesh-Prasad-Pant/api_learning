<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\CheckoutReservationService;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
Schedule::call(function () {
    app(CheckoutReservationService::class)->expireDue();
    })->name('expire-checkout-reservations')
      ->everyMinute()
      ->withoutOverlapping();