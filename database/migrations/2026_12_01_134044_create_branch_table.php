<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Branch marketing: kantor / tim sales internal perusahaan (berbeda dengan cabang = lokasi klien). */
    public function up(): void
    {
        Schema::create('branch', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 20)->unique();
            $table->string('nama', 100);
            $table->string('kepala', 100)->nullable()->comment('Nama kepala branch');
            $table->string('tlp', 30)->nullable();
            $table->string('alamat', 500)->nullable();
            $table->string('status', 20)->default('aktif')->comment('aktif | tidak_aktif');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch');
    }
};
