<?php

use Illuminate\Support\Facades\Route;
use Koramit\LaravelLINEBot\Http\Controllers\LINEWebhookController;
use Koramit\LaravelLINEBot\Http\Middleware\VerifyLINEWebhook;

Route::middlewareGroup('line-webhook', [VerifyLINEWebhook::class]);

Route::post('/line-webhook', LINEWebhookController::class)->middleware('line-webhook');
