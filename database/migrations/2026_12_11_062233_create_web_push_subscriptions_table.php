<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Langganan Web Push per browser/perangkat guru. Endpoint disimpan apa
 * adanya untuk pengiriman; pencarian memakai endpoint_hash (SHA-256)
 * karena endpoint URL bisa lebih panjang dari batas indeks MySQL.
 * Kunci p256dh/auth adalah kredensial langganan — tidak pernah
 * ditampilkan kembali ke klien mana pun.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('web_push_subscriptions')) {
            Schema::create('web_push_subscriptions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('user_id')->index();
                $table->text('endpoint');
                $table->char('endpoint_hash', 64)->unique();
                $table->text('p256dh');
                $table->string('auth', 100);
                $table->string('user_agent', 500)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('web_push_subscriptions');
    }
};
