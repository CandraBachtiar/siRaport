<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable([
    'riwayat_wali_kelas_id',
    'user_id',
    'aksi',
    'alasan',
    'referensi_bukti',
    'data_sebelum',
    'data_sesudah',
])]
class RiwayatWaliKelasAudit extends Model
{
    protected $table = 'riwayat_wali_kelas_audit';

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Audit penugasan wali kelas tidak dapat diubah.');
        });

        static::deleting(function (): never {
            throw new LogicException('Audit penugasan wali kelas tidak dapat dihapus.');
        });
    }

    public function riwayatWaliKelas(): BelongsTo
    {
        return $this->belongsTo(RiwayatWaliKelas::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'data_sebelum' => 'array',
            'data_sesudah' => 'array',
        ];
    }
}
