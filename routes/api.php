<?php

use App\Http\Controllers\SmsController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.sms-client')->prefix('v1')->group(function () {
    Route::post('/sms/send', [SmsController::class, 'send']);
});
