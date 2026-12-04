<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['deskripsi_id', 'aktor_id', 'aksi', 'status_sebelum', 'status_sesudah', 'catatan'])]
class DeskripsiStatusHistory extends Model
{
    protected $table = 'deskripsi_status_histories';

    public function deskripsi(): BelongsTo
    {
        return $this->belongsTo(Deskripsi::class);
    }

    public function aktor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aktor_id');
    }
}
