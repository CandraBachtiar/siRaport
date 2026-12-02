<?php

namespace Tests\Feature\Admin;

use App\Models\Guru;
use App\Models\Kelas;
use App\Models\RiwayatWaliKelas;
use App\Models\RiwayatWaliKelasAudit;
use App\Models\TahunAjaran;
use App\Models\User;
use LogicException;
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class RiwayatWaliKelasControllerTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAdminTestSchema();
    }

    public function test_admin_can_record_successive_assignments_and_audits_the_change(): void
    {
        $admin = User::factory()->admin()->create();
        $kelas = Kelas::factory()->create();
        $firstGuru = Guru::factory()->create();
        $secondGuru = Guru::factory()->create();
        $year = TahunAjaran::factory()->create([
            'tahun' => '2026/2027',
            'semester' => 'Ganjil',
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-12-31',
        ]);

        $this->actingAs($admin)->post(route('admin.kelas.riwayat-wali-kelas.store', $kelas), [
            'guru_id' => $firstGuru->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2026-07-01',
            'alasan' => 'Penugasan awal semester.',
            'referensi_bukti' => 'SK-001',
        ])->assertRedirect(route('admin.kelas.edit', $kelas));

        $firstAssignment = RiwayatWaliKelas::query()->firstOrFail();

        $this->actingAs($admin)->post(route('admin.kelas.riwayat-wali-kelas.store', $kelas), [
            'guru_id' => $secondGuru->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2026-10-01',
            'alasan' => 'Pergantian wali kelas.',
            'referensi_bukti' => 'SK-002',
        ])->assertRedirect(route('admin.kelas.edit', $kelas));

        $this->assertSame('2026-09-30', $firstAssignment->fresh()->berakhir_pada->toDateString());
        $this->assertDatabaseHas('riwayat_wali_kelas', [
            'kelas_id' => $kelas->id,
            'guru_id' => $secondGuru->id,
        ]);
        $this->assertSame(
            '2026-10-01',
            RiwayatWaliKelas::query()->where('guru_id', $secondGuru->id)->firstOrFail()->mulai_pada->toDateString(),
        );
        $this->assertDatabaseHas('riwayat_wali_kelas_audit', [
            'riwayat_wali_kelas_id' => $firstAssignment->id,
            'aksi' => 'pergantian',
            'referensi_bukti' => 'SK-002',
        ]);
        $this->assertSame($secondGuru->id, $kelas->fresh()->wali_kelas_id);
    }

    public function test_teacher_cannot_manage_homeroom_history(): void
    {
        $teacher = User::factory()->guru()->create();
        $kelas = Kelas::factory()->create();

        $this->actingAs($teacher)->post(route('admin.kelas.riwayat-wali-kelas.store', $kelas), [])
            ->assertForbidden();

        $this->assertDatabaseCount('riwayat_wali_kelas', 0);
    }

    public function test_new_wali_assignment_requires_a_period_with_both_official_dates(): void
    {
        $admin = User::factory()->admin()->create();
        $kelas = Kelas::factory()->create();
        $guru = Guru::factory()->create();
        $year = TahunAjaran::factory()->create();

        $this->actingAs($admin)->from(route('admin.kelas.edit', $kelas))
            ->post(route('admin.kelas.riwayat-wali-kelas.store', $kelas), [
                'guru_id' => $guru->id,
                'tahun_ajaran_id' => $year->id,
                'mulai_pada' => '2026-07-01',
                'alasan' => 'Penugasan belum boleh dicatat.',
                'referensi_bukti' => 'SK-INCOMPLETE',
            ])
            ->assertRedirect(route('admin.kelas.edit', $kelas))
            ->assertSessionHasErrors('tahun_ajaran_id');

        $this->assertDatabaseCount('riwayat_wali_kelas', 0);
        $this->assertNull($kelas->fresh()->wali_kelas_id);
    }

    public function test_assignment_start_must_be_inside_the_period_inclusive(): void
    {
        $admin = User::factory()->admin()->create();
        $kelas = Kelas::factory()->create();
        $guru = Guru::factory()->create();
        $year = TahunAjaran::factory()->create([
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ]);
        foreach (['2025-06-30', '2026-01-01'] as $startDate) {
            $this->actingAs($admin)->from(route('admin.kelas.edit', $kelas))
                ->post(route('admin.kelas.riwayat-wali-kelas.store', $kelas), [
                    'guru_id' => $guru->id,
                    'tahun_ajaran_id' => $year->id,
                    'mulai_pada' => $startDate,
                    'alasan' => 'Tanggal di luar periode.',
                    'referensi_bukti' => 'SK-OUTSIDE',
                ])
                ->assertRedirect(route('admin.kelas.edit', $kelas))
                ->assertSessionHasErrors('mulai_pada');
        }

        $this->assertDatabaseCount('riwayat_wali_kelas', 0);
    }

    public function test_endpoints_are_inclusive_and_open_assignment_ends_at_period_boundary(): void
    {
        $admin = User::factory()->admin()->create();
        $kelas = Kelas::factory()->create();
        $firstGuru = Guru::factory()->create();
        $secondGuru = Guru::factory()->create();
        $year = TahunAjaran::factory()->create([
            'tahun' => '2025/2026',
            'semester' => 'Ganjil',
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ]);

        $this->actingAs($admin)->post(route('admin.kelas.riwayat-wali-kelas.store', $kelas), [
            'guru_id' => $firstGuru->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2025-07-01',
            'alasan' => 'Mulai tepat pada awal periode.',
            'referensi_bukti' => 'SK-BOUNDARY-1',
        ])->assertRedirect(route('admin.kelas.edit', $kelas));

        $this->actingAs($admin)->post(route('admin.kelas.riwayat-wali-kelas.store', $kelas), [
            'guru_id' => $secondGuru->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2025-12-31',
            'alasan' => 'Pergantian pada akhir periode.',
            'referensi_bukti' => 'SK-BOUNDARY-2',
        ])->assertRedirect(route('admin.kelas.edit', $kelas));

        $firstAssignment = RiwayatWaliKelas::query()->where('guru_id', $firstGuru->id)->firstOrFail();
        $secondAssignment = RiwayatWaliKelas::query()->where('guru_id', $secondGuru->id)->firstOrFail();
        $this->assertSame('2025-12-30', $firstAssignment->berakhir_pada->toDateString());
        $this->assertNull($secondAssignment->berakhir_pada);

        $this->actingAs($admin)->post(route('admin.kelas.riwayat-wali-kelas.close', [$kelas, $secondAssignment]), [
            'berakhir_pada' => '2025-12-31',
            'alasan' => 'Ditutup tepat pada akhir periode.',
            'referensi_bukti' => 'SK-BOUNDARY-3',
        ])->assertRedirect(route('admin.kelas.edit', $kelas));

        $this->assertSame('2025-12-31', $secondAssignment->fresh()->berakhir_pada->toDateString());
    }

    public function test_closing_assignment_outside_period_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        $kelas = Kelas::factory()->create();
        $guru = Guru::factory()->create();
        $year = TahunAjaran::factory()->create([
            'aktif' => true,
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ]);
        $kelas->update(['wali_kelas_id' => $guru->id]);
        $assignment = RiwayatWaliKelas::query()->create([
            'kelas_id' => $kelas->id,
            'guru_id' => $guru->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2025-07-01',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Penugasan awal.',
            'referensi_bukti' => 'SK-CLOSE-OUTSIDE',
        ]);

        $this->actingAs($admin)->from(route('admin.kelas.edit', $kelas))
            ->post(route('admin.kelas.riwayat-wali-kelas.close', [$kelas, $assignment]), [
                'berakhir_pada' => '2026-01-01',
                'alasan' => 'Tanggal penutupan di luar periode.',
                'referensi_bukti' => 'SK-CLOSE-OUTSIDE',
            ])
            ->assertRedirect(route('admin.kelas.edit', $kelas))
            ->assertSessionHasErrors('berakhir_pada');

        $this->assertNull($assignment->fresh()->berakhir_pada);
        $this->assertDatabaseCount('riwayat_wali_kelas_audit', 0);
        $this->assertSame($guru->id, $kelas->fresh()->wali_kelas_id);
    }

    public function test_corrected_assignment_dates_must_remain_inside_period(): void
    {
        $admin = User::factory()->admin()->create();
        $kelas = Kelas::factory()->create();
        $guru = Guru::factory()->create();
        $year = TahunAjaran::factory()->create([
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ]);
        $assignment = RiwayatWaliKelas::query()->create([
            'kelas_id' => $kelas->id,
            'guru_id' => $guru->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2025-07-01',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Penugasan awal.',
            'referensi_bukti' => 'SK-CORRECT-OUTSIDE',
        ]);

        $this->actingAs($admin)->from(route('admin.kelas.edit', $kelas))
            ->put(route('admin.kelas.riwayat-wali-kelas.correct', [$kelas, $assignment]), [
                'guru_id' => $guru->id,
                'mulai_pada' => '2025-07-01',
                'berakhir_pada' => '2026-01-01',
                'alasan' => 'Koreksi dengan tanggal di luar periode.',
                'referensi_bukti' => 'SK-CORRECT-OUTSIDE',
            ])
            ->assertRedirect(route('admin.kelas.edit', $kelas))
            ->assertSessionHasErrors('berakhir_pada');

        $this->assertNull($assignment->fresh()->berakhir_pada);
        $this->assertDatabaseCount('riwayat_wali_kelas_audit', 0);
    }

    public function test_same_class_assignments_cannot_overlap_across_academic_period_records(): void
    {
        $admin = User::factory()->admin()->create();
        $kelas = Kelas::factory()->create();
        $firstGuru = Guru::factory()->create();
        $secondGuru = Guru::factory()->create();
        $firstPeriod = TahunAjaran::factory()->create([
            'tahun' => '2025/2026',
            'semester' => 'Ganjil',
            'mulai_pada' => '2025-07-01',
            'berakhir_pada' => '2025-12-31',
        ]);
        $secondPeriod = TahunAjaran::factory()->create([
            'tahun' => '2025/2026',
            'semester' => 'Genap',
            'mulai_pada' => '2025-11-01',
            'berakhir_pada' => '2026-06-30',
        ]);

        $this->actingAs($admin)->post(route('admin.kelas.riwayat-wali-kelas.store', $kelas), [
            'guru_id' => $firstGuru->id,
            'tahun_ajaran_id' => $firstPeriod->id,
            'mulai_pada' => '2025-07-01',
            'alasan' => 'Penugasan periode pertama.',
            'referensi_bukti' => 'SK-CROSS-1',
        ])->assertRedirect(route('admin.kelas.edit', $kelas));

        $this->actingAs($admin)->from(route('admin.kelas.edit', $kelas))
            ->post(route('admin.kelas.riwayat-wali-kelas.store', $kelas), [
                'guru_id' => $secondGuru->id,
                'tahun_ajaran_id' => $secondPeriod->id,
                'mulai_pada' => '2025-11-01',
                'alasan' => 'Penugasan ini bertumpang tindih.',
                'referensi_bukti' => 'SK-CROSS-2',
            ])
            ->assertRedirect(route('admin.kelas.edit', $kelas))
            ->assertSessionHasErrors('mulai_pada');

        $this->assertDatabaseCount('riwayat_wali_kelas', 1);
        $this->assertDatabaseCount('riwayat_wali_kelas_audit', 1);
        $this->assertDatabaseHas('kelas', ['id' => $kelas->id, 'wali_kelas_id' => null]);

        $secondPeriod->update([
            'mulai_pada' => '2026-01-01',
            'berakhir_pada' => '2026-06-30',
        ]);

        $this->actingAs($admin)->post(route('admin.kelas.riwayat-wali-kelas.store', $kelas), [
            'guru_id' => $secondGuru->id,
            'tahun_ajaran_id' => $secondPeriod->id,
            'mulai_pada' => '2026-01-01',
            'alasan' => 'Penugasan setelah periode sebelumnya berakhir.',
            'referensi_bukti' => 'SK-CROSS-3',
        ])->assertRedirect(route('admin.kelas.edit', $kelas));

        $this->assertDatabaseCount('riwayat_wali_kelas', 2);
        $this->assertDatabaseHas('riwayat_wali_kelas', [
            'kelas_id' => $kelas->id,
            'guru_id' => $secondGuru->id,
        ]);
    }

    public function test_future_assignment_in_inactive_period_does_not_change_current_class_teacher(): void
    {
        $admin = User::factory()->admin()->create();
        $kelas = Kelas::factory()->create();
        $guru = Guru::factory()->create();
        $futurePeriod = TahunAjaran::factory()->create([
            'tahun' => '2027/2028',
            'semester' => 'Ganjil',
            'aktif' => false,
            'mulai_pada' => '2027-07-01',
            'berakhir_pada' => '2027-12-31',
        ]);

        $this->actingAs($admin)->post(route('admin.kelas.riwayat-wali-kelas.store', $kelas), [
            'guru_id' => $guru->id,
            'tahun_ajaran_id' => $futurePeriod->id,
            'mulai_pada' => '2027-07-01',
            'alasan' => 'Penugasan periode mendatang.',
            'referensi_bukti' => 'SK-FUTURE',
        ])->assertRedirect(route('admin.kelas.edit', $kelas));

        $this->assertDatabaseCount('riwayat_wali_kelas', 1);
        $this->assertNull($kelas->fresh()->wali_kelas_id);
    }

    public function test_future_assignment_in_active_period_is_scheduled_without_early_access(): void
    {
        $this->travelTo('2026-07-15 12:00:00');
        $admin = User::factory()->admin()->create();
        $kelas = Kelas::factory()->create();
        $guru = Guru::factory()->create();
        $activePeriod = TahunAjaran::factory()->create([
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-12-31',
        ]);

        $this->actingAs($admin)->from(route('admin.kelas.edit', $kelas))
            ->post(route('admin.kelas.riwayat-wali-kelas.store', $kelas), [
                'guru_id' => $guru->id,
                'tahun_ajaran_id' => $activePeriod->id,
                'mulai_pada' => '2026-07-16',
                'alasan' => 'Penugasan masa depan di periode aktif.',
                'referensi_bukti' => 'SK-ACTIVE-FUTURE',
            ])->assertRedirect(route('admin.kelas.edit', $kelas));

        $this->assertDatabaseCount('riwayat_wali_kelas', 1);
        $this->assertNull($kelas->fresh()->wali_kelas_id);

        $this->actingAs($guru->user)->get(route('guru.wali.siswa.index'))->assertForbidden();

        $this->travelTo('2026-07-16 00:01:00');
        $this->actingAs($guru->user)->get(route('guru.wali.siswa.index'))->assertOk();
    }

    public function test_active_assignment_closed_today_remains_current_through_inclusive_day(): void
    {
        $this->travelTo('2026-12-02 12:00:00');
        $admin = User::factory()->admin()->create();
        $guru = Guru::factory()->create();
        $kelas = Kelas::factory()->create(['wali_kelas_id' => $guru->id]);
        $year = TahunAjaran::factory()->create([
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-12-31',
        ]);
        $assignment = RiwayatWaliKelas::query()->create([
            'kelas_id' => $kelas->id,
            'guru_id' => $guru->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2026-07-01',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Penugasan sampai hari ini.',
            'referensi_bukti' => 'SK-CLOSE-TODAY',
        ]);

        $this->actingAs($admin)->post(route('admin.kelas.riwayat-wali-kelas.close', [$kelas, $assignment]), [
            'berakhir_pada' => '2026-12-02',
            'alasan' => 'Berlaku sampai akhir hari ini.',
            'referensi_bukti' => 'SK-CLOSE-TODAY',
        ])->assertRedirect(route('admin.kelas.edit', $kelas));

        $this->assertSame($guru->id, $kelas->fresh()->wali_kelas_id);
    }

    public function test_admin_can_view_homeroom_history_and_audit(): void
    {
        $admin = User::factory()->admin()->create();
        $guru = Guru::factory()->create();
        $kelas = Kelas::factory()->create();
        $year = TahunAjaran::factory()->create();
        $assignment = RiwayatWaliKelas::query()->create([
            'kelas_id' => $kelas->id,
            'guru_id' => $guru->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2026-07-01',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Penugasan awal.',
            'referensi_bukti' => 'SK-003',
        ]);
        $assignment->audit()->create([
            'user_id' => $admin->id,
            'aksi' => 'pencatatan',
            'alasan' => 'Penugasan awal.',
            'referensi_bukti' => 'SK-003',
            'data_sesudah' => ['guru_id' => $guru->id],
        ]);

        $this->actingAs($admin)->get(route('admin.kelas.edit', $kelas))
            ->assertOk()
            ->assertSee('Riwayat Penugasan')
            ->assertSee('Penugasan awal.')
            ->assertSee('SK-003');
    }

    public function test_admin_can_close_and_correct_assignments_without_deleting_history(): void
    {
        $admin = User::factory()->admin()->create();
        $guru = Guru::factory()->create();
        $replacementGuru = Guru::factory()->create();
        $kelas = Kelas::factory()->create();
        $year = TahunAjaran::factory()->create([
            'tahun' => '2026/2027',
            'semester' => 'Ganjil',
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-12-31',
        ]);
        $assignment = RiwayatWaliKelas::query()->create([
            'kelas_id' => $kelas->id,
            'guru_id' => $guru->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2026-07-01',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Penugasan awal.',
            'referensi_bukti' => 'SK-004',
        ]);

        $this->actingAs($admin)->post(route('admin.kelas.riwayat-wali-kelas.close', [$kelas, $assignment]), [
            'berakhir_pada' => '2026-09-30',
            'alasan' => 'Penugasan berakhir.',
            'referensi_bukti' => 'SK-005',
        ])->assertRedirect(route('admin.kelas.edit', $kelas));

        $this->actingAs($admin)->put(route('admin.kelas.riwayat-wali-kelas.correct', [$kelas, $assignment]), [
            'guru_id' => $replacementGuru->id,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-09-29',
            'alasan' => 'Koreksi tanggal penugasan.',
            'referensi_bukti' => 'SK-006',
        ])->assertRedirect(route('admin.kelas.edit', $kelas));

        $this->assertDatabaseHas('riwayat_wali_kelas', [
            'id' => $assignment->id,
            'guru_id' => $replacementGuru->id,
        ]);
        $this->assertDatabaseHas('riwayat_wali_kelas_audit', [
            'riwayat_wali_kelas_id' => $assignment->id,
            'aksi' => 'penutupan',
        ]);
        $this->assertDatabaseHas('riwayat_wali_kelas_audit', [
            'riwayat_wali_kelas_id' => $assignment->id,
            'aksi' => 'koreksi',
        ]);

        $correctionAudit = RiwayatWaliKelasAudit::query()
            ->where('riwayat_wali_kelas_id', $assignment->id)
            ->where('aksi', 'koreksi')
            ->firstOrFail();

        $this->assertSame($admin->id, $correctionAudit->user_id);
        $this->assertSame('Penugasan awal.', $correctionAudit->data_sebelum['alasan']);
        $this->assertSame('SK-004', $correctionAudit->data_sebelum['referensi_bukti']);
        $this->assertSame('Koreksi tanggal penugasan.', $correctionAudit->data_sesudah['alasan']);
        $this->assertSame('SK-006', $correctionAudit->data_sesudah['referensi_bukti']);
        $this->assertSame('2026-09-29', $correctionAudit->data_sesudah['berakhir_pada']);
        $this->assertSame('2026/2027', $correctionAudit->data_sebelum['tahun']);
        $this->assertSame('Ganjil', $correctionAudit->data_sebelum['semester']);
    }

    public function test_correction_of_historical_assignment_does_not_clear_current_master_teacher(): void
    {
        $this->travelTo('2026-12-02 12:00:00');
        $admin = User::factory()->admin()->create();
        $previousTeacher = Guru::factory()->create();
        $currentTeacher = Guru::factory()->create();
        $replacementTeacher = Guru::factory()->create();
        $year = TahunAjaran::factory()->create([
            'aktif' => true,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-12-31',
        ]);
        $kelas = Kelas::factory()->create(['wali_kelas_id' => $currentTeacher->id]);
        $historicalAssignment = RiwayatWaliKelas::query()->create([
            'kelas_id' => $kelas->id,
            'guru_id' => $previousTeacher->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2026-07-01',
            'berakhir_pada' => '2026-08-31',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Penugasan sebelumnya.',
            'referensi_bukti' => 'SK-HIST-OLD',
        ]);
        RiwayatWaliKelas::query()->create([
            'kelas_id' => $kelas->id,
            'guru_id' => $currentTeacher->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2026-09-01',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Penugasan saat ini.',
            'referensi_bukti' => 'SK-HIST-CURRENT',
        ]);

        $this->actingAs($admin)->put(
            route('admin.kelas.riwayat-wali-kelas.correct', [$kelas, $historicalAssignment]),
            [
                'guru_id' => $replacementTeacher->id,
                'mulai_pada' => '2026-07-02',
                'berakhir_pada' => '2026-08-30',
                'alasan' => 'Koreksi riwayat lama.',
                'referensi_bukti' => 'SK-HIST-CORRECTED',
            ],
        )->assertRedirect(route('admin.kelas.edit', $kelas));

        $this->assertSame($currentTeacher->id, $kelas->fresh()->wali_kelas_id);
    }

    public function test_audit_model_rejects_updates_and_deletes(): void
    {
        $admin = User::factory()->admin()->create();
        $kelas = Kelas::factory()->create();
        $guru = Guru::factory()->create();
        $year = TahunAjaran::factory()->create();
        $assignment = RiwayatWaliKelas::query()->create([
            'kelas_id' => $kelas->id,
            'guru_id' => $guru->id,
            'tahun_ajaran_id' => $year->id,
            'mulai_pada' => '2026-07-01',
            'dicatat_oleh' => $admin->id,
            'alasan' => 'Penugasan awal.',
            'referensi_bukti' => 'SK-AUDIT-001',
        ]);
        $audit = RiwayatWaliKelasAudit::query()->create([
            'riwayat_wali_kelas_id' => $assignment->id,
            'user_id' => $admin->id,
            'aksi' => 'koreksi',
            'alasan' => 'Audit awal.',
            'referensi_bukti' => 'AUDIT-001',
        ]);

        try {
            $audit->update(['alasan' => 'Audit diubah.']);
            $this->fail('Audit Eloquent semestinya menolak update.');
        } catch (LogicException $exception) {
            $this->assertSame('Audit penugasan wali kelas tidak dapat diubah.', $exception->getMessage());
        }

        try {
            $audit->delete();
            $this->fail('Audit Eloquent semestinya menolak penghapusan.');
        } catch (LogicException $exception) {
            $this->assertSame('Audit penugasan wali kelas tidak dapat dihapus.', $exception->getMessage());
        }

        $this->assertDatabaseHas('riwayat_wali_kelas_audit', [
            'id' => $audit->id,
            'alasan' => 'Audit awal.',
        ]);
    }
}
