<?php

namespace Tests\Feature\Services;

use App\Enums\HomeroomAuthorizationStatus;
use App\Enums\PlacementHistoryStatus;
use App\Models\Guru;
use App\Models\Kelas;
use App\Models\RiwayatPenempatanSiswa;
use App\Models\RiwayatWaliKelas;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use App\Services\HomeroomAuthorizationService;
use App\Services\PlacementHistoryReader;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesAdminTestSchema;
use Tests\TestCase;

class HomeroomAuthorizationServiceTest extends TestCase
{
    use CreatesAdminTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdminTestSchema();
        $this->travelTo('2026-10-15 12:00:00');
    }

    public function test_active_assignment_grants_management_even_when_master_is_stale(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $otherTeacher = Guru::factory()->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $otherTeacher->id]);
        $period = $this->period(true);
        $assignment = $this->assignment($class, $teacher, $period, '2026-10-01');

        $decision = $this->service()->forCurrentClass($teacherUser, $class);

        $this->assertSame(HomeroomAuthorizationStatus::Active, $decision->status);
        $this->assertTrue($decision->canRead);
        $this->assertTrue($decision->canManage);
        $this->assertTrue($decision->masterMismatch);
        $this->assertSame($assignment->id, $decision->assignment?->id);
        $this->assertSame([$class->id], $this->service()->classesForCurrentManagement($teacherUser)->modelKeys());
    }

    public function test_assignment_boundaries_are_inclusive_and_end_access_afterward(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $period = $this->period(true, '2026-10-01', '2026-12-31');
        $this->assignment($class, $teacher, $period, '2026-10-10', '2026-10-20');

        $this->travelTo('2026-10-09 12:00:00');
        $this->assertSame(HomeroomAuthorizationStatus::None, $this->service()->forCurrentClass($teacherUser, $class)->status);

        $this->travelTo('2026-10-10 12:00:00');
        $this->assertTrue($this->service()->forCurrentClass($teacherUser, $class)->canManage);

        $this->travelTo('2026-10-20 12:00:00');
        $this->assertTrue($this->service()->forCurrentClass($teacherUser, $class)->canManage);

        $this->travelTo('2026-10-21 12:00:00');
        $decision = $this->service()->forCurrentClass($teacherUser, $class);
        $this->assertFalse($decision->canManage);
        $this->assertTrue($decision->masterMismatch);
    }

    public function test_active_period_that_has_ended_does_not_grant_management(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $period = $this->period(true, '2026-07-01', '2026-09-30');
        $this->assignment($class, $teacher, $period, '2026-07-01');

        $decision = $this->service()->forCurrentClass($teacherUser, $class);

        $this->assertSame(HomeroomAuthorizationStatus::None, $decision->status);
        $this->assertFalse($decision->canManage);
        $this->assertTrue($decision->masterMismatch);
    }

    public function test_future_assignment_is_denied_until_its_start_date_arrives(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $period = $this->period(true);
        $this->assignment($class, $teacher, $period, '2026-10-16');

        $this->assertFalse($this->service()->forCurrentClass($teacherUser, $class)->canManage);

        $this->travelTo('2026-10-16 00:01:00');
        $this->assertTrue($this->service()->forCurrentClass($teacherUser, $class)->canManage);
    }

    public function test_inactive_period_assignment_is_read_only_and_not_current_management(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create();
        $period = $this->period(false);
        $this->assignment($class, $teacher, $period, '2026-10-01');

        $decision = $this->service()->forCurrentClass($teacherUser, $class);

        $this->assertSame(HomeroomAuthorizationStatus::Historical, $decision->status);
        $this->assertTrue($decision->canRead);
        $this->assertFalse($decision->canManage);
    }

    public function test_overlapping_assignment_history_denies_access_as_a_conflict(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $otherTeacher = Guru::factory()->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $period = $this->period(true);
        $this->assignment($class, $teacher, $period, '2026-10-01');
        $this->assignment($class, $otherTeacher, $period, '2026-10-10');

        $decision = $this->service()->forCurrentClass($teacherUser, $class);

        $this->assertSame(HomeroomAuthorizationStatus::Conflict, $decision->status);
        $this->assertFalse($decision->canRead);
        $this->assertFalse($decision->canManage);
    }

    public function test_incomplete_period_history_denies_access_and_disables_legacy_fallback(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $period = $this->period(true, null, null);
        $this->assignment($class, $teacher, $period, '2026-10-01');

        $decision = $this->service()->forCurrentClass($teacherUser, $class);

        $this->assertSame(HomeroomAuthorizationStatus::Incomplete, $decision->status);
        $this->assertFalse($decision->canManage);
    }

    public function test_legacy_master_fallback_is_active_only_and_requires_no_history(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $period = $this->period(true);

        $decision = $this->service()->forCurrentClass($teacherUser, $class);

        $this->assertSame(HomeroomAuthorizationStatus::Legacy, $decision->status);
        $this->assertTrue($decision->canManage);

        $student = Siswa::factory()->create();
        $this->placement($student, $class, $period, '2026-07-01');
        $historical = $this->service()->forStudentOnDate(
            $teacherUser,
            $class,
            $student,
            $period,
            Carbon::parse('2026-08-01'),
        );
        $this->assertSame(HomeroomAuthorizationStatus::None, $historical->status);
        $this->assertFalse($historical->canRead);

        $this->travelTo('2027-01-01 12:00:00');
        $this->assertFalse($this->service()->forCurrentClass($teacherUser, $class)->canManage);
    }

    public function test_ended_history_blocks_legacy_fallback_even_when_master_still_points_to_teacher(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $period = $this->period(true);
        $this->assignment($class, $teacher, $period, '2026-07-01', '2026-09-30');

        $decision = $this->service()->forCurrentClass($teacherUser, $class);

        $this->assertFalse($decision->canManage);
        $this->assertNotSame(HomeroomAuthorizationStatus::Legacy, $decision->status);
        $this->assertTrue($decision->masterMismatch);
    }

    public function test_teacher_can_manage_several_verified_classes_but_not_future_class(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $period = $this->period(true);
        $firstClass = Kelas::factory()->create();
        $secondClass = Kelas::factory()->create();
        $futureClass = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $this->assignment($firstClass, $teacher, $period, '2026-10-01');
        $this->assignment($secondClass, $teacher, $period, '2026-10-01');
        $this->assignment($futureClass, $teacher, $period, '2026-10-16');

        $classes = $this->service()->classesForCurrentManagement($teacherUser);

        $this->assertEqualsCanonicalizing([$firstClass->id, $secondClass->id], $classes->modelKeys());
        $this->assertNotContains($futureClass->id, $classes->modelKeys());
    }

    public function test_active_teacher_can_manage_current_legacy_student_without_any_period_placement_record(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create();
        $student = Siswa::factory()->for($class)->create();
        $period = $this->period(true);
        $this->assignment($class, $teacher, $period, '2026-10-01');

        $decision = $this->service()->forCurrentStudentManagement($teacherUser, $class, $student);

        $this->assertSame(HomeroomAuthorizationStatus::Legacy, $decision->status);
        $this->assertTrue($decision->canRead);
        $this->assertTrue($decision->canManage);
        $this->assertSame(PlacementHistoryStatus::Unknown, $decision->placement?->status);
    }

    public function test_current_student_fallback_does_not_override_known_expired_placement(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create();
        $student = Siswa::factory()->for($class)->create();
        $period = $this->period(true);
        $this->assignment($class, $teacher, $period, '2026-10-01');
        $this->placement($student, $class, $period, '2026-07-01', '2026-10-14');

        $decision = $this->service()->forCurrentStudentManagement($teacherUser, $class, $student);

        $this->assertSame(HomeroomAuthorizationStatus::Unknown, $decision->status);
        $this->assertFalse($decision->canRead);
        $this->assertFalse($decision->canManage);
    }

    public function test_current_student_management_does_not_use_current_class_after_student_moves(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create();
        $otherClass = Kelas::factory()->create();
        $student = Siswa::factory()->for($otherClass)->create();
        $period = $this->period(true);
        $this->assignment($class, $teacher, $period, '2026-10-01');

        $decision = $this->service()->forCurrentStudentManagement($teacherUser, $class, $student);

        $this->assertSame(HomeroomAuthorizationStatus::StudentNotPlaced, $decision->status);
        $this->assertFalse($decision->canManage);
    }

    public function test_user_without_teacher_identity_cannot_receive_homeroom_authority(): void
    {
        $admin = User::factory()->admin()->create();
        $class = Kelas::factory()->create();
        $this->period(true);

        $decision = $this->service()->forCurrentClass($admin, $class);

        $this->assertSame(HomeroomAuthorizationStatus::None, $decision->status);
        $this->assertFalse($decision->canRead);
        $this->assertFalse($decision->canManage);
    }

    public function test_multiple_active_periods_deny_management(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $this->period(true, '2026-07-01', '2026-12-31', 'Ganjil');
        $this->period(true, '2026-07-01', '2026-12-31', 'Genap');

        $decision = $this->service()->forCurrentClass($teacherUser, $class);

        $this->assertSame(HomeroomAuthorizationStatus::Conflict, $decision->status);
        $this->assertFalse($decision->canManage);
    }

    public function test_former_teacher_can_read_a_dated_record_only_with_verified_assignment_and_placement(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create();
        $student = Siswa::factory()->create();
        $period = $this->period(false);
        $assignment = $this->assignment($class, $teacher, $period, '2026-07-01', '2026-09-30');
        $placement = $this->placement($student, $class, $period, '2026-07-01', '2026-09-30');

        $decision = $this->service()->forStudentOnDate(
            $teacherUser,
            $class,
            $student,
            $period,
            Carbon::parse('2026-09-15'),
        );

        $this->assertSame(HomeroomAuthorizationStatus::Historical, $decision->status);
        $this->assertTrue($decision->canRead);
        $this->assertFalse($decision->canManage);
        $this->assertSame($assignment->id, $decision->assignment?->id);
        $this->assertSame(PlacementHistoryStatus::Verified, $decision->placement?->status);
        $this->assertSame($placement->id, $decision->placement?->placement()?->id);
    }

    public function test_former_teacher_cannot_read_a_student_who_joined_after_assignment_ended(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create();
        $student = Siswa::factory()->create();
        $period = $this->period(false);
        $this->assignment($class, $teacher, $period, '2026-07-01', '2026-09-30');
        $this->placement($student, $class, $period, '2026-10-01');

        $decision = $this->service()->forStudentOnDate(
            $teacherUser,
            $class,
            $student,
            $period,
            Carbon::parse('2026-10-05'),
        );

        $this->assertSame(HomeroomAuthorizationStatus::None, $decision->status);
        $this->assertFalse($decision->canRead);
    }

    public function test_historical_student_read_denies_unknown_different_class_and_conflicting_placement(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create();
        $otherClass = Kelas::factory()->create();
        $period = $this->period(false);
        $this->assignment($class, $teacher, $period, '2026-07-01');
        $unknownStudent = Siswa::factory()->create();
        $otherClassStudent = Siswa::factory()->create();
        $conflictedStudent = Siswa::factory()->create();
        $this->placement($otherClassStudent, $otherClass, $period, '2026-07-01');
        $this->placement($conflictedStudent, $class, $period, '2026-07-01');
        $this->placement($conflictedStudent, $otherClass, $period, '2026-07-01');

        $unknown = $this->service()->forStudentOnDate($teacherUser, $class, $unknownStudent, $period, Carbon::parse('2026-08-01'));
        $different = $this->service()->forStudentOnDate($teacherUser, $class, $otherClassStudent, $period, Carbon::parse('2026-08-01'));
        $conflict = $this->service()->forStudentOnDate($teacherUser, $class, $conflictedStudent, $period, Carbon::parse('2026-08-01'));

        $this->assertSame(HomeroomAuthorizationStatus::Unknown, $unknown->status);
        $this->assertSame(HomeroomAuthorizationStatus::StudentNotPlaced, $different->status);
        $this->assertSame(HomeroomAuthorizationStatus::Conflict, $conflict->status);
        $this->assertFalse($unknown->canRead);
        $this->assertFalse($different->canRead);
        $this->assertFalse($conflict->canRead);
    }

    public function test_historical_placement_is_used_even_when_students_current_class_has_changed(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $oldClass = Kelas::factory()->create();
        $newClass = Kelas::factory()->create();
        $student = Siswa::factory()->for($newClass)->create();
        $period = $this->period(false);
        $this->assignment($oldClass, $teacher, $period, '2026-07-01', '2026-09-30');
        $this->placement($student, $oldClass, $period, '2026-07-01', '2026-09-30');
        $this->placement($student, $newClass, $period, '2026-10-01');

        $decision = $this->service()->forStudentOnDate(
            $teacherUser,
            $oldClass,
            $student,
            $period,
            Carbon::parse('2026-09-15'),
        );

        $this->assertSame(HomeroomAuthorizationStatus::Historical, $decision->status);
        $this->assertTrue($decision->canRead);
        $this->assertFalse($decision->canManage);
    }

    public function test_active_successor_can_read_verified_dated_history_read_only(): void
    {
        [$successorUser, $successor] = $this->teacher();
        $formerTeacher = Guru::factory()->create();
        $class = Kelas::factory()->create();
        $student = Siswa::factory()->create();
        $period = $this->period(true);
        $this->assignment($class, $formerTeacher, $period, '2026-07-01', '2026-09-30');
        $this->assignment($class, $successor, $period, '2026-10-01');
        $this->placement($student, $class, $period, '2026-07-01');

        $decision = $this->service()->forStudentOnDate(
            $successorUser,
            $class,
            $student,
            $period,
            Carbon::parse('2026-09-15'),
        );

        $this->assertSame(HomeroomAuthorizationStatus::SuccessorReadOnly, $decision->status);
        $this->assertTrue($decision->canRead);
        $this->assertFalse($decision->canManage);
    }

    public function test_unassigned_teacher_cannot_observe_student_placement_status(): void
    {
        [$teacherUser] = $this->teacher();
        $formerTeacher = Guru::factory()->create();
        $class = Kelas::factory()->create();
        $student = Siswa::factory()->create();
        $period = $this->period(false, '2026-07-01', '2026-12-31');
        $this->assignment($class, $formerTeacher, $period, '2026-07-01');
        $this->placement($student, $class, $period, '2026-07-01');

        $datedDecision = $this->service()->forStudentOnDate(
            $teacherUser,
            $class,
            $student,
            $period,
            Carbon::parse('2026-08-01'),
        );
        $aggregateDecision = $this->service()->forStudentForWholePeriod(
            $teacherUser,
            $class,
            $student,
            $period,
        );

        $this->assertSame(HomeroomAuthorizationStatus::None, $datedDecision->status);
        $this->assertSame(HomeroomAuthorizationStatus::None, $aggregateDecision->status);
        $this->assertNull($datedDecision->placement);
        $this->assertNull($aggregateDecision->placement);
        $this->assertFalse($datedDecision->canRead);
        $this->assertFalse($aggregateDecision->canRead);
    }

    public function test_whole_period_aggregate_requires_full_assignment_and_student_placement_coverage(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create();
        $student = Siswa::factory()->create();
        $period = $this->period(false, '2026-07-01', '2026-12-31');
        $assignment = $this->assignment($class, $teacher, $period, '2026-07-01');
        $this->placement($student, $class, $period, '2026-07-01');

        $decision = $this->service()->forStudentForWholePeriod($teacherUser, $class, $student, $period);

        $this->assertSame(HomeroomAuthorizationStatus::Historical, $decision->status);
        $this->assertTrue($decision->canRead);
        $this->assertFalse($decision->canManage);
        $this->assertSame($assignment->id, $decision->assignment?->id);
    }

    public function test_whole_period_aggregate_denies_partial_assignment_coverage(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create();
        $student = Siswa::factory()->create();
        $period = $this->period(false, '2026-07-01', '2026-12-31');
        $this->assignment($class, $teacher, $period, '2026-09-01');
        $this->placement($student, $class, $period, '2026-07-01');

        $decision = $this->service()->forStudentForWholePeriod($teacherUser, $class, $student, $period);

        $this->assertSame(HomeroomAuthorizationStatus::PartialCoverage, $decision->status);
        $this->assertFalse($decision->canRead);
    }

    public function test_whole_period_aggregate_denies_partial_student_placement(): void
    {
        [$teacherUser, $teacher] = $this->teacher();
        $class = Kelas::factory()->create();
        $student = Siswa::factory()->create();
        $period = $this->period(false, '2026-07-01', '2026-12-31');
        $this->assignment($class, $teacher, $period, '2026-07-01');
        $this->placement($student, $class, $period, '2026-09-01');

        $decision = $this->service()->forStudentForWholePeriod($teacherUser, $class, $student, $period);

        $this->assertSame(HomeroomAuthorizationStatus::Unknown, $decision->status);
        $this->assertFalse($decision->canRead);
    }

    private function teacher(): array
    {
        $user = User::factory()->guru()->create();

        return [$user, Guru::factory()->for($user)->create()];
    }

    private function period(
        bool $active,
        ?string $startDate = '2026-07-01',
        ?string $endDate = '2026-12-31',
        string $semester = 'Ganjil',
    ): TahunAjaran {
        return TahunAjaran::factory()->create([
            'tahun' => '2026/2027',
            'semester' => $semester,
            'aktif' => $active,
            'mulai_pada' => $startDate,
            'berakhir_pada' => $endDate,
        ]);
    }

    private function assignment(
        Kelas $class,
        Guru $teacher,
        TahunAjaran $period,
        string $startDate,
        ?string $endDate = null,
    ): RiwayatWaliKelas {
        $recorder = User::factory()->admin()->create();

        return RiwayatWaliKelas::query()->create([
            'kelas_id' => $class->id,
            'guru_id' => $teacher->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => $startDate,
            'berakhir_pada' => $endDate,
            'dicatat_oleh' => $recorder->id,
            'alasan' => 'Penugasan fixture.',
            'referensi_bukti' => 'SK-AUTH-001',
        ]);
    }

    private function placement(
        Siswa $student,
        Kelas $class,
        TahunAjaran $period,
        string $startDate,
        ?string $endDate = null,
    ): RiwayatPenempatanSiswa {
        return RiwayatPenempatanSiswa::query()->create([
            'siswa_id' => $student->id,
            'kelas_id' => $class->id,
            'tahun_ajaran_id' => $period->id,
            'mulai_pada' => $startDate,
            'berakhir_pada' => $endDate,
        ]);
    }

    private function service(): HomeroomAuthorizationService
    {
        return new HomeroomAuthorizationService(new PlacementHistoryReader);
    }
}
