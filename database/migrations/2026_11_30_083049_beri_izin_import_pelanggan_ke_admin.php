<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Import Excel Data Pelanggan (pelanggan.data.import) diberikan ke role Admin yang sudah ada, sama dengan bawaan role Admin
     * baru di HakAkses. Role lain diberi lewat menu Hak Akses bila perlu.
     */
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $izin = Permission::findOrCreate('pelanggan.data.import', 'web');
        Role::where(['name' => 'Admin', 'guard_name' => 'web'])->first()?->givePermissionTo($izin);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Izin yang sudah diberikan dibiarkan; dicabut lewat menu Hak Akses bila perlu
    }
};
