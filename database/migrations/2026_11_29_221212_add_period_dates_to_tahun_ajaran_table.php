<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tahun_ajaran', function (Blueprint $table): void {
            $table->date('mulai_pada')->nullable()->after('aktif');
            $table->date('berakhir_pada')->nullable()->after('mulai_pada');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('tahun_ajaran')
            ->whereNotNull('mulai_pada')
            ->orWhereNotNull('berakhir_pada')
            ->exists()) {
            throw new RuntimeException('Tanggal periode yang sudah dicatat tidak dapat dihapus melalui rollback.');
        }

        Schema::table('tahun_ajaran', function (Blueprint $table): void {
            $table->dropColumn(['mulai_pada', 'berakhir_pada']);
        });
    }
};
