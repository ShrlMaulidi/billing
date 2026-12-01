<?php

namespace App\Models;

use App\Support\TercatatAudit;
use Database\Factories\BranchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Branch marketing (menu Kelola Data › Branch Marketing): kantor / tim sales internal perusahaan. Sales berada di satu
 * branch (users.branch_id, role Sales Branch); klien di Data Klien mencatat branch & sales yang membawanya, untuk laporan per branch.
 * Berbeda dengan Cabang (Lokasi), yang merupakan lokasi klien.
 */
#[Table('branch')]
#[Fillable(['kode', 'nama', 'kepala', 'tlp', 'alamat', 'status'])]
class Branch extends Model
{
    /** @use HasFactory<BranchFactory> */
    use HasFactory, TercatatAudit;

    /** Nama modul & jenis data di menu Logs (jejak audit). */
    public const MODUL_AUDIT = 'Branch';

    public const JENIS_AUDIT = 'branch';

    /** Tim sales branch ini. */
    public function sales(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** Cabang (Mitra Reseller & Retail) yang dibawa branch ini. */
    public function lokasi(): HasMany
    {
        return $this->hasMany(Lokasi::class);
    }

    /** Korporat & instansi pemerintah yang dibawa branch ini. */
    public function instansi(): HasMany
    {
        return $this->hasMany(PelangganInstansi::class);
    }

    public function labelAudit(): string
    {
        return "{$this->kode} - {$this->nama}";
    }
}
