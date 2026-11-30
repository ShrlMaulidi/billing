<?php

namespace Tests\Feature;

use App\Models\Lokasi;
use App\Models\Paket;
use App\Models\Pelanggan;
use App\Models\Router;
use App\Models\User;
use App\Services\Mikrotik\MikrotikConnector;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;
use ZipArchive;

class ImportPelangganTest extends TestCase
{
    use RefreshDatabase;

    private const JUDUL = ['ID Pelanggan', 'Nama *', 'No HP *', 'Alamat *', 'Cabang', 'Router', 'Paket *', 'Username PPPoE/Hotspot', 'IP Address', 'Tgl Registrasi *', 'Tgl Jatuh Tempo *', 'Lunas Sampai Tagihan', 'Catatan'];

    private Lokasi $garut;

    private Lokasi $bandung;

    private Router $routerGarut;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-15 09:00:00');
        // Import tidak boleh menghubungi router: panggilan apa pun ke mock ini membuat baris gagal disimpan
        $this->mock(MikrotikConnector::class);
        $this->garut = Lokasi::create(['kode_lokasi' => 'C001', 'nama_lokasi' => 'MSS Garut']);
        $this->bandung = Lokasi::create(['kode_lokasi' => 'C002', 'nama_lokasi' => 'MSS Bandung']);
        $this->routerGarut = $this->router('CCR Garut', $this->garut);
        $this->router('CCR Bandung', $this->bandung);
        Paket::create(['nama_paket' => 'Home 20 Mbps', 'harga' => 200000, 'jenis' => 'bulanan', 'jns_koneksi' => 'pppoe', 'profile_mikrotik' => '20Mbps']);
        Paket::create(['nama_paket' => 'Static 10', 'harga' => 150000, 'jenis' => 'bulanan', 'jns_koneksi' => 'static', 'filter_lokasi' => true, 'id_lokasi' => $this->garut->id]);
        Pelanggan::create([
            'nama' => 'Pelanggan Lama', 'tlp' => '081299999999', 'alamat' => 'Jl. Lama', 'id_lokasi' => $this->garut->id, 'router_id' => $this->routerGarut->id,
            'jns_koneksi' => 'pppoe', 'username_pppoe' => 'lama', 'jns_tagihan' => 'prabayar', 'skema_tagihan' => 'full', 'tgl_registrasi' => '2026-01-01', 'status' => 'aktif',
        ]);
    }

    public function test_preview_checks_every_row_without_saving_then_saves_valid_rows_with_login_accounts(): void
    {
        $this->actingAs(User::factory()->peran('Admin')->create());
        $file = $this->xlsx([
            // No HP diketik sebagai angka (nol hilang), jenis koneksi mengikuti paket, sudah lunas sampai tagihan Oktober
            ['', 'Budi Contoh', 81200000001, 'Jl. Contoh 1', 'C001', 'CCR Garut', 'Home 20 Mbps', 'budi.contoh', '10.10.10.2', new DateTimeImmutable('2024-01-15'), 10, '10/2026', 'pindahan'],
            // Cabang lewat nama, router kosong (cabang hanya punya satu router), tanpa Lunas Sampai: ditagih sejak registrasi
            ['PLG-2', 'Siti Contoh', '081200000002', 'Jl. Contoh 2', 'mss garut', '', 'Static 10', '', '10.10.10.3', '01/03/2026', '5', '', ''],
            ['', 'Dobel Lama', '0812-9999-9999', 'Jl. Contoh 3', 'C001', '', 'Home 20 Mbps', 'dobel', '10.10.10.4', '2025-01-01', 10, '', ''],
            ['', 'Dobel File', '6281200000001', 'Jl. Contoh 4', 'C001', '', 'Home 20 Mbps', 'dobel2', '10.10.10.5', '2025-01-01', 10, '', ''],
            ['', 'Salah Isi', '081200000005', 'Jl. Contoh 5', 'C001', '', 'Paket Hilang', '', '', '31/02/2024', 40, '', ''],
        ]);

        $token = $this->post('/pelanggan/import/pratinjau', ['file' => $file], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('total', 5)->assertJsonPath('siap', 2)->assertJsonPath('diabaikan', ['Catatan'])
            ->assertJsonPath('baris.0.baris', 2)->assertJsonPath('baris.0.tlp', '081200000001')->assertJsonPath('baris.0.koneksi', 'PPPoE')
            ->assertJsonPath('baris.0.tagihan', ['jumlah' => 1, 'total' => 200000])
            ->assertJsonPath('baris.1.cabang', 'MSS Garut')->assertJsonPath('baris.1.tagihan', ['jumlah' => 9, 'total' => 9 * 150000])
            ->assertJsonPath('baris.2.galat', ['No HP sudah terdaftar di Data Pelanggan'])
            ->assertJsonPath('baris.3.galat', ['No HP sudah terdaftar di Data Pelanggan'])
            ->assertJsonPath('baris.4.galat', ['Paket "Paket Hilang" tidak tersedia untuk cabang ini', 'Tgl Registrasi tidak valid (contoh: 15/01/2024)', 'Tgl Jatuh Tempo harus angka 1–27'])
            ->json('token');
        $this->assertSame(1, Pelanggan::count());

        $this->postJson('/pelanggan/import/simpan', ['token' => $token])->assertOk()
            ->assertJsonPath('selesai', true)->assertJsonPath('berhasil', 2)->assertJsonPath('gagal', []);

        $budi = Pelanggan::with(['paket', 'pembayaran'])->firstWhere('nama', 'Budi Contoh');
        $this->assertSame(sprintf('P%05d', $budi->id), $budi->id_pelanggan);
        $this->assertSame(['081200000001', 'pppoe', $this->routerGarut->id, '2026-11-01', 'on'], [$budi->tlp, $budi->jns_koneksi, $budi->router_id, $budi->tagihan_mulai->toDateString(), $budi->status_langganan]);
        $this->assertSame('081200000001', $budi->user->username);
        $this->assertSame(['2026-11-01'], array_column($budi->tagihanBelumDibayar(), 'periode'));
        $this->assertFalse(Pelanggan::belumLunas('2026-10-01')->whereKey($budi->id)->exists());
        $this->assertTrue(Pelanggan::belumLunas('2026-11-01')->whereKey($budi->id)->exists());
        $this->assertSame(['PLG-2', 'static'], [Pelanggan::firstWhere('nama', 'Siti Contoh')->id_pelanggan, Pelanggan::firstWhere('nama', 'Siti Contoh')->jns_koneksi]);

        // Sesi import selesai: token tidak bisa dipakai lagi
        $this->postJson('/pelanggan/import/simpan', ['token' => $token])->assertStatus(422)->assertJsonValidationErrors('token');
    }

    public function test_rows_are_checked_again_when_saving(): void
    {
        $this->actingAs(User::factory()->peran('Admin')->create());
        $token = $this->post('/pelanggan/import/pratinjau', ['file' => $this->xlsx([
            ['', 'Budi Contoh', '081200000001', 'Jl. Contoh 1', 'C001', '', 'Home 20 Mbps', 'budi.contoh', '10.10.10.2', '2024-01-15', 10, '', ''],
        ])], ['Accept' => 'application/json'])->assertJsonPath('siap', 1)->json('token');

        // Sebelum disimpan, nomor yang sama keburu dipakai pelanggan yang ditambahkan manual
        Pelanggan::create(['nama' => 'Ditambah Manual', 'tlp' => '081200000001', 'alamat' => 'Jl. A', 'id_lokasi' => $this->garut->id, 'status' => 'aktif']);

        $this->postJson('/pelanggan/import/simpan', ['token' => $token])->assertOk()
            ->assertJsonPath('berhasil', 0)->assertJsonPath('gagal.0.galat', ['No HP sudah terdaftar di Data Pelanggan']);
        $this->assertFalse(Pelanggan::where('nama', 'Budi Contoh')->exists());
    }

    public function test_branch_user_imports_only_into_own_branch_and_cannot_use_another_users_import(): void
    {
        $this->actingAs(User::factory()->peran('Admin')->create(['id_lokasi' => $this->bandung->id]));
        $res = $this->post('/pelanggan/import/pratinjau', ['file' => $this->xlsx([
            ['', 'Ke Cabang Lain', '081200000001', 'Jl. Contoh 1', 'C001', 'CCR Garut', 'Home 20 Mbps', 'a.contoh', '10.10.10.2', '2024-01-15', 10, '', ''],
            ['', 'Cabang Sendiri', '081200000002', 'Jl. Contoh 2', '', '', 'Home 20 Mbps', 'b.contoh', '10.10.10.3', '2024-01-15', 10, '', ''],
        ])], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('baris.0.galat', ['Cabang "C001" tidak ditemukan'])
            ->assertJsonPath('baris.1.cabang', 'MSS Bandung')->assertJsonPath('baris.1.galat', []);

        $this->actingAs(User::factory()->peran('Admin')->create());
        $this->postJson('/pelanggan/import/simpan', ['token' => $res->json('token')])->assertStatus(422);
        $this->assertSame(1, Pelanggan::count());
    }

    public function test_import_requires_permission(): void
    {
        $this->actingAs(User::factory()->peran('Sales')->create());

        $this->get('/pelanggan/import/template')->assertForbidden();
        $this->post('/pelanggan/import/pratinjau', ['file' => $this->xlsx([])], ['Accept' => 'application/json'])->assertForbidden();
        $this->postJson('/pelanggan/import/simpan', ['token' => str_repeat('a', 40)])->assertForbidden();
    }

    public function test_template_lists_columns_and_choices_for_the_users_branch(): void
    {
        $this->actingAs(User::factory()->peran('Admin')->create(['id_lokasi' => $this->garut->id]));
        Paket::create(['nama_paket' => '=HYPERLINK("http://contoh.test")', 'harga' => 1000, 'jenis' => 'bulanan', 'jns_koneksi' => 'pppoe', 'profile_mikrotik' => 'x']);

        $res = $this->get('/pelanggan/import/template')->assertOk()->assertDownload('template-import-pelanggan.xlsx');

        $reader = new Reader;
        $reader->open($res->baseResponse->getFile()->getPathname());
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();
        // Nama yang diketik user selalu ditulis sebagai teks, bukan rumus Excel
        $zip = new ZipArchive;
        $zip->open($res->baseResponse->getFile()->getPathname());
        $this->assertStringNotContainsString('<f>', $zip->getFromName('xl/worksheets/sheet3.xml'));
        $zip->close();
        unlink($res->baseResponse->getFile()->getPathname());

        $this->assertSame(['Data Pelanggan', 'Petunjuk', 'Pilihan'], array_keys($sheets));
        $this->assertCount(1, $sheets['Data Pelanggan']);
        $this->assertSame(['ID Pelanggan', 'Nama *', 'No HP *'], array_slice($sheets['Data Pelanggan'][0], 0, 3));
        $pilihan = array_merge(...$sheets['Pilihan']);
        $this->assertContains('MSS Garut', $pilihan);
        $this->assertContains('Static 10', $pilihan);
        $this->assertNotContains('MSS Bandung', $pilihan);
        $this->assertNotContains('CCR Bandung', $pilihan);
    }

    public function test_rejects_non_xlsx_files_and_files_without_required_columns(): void
    {
        $this->actingAs(User::factory()->peran('Admin')->create());

        $this->post('/pelanggan/import/pratinjau', ['file' => UploadedFile::fake()->create('pelanggan.xls', 10, 'application/vnd.ms-excel')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('file');
        $this->post('/pelanggan/import/pratinjau', ['file' => $this->xlsx([['Budi', '081200000001']], ['Nama', 'Telepon'])], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'Kolom wajib tidak ditemukan di baris judul: Alamat, Paket, Tgl Registrasi, Tgl Jatuh Tempo. Gunakan template dari tombol Download Template.');
    }

    public function test_months_paid_in_the_old_system_are_not_billed_including_prorate(): void
    {
        $pelanggan = Pelanggan::create([
            'nama' => 'Prorate Pindahan', 'tlp' => '081200000009', 'alamat' => 'Jl. B', 'id_lokasi' => $this->garut->id, 'id_paket' => Paket::firstWhere('nama_paket', 'Home 20 Mbps')->id,
            'jns_tagihan' => 'prabayar', 'skema_tagihan' => 'prorate', 'tgl_registrasi' => '2026-10-15', 'tagihan_mulai' => '2026-11-01', 'status' => 'aktif',
        ])->load(['paket', 'pembayaran']);

        $this->assertNull($pelanggan->periodeProrate());
        $this->assertSame([['2026-11-01', 200000]], array_map(fn (array $t) => [$t['periode'], $t['nominal']], $pelanggan->tagihanBelumDibayar()));
    }

    private function router(string $nama, Lokasi $lokasi): Router
    {
        return Router::create([
            'nama_router' => $nama, 'id_lokasi' => $lokasi->id, 'mode_koneksi' => 'langsung', 'host' => '203.0.113.10', 'port_api' => 8728,
            'username' => 'billing', 'password' => 'rahasia', 'profile_isolir' => 'ISOLIR',
        ]);
    }

    /**
     * @param  list<list<mixed>>  $baris
     * @param  list<string>  $judul
     */
    private function xlsx(array $baris, array $judul = self::JUDUL): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'import').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues($judul));
        foreach ($baris as $b) {
            $writer->addRow(Row::fromValues($b));
        }
        $writer->close();

        return new UploadedFile($path, 'pelanggan.xlsx', null, null, true);
    }
}
