<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\User;
use App\Support\HakAkses;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kelola Data › Branch Marketing (khusus user pusat): kantor / tim sales internal. Anggota tim = user ber-role Sales Branch
 * (berbeda dengan role Sales untuk pelanggan rumahan), diatur di User › Manajemen User; klien memilih branch & sales-nya di Data Klien.
 */
class BranchController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('KelolaData/Branch', [
            'rows' => Branch::withCount(['lokasi as jumlah_cabang', 'instansi as jumlah_instansi'])
                ->with(['sales' => fn ($q) => $q->select(['id', 'name', 'branch_id', 'status'])->withCount(['lokasiSales as jumlah_cabang', 'instansiSales as jumlah_instansi'])->orderBy('name')])
                ->orderBy('kode')->get()
                ->map(fn (Branch $b) => [
                    ...$b->only(['id', 'kode', 'nama', 'kepala', 'tlp', 'alamat', 'status']),
                    'jumlah_sales' => $b->sales->where('status', 'aktif')->count(),
                    'jumlah_klien' => $b->jumlah_cabang + $b->jumlah_instansi,
                    'tim' => $b->sales->map(fn (User $u) => [
                        'id' => $u->id, 'nama' => $u->name, 'status' => $u->status, 'jumlah_klien' => $u->jumlah_cabang + $u->jumlah_instansi,
                    ])->values(),
                ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $branch = Branch::create($this->validated($request));

        return response()->json(['message' => "Branch {$branch->nama} ditambahkan"]);
    }

    public function update(Request $request, Branch $branch): JsonResponse
    {
        $branch->update($this->validated($request, $branch));

        return response()->json(['message' => "Branch {$branch->nama} diperbarui"]);
    }

    /** Branch yang masih punya sales atau klien tidak bisa dihapus (riwayat laporan per branch tetap utuh). */
    public function destroy(Branch $branch): JsonResponse
    {
        $dipakai = array_filter([
            'sales' => $branch->sales()->count(),
            'klien' => $branch->lokasi()->count() + $branch->instansi()->count(),
        ]);
        if ($dipakai) {
            $rincian = collect($dipakai)->map(fn (int $n, string $jenis) => "$n $jenis")->implode(' dan ');

            return response()->json(['message' => "Branch {$branch->nama} masih dipakai $rincian. Ubah statusnya menjadi Tidak Aktif."], 422);
        }
        $branch->delete();

        return response()->json(['message' => "Branch {$branch->nama} dihapus"]);
    }

    /**
     * Pilihan branch untuk form (Data Klien, Manajemen User): branch aktif, ditambah branch yang sudah tersimpan di data
     * yang sedang diedit walau sudah tidak aktif.
     *
     * @return Collection<int, array{value: int, label: string}>
     */
    public static function pilihan(): Collection
    {
        return Branch::orderBy('nama')->get(['id', 'kode', 'nama', 'status'])
            ->map(fn (Branch $b) => ['value' => $b->id, 'label' => $b->nama.($b->status === 'aktif' ? '' : ' (tidak aktif)'), 'aktif' => $b->status === 'aktif']);
    }

    /**
     * Aturan isian Branch & Sales klien (Data Klien): branch aktif (atau branch lama klien ini), sales anggota aktif branch
     * tersebut. Sales lama yang sudah nonaktif tetap boleh dipertahankan selama branch-nya tidak diganti.
     *
     * @return array<string, list<mixed>>
     */
    public static function aturanKlien(Request $request, ?Model $klien, bool $wajib = true): array
    {
        $branchLama = $klien?->branch_id;
        $salesLama = $klien?->sales_id;

        return [
            'branch_id' => [...($wajib ? ['required'] : ['sometimes', 'required']), 'integer',
                Rule::exists('branch', 'id')->where(fn ($q) => $q->where('status', 'aktif')->when($branchLama, fn ($q, $id) => $q->orWhere('id', $id)))],
            'sales_id' => ['nullable', 'integer', function (string $attribute, mixed $value, Closure $fail) use ($request, $branchLama, $salesLama) {
                if ((int) $value === $salesLama && $request->integer('branch_id') === $branchLama) {
                    return;
                }
                $anggota = User::role(HakAkses::SALES_BRANCH)->whereKey($value)->where('status', 'aktif')->where('branch_id', $request->integer('branch_id'))->exists();
                if (! $anggota) {
                    $fail('Sales harus anggota aktif branch yang dipilih');
                }
            }],
        ];
    }

    /**
     * Pilihan sales per branch untuk form Data Klien (difilter sesuai branch yang dipilih di form).
     *
     * @return Collection<int, array{value: int, label: string, branch_id: int, aktif: bool}>
     */
    public static function pilihanSales(): Collection
    {
        return User::role(HakAkses::SALES_BRANCH)->whereNotNull('branch_id')->orderBy('name')->get(['id', 'name', 'branch_id', 'status'])
            ->map(fn (User $u) => ['value' => $u->id, 'label' => $u->name.($u->status === 'aktif' ? '' : ' (nonaktif)'), 'branch_id' => $u->branch_id, 'aktif' => $u->status === 'aktif']);
    }

    private function validated(Request $request, ?Branch $branch = null): array
    {
        return $request->validate([
            'kode' => ['required', 'string', 'max:20', Rule::unique('branch')->ignore($branch)],
            'nama' => ['required', 'string', 'max:100'],
            'kepala' => ['nullable', 'string', 'max:100'],
            'tlp' => ['nullable', 'string', 'max:30'],
            'alamat' => ['nullable', 'string', 'max:500'],
            'status' => ['required', 'in:aktif,tidak_aktif'],
        ], $this->pesanValidasi(), [
            'kode' => 'Kode branch', 'nama' => 'Nama branch', 'kepala' => 'Kepala branch', 'tlp' => 'Tlp', 'alamat' => 'Alamat', 'status' => 'Status',
        ]);
    }
}
