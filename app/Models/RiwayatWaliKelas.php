<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

#[Fillable([
    'kelas_id',
    'guru_id',
    'tahun_ajaran_id',
    'mulai_pada',
    'berakhir_pada',
    'dicatat_oleh',
    'alasan',
    'referensi_bukti',
])]
class RiwayatWaliKelas extends Model
{
    protected $table = 'riwayat_wali_kelas';

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new LogicException('Riwayat wali kelas tidak dapat dihapus. Catat koreksi agar perubahan terlacak.');
        });
    }

    public function kelas(): BelongsTo
    {
        return $this->belongsTo(Kelas::class);
    }

    public function guru(): BelongsTo
    {
        return $this->belongsTo(Guru::class);
    }

    public function tahunAjaran(): BelongsTo
    {
        return $this->belongsTo(TahunAjaran::class);
    }

    public function pencatat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dicatat_oleh');
    }

    public function audit(): HasMany
    {
        return $this->hasMany(RiwayatWaliKelasAudit::class);
    }

    public function covers(string $date, ?string $periodEndDate = null): bool
    {
        $selectedDate = Carbon::parse($date);
        $effectiveEndDate = collect([
            $this->berakhir_pada?->toDateString(),
            $periodEndDate,
        ])->filter()->sort()->first();

        return $this->mulai_pada->lessThanOrEqualTo($selectedDate)
            && ($effectiveEndDate === null
                || Carbon::parse($effectiveEndDate)->greaterThanOrEqualTo($selectedDate));
    }

    protected function casts(): array
    {
        return [
            'mulai_pada' => 'date',
            'berakhir_pada' => 'date',
        ];
    }
}
