<?php

namespace App\Support;

/**
 * Template script isolir MikroTik (RouterOS v6 & v7) untuk metode Static, PPPoE, dan Hotspot.
 *
 * Pelanggan isolir = IP di address-list ISOLIR (PPPoE/Hotspot otomatis lewat profile isolir, Static manual).
 * HTTP diarahkan lewat web proxy ke halaman isolir billing; lalu lintas lain diblokir kecuali DNS
 * dan alamat di ISOLIR-ALLOW. Comment tiap aturan = TAG + keterangan fungsinya (mis. "isolir-mss: izinkan DNS (UDP)")
 * agar mudah dipahami di Winbox. Aturan lama dicari dengan awalan TAG, jadi aman di-paste ulang, termasuk di atas
 * script versi lama yang comment-nya persis TAG.
 */
class IsolirScript
{
    private const TAG = 'isolir-mss';

    /** Cari semua aturan buatan template: comment diawali TAG. */
    private const CARI = 'find where comment~"^'.self::TAG.'"';

    /**
     * @param  array{profile: string, jaringan: string, port_proxy: int, url_isolir: string, alamat_izin: array<int, string>}  $opsi
     */
    public function __construct(private array $opsi) {}

    /** @return array{static: string, pppoe: string, hotspot: string} */
    public function semua(): array
    {
        return ['static' => $this->statik(), 'pppoe' => $this->pppoe(), 'hotspot' => $this->hotspot()];
    }

    public function statik(): string
    {
        return $this->gabung([
            ...$this->judul('Static (IP statis)'),
            ...$this->dasar(),
            '',
            '# 5. Isolir pelanggan statis: tambahkan IP-nya ke address-list ISOLIR. Aktifkan kembali = hapus dari list.',
            '# /ip firewall address-list add list=ISOLIR address=IP_PELANGGAN comment="NAMA_PELANGGAN"',
            '# /ip firewall address-list remove [find list=ISOLIR address=IP_PELANGGAN]',
        ]);
    }

    public function pppoe(): string
    {
        [$gateway, $range, $cidr] = $this->jaringan();
        $profile = $this->q($this->opsi['profile']);

        return $this->gabung([
            ...$this->judul('PPPoE'),
            ...$this->dasar(),
            '',
            '# 5. IP pool & PPP profile isolir (nama profile = "Profile Isolir" di menu Router billing)',
            $this->upsert('/ip pool', $profile, "ranges=$range"),
            $this->upsert('/ppp profile', $profile, "local-address=$gateway remote-address=$profile address-list=ISOLIR"),
            $this->masquerade($cidr),
        ]);
    }

    public function hotspot(): string
    {
        [, $range, $cidr] = $this->jaringan();
        $profile = $this->q($this->opsi['profile']);

        return $this->gabung([
            ...$this->judul('Hotspot'),
            ...$this->dasar(),
            '',
            '# 5. IP pool & Hotspot user profile isolir; pindahkan user hotspot ke profile ini untuk mengisolir',
            $this->upsert('/ip pool', $profile, "ranges=$range"),
            $this->upsert('/ip hotspot user profile', $profile, "address-pool=$profile address-list=ISOLIR"),
            $this->masquerade($cidr),
        ]);
    }

    /** NAT agar jaringan pool isolir tetap bisa keluar ke billing dan DNS. */
    private function masquerade(string $cidr): string
    {
        return "/ip firewall nat add chain=srcnat src-address=$cidr action=masquerade {$this->komentar('masquerade jaringan isolir')}";
    }

    /** @return array<int, string> */
    private function judul(string $metode): array
    {
        return [
            "# ===== Template isolir MSS - $metode =====",
            '# Paste di New Terminal MikroTik. Aman di-paste ulang (aturan lama yang comment-nya diawali "'.self::TAG.'" dihapus dulu).',
            '# Halaman isolir: '.$this->opsi['url_isolir'],
            '',
        ];
    }

    /**
     * Bagian yang sama untuk semua metode: alamat yang diizinkan, web proxy, redirect HTTP, dan blokir.
     *
     * @return array<int, string>
     */
    private function dasar(): array
    {
        $port = $this->opsi['port_proxy'];
        $hostBilling = parse_url($this->opsi['url_isolir'], PHP_URL_HOST);
        // Tujuan redirect ditulis tanpa skema: RouterOS v6 & v7 menambahkan http:// sendiri
        // (https://host/isolir di v7 menjadi http://https//host/isolir)
        $tujuan = preg_replace('#^https?://#', '', $this->opsi['url_isolir']);
        $cari = self::CARI;

        $izin = array_map(
            $this->izinkan(...),
            array_values(array_unique([$hostBilling, ...$this->opsi['alamat_izin']])),
        );
        // Urutan akhir di firewall: accept izin & DNS → reject TCP → drop sisanya; proxy hanya untuk pelanggan isolir
        $blokir = [
            ['chain=forward src-address-list=ISOLIR dst-address-list=ISOLIR-ALLOW action=accept', 'izinkan billing dan alamat tambahan'],
            ['chain=forward src-address-list=ISOLIR protocol=udp dst-port=53 action=accept', 'izinkan DNS (UDP)'],
            ['chain=forward src-address-list=ISOLIR protocol=tcp dst-port=53 action=accept', 'izinkan DNS (TCP)'],
            ['chain=forward src-address-list=ISOLIR protocol=tcp action=reject reject-with=tcp-reset', 'tolak TCP lain (HTTPS, aplikasi, game)'],
            ['chain=forward src-address-list=ISOLIR action=drop', 'blokir sisa lalu lintas'],
            ["chain=input src-address-list=ISOLIR protocol=tcp dst-port=$port action=accept", 'pelanggan isolir boleh ke web proxy'],
            ["chain=input protocol=tcp dst-port=$port action=drop", 'tutup web proxy dari luar'],
        ];

        return [
            '# 1. Alamat yang tetap boleh diakses pelanggan isolir (billing + tambahan)',
            "/ip firewall address-list remove [$cari]",
            ...$izin,
            '',
            '# 2. Web proxy: semua halaman HTTP diarahkan ke halaman isolir',
            "/ip proxy set enabled=yes port=$port",
            "/ip proxy access remove [$cari]",
            "/ip proxy access add dst-host={$this->q($hostBilling)} action=allow {$this->komentar('halaman billing boleh dibuka')}",
            $this->perVersi(
                v6: "/ip proxy access add action=deny redirect-to={$this->q($tujuan)} {$this->komentar('arahkan ke halaman isolir')}",
                v7: "/ip proxy access add action=redirect action-data={$this->q($tujuan)} {$this->komentar('arahkan ke halaman isolir')}",
            ),
            $this->keAtas('/ip proxy access'),
            '',
            '# 3. Arahkan HTTP pelanggan isolir ke web proxy',
            "/ip firewall nat remove [$cari]",
            $this->diAtas(
                '/ip firewall nat',
                "chain=dstnat src-address-list=ISOLIR dst-address-list=!ISOLIR-ALLOW protocol=tcp dst-port=80 action=redirect to-ports=$port",
                'HTTP pelanggan isolir ke web proxy',
            ),
            '',
            '# 4. Blokir akses lain pelanggan isolir (HTTPS, aplikasi, game) kecuali DNS & alamat yang diizinkan',
            "/ip firewall filter remove [$cari]",
            // Tiap aturan disisipkan paling atas, jadi ditulis terbalik agar urutan akhirnya sesuai $blokir
            ...array_map(fn (array $baris) => $this->diAtas('/ip firewall filter', ...$baris), array_reverse($blokir)),
        ];
    }

    /**
     * Tambah alamat ke ISOLIR-ALLOW. IP/prefix ditulis langsung. Domain dicoba apa adanya (RouterOS 6.36+ me-resolve
     * sendiri dan mengikuti perubahan IP); RouterOS lama hanya menerima IP dan menolaknya ("value of address expects
     * range of ip addresses"), jadi domain di-resolve sekali saat paste lewat :resolve. Domain disimpan di variabel
     * agar penolakan terjadi saat dijalankan dan bisa ditangkap on-error.
     */
    private function izinkan(string $alamat): string
    {
        $add = fn (string $nilai, string $keterangan) => "/ip firewall address-list add list=ISOLIR-ALLOW address=$nilai {$this->komentar($keterangan)}";

        if (preg_match('#^\d{1,3}(\.\d{1,3}){3}(/\d{1,2})?$#', $alamat)) {
            return $add($this->q($alamat), 'boleh diakses saat isolir');
        }

        return "{ :local a {$this->q($alamat)}; :do { {$add('$a', 'boleh diakses saat isolir')} }"
            ." on-error={ :do { {$add('[:resolve $a]', "boleh diakses saat isolir, IP dari $alamat")} }"
            .' on-error={ :put "ISOLIR-ALLOW: $a gagal di-resolve, tambahkan IP-nya manual" } } }';
    }

    /** Comment aturan: TAG + keterangan fungsinya, mis. comment="isolir-mss: izinkan DNS (UDP)". */
    private function komentar(string $keterangan): string
    {
        return 'comment='.$this->q(self::TAG.': '.$keterangan);
    }

    /** Tambah aturan di atas aturan non-dinamis pertama (atau biasa bila daftar masih kosong). */
    private function diAtas(string $menu, string $aturan, string $keterangan): string
    {
        $add = "$menu add $aturan {$this->komentar($keterangan)}";

        return "{ :local r [$menu find where dynamic=no]; :if ([:len \$r] > 0) do={ $add place-before=[:pick \$r 0] } else={ $add } }";
    }

    /**
     * Pindahkan aturan yang comment-nya diawali TAG ke paling atas daftar, urutannya tetap. Dipakai untuk proxy access yang dicek
     * berurutan (aturan pertama yang cocok menang), agar sisa aturan isolir lama tidak mendahului.
     */
    private function keAtas(string $menu): string
    {
        $tag = self::TAG;

        return "{ :local lain [$menu find where !(comment~\"^$tag\")]; :if ([:len \$lain] > 0) do={ $menu move [$menu ".self::CARI.'] destination=[:pick $lain 0] } }';
    }

    /**
     * Jalankan perintah sesuai versi RouterOS router. Dibungkus :parse karena parser RouterOS menolak
     * parameter yang tidak dikenal versinya walau berada di cabang :if yang tidak dijalankan.
     */
    private function perVersi(string $v6, string $v7): string
    {
        return ':if ([:pick [/system resource get version] 0 1] = "6") do={ :local c [:parse '.$this->q($v6).']; $c }'
            .' else={ :local c [:parse '.$this->q($v7).']; $c }';
    }

    /** Add bila belum ada, set bila sudah ada (pool/profile tidak dihapus karena bisa sedang dipakai). */
    private function upsert(string $menu, string $nama, string $atribut): string
    {
        return ":if ([:len [$menu find name=$nama]] = 0) do={ $menu add name=$nama $atribut } else={ $menu set [find name=$nama] $atribut }";
    }

    /** @return array{0: string, 1: string, 2: string} gateway, range pool, CIDR jaringan */
    private function jaringan(): array
    {
        [$ip, $prefix] = explode('/', $this->opsi['jaringan']);
        $mask = (-1 << (32 - (int) $prefix)) & 0xFFFFFFFF;
        $network = ip2long($ip) & $mask;
        $broadcast = $network | (~$mask & 0xFFFFFFFF);

        return [long2ip($network + 1), long2ip($network + 2).'-'.long2ip($broadcast - 1), long2ip($network)."/$prefix"];
    }

    private function q(string $nilai): string
    {
        return RouterOsScript::quote($nilai);
    }

    /** @param array<int, string> $baris */
    private function gabung(array $baris): string
    {
        return implode("\n", $baris);
    }
}
