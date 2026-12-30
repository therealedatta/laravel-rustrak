<?php

use Illuminate\Support\Facades\Route;
use TheRealEdatta\Rustrak\Http\Controllers\EnvelopeController;

Route::post('monitoring', EnvelopeController::class)
    ->middleware('throttle:rustrak')
    ->name('rustrak.tunnel');
