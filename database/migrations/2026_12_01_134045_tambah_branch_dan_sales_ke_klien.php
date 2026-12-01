<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tim sales tiap branch (users.branch_id) dan klien yang dibawa branch & sales mana: cabang (lokasi) dan
     * korporat / instansi (pelanggan_instansi, sales_id sudah ada). Klien lama boleh kosong, diisi lewat Edit.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('id_lokasi')->constrained('branch')->nullOnDelete();
        });
        Schema::table('lokasi', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('tipe')->constrained('branch')->nullOnDelete();
            $table->foreignId('sales_id')->nullable()->after('branch_id')->constrained('users')->nullOnDelete();
        });
        Schema::table('pelanggan_instansi', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('status')->constrained('branch')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pelanggan_instansi', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
        });
        Schema::table('lokasi', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_id');
            $table->dropConstrainedForeignId('branch_id');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
        });
    }
};
