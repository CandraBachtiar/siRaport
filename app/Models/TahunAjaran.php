<?php

namespace App\Models;

use Database\Factories\TahunAjaranFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['tahun', 'semester', 'aktif', 'mulai_pada', 'berakhir_pada'])]
class TahunAjaran extends Model
{
    /** @use HasFactory<TahunAjaranFactory> */
    use HasFactory;

    protected $table = 'tahun_ajaran';

    public function pengampu(): HasMany
    {
        return $this->hasMany(Pengampu::class);
    }

    public function riwayatPenempatanSiswa(): HasMany
    {
        return $this->hasMany(RiwayatPenempatanSiswa::class);
    }

    public function riwayatWaliKelas(): HasMany
    {
        return $this->hasMany(RiwayatWaliKelas::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'aktif' => 'boolean',
            'mulai_pada' => 'date',
            'berakhir_pada' => 'date',
        ];
    }
}
