<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kredensial kiosk per-perangkat. Token asli hanya ditampilkan sekali
 * saat dibuat admin; yang tersimpan adalah SHA-256 hash-nya, jadi
 * kebocoran tabel ini tidak memberi token yang bisa dipakai, dan satu
 * perangkat yang hilang dapat dicabut tanpa mematikan semua kiosk
 * (token bersama lama di absensi_setting tetap didukung sebagai
 * kredensial warisan sampai semua perangkat bermigrasi).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('kiosk_devices')) {
            Schema::create('kiosk_devices', function (Blueprint $table): void {
                $table->id();
                $table->string('nama', 100);
                $table->string('token_hash', 64)->unique();
                $table->boolean('aktif')->default(true);
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('kiosk_devices');
    }
};
