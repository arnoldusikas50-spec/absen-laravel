<?php

use App\Http\Controllers\Api\NfcController;
use App\Http\Controllers\Api\RekapHarianController;
use App\Http\Controllers\Api\TelegramBotController;
use App\Http\Controllers\Api\WhatsappWebhookController;
use Illuminate\Support\Facades\Route;

// Auth via API key di controller (tanpa CSRF / tanpa session).
// throttle:api-key wajib: grup 'api' tidak memasang throttle bawaan, dan
// tanpa batas ini api_key dapat ditebak secara online tanpa hambatan.

Route::get('rekap-harian', [RekapHarianController::class, 'harian'])->middleware('throttle:api-key')->name('api.rekap-harian.harian');
Route::get('telegram/setup', [TelegramBotController::class, 'setup'])->middleware('throttle:api-key')->name('api.telegram.setup');
Route::post('telegram/webhook', [TelegramBotController::class, 'webhook'])->middleware('throttle:api-key')->name('api.telegram.webhook');
Route::get('whatsapp/setup', [WhatsappWebhookController::class, 'setup'])->middleware('throttle:api-key')->name('api.whatsapp.setup');
Route::post('whatsapp/webhook', [WhatsappWebhookController::class, 'webhook'])->middleware('throttle:api-key')->name('api.whatsapp.webhook');

// NFC API Routes (untuk aplikasi Android). Autentikasi via API key, bukan
// session login. Berada di grup 'api' agar POST dari perangkat tidak terkena
// CSRF 419 seperti ketika masih terdaftar di routes/web.php.
// nfc/scan tidak diberi throttle rute: limiter per-IP + per-device di
// controller sudah membatasi volume scan pagi hari yang sah.
Route::post('nfc/scan', [NfcController::class, 'scan'])->name('api.nfc.scan');
Route::post('nfc/check', [NfcController::class, 'checkCard'])->middleware('throttle:api-key')->name('api.nfc.check');
Route::post('nfc/cards', [NfcController::class, 'listCards'])->middleware('throttle:api-cards')->name('api.nfc.cards');
