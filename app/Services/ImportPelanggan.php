<?php

namespace App\Services;

use App\Models\Area;
use App\Models\Lokasi;
use App\Models\Paket;
use App\Models\Pelanggan;
use App\Models\Router;
use App\Models\User;
use App\Support\NomorHp;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Comment\TextRun;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Throwable;

/**
 * Import Excel (.xlsx) Data Pelanggan, untuk memindahkan pelanggan dari sistem lama. Tiga tahap: baca() file, periksa()
 * setiap baris (tanpa menyimpan, untuk pratinjau), lalu simpan() baris yang lolos. Router MikroTik tidak disentuh sama
 * sekali: pelanggan pindahan biasanya sudah punya akun di router. Kolom "Lunas Sampai Tagihan" mengisi tagihan_mulai agar
 * bulan yang sudah dibayar di sistem lama tidak muncul sebagai tunggakan.
 */
class ImportPelanggan
{
    /** Batas baris per file agar pratinjau tetap ringan; data lebih banyak dipecah menjadi beberapa file. */
    public const MAKS_BARIS = 2000;

    /**
     * Kolom file. Judul kolom dicocokkan tanpa memperhatikan huruf besar-kecil, spasi, tanda baca, tanda * dan teks
     * dalam kurung, jadi file dari sistem lama tetap terbaca selama judulnya salah satu alias.
     *
     * @var array<string, array{judul: string, wajib: bool, ket: string, contoh: string, alias: list<string>}>
     */
    public const KOLOM = [
        'id_pelanggan' => ['judul' => 'ID Pelanggan', 'wajib' => false, 'ket' => 'Kosongkan untuk dibuat otomatis (P00001, P00002, …).', 'contoh' => 'PLG-0001',
            'alias' => ['id', 'kodepelanggan', 'nopelanggan', 'nomorpelanggan', 'customerid']],
        'nama' => ['judul' => 'Nama', 'wajib' => true, 'ket' => 'Nama pelanggan, maksimal 100 karakter.', 'contoh' => 'Budi Contoh',
            'alias' => ['namapelanggan', 'name', 'namalengkap']],
        'tlp' => ['judul' => 'No HP', 'wajib' => true, 'ket' => 'Nomor HP aktif (jadi username & password awal akun pelanggan). Nol di depan yang hilang karena Excel dipulihkan otomatis.', 'contoh' => '081200000001',
            'alias' => ['hp', 'nohp', 'nomorhp', 'notelepon', 'notlp', 'telepon', 'tlp', 'telp', 'nowa', 'nomorwa', 'whatsapp', 'phone']],
        'nik' => ['judul' => 'NIK', 'wajib' => false, 'ket' => '16 digit. Format kolomnya sebagai Text agar digit terakhir tidak berubah.', 'contoh' => '',
            'alias' => ['noktp', 'ktp', 'nomorktp']],
        'alamat' => ['judul' => 'Alamat', 'wajib' => true, 'ket' => 'Alamat pemasangan, maksimal 500 karakter.', 'contoh' => 'Jl. Contoh No. 1',
            'alias' => ['address', 'alamatpemasangan', 'alamatlengkap']],
        'cabang' => ['judul' => 'Cabang', 'wajib' => true, 'ket' => 'Kode atau nama cabang (lihat sheet Pilihan). Boleh kosong bila Anda hanya punya satu cabang.', 'contoh' => '',
            'alias' => ['lokasi', 'kodecabang', 'namacabang', 'kodelokasi', 'namalokasi']],
        'area' => ['judul' => 'Area', 'wajib' => false, 'ket' => 'Nama area di cabang tersebut (lihat sheet Pilihan).', 'contoh' => '',
            'alias' => ['namaarea', 'wilayah']],
        'router' => ['judul' => 'Router', 'wajib' => true, 'ket' => 'Nama router (lihat sheet Pilihan). Boleh kosong bila cabang hanya punya satu router.', 'contoh' => '',
            'alias' => ['namarouter', 'mikrotik', 'nas']],
        'paket' => ['judul' => 'Paket', 'wajib' => true, 'ket' => 'Nama paket persis seperti di Kelola Data › Paket (lihat sheet Pilihan).', 'contoh' => '',
            'alias' => ['namapaket', 'layanan', 'package', 'profile']],
        'jns_koneksi' => ['judul' => 'Jenis Koneksi', 'wajib' => false, 'ket' => 'PPPoE, Hotspot, Static, atau IP Binding. Kosong = mengikuti jenis koneksi paket.', 'contoh' => 'PPPoE',
            'alias' => ['koneksi', 'tipekoneksi', 'jeniskoneksi']],
        'username_pppoe' => ['judul' => 'Username PPPoE/Hotspot', 'wajib' => false, 'ket' => 'Wajib untuk PPPoE & Hotspot, harus sama dengan nama secret/user di router.', 'contoh' => 'budi.contoh',
            'alias' => ['username', 'usernamepppoe', 'userpppoe', 'usernamehotspot', 'user', 'secret']],
        'ip_address' => ['judul' => 'IP Address', 'wajib' => false, 'ket' => 'Wajib untuk Static & PPPoE (remote address).', 'contoh' => '10.10.10.2',
            'alias' => ['ip', 'remoteaddress', 'alamatip']],
        'mac_address' => ['judul' => 'MAC Address', 'wajib' => false, 'ket' => 'Wajib untuk IP Binding, format AA:BB:CC:DD:EE:FF.', 'contoh' => '',
            'alias' => ['mac']],
        'jns_tagihan' => ['judul' => 'Jenis Tagihan', 'wajib' => false, 'ket' => 'Prabayar atau Pascabayar. Kosong = Prabayar.', 'contoh' => 'Prabayar',
            'alias' => ['tipetagihan', 'jenisbayar']],
        'skema_tagihan' => ['judul' => 'Skema Tagihan', 'wajib' => false, 'ket' => 'Full atau Prorate. Kosong = Full.', 'contoh' => 'Full',
            'alias' => ['skema']],
        'tgl_registrasi' => ['judul' => 'Tgl Registrasi', 'wajib' => true, 'ket' => 'Tanggal mulai berlangganan, mis. 15/01/2024 (tanggal/bulan/tahun) atau 2024-01-15.', 'contoh' => '15/01/2024',
            'alias' => ['tanggalregistrasi', 'tgldaftar', 'tanggaldaftar', 'tglpasang', 'tanggalpasang', 'registrasi', 'tglmulai', 'tanggalmulai']],
        'tgl_jatuh_tempo' => ['judul' => 'Tgl Jatuh Tempo', 'wajib' => true, 'ket' => 'Tanggal jatuh tempo tiap bulan, angka 1–'.Pelanggan::JATUH_TEMPO_MAKS.'.', 'contoh' => '10',
            'alias' => ['tanggaljatuhtempo', 'jatuhtempo', 'jthtempo', 'duedate']],
        'ppn' => ['judul' => 'PPN', 'wajib' => false, 'ket' => 'Ya atau Tidak. Kosong = Tidak.', 'contoh' => 'Tidak',
            'alias' => ['pajak']],
        'lunas_sampai' => ['judul' => 'Lunas Sampai Tagihan', 'wajib' => false, 'ket' => 'Bulan tagihan terakhir yang SUDAH dibayar di sistem lama, mis. 10/2026 atau Okt 2026. Tagihan dimulai bulan berikutnya. Kosong = semua tagihan sejak registrasi dianggap belum dibayar.', 'contoh' => '10/2026',
            'alias' => ['lunassampai', 'lunassampaibulan', 'terakhirbayar', 'bulanterakhirbayar', 'bayarterakhir', 'lunasterakhir']],
    ];

    /** Kolom yang harus ada di judul file. Cabang & router boleh tidak ada (diisi otomatis bila hanya ada satu pilihan). */
    private const JUDUL_WAJIB = ['nama', 'tlp', 'alamat', 'paket', 'tgl_registrasi', 'tgl_jatuh_tempo'];

    private const BULAN = ['jan' => 1, 'feb' => 2, 'peb' => 2, 'mar' => 3, 'apr' => 4, 'mei' => 5, 'may' => 5, 'jun' => 6, 'jul' => 7,
        'agu' => 8, 'agt' => 8, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'oct' => 10, 'nov' => 11, 'nop' => 11, 'des' => 12, 'dec' => 12];

    public function __construct(private AkunPelanggan $akunPelanggan) {}

    /**
     * Baca sheet pertama: baris pertama yang berisi = judul kolom, baris kosong dilewati. Semua nilai dijadikan teks
     * (tanggal Excel → Y-m-d) agar bisa disimpan sementara di cache dan diperiksa ulang saat menyimpan.
     *
     * @return array{baris: list<array{baris: int, nilai: array<string, string>}>, diabaikan: list<string>}
     *
     * @throws ValidationException
     */
    public function baca(string $path): array
    {
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));
        try {
            $reader->open($path);
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'File tidak bisa dibaca. Pastikan file Excel .xlsx yang tidak dikunci password.']);
        }

        $peta = null;
        $diabaikan = [];
        $baris = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $nomor => $row) {
                    $nilai = array_map(self::teks(...), $row->toArray());
                    if (implode('', $nilai) === '') {
                        continue;
                    }
                    if ($peta === null) {
                        [$peta, $diabaikan] = $this->petakanJudul($nilai);

                        continue;
                    }
                    if (count($baris) >= self::MAKS_BARIS) {
                        throw ValidationException::withMessages(['file' => 'Maksimal '.self::MAKS_BARIS.' pelanggan per file. Pecah data menjadi beberapa file.']);
                    }
                    $baris[] = ['baris' => (int) $nomor, 'nilai' => array_map(fn (int $i) => $nilai[$i] ?? '', $peta)];
                }
                // Hanya sheet pertama (sheet Petunjuk & Pilihan di template tidak ikut dibaca)
                break;
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'Isi file tidak bisa dibaca. Simpan ulang file dari Excel sebagai .xlsx lalu coba lagi.']);
        } finally {
            $reader->close();
        }

        if ($peta === null) {
            throw ValidationException::withMessages(['file' => 'File kosong. Isi data pelanggan di sheet pertama, mulai dari baris di bawah judul kolom.']);
        }

        return ['baris' => $baris, 'diabaikan' => $diabaikan];
    }

    /**
     * Periksa setiap baris tanpa menyimpan. Nomor HP, ID pelanggan, dan akun router dicek terhadap data yang sudah ada
     * dan terhadap baris sebelumnya di file yang sama. User cabang hanya bisa mengimpor ke cabangnya sendiri.
     *
     * @param  list<array{baris: int, nilai: array<string, string>}>  $baris
     * @return array{siap: list<array{baris: int, nilai: array<string, string>, data: array<string, mixed>}>, ringkasan: list<array<string, mixed>>}
     */
    public function periksa(array $baris, User $user): array
    {
        $acuan = $this->acuan($user);
        $siap = [];
        $ringkasan = [];

        foreach ($baris as $b) {
            [$data, $galat, $info] = $this->periksaBaris($b['nilai'], $acuan);
            if (! $galat) {
                $this->tandaiTerpakai($acuan['terpakai'], $data);
                $siap[] = [...$b, 'data' => $data];
            }
            $ringkasan[] = [
                'baris' => $b['baris'],
                'nama' => $b['nilai']['nama'] ?? '',
                'tlp' => $data['tlp'] ?? ($b['nilai']['tlp'] ?? ''),
                ...$info,
                'galat' => $galat,
            ];
        }

        return ['siap' => $siap, 'ringkasan' => $ringkasan];
    }

    /**
     * Simpan satu baris yang sudah lolos periksa(), seperti Tambah Pelanggan: ID otomatis bila kosong dan akun login
     * pelanggan (username & password awal = nomor HP). Router tidak dihubungi.
     *
     * @param  array<string, mixed>  $data
     */
    public function simpan(array $data): Pelanggan
    {
        return DB::transaction(function () use ($data) {
            $pelanggan = Pelanggan::create($data);
            if (! $pelanggan->id_pelanggan) {
                $pelanggan->update(['id_pelanggan' => sprintf('P%05d', $pelanggan->id)]);
            }
            $this->akunPelanggan->sinkronkan($pelanggan);

            return $pelanggan;
        });
    }

    /**
     * Template .xlsx: sheet Data Pelanggan (judul kolom saja, agar tidak ada baris contoh yang ikut terimpor), Petunjuk
     * (arti & contoh tiap kolom), dan Pilihan (cabang, router, paket, area yang bisa dipakai user ini).
     *
     * @return string path file sementara; hapus setelah dikirim
     */
    public function template(User $user): string
    {
        $acuan = $this->acuan($user);
        File::ensureDirectoryExists(storage_path('app/private'));
        $path = storage_path('app/private/template-import-'.Str::random(16).'.xlsx');
        $judul = (new Style)->withFontBold(true)->withFontColor(Color::WHITE)->withBackgroundColor('1F4FA0');
        $tebal = (new Style)->withFontBold(true);

        $writer = new Writer;
        $writer->openToFile($path);
        try {
            $sheet = $writer->getCurrentSheet()->setName('Data Pelanggan');
            $writer->addRow(self::baris(array_map(fn (array $k) => $k['judul'].($k['wajib'] ? ' *' : ''), array_values(self::KOLOM)), $judul));
            foreach (array_values(self::KOLOM) as $i => $k) {
                $sheet->setColumnWidth(max(14, mb_strlen($k['judul']) + 4), $i + 1);
            }

            $sheet = $writer->addNewSheetAndMakeItCurrent()->setName('Petunjuk');
            $writer->addRow(self::baris(['Import Data Pelanggan'], $tebal));
            $writer->addRows(array_map(fn (string $t) => self::baris([$t]), [
                'Isi data di sheet "Data Pelanggan", satu pelanggan per baris, mulai baris ke-2. Jangan ubah judul kolom.',
                'Kolom bertanda * wajib diisi. Maksimal '.self::MAKS_BARIS.' pelanggan per file.',
                'Router MikroTik TIDAK diubah: pastikan akun PPPoE/Hotspot/IP pelanggan sudah ada di router.',
                'Akun login pelanggan dibuat otomatis: username & password awal = No HP.',
                'Isi "Lunas Sampai Tagihan" agar bulan yang sudah dibayar di sistem lama tidak muncul sebagai tunggakan.',
                '',
            ]));
            $writer->addRow(self::baris(['Kolom', 'Wajib', 'Keterangan', 'Contoh'], $tebal));
            $writer->addRows(array_map(fn (array $k) => self::baris([$k['judul'], $k['wajib'] ? 'Ya' : '', $k['ket'], $k['contoh']]), array_values(self::KOLOM)));
            $sheet->setColumnWidth(26, 1);
            $sheet->setColumnWidth(8, 2);
            $sheet->setColumnWidth(90, 3);
            $sheet->setColumnWidth(18, 4);

            $sheet = $writer->addNewSheetAndMakeItCurrent()->setName('Pilihan');
            $namaCabang = $acuan['lokasi']->pluck('nama_lokasi', 'id');
            $writer->addRow(self::baris(['Cabang (kode)', 'Cabang (nama)'], $tebal));
            $writer->addRows($acuan['lokasi']->map(fn (Lokasi $l) => self::baris([$l->kode_lokasi, $l->nama_lokasi]))->all());
            $writer->addRow(self::baris(['']));
            $writer->addRow(self::baris(['Router', 'Cabang'], $tebal));
            $writer->addRows($acuan['router']->map(fn (Router $r) => self::baris([$r->nama_router, $namaCabang[$r->id_lokasi] ?? 'Semua cabang']))->all());
            $writer->addRow(self::baris(['']));
            $writer->addRow(self::baris(['Paket', 'Cabang', 'Jenis Koneksi', 'Harga'], $tebal));
            $writer->addRows($acuan['paket']->filter(fn (Paket $p) => ! $p->filter_lokasi || $namaCabang->has($p->id_lokasi))
                ->map(fn (Paket $p) => self::baris([$p->nama_paket, $p->filter_lokasi ? $namaCabang[$p->id_lokasi] : 'Semua cabang', Pelanggan::KONEKSI[$p->jns_koneksi] ?? $p->jns_koneksi, $p->harga]))->all());
            $writer->addRow(self::baris(['']));
            $writer->addRow(self::baris(['Area', 'Cabang'], $tebal));
            $writer->addRows($acuan['area']->map(fn (Area $a) => self::baris([$a->nama_area, $namaCabang[$a->id_lokasi] ?? '']))->all());
            $sheet->setColumnWidth(28, 1, 2);
            $sheet->setColumnWidth(16, 3, 4);
        } finally {
            $writer->close();
        }

        return $path;
    }

    /**
     * Satu baris template. Teks selalu ditulis sebagai teks: openspout menganggap teks berawalan "=" sebagai rumus,
     * padahal nama cabang/router/paket diketik user.
     *
     * @param  list<string|int|null>  $nilai
     */
    private static function baris(array $nilai, ?Style $style = null): Row
    {
        return new Row(array_map(fn ($v) => is_string($v) ? new StringCell($v, $style) : Cell::fromValue($v, $style), $nilai));
    }

    /**
     * Data acuan untuk memeriksa baris: pilihan cabang/router/paket/area yang boleh dipakai user ini, dan nilai unik
     * yang sudah terpakai di seluruh pelanggan (semua cabang, karena nomor HP menjadi username login).
     *
     * @return array{lokasi: Collection<int, Lokasi>, router: Collection<int, Router>, paket: Collection<int, Paket>, area: Collection<int, Area>, terpakai: array<string, array<string, true>>}
     */
    private function acuan(User $user): array
    {
        $cabang = $user->id_lokasi;
        $terpakai = ['tlp' => [], 'id' => [], 'akun' => [], 'staf' => []];
        foreach (Pelanggan::query()->toBase()->get(['id_pelanggan', 'tlp', 'router_id', 'username_pppoe', 'ip_address', 'mac_address']) as $p) {
            $this->tandaiTerpakai($terpakai, (array) $p);
        }
        // Nomor HP yang sudah menjadi username user aplikasi (staf) tidak bisa dipakai akun pelanggan
        foreach (User::withoutRole(AkunPelanggan::ROLE)->pluck('username') as $username) {
            $terpakai['staf'][NomorHp::normalkan((string) $username)] = true;
        }

        return [
            'lokasi' => Lokasi::when($cabang, fn ($q, $id) => $q->whereKey($id))->orderBy('nama_lokasi')->get(['id', 'kode_lokasi', 'nama_lokasi']),
            'router' => Router::when($cabang, fn ($q, $id) => $q->where(fn ($q) => $q->where('id_lokasi', $id)->orWhereNull('id_lokasi')))->orderBy('nama_router')->get(['id', 'nama_router', 'id_lokasi']),
            // Paket khusus cabang didahulukan saat ada paket bernama sama untuk semua cabang
            'paket' => Paket::orderByDesc('filter_lokasi')->orderBy('nama_paket')->get(['id', 'nama_paket', 'harga', 'jns_koneksi', 'filter_lokasi', 'id_lokasi']),
            'area' => Area::when($cabang, fn ($q, $id) => $q->where('id_lokasi', $id))->orderBy('nama_area')->get(['id', 'nama_area', 'id_lokasi']),
            'terpakai' => $terpakai,
        ];
    }

    /**
     * @param  array<string, array<string, true>>  $terpakai
     * @param  array<string, mixed>  $p  kolom pelanggan
     */
    private function tandaiTerpakai(array &$terpakai, array $p): void
    {
        if (filled($p['tlp'] ?? null)) {
            $terpakai['tlp'][NomorHp::normalkan((string) $p['tlp'])] = true;
        }
        if (filled($p['id_pelanggan'] ?? null)) {
            $terpakai['id'][mb_strtolower((string) $p['id_pelanggan'])] = true;
        }
        foreach (['username_pppoe' => 'u', 'ip_address' => 'i', 'mac_address' => 'm'] as $kolom => $kode) {
            if (filled($p[$kolom] ?? null)) {
                $terpakai['akun'][self::kunciAkun($kode, $p['router_id'] ?? null, (string) $p[$kolom])] = true;
            }
        }
    }

    private static function kunciAkun(string $kode, mixed $router, string $nilai): string
    {
        return $kode.'|'.(int) $router.'|'.mb_strtolower($nilai);
    }

    /**
     * @param  array<string, string>  $n  nilai baris per kolom
     * @param  array<string, mixed>  $acuan
     * @return array{0: array<string, mixed>, 1: list<string>, 2: array<string, mixed>} data siap simpan, pesan galat, info pratinjau
     */
    private function periksaBaris(array $n, array $acuan): array
    {
        $galat = [];
        $info = ['cabang' => null, 'paket' => null, 'koneksi' => null, 'akun' => null, 'tagihan' => null];

        // Cabang: kode/nama; kosong boleh bila user hanya punya satu cabang
        $lokasi = $this->cocokkan($acuan['lokasi'], $n['cabang'] ?? '', ['kode_lokasi', 'nama_lokasi']);
        if (($n['cabang'] ?? '') === '') {
            $lokasi = $acuan['lokasi']->count() === 1 ? $acuan['lokasi']->first() : null;
            if (! $lokasi) {
                $galat[] = 'Cabang wajib diisi';
            }
        } elseif (! $lokasi) {
            $galat[] = "Cabang \"{$n['cabang']}\" tidak ditemukan";
        }
        $info['cabang'] = $lokasi?->nama_lokasi;

        $koneksi = self::pilihan($n['jns_koneksi'] ?? '', [
            'pppoe' => ['pppoe', 'ppp', 'pppoeserver'], 'hotspot' => ['hotspot'], 'static' => ['static', 'statis', 'ipstatic', 'ipstatis', 'queue', 'simplequeue'],
            'ip_binding' => ['ipbinding', 'binding', 'hotspotipbinding'],
        ]);
        if ($koneksi === false) {
            $galat[] = 'Jenis Koneksi harus PPPoE, Hotspot, Static, atau IP Binding';
            $koneksi = null;
        }

        $router = null;
        $paket = null;
        $area = null;
        if ($lokasi) {
            // Router: nama; kosong boleh bila cabang hanya punya satu router
            $routerCabang = $acuan['router']->filter(fn (Router $r) => $r->id_lokasi === null || (int) $r->id_lokasi === $lokasi->id);
            if (($n['router'] ?? '') === '') {
                $milikCabang = $routerCabang->where('id_lokasi', $lokasi->id);
                $router = $milikCabang->count() === 1 ? $milikCabang->first() : ($routerCabang->count() === 1 ? $routerCabang->first() : null);
                if (! $router) {
                    $galat[] = $routerCabang->isEmpty() ? 'Cabang ini belum punya router (tambahkan di Kelola Data › Router)' : 'Router wajib diisi (cabang ini punya beberapa router)';
                }
            } else {
                $router = $this->cocokkan($routerCabang, $n['router'], ['nama_router']);
                if (! $router) {
                    $galat[] = "Router \"{$n['router']}\" tidak ditemukan di cabang ini";
                }
            }

            // Paket: nama, untuk semua cabang atau khusus cabang ini; jenis koneksi kosong = ikut paket
            $namaPaket = $n['paket'] ?? '';
            $kandidat = $acuan['paket']->filter(fn (Paket $p) => (! $p->filter_lokasi || (int) $p->id_lokasi === $lokasi->id) && self::sama($p->nama_paket, $namaPaket));
            if ($namaPaket === '') {
                $galat[] = 'Paket wajib diisi';
            } elseif ($kandidat->isEmpty()) {
                $galat[] = "Paket \"{$namaPaket}\" tidak tersedia untuk cabang ini";
            } elseif ($koneksi) {
                $paket = $kandidat->firstWhere('jns_koneksi', $koneksi);
                if (! $paket) {
                    $galat[] = "Paket \"{$namaPaket}\" bukan untuk koneksi ".Pelanggan::KONEKSI[$koneksi];
                }
            } elseif ($kandidat->pluck('jns_koneksi')->unique()->count() > 1) {
                $galat[] = "Jenis Koneksi wajib diisi (paket \"{$namaPaket}\" ada untuk beberapa jenis koneksi)";
            } else {
                $paket = $kandidat->first();
                $koneksi = $paket->jns_koneksi;
            }

            if (($n['area'] ?? '') !== '') {
                $area = $this->cocokkan($acuan['area']->where('id_lokasi', $lokasi->id), $n['area'], ['nama_area']);
                if (! $area) {
                    $galat[] = "Area \"{$n['area']}\" tidak ditemukan di cabang ini";
                }
            }
        }
        $info['paket'] = $paket?->nama_paket;
        $info['koneksi'] = $koneksi ? Pelanggan::KONEKSI[$koneksi] : null;

        $jnsTagihan = self::pilihan($n['jns_tagihan'] ?? '', ['prabayar' => ['prabayar', 'pra', 'prepaid'], 'pascabayar' => ['pascabayar', 'pasca', 'postpaid']]) ?? 'prabayar';
        if ($jnsTagihan === false) {
            $galat[] = 'Jenis Tagihan harus Prabayar atau Pascabayar';
        }
        $skema = self::pilihan($n['skema_tagihan'] ?? '', ['full' => ['full', 'penuh', 'tagihanfull'], 'prorate' => ['prorate', 'prorata']]) ?? 'full';
        if ($skema === false) {
            $galat[] = 'Skema Tagihan harus Full atau Prorate';
        }
        $ppn = self::pilihan($n['ppn'] ?? '', ['1' => ['ya', 'y', 'iya', '1', 'true', 'yes'], '0' => ['tidak', 't', 'no', 'n', '0', 'false', 'tdk']]) ?? '0';
        if ($ppn === false) {
            $galat[] = 'PPN harus Ya atau Tidak';
        }

        $registrasi = self::tanggal($n['tgl_registrasi'] ?? '');
        if (($n['tgl_registrasi'] ?? '') === '') {
            $galat[] = 'Tgl Registrasi wajib diisi';
        } elseif (! $registrasi) {
            $galat[] = 'Tgl Registrasi tidak valid (contoh: 15/01/2024)';
        } elseif ($registrasi->isAfter(today())) {
            $galat[] = 'Tgl Registrasi tidak boleh setelah hari ini';
        }
        $jatuhTempo = self::jatuhTempo($n['tgl_jatuh_tempo'] ?? '');
        if ($jatuhTempo === null) {
            $galat[] = 'Tgl Jatuh Tempo harus angka 1–'.Pelanggan::JATUH_TEMPO_MAKS;
        }

        $lunasSampai = self::bulan($n['lunas_sampai'] ?? '');
        if (($n['lunas_sampai'] ?? '') !== '' && ! $lunasSampai) {
            $galat[] = 'Lunas Sampai Tagihan tidak valid (contoh: 10/2026 atau Okt 2026)';
        } elseif ($lunasSampai && $lunasSampai->isAfter(today()->startOfMonth()->addMonths(12))) {
            $galat[] = 'Lunas Sampai Tagihan paling jauh 12 bulan ke depan';
        }

        $data = [
            'id_pelanggan' => ($n['id_pelanggan'] ?? '') === '' ? null : $n['id_pelanggan'],
            'nama' => $n['nama'] ?? '',
            'tlp' => self::nomorHp($n['tlp'] ?? ''),
            'nik' => ($n['nik'] ?? '') === '' ? null : $n['nik'],
            'alamat' => $n['alamat'] ?? '',
            'jns_tagihan' => $jnsTagihan ?: 'prabayar',
            'skema_tagihan' => $skema ?: 'full',
            'id_lokasi' => $lokasi?->id,
            'id_area' => $area?->id,
            'id_paket' => $paket?->id,
            'router_id' => $router?->id,
            'jns_koneksi' => $koneksi,
            'username_pppoe' => in_array($koneksi, ['pppoe', 'hotspot'], true) ? (($n['username_pppoe'] ?? '') ?: null) : null,
            'ip_address' => in_array($koneksi, ['static', 'ip_binding', 'pppoe'], true) ? (($n['ip_address'] ?? '') ?: null) : null,
            'mac_address' => $koneksi === 'ip_binding' && ($n['mac_address'] ?? '') !== '' ? strtoupper(str_replace('-', ':', $n['mac_address'])) : null,
            'tgl_registrasi' => $registrasi?->toDateString(),
            'tgl_jatuh_tempo' => $jatuhTempo,
            'tagihan_mulai' => null,
            'ppn' => $ppn === '1',
            'status' => 'aktif',
        ];
        $info['akun'] = $data['username_pppoe'] ?? $data['mac_address'] ?? $data['ip_address'];

        $format = Validator::make($data, [
            'id_pelanggan' => ['nullable', 'string', 'max:50'],
            'nama' => ['required', 'string', 'max:100'],
            'tlp' => ['required', 'string', 'max:30'],
            'nik' => ['nullable', 'digits:16'],
            'alamat' => ['required', 'string', 'max:500'],
            // Dikirim ke router saat isolir: tolak karakter kontrol
            'username_pppoe' => ['nullable', 'required_if:jns_koneksi,pppoe,hotspot', 'string', 'max:100', 'not_regex:/[\x00-\x1F\x7F]/'],
            'ip_address' => ['nullable', 'required_if:jns_koneksi,static,pppoe', 'ip'],
            'mac_address' => ['nullable', 'required_if:jns_koneksi,ip_binding', 'regex:/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/'],
        ], [
            'required' => ':attribute wajib diisi', 'required_if' => ':attribute wajib diisi untuk koneksi '.($info['koneksi'] ?? 'ini'),
            'max' => ':attribute maksimal :max karakter', 'digits' => ':attribute harus 16 digit angka', 'ip' => ':attribute tidak valid',
            'regex' => ':attribute harus berformat AA:BB:CC:DD:EE:FF', 'not_regex' => ':attribute berisi karakter yang tidak diizinkan',
        ], ['id_pelanggan' => 'ID Pelanggan', 'nama' => 'Nama', 'tlp' => 'No HP', 'nik' => 'NIK', 'alamat' => 'Alamat',
            'username_pppoe' => 'Username', 'ip_address' => 'IP Address', 'mac_address' => 'MAC Address']);
        array_push($galat, ...$format->errors()->all());

        // Nilai unik: data yang sudah ada dan baris sebelumnya di file ini
        $t = $acuan['terpakai'];
        if ($data['tlp'] !== '' && ! NomorHp::sah($data['tlp'])) {
            $galat[] = 'No HP harus nomor HP yang valid (10–15 digit, mis. 0812xxxxxxxx)';
        } elseif (isset($t['tlp'][$data['tlp']])) {
            $galat[] = 'No HP sudah terdaftar di Data Pelanggan';
        } elseif (isset($t['staf'][$data['tlp']])) {
            $galat[] = 'No HP sudah dipakai sebagai username user aplikasi';
        }
        if ($data['id_pelanggan'] && isset($t['id'][mb_strtolower($data['id_pelanggan'])])) {
            $galat[] = 'ID Pelanggan sudah dipakai';
        }
        foreach (['username_pppoe' => ['u', 'Username'], 'ip_address' => ['i', 'IP Address'], 'mac_address' => ['m', 'MAC Address']] as $kolom => [$kode, $label]) {
            if ($data[$kolom] && $router && isset($t['akun'][self::kunciAkun($kode, $router->id, $data[$kolom])])) {
                $galat[] = "{$label} sudah dipakai pelanggan lain di router ini";
            }
        }

        // Bulan tagihan berikutnya setelah yang sudah lunas, dalam periode pemakaian sesuai jenis tagihan
        if ($lunasSampai && ! $galat) {
            $pelanggan = (new Pelanggan)->forceFill($data);
            $data['tagihan_mulai'] = $pelanggan->periodePemakaian($lunasSampai->copy()->addMonth()->toDateString());
        }
        if (! $galat && $paket) {
            $info['tagihan'] = $this->tagihanAwal($data, $paket);
        }

        return [$data, array_values(array_unique($galat)), $info];
    }

    /**
     * Tagihan belum dibayar yang langsung muncul setelah diimpor, agar staf bisa memeriksa kolom Lunas Sampai Tagihan.
     *
     * @param  array<string, mixed>  $data
     * @return array{jumlah: int, total: int}
     */
    private function tagihanAwal(array $data, Paket $paket): array
    {
        $pelanggan = (new Pelanggan)->forceFill($data);
        $pelanggan->setRelation('paket', $paket);
        $pelanggan->setRelation('pembayaran', collect());
        $tagihan = $pelanggan->tagihanBelumDibayar();

        return ['jumlah' => count($tagihan), 'total' => (int) array_sum(array_column($tagihan, 'nominal'))];
    }

    /**
     * Peta posisi kolom file → kunci KOLOM. Judul yang tidak dikenal diabaikan; judul wajib yang tidak ada ditolak.
     *
     * @param  list<string>  $judul
     * @return array{0: array<string, int>, 1: list<string>}
     *
     * @throws ValidationException
     */
    private function petakanJudul(array $judul): array
    {
        $alias = [];
        foreach (self::KOLOM as $kunci => $k) {
            foreach ([$kunci, $k['judul'], ...$k['alias']] as $nama) {
                $alias[self::normalJudul($nama)] ??= $kunci;
            }
        }

        $peta = [];
        $diabaikan = [];
        foreach ($judul as $i => $teks) {
            $kunci = $alias[self::normalJudul($teks)] ?? null;
            if ($kunci && ! isset($peta[$kunci])) {
                $peta[$kunci] = $i;
            } elseif ($teks !== '') {
                $diabaikan[] = $teks;
            }
        }

        $kurang = array_diff(self::JUDUL_WAJIB, array_keys($peta));
        if ($kurang) {
            throw ValidationException::withMessages(['file' => 'Kolom wajib tidak ditemukan di baris judul: '
                .implode(', ', array_map(fn (string $k) => self::KOLOM[$k]['judul'], $kurang)).'. Gunakan template dari tombol Download Template.']);
        }

        return [$peta, $diabaikan];
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Collection<int, T>  $pilihan
     * @param  list<string>  $kolom
     * @return T|null
     */
    private function cocokkan(Collection $pilihan, string $teks, array $kolom): mixed
    {
        if ($teks === '') {
            return null;
        }

        return $pilihan->first(fn ($m) => collect($kolom)->contains(fn (string $k) => self::sama((string) $m->{$k}, $teks)));
    }

    private static function sama(string $a, string $b): bool
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($a))) === mb_strtolower(preg_replace('/\s+/u', ' ', trim($b)));
    }

    private static function normalJudul(string $teks): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(preg_replace('/\(.*?\)/', '', $teks)));
    }

    /**
     * Teks pilihan → kunci. null bila kosong, false bila tidak dikenal.
     *
     * @param  array<string, list<string>>  $pilihan
     */
    private static function pilihan(string $teks, array $pilihan): string|false|null
    {
        if ($teks === '') {
            return null;
        }
        $normal = self::normalJudul($teks);
        foreach ($pilihan as $kunci => $daftar) {
            if (in_array($normal, $daftar, true)) {
                return (string) $kunci;
            }
        }

        return false;
    }

    /** Nilai sel → teks. Tanggal Excel → Y-m-d, angka bulat tanpa ".0" atau notasi E. */
    private static function teks(mixed $nilai): string
    {
        return trim(match (true) {
            $nilai instanceof DateTimeInterface => $nilai->format('Y-m-d'),
            is_bool($nilai) => $nilai ? '1' : '0',
            is_float($nilai) && floor($nilai) === $nilai && abs($nilai) < 1e16 => sprintf('%.0f', $nilai),
            is_array($nilai) => implode('', array_map(fn ($t) => $t instanceof TextRun ? $t->text : (string) $t, $nilai)),
            $nilai === null => '',
            default => (string) $nilai,
        });
    }

    /** Excel membuang nol di depan nomor yang diketik sebagai angka (812… → 0812…). */
    private static function nomorHp(string $teks): string
    {
        $angka = preg_replace('/\D/', '', $teks);
        if ($angka === '') {
            return trim($teks);
        }

        return NomorHp::normalkan(str_starts_with($angka, '8') ? '0'.$angka : $angka);
    }

    /** Tanggal d/m/Y, d-m-Y, d.m.Y, Y-m-d, "15 Januari 2024", atau nomor seri tanggal Excel. */
    private static function tanggal(string $teks): ?Carbon
    {
        if ($teks === '') {
            return null;
        }
        if (ctype_digit($teks) && (int) $teks > 20000 && (int) $teks < 80000) {
            return Carbon::create(1899, 12, 30)->addDays((int) $teks);
        }
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $teks, $m)) {
            [$tahun, $bulan, $hari] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2}|\d{4})$/', $teks, $m)) {
            [$hari, $bulan, $tahun] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[\s\-]+([a-z]+)[\s\-]+(\d{4})$/i', $teks, $m) && ($b = self::BULAN[substr(strtolower($m[2]), 0, 3)] ?? null)) {
            [$hari, $bulan, $tahun] = [(int) $m[1], $b, (int) $m[3]];
        } else {
            return null;
        }
        $tahun += $tahun < 100 ? 2000 : 0;

        return checkdate($bulan, $hari, $tahun) && $tahun >= 1990 ? Carbon::create($tahun, $bulan, $hari) : null;
    }

    /** Bulan tagihan (awal bulan): 10/2026, 2026-10, Okt 2026, Oktober 2026, atau tanggal di bulan itu. */
    private static function bulan(string $teks): ?Carbon
    {
        if ($teks === '') {
            return null;
        }
        if (preg_match('/^(\d{1,2})[\/.\-](\d{4})$/', $teks, $m)) {
            [$bulan, $tahun] = [(int) $m[1], (int) $m[2]];
        } elseif (preg_match('/^(\d{4})[\/.\-](\d{1,2})$/', $teks, $m)) {
            [$tahun, $bulan] = [(int) $m[1], (int) $m[2]];
        } elseif (preg_match('/^([a-z]+)[\s\-]+(\d{4})$/i', $teks, $m) && ($b = self::BULAN[substr(strtolower($m[1]), 0, 3)] ?? null)) {
            [$bulan, $tahun] = [$b, (int) $m[2]];
        } elseif ($tanggal = self::tanggal($teks)) {
            return $tanggal->startOfMonth();
        } else {
            return null;
        }

        return $bulan >= 1 && $bulan <= 12 && $tahun >= 1990 ? Carbon::create($tahun, $bulan, 1) : null;
    }

    private static function jatuhTempo(string $teks): ?int
    {
        if (! ctype_digit($teks)) {
            // Diisi tanggal lengkap: pakai tanggalnya
            $teks = (string) self::tanggal($teks)?->day;
        }
        $hari = (int) $teks;

        return $hari >= 1 && $hari <= Pelanggan::JATUH_TEMPO_MAKS ? $hari : null;
    }
}
