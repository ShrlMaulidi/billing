<?php

namespace App\Http\Controllers;

use App\Services\ImportPelanggan;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Import Excel di Pelanggan › Data Pelanggan (permission pelanggan.data.import): download template, unggah file untuk
 * pratinjau (belum menyimpan apa pun), lalu simpan bertahap. Penyimpanan dipecah per beberapa baris per request karena
 * server tidak menjalankan queue worker; tiap langkah memeriksa ulang barisnya, jadi data yang berubah sejak pratinjau
 * (mis. nomor HP baru dipakai pelanggan lain) tetap ditolak. User cabang hanya bisa mengimpor ke cabangnya.
 */
class ImportPelangganController extends Controller
{
    /** Baris per request simpan: tiap baris membuat akun login (hash password), jadi dibuat kecil agar request cepat. */
    public const PER_LANGKAH = 25;

    /** Hasil pratinjau disimpan sementara (detik) sampai disimpan atau kedaluwarsa. */
    private const MASA_SIMPAN = 3600;

    public function template(Request $request, ImportPelanggan $import): BinaryFileResponse
    {
        return response()->download($import->template($request->user()), 'template-import-pelanggan.xlsx')->deleteFileAfterSend();
    }

    public function pratinjau(Request $request, ImportPelanggan $import): JsonResponse
    {
        $request->validate([
            // File hanya dibaca dari folder sementara upload, tidak disimpan
            'file' => ['required', 'file', 'max:5120', 'extensions:xlsx', 'mimes:xlsx,zip'],
        ], [
            ...$this->pesanValidasi(),
            'file.extensions' => 'File harus berformat .xlsx. File .xls lama: buka di Excel lalu Simpan Sebagai "Excel Workbook (.xlsx)".',
            'file.mimes' => 'File harus berformat .xlsx. File .xls lama: buka di Excel lalu Simpan Sebagai "Excel Workbook (.xlsx)".',
            'file.max' => 'Ukuran file maksimal 5 MB',
        ], ['file' => 'File']);

        ['baris' => $baris, 'diabaikan' => $diabaikan] = $import->baca($request->file('file')->getRealPath());
        if (! $baris) {
            throw ValidationException::withMessages(['file' => 'Belum ada data pelanggan di bawah baris judul kolom.']);
        }
        $hasil = $import->periksa($baris, $request->user());

        $token = null;
        if ($hasil['siap']) {
            $token = Str::random(40);
            Cache::put($this->kunci($token), [
                'user_id' => $request->user()->id,
                'file' => Str::limit(basename($request->file('file')->getClientOriginalName()), 80),
                // Nilai asli disimpan agar bisa diperiksa ulang saat menyimpan
                'baris' => array_map(fn (array $b) => ['baris' => $b['baris'], 'nilai' => $b['nilai']], $hasil['siap']),
                'posisi' => 0,
                'berhasil' => 0,
                'gagal' => [],
            ], self::MASA_SIMPAN);
        }

        return response()->json([
            'token' => $token,
            'total' => count($baris),
            'siap' => count($hasil['siap']),
            'baris' => $hasil['ringkasan'],
            'diabaikan' => $diabaikan,
        ]);
    }

    /** Simpan langkah berikutnya (PER_LANGKAH baris). Dipanggil berulang oleh halaman sampai selesai. */
    public function simpan(Request $request, ImportPelanggan $import): JsonResponse
    {
        $token = $request->validate(['token' => ['required', 'string', 'size:40', 'alpha_num']])['token'];
        $kunci = $this->kunci($token);

        // Satu langkah dalam satu waktu per import (klik ganda / tab ganda tidak menyimpan baris yang sama dua kali)
        $gembok = Cache::lock("{$kunci}:gembok", 120);
        if (! $gembok->get()) {
            return response()->json(['message' => 'Import sedang diproses, tunggu sebentar'], 409);
        }

        try {
            $sesi = Cache::get($kunci);
            if (! $sesi || $sesi['user_id'] !== $request->user()->id) {
                throw ValidationException::withMessages(['token' => 'Sesi import sudah kedaluwarsa. Unggah ulang file untuk melanjutkan.']);
            }

            $potong = array_slice($sesi['baris'], $sesi['posisi'], self::PER_LANGKAH);
            $ulang = $import->periksa($potong, $request->user());
            foreach ($ulang['ringkasan'] as $r) {
                if ($r['galat']) {
                    $sesi['gagal'][] = ['baris' => $r['baris'], 'nama' => $r['nama'], 'galat' => $r['galat']];
                }
            }
            foreach ($ulang['siap'] as $b) {
                try {
                    $import->simpan($b['data']);
                    $sesi['berhasil']++;
                } catch (ValidationException $e) {
                    $sesi['gagal'][] = ['baris' => $b['baris'], 'nama' => $b['data']['nama'], 'galat' => $e->validator->errors()->all()];
                } catch (Throwable $e) {
                    report($e);
                    $sesi['gagal'][] = ['baris' => $b['baris'], 'nama' => $b['data']['nama'], 'galat' => ['Gagal disimpan, coba tambahkan pelanggan ini secara manual']];
                }
            }
            $sesi['posisi'] += count($potong);
            $selesai = $sesi['posisi'] >= count($sesi['baris']);

            if ($selesai) {
                Cache::forget($kunci);
                Audit::catat('Pelanggan', 'create', "Import Excel {$sesi['file']}: {$sesi['berhasil']} pelanggan ditambahkan"
                    .($sesi['gagal'] ? ', '.count($sesi['gagal']).' gagal' : ''));
            } else {
                Cache::put($kunci, $sesi, self::MASA_SIMPAN);
            }

            return response()->json([
                'selesai' => $selesai,
                'diproses' => $sesi['posisi'],
                'total' => count($sesi['baris']),
                'berhasil' => $sesi['berhasil'],
                'gagal' => $sesi['gagal'],
            ]);
        } finally {
            $gembok->release();
        }
    }

    private function kunci(string $token): string
    {
        return "import-pelanggan:{$token}";
    }
}
