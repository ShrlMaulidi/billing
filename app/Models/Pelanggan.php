<?php

namespace App\Models;

use App\Support\NomorHp;
use App\Support\TercatatAudit;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * Pelanggan. Akun koneksi di router: username_pppoe untuk PPPoE & Hotspot, ip_address untuk Static,
 * mac_address untuk IP Binding.
 */
#[Table('pelanggan')]
#[Fillable([
    'id_pelanggan', 'nama', 'tlp', 'nik', 'alamat', 'jns_tagihan', 'skema_tagihan', 'id_lokasi', 'id_area', 'id_paket', 'router_id', 'jns_koneksi',
    'username_pppoe', 'ip_address', 'mac_address', 'tgl_registrasi', 'tgl_jatuh_tempo', 'tagihan_mulai', 'ppn', 'sales_id',
    'status', 'status_langganan', 'profile_asal', 'isolir_at',
])]
class Pelanggan extends Model
{
    use TercatatAudit;

    /** Nama modul & jenis data di menu Logs (jejak audit). */
    public const MODUL_AUDIT = 'Pelanggan';

    public const JENIS_AUDIT = 'pelanggan';

    public const KONEKSI = ['pppoe' => 'PPPoE', 'hotspot' => 'Hotspot', 'static' => 'Static', 'ip_binding' => 'IP Binding'];

    public const SKEMA_TAGIHAN = ['full' => 'Tagihan Full', 'prorate' => 'Prorate'];

    /** Jatuh tempo tanggal 1–27 agar selalu ada di setiap bulan, termasuk Februari. */
    public const JATUH_TEMPO_MAKS = 27;

    protected function casts(): array
    {
        return [
            'tgl_registrasi' => 'date:Y-m-d',
            'tgl_jatuh_tempo' => 'integer',
            'tagihan_mulai' => 'date:Y-m-d',
            'ppn' => 'boolean',
            'isolir_at' => 'datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    public function paket(): BelongsTo
    {
        return $this->belongsTo(Paket::class, 'id_paket');
    }

    public function lokasi(): BelongsTo
    {
        return $this->belongsTo(Lokasi::class, 'id_lokasi');
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class, 'id_area');
    }

    public function sales(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_id');
    }

    /** Akun login pelanggan (role Pelanggan), dibuat otomatis lewat App\Services\AkunPelanggan. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function pembayaran(): HasMany
    {
        return $this->hasMany(Pembayaran::class);
    }

    /**
     * Saring kasar nomor HP: 9 digit terakhir, setelah pemisah spasi/-/. dibuang. Hasilnya dicocokkan persis lagi dengan
     * NomorHp::normalkan, karena 0812…, 62812…, dan +62 812-… dianggap nomor yang sama.
     */
    #[Scope]
    protected function nomorHpMirip(Builder $query, string $tlp): void
    {
        $query->whereRaw("REPLACE(REPLACE(REPLACE(tlp, '-', ''), ' ', ''), '.', '') LIKE ?", ['%'.substr(NomorHp::normalkan($tlp), -9)]);
    }

    /** Pelanggan aktif yang sudah membayar tagihan yang muncul di bulan tagihan (Y-m-01). */
    #[Scope]
    protected function lunas(Builder $query, string $bulanTagihan): void
    {
        $this->perJenisTagihan($query, $bulanTagihan, fn ($q, $pemakaian) => $q->whereHas('pembayaran', fn ($p) => $p->where('periode', $pemakaian)));
    }

    /** Pelanggan aktif berpaket berbayar yang tagihannya sudah muncul di bulan tagihan tetapi belum dibayar. */
    #[Scope]
    protected function belumLunas(Builder $query, string $bulanTagihan): void
    {
        $query->whereHas('paket', fn ($q) => $q->where('harga', '>', 0));
        $this->perJenisTagihan($query, $bulanTagihan, fn ($q, $pemakaian) => $q
            ->where(fn ($q) => $q->whereNull('tgl_registrasi')->orWhere('tgl_registrasi', '<', Carbon::parse($pemakaian)->addMonth()->toDateString()))
            ->where(fn ($q) => $q->whereNull('tagihan_mulai')->orWhere('tagihan_mulai', '<=', $pemakaian))
            ->whereDoesntHave('pembayaran', fn ($p) => $p->where('periode', $pemakaian)));
    }

    /**
     * Prabayar ditagih untuk pemakaian bulan itu, pascabayar untuk pemakaian bulan sebelumnya.
     *
     * @param  callable(Builder, string): mixed  $kondisi  menerima query & periode pemakaian
     */
    private function perJenisTagihan(Builder $query, string $bulanTagihan, callable $kondisi): void
    {
        $query->where('status', 'aktif')->where(fn ($q) => $q
            ->where(fn ($q) => $kondisi($q->where('jns_tagihan', '!=', 'pascabayar'), $bulanTagihan))
            ->orWhere(fn ($q) => $kondisi($q->where('jns_tagihan', 'pascabayar'), Carbon::parse($bulanTagihan)->subMonth()->format('Y-m-d'))));
    }

    /** Periode pemakaian (Y-m-01) yang ditagih pada bulan tagihan sesuai jenis tagihan pelanggan. */
    public function periodePemakaian(string $bulanTagihan): string
    {
        return $this->jns_tagihan === 'pascabayar' ? Carbon::parse($bulanTagihan)->subMonth()->format('Y-m-d') : $bulanTagihan;
    }

    /**
     * Periode pemakaian (Y-m-01) ditagih di billing ini: sejak bulan registrasi, dan untuk pelanggan pindahan (Import Excel)
     * sejak tagihan_mulai karena pemakaian sebelumnya sudah dibayar di sistem lama. Aturan sama dengan scope belumLunas.
     */
    public function ditagihUntuk(string $pemakaian): bool
    {
        if ($this->tgl_registrasi && $this->tgl_registrasi->toDateString() >= Carbon::parse($pemakaian)->addMonth()->toDateString()) {
            return false;
        }

        return ! $this->tagihan_mulai || $this->tagihan_mulai->toDateString() <= $pemakaian;
    }

    /**
     * Jumlah hari prorate (tanggal registrasi s/d akhir bulan, inklusif); null bila skema full, registrasi tanggal 1,
     * atau bulan registrasi sudah dibayar di sistem lama (pelanggan pindahan).
     */
    public function hariProrate(): ?int
    {
        if ($this->skema_tagihan !== 'prorate' || ! $this->tgl_registrasi || $this->tgl_registrasi->day === 1
            || ! $this->ditagihUntuk($this->tgl_registrasi->format('Y-m-01'))) {
            return null;
        }

        return $this->tgl_registrasi->daysInMonth - $this->tgl_registrasi->day + 1;
    }

    /** Periode pemakaian yang ditagih prorate (bulan registrasi), null bila tidak ada prorate. */
    public function periodeProrate(): ?string
    {
        return $this->hariProrate() ? $this->tgl_registrasi->format('Y-m-01') : null;
    }

    /** Tanggal tagihan prorate muncul: prabayar saat registrasi, pascabayar tanggal 1 bulan berikutnya. */
    public function prorateMuncul(): ?string
    {
        if (! $this->periodeProrate()) {
            return null;
        }

        return $this->jns_tagihan === 'pascabayar'
            ? $this->tgl_registrasi->copy()->startOfMonth()->addMonth()->toDateString()
            : $this->tgl_registrasi->toDateString();
    }

    /**
     * Nominal tagihan satu periode pemakaian: prorate (dibulatkan ke ribuan ke atas, tidak melebihi harga paket)
     * untuk bulan registrasi pelanggan berskema prorate, selain itu harga paket. Muat relasi paket lebih dulu.
     */
    public function tagihanUntuk(string $periode): ?int
    {
        $harga = $this->paket?->harga;
        $hari = $this->hariProrate();
        if ($harga === null || ! $hari || $periode !== $this->periodeProrate()) {
            return $harga;
        }

        return (int) min($harga, ceil($harga * $hari / $this->tgl_registrasi->daysInMonth / 1000) * 1000);
    }

    /**
     * Isi invoice untuk satu bulan tagihan (Y-m-01): pemakaian bulan itu (prabayar) atau bulan sebelumnya (pascabayar),
     * nominal penuh/prorate, dan jatuh tempo. Dipakai invoice dashboard & cek tagihan publik. Muat relasi paket lebih dulu.
     *
     * @return array{no_tagihan: string, nama_paket: ?string, harga_paket: ?int, periode_pembayaran: string, periode: string, nominal: ?int, is_prorate: bool, hari_prorate: ?string, jatuh_tempo: ?string}
     */
    public function invoice(string $bulanTagihan): array
    {
        $awal = Carbon::parse($bulanTagihan);
        $periode = $this->periodePemakaian($bulanTagihan);
        $prorate = $periode === $this->periodeProrate();

        return [
            'no_tagihan' => sprintf('TGH%s-%05d', $awal->format('Ym'), $this->id),
            'nama_paket' => $this->paket?->nama_paket,
            'harga_paket' => $this->paket?->harga,
            'periode_pembayaran' => $bulanTagihan,
            'periode' => $periode,
            'nominal' => $this->tagihanUntuk($periode),
            'is_prorate' => $prorate,
            'hari_prorate' => $prorate ? "{$this->hariProrate()}/{$this->tgl_registrasi->daysInMonth}" : null,
            // Jatuh tempo lama di atas tanggal 27 dipotong ke akhir bulan
            'jatuh_tempo' => $this->tgl_jatuh_tempo ? $awal->copy()->day(min($this->tgl_jatuh_tempo, $awal->daysInMonth))->toDateString() : null,
        ];
    }

    /**
     * Invoice yang sudah muncul tetapi belum dibayar dalam beberapa bulan tagihan terakhir (aturan sama dengan scope belumLunas).
     * Muat relasi paket & pembayaran lebih dulu.
     *
     * @return list<array<string, mixed>> isi invoice(), bulan terlama dulu
     */
    public function tagihanBelumDibayar(int $jumlahBulan = 12): array
    {
        if ($this->status !== 'aktif' || ! $this->paket || $this->paket->harga <= 0) {
            return [];
        }
        $dibayar = $this->pembayaran->pluck('periode')->all();
        $hasil = [];
        foreach (range($jumlahBulan - 1, 0) as $mundur) {
            $bulanTagihan = today()->startOfMonth()->subMonths($mundur)->format('Y-m-d');
            $pemakaian = $this->periodePemakaian($bulanTagihan);
            // Tagihan baru muncul untuk pemakaian sejak bulan registrasi (pelanggan pindahan: sejak tagihan_mulai)
            if (! $this->ditagihUntuk($pemakaian)) {
                continue;
            }
            if (! in_array($pemakaian, $dibayar, true)) {
                $hasil[] = $this->invoice($bulanTagihan);
            }
        }

        return $hasil;
    }

    /** Tagihan prorate sudah muncul tetapi belum dibayar. Muat relasi pembayaran lebih dulu. */
    public function prorateBelumDibayar(): bool
    {
        $periode = $this->periodeProrate();

        return $periode !== null && $this->status === 'aktif' && $this->prorateMuncul() <= today()->toDateString()
            && ! $this->pembayaran->contains('periode', $periode);
    }

    /** Identitas akun di router sesuai jenis koneksi (username, IP, atau MAC). */
    public function akunKoneksi(): ?string
    {
        return match ($this->jns_koneksi) {
            'static' => $this->ip_address,
            'ip_binding' => $this->mac_address,
            default => $this->username_pppoe,
        };
    }

    /**
     * Baris tabel pelanggan di halaman. Muat relasi lokasi & paket lebih dulu agar tidak N+1.
     * Relasi lokasi/area & timestamp tidak dikirim (halaman memakai nama yang sudah diratakan); relasi router tetap
     * karena halaman Pelanggan memakai nama router & profile isolirnya.
     *
     * @return array<string, mixed>
     */
    /**
     * Link Cek Tagihan bertanda tangan untuk pelanggan ini (isi QR kartu member & link di pesan WhatsApp). Permanen karena
     * kartu dicetak; tanda tangan relatif agar tetap sah di balik proxy/Cloudflare.
     */
    public function linkCekTagihan(): string
    {
        return url(URL::signedRoute('cek-tagihan.kartu', ['pelanggan' => $this->id], absolute: false));
    }

    public function toBaris(): array
    {
        return [
            ...Arr::except($this->toArray(), ['lokasi', 'area', 'created_at', 'updated_at']),
            'cabang' => $this->lokasi?->nama_lokasi ?? '-',
            'paket' => $this->paket?->nama_paket ?? '-',
            'harga' => $this->paket?->harga,
        ];
    }
}
