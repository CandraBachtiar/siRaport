<?php

namespace App\Models;

use Database\Factories\DeskripsiFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'nilai_id', 'siswa_id', 'pengampu_id', 'dibuat_oleh', 'dikirim_oleh', 'ditinjau_oleh', 'dikembalikan_oleh',
    'divalidasi_oleh', 'rekomendasi', 'deskripsi_akhir', 'status', 'status_lama', 'catatan_revisi',
    'dikirim_pada', 'ditinjau_pada', 'dikembalikan_pada', 'divalidasi_pada', 'legacy_source_ids',
    'legacy_diperiksa_oleh', 'legacy_diperiksa_pada', 'validasi_fingerprint', 'fingerprint_akademik',
])]
class Deskripsi extends Model
{
    public const STATUS_DRAF = 'draft';

    public const STATUS_MENUNGGU_TINJAUAN = 'menunggu_tinjauan';

    public const STATUS_PERLU_REVISI = 'perlu_revisi';

    public const STATUS_TERVALIDASI = 'tervalidasi';

    /** @use HasFactory<DeskripsiFactory> */
    use HasFactory;

    protected $table = 'deskripsi';

    public function nilai(): BelongsTo
    {
        return $this->belongsTo(Nilai::class);
    }

    public function siswa(): BelongsTo
    {
        return $this->belongsTo(Siswa::class);
    }

    public function pengampu(): BelongsTo
    {
        return $this->belongsTo(Pengampu::class);
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dibuat_oleh');
    }

    public function pengirim(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dikirim_oleh');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'divalidasi_oleh');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(DeskripsiStatusHistory::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => 'string',
            'legacy_source_ids' => 'array',
            'dikirim_pada' => 'datetime',
            'ditinjau_pada' => 'datetime',
            'dikembalikan_pada' => 'datetime',
            'divalidasi_pada' => 'datetime',
            'legacy_diperiksa_pada' => 'datetime',
        ];
    }
}
