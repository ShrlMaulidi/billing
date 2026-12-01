<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Lokasi;
use App\Models\PelangganInstansi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_manages_branches_and_sees_each_sales_team(): void
    {
        $this->actingAs(User::factory()->peran('Admin')->create());

        $this->postJson('/kelola-data/branch', ['kode' => 'BR-GRT', 'nama' => 'Branch Garut', 'kepala' => 'Budi Kepala', 'status' => 'aktif'])
            ->assertOk()->assertJsonPath('message', 'Branch Branch Garut ditambahkan');
        $this->postJson('/kelola-data/branch', ['kode' => 'BR-GRT', 'nama' => '', 'status' => 'buka'])->assertStatus(422)
            ->assertJsonValidationErrors(['kode' => 'Kode branch sudah dipakai', 'nama' => 'Nama branch wajib diisi', 'status' => 'Status tidak valid']);

        $branch = Branch::sole();
        $rina = User::factory()->peran('Sales Branch')->create(['name' => 'Rina Sales', 'branch_id' => $branch->id]);
        $dodi = User::factory()->peran('Sales Branch')->create(['name' => 'Dodi Lama', 'branch_id' => $branch->id, 'status' => 'nonaktif']);
        Lokasi::create(['tipe' => 'reseller', 'kode_lokasi' => 'C001', 'nama_lokasi' => 'MSS Garut', 'branch_id' => $branch->id, 'sales_id' => $rina->id]);
        PelangganInstansi::create(['tipe' => 'korporat', 'nama' => 'PT Contoh', 'alamat' => 'Jl. A', 'kapasitas' => '10 Mbps', 'harga' => 1000000,
            'tanggal_aktif' => '2026-11-01', 'jns_tagihan' => 'prabayar', 'status' => 'berlangganan', 'branch_id' => $branch->id, 'sales_id' => $rina->id]);

        $this->get('/kelola-data/branch')->assertOk()->assertInertia(fn ($page) => $page->component('KelolaData/Branch')
            ->where('rows.0.jumlah_sales', 1)->where('rows.0.jumlah_klien', 2)
            ->where('rows.0.tim', [
                ['id' => $dodi->id, 'nama' => 'Dodi Lama', 'status' => 'nonaktif', 'jumlah_klien' => 0],
                ['id' => $rina->id, 'nama' => 'Rina Sales', 'status' => 'aktif', 'jumlah_klien' => 2],
            ]));

        $this->putJson("/kelola-data/branch/{$branch->id}", ['kode' => 'BR-GRT', 'nama' => 'Branch Garut Kota', 'status' => 'tidak_aktif'])->assertOk();
        $this->assertSame(['Branch Garut Kota', 'tidak_aktif'], [$branch->fresh()->nama, $branch->fresh()->status]);
    }

    public function test_branch_with_sales_or_clients_cannot_be_deleted(): void
    {
        $this->actingAs(User::factory()->peran('Admin')->create());
        $dipakai = Branch::factory()->create(['nama' => 'Branch Garut']);
        User::factory()->peran('Sales Branch')->create(['branch_id' => $dipakai->id]);
        Lokasi::create(['tipe' => 'reseller', 'kode_lokasi' => 'C001', 'nama_lokasi' => 'MSS Garut', 'branch_id' => $dipakai->id]);
        $kosong = Branch::factory()->create();

        $this->deleteJson("/kelola-data/branch/{$dipakai->id}")->assertStatus(422)
            ->assertJsonPath('message', 'Branch Branch Garut masih dipakai 1 sales dan 1 klien. Ubah statusnya menjadi Tidak Aktif.');
        $this->deleteJson("/kelola-data/branch/{$kosong->id}")->assertOk();
        $this->assertSame([$dipakai->id], Branch::pluck('id')->all());
    }

    public function test_branch_menu_requires_permission_and_a_head_office_user(): void
    {
        $branch = Branch::factory()->create();
        $lokasi = Lokasi::create(['tipe' => 'reseller', 'kode_lokasi' => 'C001', 'nama_lokasi' => 'MSS Garut']);

        $this->actingAs(User::factory()->peran('Sales')->create());
        $this->get('/kelola-data/branch')->assertForbidden();
        $this->postJson('/kelola-data/branch', ['kode' => 'X', 'nama' => 'X', 'status' => 'aktif'])->assertForbidden();

        // User cabang tidak membuka menu pusat walau role-nya punya izin
        $this->actingAs(User::factory()->peran('Admin')->create(['id_lokasi' => $lokasi->id]));
        $this->get('/kelola-data/branch')->assertForbidden();
        $this->deleteJson("/kelola-data/branch/{$branch->id}")->assertForbidden();
        $this->assertTrue($branch->exists());
    }

    public function test_branch_user_editing_own_branch_cannot_change_its_marketing_branch_or_sales(): void
    {
        $garut = Branch::factory()->create();
        $bandung = Branch::factory()->create();
        $lokasi = Lokasi::create(['tipe' => 'reseller', 'kode_lokasi' => 'C001', 'nama_lokasi' => 'MSS Garut', 'alamat_lokasi' => 'Jl. A', 'branch_id' => $garut->id]);
        User::factory()->peran('Sales Branch')->create(['branch_id' => $bandung->id]);

        $mitra = User::factory()->peran('Mitra')->create(['id_lokasi' => $lokasi->id]);
        $mitra->givePermissionTo('kelola_data.cabang.update');
        $this->actingAs($mitra);
        $this->putJson("/cabang/{$lokasi->id}", ['kode_lokasi' => 'C001', 'nama_lokasi' => 'MSS Garut Baru', 'alamat_lokasi' => 'Jl. A', 'status' => 'aktif', 'branch_id' => $bandung->id])->assertOk();

        $this->assertSame(['MSS Garut Baru', $garut->id], [$lokasi->fresh()->nama_lokasi, $lokasi->fresh()->branch_id]);
    }

    public function test_only_sales_branch_users_join_an_active_branch_team(): void
    {
        $this->actingAs(User::factory()->create());
        $branch = Branch::factory()->create(['nama' => 'Branch Garut']);
        $tutup = Branch::factory()->create(['status' => 'tidak_aktif']);
        $user = ['nama' => 'Rina', 'username' => 'rina', 'email' => null, 'id_lokasi' => null, 'password' => 'rahasia123', 'status' => 'aktif'];

        $this->postJson('/user', [...$user, 'role' => 'Sales Branch', 'branch_id' => null])->assertStatus(422)->assertJsonValidationErrors(['branch_id' => 'Branch wajib diisi']);
        $this->postJson('/user', [...$user, 'role' => 'Sales Branch', 'branch_id' => (string) $branch->id])->assertOk();
        $this->assertSame($branch->id, User::firstWhere('username', 'rina')->branch_id);
        $this->get('/user/manajemen')->assertInertia(fn ($page) => $page->where('rows', fn ($rows) => collect($rows)->firstWhere('username', 'rina')['branch'] === 'Branch Garut'));

        // Sales pelanggan rumahan bukan tim branch
        $this->postJson('/user', [...$user, 'username' => 'sales.rumahan', 'role' => 'Sales', 'branch_id' => $branch->id])->assertOk();
        $this->assertNull(User::firstWhere('username', 'sales.rumahan')->branch_id);

        $this->postJson('/user', [...$user, 'username' => 'baru', 'role' => 'Sales Branch', 'branch_id' => $tutup->id])->assertStatus(422)
            ->assertJsonValidationErrors(['branch_id' => 'Branch ini sudah tidak aktif']);
    }
}
