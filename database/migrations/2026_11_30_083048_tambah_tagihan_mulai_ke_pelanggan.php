<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pelanggan pindahan dari sistem lama (Import Excel): pemakaian sebelum bulan ini sudah dibayar di sistem lama, jadi
     * tidak ditagih lagi di sini. Kosong = ditagih sejak bulan registrasi seperti biasa.
     */
    public function up(): void
    {
        Schema::table('pelanggan', function (Blueprint $table) {
            $table->date('tagihan_mulai')->nullable()->after('tgl_jatuh_tempo')->comment('Y-m-01 periode pemakaian pertama yang ditagih (pelanggan pindahan)');
        });
    }

    public function down(): void
    {
        Schema::table('pelanggan', function (Blueprint $table) {
            $table->dropColumn('tagihan_mulai');
        });
    }
};
