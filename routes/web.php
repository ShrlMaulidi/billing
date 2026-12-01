<?php

use App\Http\Controllers\AkunPelangganController;
use App\Http\Controllers\AreaController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AutoIsolirController;
use App\Http\Controllers\BayarOnlineController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\CabangController;
use App\Http\Controllers\CekTagihanController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataPelangganController;
use App\Http\Controllers\HakAksesController;
use App\Http\Controllers\ImportPelangganController;
use App\Http\Controllers\InfoPelangganController;
use App\Http\Controllers\IsolirController;
use App\Http\Controllers\KelolaDataController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\LaporanController;
use App\Http\Controllers\NotifikasiController;
use App\Http\Controllers\PajakController;
use App\Http\Controllers\PaketController;
use App\Http\Controllers\PaymentGatewayController;
use App\Http\Controllers\PelangganController;
use App\Http\Controllers\PembayaranController;
use App\Http\Controllers\PortalPelangganController;
use App\Http\Controllers\PortalTiketController;
use App\Http\Controllers\RekeningController;
use App\Http\Controllers\RouterController;
use App\Http\Controllers\SistemController;
use App\Http\Controllers\TagihanWaController;
use App\Http\Controllers\TiketController;
use App\Http\Controllers\TransaksiController;
use App\Http\Controllers\TunnelController;
use App\Http\Controllers\UserController;
use App\Services\AkunPelanggan;
use Illuminate\Support\Facades\Route;

// Halaman pertama: company profile (tanpa login)
Route::get('/', LandingController::class)->name('landing');
// Cek tagihan pelanggan tanpa login; pencarian lewat POST agar nomor HP tidak tercatat di URL
// Halaman informasi pelanggan (link untuk dibagikan ke pelanggan); staf yang login dialihkan ke Data Pelanggan (/pelanggan/data)
Route::get('/pelanggan', [InfoPelangganController::class, 'index'])->name('info-pelanggan');
Route::post('/pelanggan/cek-tagihan', [InfoPelangganController::class, 'cari'])->middleware('throttle:cek-tagihan')->name('info-pelanggan.cari');
Route::get('/pelanggan/cek-tagihan', [InfoPelangganController::class, 'kembali']);
Route::get('/cek-tagihan', [CekTagihanController::class, 'index'])->name('cek-tagihan');
Route::post('/cek-tagihan', [CekTagihanController::class, 'cari'])->middleware('throttle:cek-tagihan')->name('cek-tagihan.cari');
// Tujuan QR kartu member: link bertanda tangan (tanda tangan relatif agar tetap sah di balik proxy/Cloudflare), tanpa login
Route::get('/cek-tagihan/kartu/{pelanggan}', [CekTagihanController::class, 'kartu'])->whereNumber('pelanggan')
    ->middleware(['signed:relative', 'throttle:cek-tagihan'])->name('cek-tagihan.kartu');
// Kwitansi periode lunas dari riwayat Cek Tagihan: link bertanda tangan & kedaluwarsa, ID tidak bisa diganti
Route::get('/cek-tagihan/kwitansi/{pembayaran}', [CekTagihanController::class, 'kwitansi'])->whereNumber('pembayaran')
    ->middleware(['signed:relative', 'throttle:cek-tagihan'])->name('cek-tagihan.kwitansi');
// Pembayaran online Midtrans (tanpa login). Webhook dikecualikan dari CSRF di bootstrap/app.php; keabsahannya lewat signature_key
Route::post('/cek-tagihan/bayar', [BayarOnlineController::class, 'bayar'])->middleware('throttle:bayar-online')->name('midtrans.bayar');
Route::get('/cek-tagihan/selesai', [BayarOnlineController::class, 'selesai'])->middleware('throttle:bayar-online')->name('midtrans.selesai');
Route::post('/midtrans/notifikasi', [BayarOnlineController::class, 'notifikasi'])->middleware('throttle:120,1')->name('midtrans.notifikasi');
// Webhook Xendit (Callback URL diisi di dashboard Xendit) & Tripay (callback_url dikirim per transaksi); dikecualikan dari CSRF
Route::post('/pembayaran/notifikasi/{provider}', [BayarOnlineController::class, 'notifikasi'])->whereIn('provider', ['xendit', 'tripay'])
    ->middleware('throttle:120,1')->name('pembayaran.notifikasi');
// Tujuan redirect web proxy router untuk pelanggan terisolir (tanpa login)
Route::get('/isolir', [IsolirController::class, 'halaman'])->name('isolir');
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->name('login.store');
});

/*
 * Semua halaman aplikasi & aksi Mikrotik wajib login, dan tiap route dijaga permission spatie
 * "{menu}.{aksi}" (daftar lengkap di App\Support\HakAkses, diatur lewat menu User › Hak Akses).
 */
Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');
    // Profil sendiri boleh dibuka semua user yang login
    Route::get('/profil', [SistemController::class, 'profil'])->name('profil');

    // Dashboard pelanggan khusus akun pelanggan (dibuat otomatis dari Data Pelanggan); akun pelanggan ditolak di semua menu staf
    Route::prefix('akun-saya')->middleware('role:'.AkunPelanggan::ROLE)->group(function () {
        Route::controller(PortalPelangganController::class)->group(function () {
            Route::get('/', 'index')->name('akun-saya');
            Route::get('/riwayat', 'riwayat')->name('akun-saya.riwayat');
            Route::get('/riwayat/{pembayaran}/invoice', 'invoice')->whereNumber('pembayaran')->name('akun-saya.invoice');
            Route::get('/riwayat/{pembayaran}/kuitansi', 'kuitansi')->whereNumber('pembayaran')->name('akun-saya.kuitansi');
            // Tujuan setelah bayar online (dialihkan dari halaman selesai Midtrans)
            Route::get('/pembayaran', 'pembayaran')->name('akun-saya.pembayaran');
            Route::get('/akun', 'akun')->name('akun-saya.akun');
            // Foto profil milik akun yang login saja (tanpa parameter ID)
            Route::get('/foto', 'foto')->name('akun-saya.foto');
            Route::post('/foto', 'unggahFoto')->middleware('throttle:10,1')->name('akun-saya.foto.unggah');
            Route::delete('/foto', 'hapusFoto')->middleware('throttle:10,1')->name('akun-saya.foto.hapus');
            // Login pertama / setelah password di-reset: wajib membuat password baru (lihat BatasiAkunPelanggan)
            Route::get('/password-baru', 'passwordBaru')->name('akun-saya.password-baru');
            Route::put('/password', 'gantiPassword')->middleware('throttle:6,1')->name('akun-saya.password');
        });
        Route::prefix('tiket')->name('akun-saya.tiket')->controller(PortalTiketController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store')->middleware('throttle:10,1')->name('.store');
            Route::get('/{tiket}', 'show')->whereNumber('tiket')->name('.show');
            Route::post('/{tiket}/pesan', 'balas')->whereNumber('tiket')->middleware('throttle:20,1')->name('.balas');
        });
    });

    // Tiket dari dashboard pelanggan; user cabang hanya tiket cabangnya (dicek di controller)
    Route::prefix('tiket')->name('tiket.')->controller(TiketController::class)->group(function () {
        Route::get('/', 'index')->middleware('permission:tiket.view')->name('index');
        Route::get('/{tiket}', 'show')->whereNumber('tiket')->middleware('permission:tiket.view')->name('show');
        Route::post('/{tiket}/pesan', 'balas')->whereNumber('tiket')->middleware('permission:tiket.update')->name('balas');
        Route::put('/{tiket}/status', 'status')->whereNumber('tiket')->middleware('permission:tiket.update')->name('status');
    });

    // Akun login pelanggan (terpisah dari Manajemen User); user cabang hanya akun pelanggan cabangnya
    Route::prefix('user/akun-pelanggan')->name('akun-pelanggan.')->controller(AkunPelangganController::class)->group(function () {
        Route::get('/', 'index')->middleware('permission:user.akun_pelanggan.view')->name('index');
        Route::put('/{user}/reset-password', 'resetPassword')->whereNumber('user')->middleware('permission:user.akun_pelanggan.update')->name('reset-password');
        Route::put('/{user}/status', 'status')->whereNumber('user')->middleware('permission:user.akun_pelanggan.update')->name('status');
    });

    Route::controller(DashboardController::class)->group(function () {
        Route::get('/dashboard', 'index')->middleware('permission:dashboard.view')->name('dashboard');
        Route::get('/dashboard/pelanggan', 'pelanggan')->middleware('permission:dashboard.view')->name('dashboard.pelanggan');
        Route::post('/dashboard/perubahan-gateway/diperiksa', 'gatewayDiperiksa')->middleware('permission:dashboard.view')->name('dashboard.gateway-diperiksa');
        Route::get('/dashboard-cabang', 'cabang')->middleware('permission:dashboard_cabang.view')->name('dashboard-cabang');
        Route::get('/dashboard-cabang/{id}', 'cabangDetail')->middleware('permission:dashboard_cabang.view')->name('dashboard-cabang.detail');
        Route::get('/income-summary', 'income')->middleware('permission:income_summary.view')->name('income-summary');
    });

    Route::prefix('kelola-data')->name('kelola-data.')->controller(KelolaDataController::class)->group(function () {
        Route::get('/kartu-member', 'kartuMember')->middleware('permission:kelola_data.kartu_member.view')->name('kartu-member');
        Route::get('/pph', 'pph')->middleware('permission:kelola_data.pph.view')->name('pph');
    });

    // Notifikasi: WhatsApp per cabang (scan QR lewat wa-gateway) & template tagihan; user cabang hanya cabangnya (dicek di controller)
    Route::prefix('kelola-data/notifikasi')->name('kelola-data.notifikasi')->controller(NotifikasiController::class)->group(function () {
        Route::get('/', 'index')->middleware('permission:kelola_data.notifikasi.view')->name('');
        Route::get('/{lokasi}/whatsapp', 'status')->whereNumber('lokasi')->middleware(['permission:kelola_data.notifikasi.update', 'throttle:60,1'])->name('.status');
        Route::post('/{lokasi}/whatsapp', 'hubungkan')->whereNumber('lokasi')->middleware(['permission:kelola_data.notifikasi.update', 'throttle:10,1'])->name('.hubungkan');
        Route::delete('/{lokasi}/whatsapp', 'putuskan')->whereNumber('lokasi')->middleware(['permission:kelola_data.notifikasi.update', 'throttle:10,1'])->name('.putuskan');
        Route::post('/{lokasi}/whatsapp/uji', 'uji')->whereNumber('lokasi')->middleware(['permission:kelola_data.notifikasi.update', 'throttle:5,1'])->name('.uji');
        Route::put('/{lokasi}/template', 'simpanTemplate')->whereNumber('lokasi')->middleware('permission:kelola_data.notifikasi.update')->name('.template');
        Route::delete('/{lokasi}/template', 'hapusTemplate')->whereNumber('lokasi')->middleware('permission:kelola_data.notifikasi.update')->name('.template.hapus');
    });

    // Pengaturan pajak per cabang per bulan; mengubah tarif & bagi hasil hanya untuk user semua cabang (lihat grup semua_cabang)
    Route::get('/kelola-data/pajak', [PajakController::class, 'index'])->middleware('permission:kelola_data.pajak.view')->name('kelola-data.pajak');

    // Cabang & area (database). Cabang (Mitra Reseller / Retail) ditambahkan lewat menu Data Klien, dan bisa diubah/dihapus dari kedua menu
    Route::get('/kelola-data/cabang', [CabangController::class, 'index'])->middleware('permission:kelola_data.cabang.view')->name('kelola-data.cabang');
    Route::post('/cabang', [CabangController::class, 'store'])->middleware('permission:data_pelanggan.create')->name('cabang.store');
    Route::put('/cabang/{lokasi}', [CabangController::class, 'update'])->middleware('permission:kelola_data.cabang.update|data_pelanggan.update')->name('cabang.update');
    Route::delete('/cabang/{lokasi}', [CabangController::class, 'destroy'])->middleware('permission:kelola_data.cabang.delete|data_pelanggan.delete')->name('cabang.destroy');
    Route::get('/kelola-data/area', [AreaController::class, 'index'])->middleware('permission:kelola_data.area.view')->name('kelola-data.area');
    Route::post('/area', [AreaController::class, 'store'])->middleware('permission:kelola_data.area.create')->name('area.store');
    Route::put('/area/{area}', [AreaController::class, 'update'])->middleware('permission:kelola_data.area.update')->name('area.update');
    Route::delete('/area/{area}', [AreaController::class, 'destroy'])->middleware('permission:kelola_data.area.delete')->name('area.destroy');

    // Data pelanggan (database) — akun koneksi di Mikrotik & On/Off internet lewat isolir PPPoE
    // /pelanggan dipakai halaman informasi pelanggan (publik), jadi Data Pelanggan staf di /pelanggan/data
    Route::get('/pelanggan/data', [PelangganController::class, 'index'])->middleware('permission:pelanggan.data.view')->name('pelanggan.index');
    Route::get('/pelanggan/on', [PelangganController::class, 'index'])->defaults('status', 'on')->middleware('permission:pelanggan.on.view')->name('pelanggan.on');
    // Lunas / belum lunas dihitung dari pembayaran pada periode filter (default bulan berjalan)
    Route::get('/pelanggan/lunas', [PelangganController::class, 'index'])->defaults('status', 'lunas')->middleware('permission:pelanggan.lunas.view')->name('pelanggan.lunas');
    Route::get('/pelanggan/belum-lunas', [PelangganController::class, 'index'])->defaults('status', 'belum_lunas')->middleware('permission:pelanggan.belum_lunas.view')->name('pelanggan.belum-lunas');
    Route::get('/pelanggan/berhenti', [PelangganController::class, 'index'])->defaults('status', 'berhenti')->middleware('permission:pelanggan.berhenti.view')->name('pelanggan.berhenti');
    Route::get('/pelanggan/prorate', [PelangganController::class, 'index'])->defaults('status', 'prorate')->middleware('permission:pelanggan.prorate.view')->name('pelanggan.prorate');
    Route::get('/pelanggan/off', [PelangganController::class, 'index'])->defaults('status', 'off')->middleware('permission:pelanggan.off.view')->name('pelanggan.off');
    // Import Excel pelanggan pindahan (router tidak disentuh); simpan dipanggil berulang per beberapa baris
    Route::prefix('/pelanggan/import')->name('pelanggan.import.')->middleware('permission:pelanggan.data.import')->controller(ImportPelangganController::class)->group(function () {
        Route::get('/template', 'template')->middleware('throttle:20,1')->name('template');
        Route::post('/pratinjau', 'pratinjau')->middleware('throttle:10,1')->name('pratinjau');
        Route::post('/simpan', 'simpan')->middleware('throttle:240,1')->name('simpan');
    });
    Route::post('/pelanggan', [PelangganController::class, 'store'])->middleware('permission:pelanggan.data.create')->name('pelanggan.store');
    Route::put('/pelanggan/{pelanggan}', [PelangganController::class, 'update'])->middleware('permission:pelanggan.data.update')->name('pelanggan.update');
    Route::delete('/pelanggan/{pelanggan}', [PelangganController::class, 'destroy'])->middleware('permission:pelanggan.data.delete')->name('pelanggan.destroy');
    Route::post('/pelanggan/{pelanggan}/bayar', [PembayaranController::class, 'store'])->middleware('permission:pelanggan.pembayaran.create')->name('pelanggan.bayar');
    Route::post('/pembayaran/massal', [PembayaranController::class, 'massal'])->middleware('permission:pelanggan.pembayaran.create')->name('pembayaran.massal');
    // Kirim tagihan via WhatsApp cabang pelanggan (ikon lonceng di Pelanggan Belum Lunas)
    Route::get('/pelanggan/{pelanggan}/tagihan-wa', [TagihanWaController::class, 'pratinjau'])->middleware('permission:pelanggan.belum_lunas.update')->name('pelanggan.tagihan-wa');
    Route::post('/pelanggan/{pelanggan}/tagihan-wa', [TagihanWaController::class, 'kirim'])->middleware(['permission:pelanggan.belum_lunas.update', 'throttle:30,1'])->name('pelanggan.tagihan-wa.kirim');
    Route::get('/pelanggan/{pelanggan}/tagihan', [PembayaranController::class, 'tagihan'])->middleware('permission:pelanggan.belum_lunas.view|pelanggan.prorate.view')->name('pelanggan.tagihan');
    Route::get('/pelanggan/{pelanggan}/pembayaran', [PembayaranController::class, 'index'])->middleware('permission:pelanggan.pembayaran.view')->name('pelanggan.pembayaran');
    Route::get('/pembayaran/{pembayaran}/kwitansi', [PembayaranController::class, 'kwitansi'])->middleware('permission:pelanggan.pembayaran.view')->name('pembayaran.kwitansi');
    Route::put('/pembayaran/{pembayaran}', [PembayaranController::class, 'update'])->middleware('permission:pelanggan.pembayaran.update')->name('pembayaran.update');
    Route::delete('/pembayaran/{pembayaran}', [PembayaranController::class, 'destroy'])->middleware('permission:pelanggan.pembayaran.delete')->name('pembayaran.destroy');

    // Rekening tujuan transfer (pilihan metode pembayaran)
    Route::get('/kelola-data/rekening', [RekeningController::class, 'index'])->middleware('permission:kelola_data.rekening.view')->name('kelola-data.rekening');
    Route::post('/rekening', [RekeningController::class, 'store'])->middleware('permission:kelola_data.rekening.create')->name('rekening.store');
    Route::put('/rekening/{rekening}', [RekeningController::class, 'update'])->middleware('permission:kelola_data.rekening.update')->name('rekening.update');
    Route::delete('/rekening/{rekening}', [RekeningController::class, 'destroy'])->middleware('permission:kelola_data.rekening.delete')->name('rekening.destroy');

    // Paket langganan (database) — profile paket bisa disinkronkan ke Mikrotik
    Route::get('/kelola-data/paket', [PaketController::class, 'index'])->middleware('permission:kelola_data.paket.view')->name('kelola-data.paket');
    Route::post('/paket', [PaketController::class, 'store'])->middleware('permission:kelola_data.paket.create')->name('paket.store');
    Route::put('/paket/{paket}', [PaketController::class, 'update'])->middleware('permission:kelola_data.paket.update')->name('paket.update');
    Route::delete('/paket/{paket}', [PaketController::class, 'destroy'])->middleware('permission:kelola_data.paket.delete')->name('paket.destroy');

    // Aksi yang langsung menghubungi router dibatasi frekuensinya (lihat AppServiceProvider)
    Route::middleware('throttle:mikrotik')->group(function () {
        // On/Off pelanggan yang dicentang, dipanggil berulang per beberapa pelanggan (lihat PelangganController::ON_OFF_PER_PERMINTAAN)
        Route::post('/pelanggan/isolir-massal', [PelangganController::class, 'onOffMassal'])->defaults('aksi', 'isolir')->middleware('permission:pelanggan.on.update')->name('pelanggan.isolir-massal');
        Route::post('/pelanggan/aktifkan-massal', [PelangganController::class, 'onOffMassal'])->defaults('aksi', 'aktifkan')->middleware('permission:pelanggan.off.update')->name('pelanggan.aktifkan-massal');
        Route::post('/pelanggan/{pelanggan}/isolir', [PelangganController::class, 'isolir'])->middleware('permission:pelanggan.on.update')->name('pelanggan.isolir');
        Route::post('/pelanggan/{pelanggan}/aktifkan', [PelangganController::class, 'aktifkan'])->middleware('permission:pelanggan.off.update')->name('pelanggan.aktifkan');
        Route::get('/pelanggan/akun-router/{router}', [PelangganController::class, 'akunRouter'])->middleware('permission:pelanggan.data.create|pelanggan.data.update')->name('pelanggan.akun-router');
        Route::get('/pelanggan/ip-router/{router}', [PelangganController::class, 'ipRouter'])->middleware('permission:pelanggan.data.create|pelanggan.data.update')->name('pelanggan.ip-router');
        Route::post('/paket/{paket}/sinkron', [PaketController::class, 'sinkron'])->middleware('permission:kelola_data.paket.update')->name('paket.sinkron');
        Route::get('/paket/profile-router/{router}', [PaketController::class, 'profileRouter'])->middleware('permission:kelola_data.paket.create|kelola_data.paket.update')->name('paket.profile-router');
        // Daftar profile dipakai saat menyalakan pelanggan yang profile asalnya tidak diketahui
        Route::get('/mikrotik/router/{router}/profiles', [RouterController::class, 'profiles'])->middleware('permission:pelanggan.off.update|kelola_data.router.view')->name('mikrotik.router.profiles');
    });

    Route::prefix('transaksi')->name('transaksi.')->controller(TransaksiController::class)->group(function () {
        Route::get('/penarikan-saldo', 'penarikan')->middleware('permission:transaksi.penarikan.view')->name('penarikan');
        Route::post('/penarikan-saldo', 'ajukanPenarikan')->middleware('permission:transaksi.penarikan.create')->name('penarikan.store');
        Route::get('/penarikan-saldo/{penarikan}/bukti', 'buktiPenarikan')->middleware('permission:transaksi.penarikan.view')->name('penarikan.bukti');
        Route::get('/setor-kewajiban', 'setor')->middleware('permission:transaksi.setor.view')->name('setor');
        Route::get('/setor-kewajiban/{setoran}/bukti', 'buktiSetoran')->middleware('permission:transaksi.setor.view')->name('setor.bukti');
        Route::get('/pengeluaran', 'pengeluaran')->middleware('permission:transaksi.pengeluaran.view')->name('pengeluaran');
    });

    // Laporan per tipe pelanggan; korporat & instansi pemerintah ada di grup semua_cabang
    Route::prefix('laporan')->controller(LaporanController::class)->group(function () {
        Route::get('/', 'semua')->middleware('permission:laporan.view')->name('laporan');
        Route::get('/mitra', 'mitra')->middleware('permission:laporan.mitra.view')->name('laporan.mitra');
        Route::get('/shafa-net', 'shafanet')->middleware('permission:laporan.shafanet.view')->name('laporan.shafanet');
    });

    // Payment gateway diatur sendiri dari aplikasi; aturan pemilik & konfirmasi password di PaymentGatewayController
    Route::prefix('payment-gateway')->controller(PaymentGatewayController::class)->group(function () {
        Route::get('/', 'index')->middleware('permission:payment_gateway.view')->name('payment-gateway');
        Route::middleware('throttle:payment-gateway')->group(function () {
            Route::post('/', 'store')->middleware('permission:payment_gateway.create')->name('payment-gateway.store');
            Route::put('/{gateway}', 'update')->middleware('permission:payment_gateway.update')->name('payment-gateway.update');
            Route::delete('/{gateway}', 'destroy')->middleware('permission:payment_gateway.delete')->name('payment-gateway.destroy');
            Route::post('/{gateway}/uji', 'uji')->middleware('permission:payment_gateway.view')->name('payment-gateway.uji');
            Route::post('/{gateway}/utama', 'utama')->middleware('permission:payment_gateway.update')->name('payment-gateway.utama');
        });
    });

    Route::controller(SistemController::class)->group(function () {
        Route::get('/logs', 'logs')->middleware('permission:logs.view')->name('logs');
    });

    // Router memakai database + koneksi Mikrotik sungguhan; data router dibatasi per cabang di controller
    Route::get('/kelola-data/router', [RouterController::class, 'index'])->middleware('permission:kelola_data.router.view')->name('kelola-data.router');
    Route::prefix('mikrotik')->name('mikrotik.')->group(function () {
        Route::post('/router', [RouterController::class, 'store'])->middleware('permission:kelola_data.router.create')->name('router.store');
        Route::put('/router/{router}', [RouterController::class, 'update'])->middleware('permission:kelola_data.router.update')->name('router.update');
        Route::delete('/router/{router}', [RouterController::class, 'destroy'])->middleware('permission:kelola_data.router.delete')->name('router.destroy');
        Route::post('/router/{router}/test', [RouterController::class, 'test'])->middleware(['permission:kelola_data.router.view', 'throttle:mikrotik'])->name('router.test');
    });

    // Menu global (tidak terikat cabang): hanya untuk user semua cabang
    Route::middleware('semua_cabang')->group(function () {
        Route::get('/laporan/dashboard', [LaporanController::class, 'dashboard'])->middleware('permission:laporan.dashboard.view')->name('laporan.dashboard');
        Route::get('/laporan/korporat', [LaporanController::class, 'korporat'])->middleware('permission:laporan.korporat.view')->name('laporan.korporat');
        Route::get('/laporan/pemerintah', [LaporanController::class, 'pemerintah'])->middleware('permission:laporan.pemerintah.view')->name('laporan.pemerintah');

        // Data Klien semua tipe; korporat & instansi pemerintah memuat NIK dan dokumen identitas
        Route::prefix('data-pelanggan')->name('data-pelanggan.')->controller(DataPelangganController::class)->group(function () {
            Route::get('/', 'index')->middleware('permission:data_pelanggan.view')->name('index');
            Route::post('/instansi', 'store')->middleware('permission:data_pelanggan.create')->name('instansi.store');
            // Multipart (upload dokumen): dikirim sebagai POST dengan _method=PUT
            Route::put('/instansi/{instansi}', 'update')->middleware('permission:data_pelanggan.update')->name('instansi.update');
            Route::delete('/instansi/{instansi}', 'destroy')->middleware('permission:data_pelanggan.delete')->name('instansi.destroy');
            Route::get('/instansi/{instansi}/dokumen/{jenis}', 'dokumen')->whereIn('jenis', ['ktp', 'npwp'])->middleware('permission:data_pelanggan.view')->name('instansi.dokumen');
        });

        // Branch marketing (tim sales internal); dipilih saat menambah Data Klien
        Route::prefix('kelola-data/branch')->name('kelola-data.branch')->controller(BranchController::class)->group(function () {
            Route::get('/', 'index')->middleware('permission:kelola_data.branch.view');
            Route::post('/', 'store')->middleware('permission:kelola_data.branch.create')->name('.store');
            Route::put('/{branch}', 'update')->whereNumber('branch')->middleware('permission:kelola_data.branch.update')->name('.update');
            Route::delete('/{branch}', 'destroy')->whereNumber('branch')->middleware('permission:kelola_data.branch.delete')->name('.destroy');
        });

        // Pembayaran Masuk (setoran mitra) hanya diinput / dibatalkan user pusat; mitra hanya melihat setoran cabangnya
        Route::post('/transaksi/setor-kewajiban', [TransaksiController::class, 'simpanSetoran'])->middleware('permission:transaksi.setor.create')->name('transaksi.setor.store');
        Route::delete('/transaksi/setor-kewajiban/{setoran}', [TransaksiController::class, 'hapusSetoran'])->middleware('permission:transaksi.setor.delete')->name('transaksi.setor.destroy');
        // Pembayaran Masuk dari korporat & instansi pemerintah (menu yang sama dengan setoran mitra)
        Route::post('/transaksi/setor-kewajiban/instansi', [TransaksiController::class, 'simpanPembayaranInstansi'])->middleware('permission:transaksi.setor.create')->name('transaksi.setor.instansi.store');
        Route::delete('/transaksi/setor-kewajiban/instansi/{pembayaran}', [TransaksiController::class, 'hapusPembayaranInstansi'])->middleware('permission:transaksi.setor.delete')->name('transaksi.setor.instansi.destroy');

        // Persetujuan penarikan saldo: user cabang (mitra) tidak boleh menyetujui penarikannya sendiri
        Route::prefix('transaksi/penarikan-saldo/{penarikan}')->name('transaksi.penarikan.')->controller(TransaksiController::class)
            ->middleware('permission:transaksi.penarikan.approve')->group(function () {
                Route::post('/setujui', 'setujuiPenarikan')->name('setujui');
                Route::post('/tolak', 'tolakPenarikan')->name('tolak');
            });

        // Bagi hasil menentukan setoran cabang, jadi user cabang tidak boleh mengubah tarifnya sendiri
        Route::put('/pajak/{lokasi}', [PajakController::class, 'update'])->middleware('permission:kelola_data.pajak.update')->name('pajak.update');

        // Template script isolir (Static/PPPoE/Hotspot) + isi halaman isolir
        Route::get('/kelola-data/template-isolir', [IsolirController::class, 'index'])->middleware('permission:kelola_data.template_isolir.view')->name('kelola-data.template-isolir');
        Route::put('/isolir/pengaturan', [IsolirController::class, 'simpanPengaturan'])->middleware('permission:kelola_data.template_isolir.update')->name('isolir.pengaturan');
        Route::post('/isolir/script', [IsolirController::class, 'script'])->middleware('permission:kelola_data.template_isolir.view')->name('isolir.script');

        // Auto isolir: jadwal isolir otomatis pelanggan lewat jatuh tempo (prosesnya perintah isolir:otomatis)
        Route::get('/kelola-data/auto-isolir', [AutoIsolirController::class, 'index'])->middleware('permission:kelola_data.auto_isolir.view')->name('kelola-data.auto-isolir');
        Route::put('/kelola-data/auto-isolir', [AutoIsolirController::class, 'update'])->middleware('permission:kelola_data.auto_isolir.update')->name('kelola-data.auto-isolir.update');

        // Tunnel memakai database + FreeRADIUS
        Route::get('/kelola-data/tunnel', [TunnelController::class, 'index'])->middleware('permission:kelola_data.tunnel.view')->name('kelola-data.tunnel');
        Route::post('/mikrotik/tunnel', [TunnelController::class, 'store'])->middleware('permission:kelola_data.tunnel.create')->name('mikrotik.tunnel.store');
        Route::put('/mikrotik/tunnel/{tunnel}', [TunnelController::class, 'update'])->middleware('permission:kelola_data.tunnel.update')->name('mikrotik.tunnel.update');
        Route::delete('/mikrotik/tunnel/{tunnel}', [TunnelController::class, 'destroy'])->middleware('permission:kelola_data.tunnel.delete')->name('mikrotik.tunnel.destroy');
        // POST: password user API ikut dikirim, jangan sampai tercatat di URL/log. Script memuat password tunnel → butuh izin ubah
        Route::post('/mikrotik/tunnel/{tunnel}/script', [TunnelController::class, 'script'])->middleware('permission:kelola_data.tunnel.update')->name('mikrotik.tunnel.script');

        // Akun user (role & cabang) dan matriks hak akses per role
        Route::get('/user/manajemen', [UserController::class, 'index'])->middleware('permission:user.manajemen.view')->name('user.manajemen');
        Route::post('/user', [UserController::class, 'store'])->middleware('permission:user.manajemen.create')->name('user.store');
        Route::put('/user/{user}', [UserController::class, 'update'])->whereNumber('user')->middleware('permission:user.manajemen.update')->name('user.update');
        Route::put('/user/{user}/status', [UserController::class, 'status'])->whereNumber('user')->middleware('permission:user.manajemen.update')->name('user.status');

        Route::get('/user/hak-akses', [HakAksesController::class, 'index'])->middleware('permission:user.hak_akses.view')->name('user.hak-akses');
        Route::post('/user/role', [HakAksesController::class, 'store'])->middleware('permission:user.hak_akses.create')->name('role.store');
        Route::put('/user/role/{role}', [HakAksesController::class, 'update'])->middleware('permission:user.hak_akses.update')->name('role.update');
        Route::delete('/user/role/{role}', [HakAksesController::class, 'destroy'])->middleware('permission:user.hak_akses.delete')->name('role.destroy');
    });
});
