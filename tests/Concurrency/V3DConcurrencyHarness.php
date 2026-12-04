<?php

use App\Http\Controllers\Admin\GuruController;
use App\Http\Controllers\Admin\KelasController;
use App\Http\Controllers\Admin\KenaikanKelasController;
use App\Http\Controllers\Admin\TahunAjaranController;
use App\Http\Controllers\Guru\RaporSiswaController;
use App\Http\Requests\SaveDataRaporSiswaRequest;
use App\Http\Requests\UpdateTahunAjaranRequest;
use App\Models\DataRaporSiswa;
use App\Models\Guru;
use App\Models\Kelas;
use App\Models\Pengampu;
use App\Models\RiwayatPenempatanSiswa;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use App\Services\HomeroomAuthorizationService;
use App\Services\PlacementHistoryManager;
use App\Services\RiwayatWaliKelasManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

final class V3DConcurrencyHarness
{
    private const TARGET_DATABASE = 'raporku_v3_concurrency';

    public static function runCommand(string $command, array $arguments): never
    {
        if ($command === 'worker') {
            self::worker($arguments[0], $arguments[2]);
        }

        if ($command === 'C01') {
            self::runC01();
            exit(0);
        }

        if ($command === 'C02') {
            self::runC02();
            exit(0);
        }

        if ($command === 'C03') {
            self::runC03();
            exit(0);
        }

        if ($command === 'C04') {
            self::runC04();
            exit(0);
        }

        if ($command === 'C05-class' || $command === 'C05-period') {
            self::runC05(substr($command, 4));
            exit(0);
        }

        if ($command === 'C06') {
            self::runC06();
            exit(0);
        }

        if ($command === 'C07') {
            self::runC07();
            exit(0);
        }

        if ($command === 'C08') {
            self::runC08();
            exit(0);
        }

        if ($command === 'C09-decision-first' || $command === 'C09-placement-first') {
            self::runC09(substr($command, 4));
            exit(0);
        }

        if ($command === 'C09-promotion-lock') {
            self::runC09PromotionLock();
            exit(0);
        }

        if ($command === 'C10-decision-first' || $command === 'C10-assignment-first') {
            self::runC10(substr($command, 4));
            exit(0);
        }

        if ($command === 'C11-decision-first' || $command === 'C11-period-first') {
            self::runC11(substr($command, 4));
            exit(0);
        }

        if ($command === 'C12') {
            self::runC12();
            exit(0);
        }

        fwrite(STDERR, "Usage: php tests/Concurrency/V3DConcurrencyHarness.php C01-C12 or C09-promotion-lock\n");
        exit(2);
    }

    private static function connectToTarget(): object
    {
        $configuredDatabase = config('database.connections.mysql.database');
        $configuredHost = config('database.connections.mysql.host');
        $configuredPort = config('database.connections.mysql.port');

        if (
            $configuredDatabase !== self::TARGET_DATABASE
            || $configuredHost !== '127.0.0.1'
            || (int) $configuredPort !== 3306
        ) {
            throw new RuntimeException('Configured DB guard failed.');
        }

        config(['database.connections.mysql.database' => self::TARGET_DATABASE]);
        config(['database.default' => 'mysql']);
        DB::purge('mysql');
        DB::setDefaultConnection('mysql');

        $identity = DB::connection('mysql')->selectOne(
            'SELECT DATABASE() AS db, @@port AS port, VERSION() AS version, CONNECTION_ID() AS connection_id, '
            .'@@transaction_isolation AS isolation_level'
        );

        if (
            $identity->db !== self::TARGET_DATABASE
            || (int) $identity->port !== 3306
            || ! str_contains((string) $identity->version, '8.0.43')
        ) {
            throw new RuntimeException('Runtime DB guard failed.');
        }

        DB::connection('mysql')->statement('SET SESSION innodb_lock_wait_timeout = 8');
        DB::connection('mysql')->statement('SET SESSION lock_wait_timeout = 8');

        return $identity;
    }

    private static function worker(string $role, string $barrierPath): never
    {
        $identity = self::connectToTarget();
        $fixture = json_decode(file_get_contents($barrierPath.'/fixture.json'), true, flags: JSON_THROW_ON_ERROR);

        if (isset($fixture['test_now'])) {
            Carbon::setTestNow($fixture['test_now']);
        }

        $context = [
            'role' => $role,
            'pid' => getmypid(),
            'database' => $identity->db,
            'connection_id' => (int) $identity->connection_id,
            'isolation_level' => $identity->isolation_level,
            'lock_timeout' => 8,
        ];

        try {
            if ($role === 'A') {
                DB::beginTransaction();

                foreach ($fixture['locks'] as $lock) {
                    $table = $lock['table'];
                    $row = DB::table($table)->where('id', $lock['id'])->lockForUpdate()->first();

                    if ($row === null) {
                        throw new RuntimeException('Configured lock row missing.');
                    }
                }

                self::writeEvent($barrierPath, 'A-ready', $context + ['at' => microtime(true)]);
                self::waitForSignal($barrierPath.'/release-A', 30);
            } else {
                self::writeEvent($barrierPath, 'B-attempting', $context + ['at' => microtime(true)]);
            }

            $context['action_started_at'] = microtime(true);
            $result = self::executeAction($fixture[$role]);
            $context['action_finished_at'] = microtime(true);

            if ($role === 'A') {
                DB::commit();
            }

            self::writeEvent($barrierPath, $role.'-done', $context + ['result' => $result]);
            exit(0);
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack(0);
            }

            $failure = [
                'exception' => $exception::class,
                'sqlstate' => $exception instanceof QueryException
                    ? ($exception->errorInfo[0] ?? null)
                    : null,
                'mysql_code' => $exception instanceof QueryException
                    ? ($exception->errorInfo[1] ?? null)
                    : null,
                'database_diagnostic' => $exception instanceof QueryException
                    ? substr((string) ($exception->errorInfo[2] ?? ''), 0, 240)
                    : null,
                'http_status' => $exception instanceof HttpExceptionInterface
                    ? $exception->getStatusCode()
                    : null,
                'validation_fields' => $exception instanceof ValidationException
                    ? array_keys($exception->errors())
                    : [],
                'diagnostic' => $exception instanceof LogicException
                    ? substr($exception->getMessage(), 0, 240)
                    : null,
            ];

            self::writeEvent($barrierPath, $role.'-done', $context + [
                'action_started_at' => $context['action_started_at'] ?? null,
                'action_finished_at' => microtime(true),
                'result' => ['status' => 'exception'] + $failure,
            ]);
            exit(1);
        }
    }

    /** @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    private static function executeAction(array $action): array
    {
        return match ($action['type']) {
            'assign' => self::assign($action),
            'close' => self::closeAssignment($action),
            'correct' => self::correctAssignment($action),
            'update_period' => self::updatePeriod($action),
            'delete_guru' => self::deleteGuru($action),
            'delete_class' => self::deleteClass($action),
            'delete_period' => self::deletePeriod($action),
            'place' => self::placeStudent($action),
            'save_decision' => self::saveDecision($action),
            default => throw new InvalidArgumentException('Unsupported harness action.'),
        };
    }

    /** @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    private static function assign(array $action): array
    {
        $assignment = app(RiwayatWaliKelasManager::class)->assign(
            User::query()->findOrFail($action['actor_id']),
            $action['class_id'],
            $action['teacher_id'],
            $action['period_id'],
            $action['start_date'],
            'Fixture sintetis '.$action['case_id'],
            'TEST-'.$action['case_id'],
        );

        return ['status' => 'success', 'assignment_id' => $assignment->id];
    }

    /** @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    private static function closeAssignment(array $action): array
    {
        $assignment = app(RiwayatWaliKelasManager::class)->close(
            User::query()->findOrFail($action['actor_id']),
            $action['assignment_id'],
            $action['end_date'],
            'Penutupan sintetis '.$action['case_id'],
            'TEST-'.$action['case_id'].'-CLOSE',
        );

        return ['status' => 'success', 'assignment_id' => $assignment->id];
    }

    /** @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    private static function correctAssignment(array $action): array
    {
        $assignment = app(RiwayatWaliKelasManager::class)->correct(
            User::query()->findOrFail($action['actor_id']),
            $action['assignment_id'],
            $action['teacher_id'],
            $action['start_date'],
            $action['end_date'],
            'Koreksi sintetis '.$action['case_id'],
            'TEST-'.$action['case_id'].'-CORRECT',
        );

        return ['status' => 'success', 'assignment_id' => $assignment->id];
    }

    /** @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    private static function updatePeriod(array $action): array
    {
        $period = TahunAjaran::query()->findOrFail($action['period_id']);
        $request = UpdateTahunAjaranRequest::create('/admin/tahun-ajaran/'.$period->id, 'PUT', [
            'tahun' => $period->tahun,
            'semester' => $period->semester,
            'aktif' => $action['active'] ?? $period->aktif,
            'mulai_pada' => $action['new_start'],
            'berakhir_pada' => $action['new_end'],
        ]);
        $route = new Route(['PUT'], 'admin/tahun-ajaran/{tahun_ajaran}', static fn (): null => null);
        $route->bind($request);
        $route->setParameter('tahun_ajaran', $period);
        $request->setRouteResolver(static fn () => $route);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->setUserResolver(fn () => User::query()->findOrFail($action['actor_id']));
        $request->validateResolved();

        app(TahunAjaranController::class)->update($request, $period);

        return ['status' => 'success', 'period_id' => $period->id];
    }

    /** @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    private static function deleteGuru(array $action): array
    {
        $response = app(GuruController::class)->destroy(Guru::query()->findOrFail($action['teacher_id']));

        return ['status' => 'returned', 'http_status' => $response->getStatusCode()];
    }

    /** @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    private static function deleteClass(array $action): array
    {
        $response = app(KelasController::class)->destroy(Kelas::query()->findOrFail($action['class_id']));

        return ['status' => 'returned', 'http_status' => $response->getStatusCode()];
    }

    /** @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    private static function deletePeriod(array $action): array
    {
        $response = app(TahunAjaranController::class)->destroy(
            TahunAjaran::query()->findOrFail($action['period_id'])
        );

        return ['status' => 'returned', 'http_status' => $response->getStatusCode()];
    }

    /** @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    private static function placeStudent(array $action): array
    {
        Carbon::setTestNow($action['test_now']);
        $request = Request::create('/admin/keputusan-kenaikan/penempatan', 'POST', $action['payload']);
        $request->setUserResolver(fn () => User::query()->findOrFail($action['actor_id']));
        $response = app(KenaikanKelasController::class)->place(
            $request,
            app(PlacementHistoryManager::class),
        );

        return ['status' => 'returned', 'http_status' => $response->getStatusCode()];
    }

    /** @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    private static function saveDecision(array $action): array
    {
        Carbon::setTestNow($action['test_now']);
        $request = SaveDataRaporSiswaRequest::create(
            '/guru/wali-kelas/siswa/'.$action['student_id'].'/data-rapor',
            'PUT',
            $action['payload'],
        );
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->setUserResolver(fn () => User::query()->findOrFail($action['actor_id']));
        $request->validateResolved();
        $response = app(RaporSiswaController::class)->update(
            $request,
            Siswa::query()->findOrFail($action['student_id']),
        );

        return ['status' => 'returned', 'http_status' => $response->getStatusCode()];
    }

    /** @param array<string, mixed> $payload */
    private static function writeEvent(string $directory, string $name, array $payload): void
    {
        file_put_contents(
            $directory.'/'.$name.'.json',
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            LOCK_EX,
        );
    }

    private static function waitForSignal(string $path, int $timeoutSeconds): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (! is_file($path)) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Harness barrier timed out.');
            }

            usleep(10000);
        }
    }

    private static function readEvent(string $directory, string $name): ?array
    {
        $path = $directory.'/'.$name.'.json';

        if (! is_file($path)) {
            return null;
        }

        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function runC01(): void
    {
        self::connectToTarget();

        $caseId = 'C01-'.bin2hex(random_bytes(4));
        $adminA = User::factory()->admin()->create();
        $adminB = User::factory()->admin()->create();
        $teacherA = Guru::factory()->create();
        $teacherB = Guru::factory()->create();
        $class = Kelas::factory()->create();
        $startYear = self::availableStartYear();
        $period = TahunAjaran::factory()->create([
            'tahun' => $startYear.'/'.($startYear + 1),
            'semester' => 'Ganjil',
            'aktif' => false,
            'mulai_pada' => $startYear.'-07-01',
            'berakhir_pada' => ($startYear + 1).'-06-30',
        ]);
        $fixture = [
            'case_id' => $caseId,
            'locks' => [['table' => 'kelas', 'id' => $class->id]],
            'A' => [
                'type' => 'assign', 'case_id' => $caseId, 'actor_id' => $adminA->id,
                'class_id' => $class->id, 'teacher_id' => $teacherA->id,
                'period_id' => $period->id, 'start_date' => $startYear.'-07-01',
            ],
            'B' => [
                'type' => 'assign', 'case_id' => $caseId, 'actor_id' => $adminB->id,
                'class_id' => $class->id, 'teacher_id' => $teacherB->id,
                'period_id' => $period->id, 'start_date' => $startYear.'-07-01',
            ],
        ];
        self::runSynchronizedCase($caseId, $fixture, [
            'class_id' => $class->id,
            'period_id' => $period->id,
            'admin_ids' => [$adminA->id, $adminB->id],
            'teacher_ids' => [$teacherA->id, $teacherB->id],
        ], function (array $workerA, array $workerB) use ($class, $teacherA): array {
            $assignmentCount = DB::table('riwayat_wali_kelas')->where('kelas_id', $class->id)->count();
            $assignments = DB::table('riwayat_wali_kelas')->where('kelas_id', $class->id)->get();
            $auditCount = DB::table('riwayat_wali_kelas_audit')
                ->whereIn('riwayat_wali_kelas_id', $assignments->pluck('id'))
                ->count();

            return [
                'assignment_count' => $assignmentCount,
                'audit_count' => $auditCount,
                'only_first_worker_assignment' => $assignments->count() === 1
                    && (int) $assignments->first()->guru_id === (int) $teacherA->id,
                'valid' => $assignmentCount === 1 && $auditCount === 1
                    && $workerA['result']['status'] === 'success'
                    && $workerB['result']['exception'] === ValidationException::class,
            ];
        });
    }

    private static function runC02(): void
    {
        self::connectToTarget();

        $caseId = 'C02-'.bin2hex(random_bytes(4));
        $adminA = User::factory()->admin()->create();
        $adminB = User::factory()->admin()->create();
        $teacherA = Guru::factory()->create();
        $teacherB = Guru::factory()->create();
        $class = Kelas::factory()->create();
        $startYear = self::availableStartYear();
        $period = self::makePeriod($startYear);
        $original = app(RiwayatWaliKelasManager::class)->assign(
            $adminA,
            $class->id,
            $teacherA->id,
            $period->id,
            $startYear.'-07-01',
            'Fixture awal '.$caseId,
            'TEST-'.$caseId.'-INITIAL',
        );
        $fixture = [
            'case_id' => $caseId,
            'locks' => [['table' => 'kelas', 'id' => $class->id]],
            'A' => [
                'type' => 'close', 'case_id' => $caseId, 'actor_id' => $adminA->id,
                'assignment_id' => $original->id, 'end_date' => $startYear.'-12-31',
            ],
            'B' => [
                'type' => 'correct', 'case_id' => $caseId, 'actor_id' => $adminB->id,
                'assignment_id' => $original->id, 'teacher_id' => $teacherB->id,
                'start_date' => $startYear.'-07-01', 'end_date' => ($startYear + 1).'-01-31',
            ],
        ];

        self::runSynchronizedCase($caseId, $fixture, [
            'class_id' => $class->id,
            'period_id' => $period->id,
            'assignment_id' => $original->id,
            'admin_ids' => [$adminA->id, $adminB->id],
            'teacher_ids' => [$teacherA->id, $teacherB->id],
        ], function (array $workerA, array $workerB) use ($original, $teacherB, $startYear): array {
            $assignment = DB::table('riwayat_wali_kelas')->find($original->id);
            $audits = DB::table('riwayat_wali_kelas_audit')
                ->where('riwayat_wali_kelas_id', $original->id)
                ->orderBy('id')
                ->get();
            $before = json_decode($audits->last()->data_sebelum, true);
            $after = json_decode($audits->last()->data_sesudah, true);

            return [
                'worker_a_status' => $workerA['result']['status'] ?? null,
                'worker_b_status' => $workerB['result']['status'] ?? null,
                'final_teacher_id' => $assignment->guru_id,
                'final_end_date' => $assignment->berakhir_pada,
                'audit_count' => $audits->count(),
                'correction_before_had_close_date' => ($before['berakhir_pada'] ?? null) === $startYear.'-12-31',
                'correction_after_end_date' => ($after['berakhir_pada'] ?? null) === ($startYear + 1).'-01-31',
                'valid' => $workerA['result']['status'] === 'success'
                    && $workerB['result']['status'] === 'success'
                    && (int) $assignment->guru_id === (int) $teacherB->id
                    && $assignment->berakhir_pada === ($startYear + 1).'-01-31'
                    && $audits->count() === 3
                    && ($before['berakhir_pada'] ?? null) === $startYear.'-12-31'
                    && ($after['berakhir_pada'] ?? null) === ($startYear + 1).'-01-31',
            ];
        });
    }

    private static function runC03(): void
    {
        self::connectToTarget();

        $caseId = 'C03-'.bin2hex(random_bytes(4));
        $adminA = User::factory()->admin()->create();
        $adminB = User::factory()->admin()->create();
        $teacher = Guru::factory()->create();
        $class = Kelas::factory()->create();
        $startYear = self::availableStartYear();
        $period = self::makePeriod($startYear);
        $fixture = [
            'case_id' => $caseId,
            'locks' => [['table' => 'kelas', 'id' => $class->id]],
            'A' => [
                'type' => 'assign', 'case_id' => $caseId, 'actor_id' => $adminA->id,
                'class_id' => $class->id, 'teacher_id' => $teacher->id,
                'period_id' => $period->id, 'start_date' => $startYear.'-07-01',
            ],
            'B' => [
                'type' => 'update_period', 'case_id' => $caseId, 'actor_id' => $adminB->id,
                'period_id' => $period->id, 'new_start' => $startYear.'-08-01',
                'new_end' => ($startYear + 1).'-06-30',
            ],
        ];

        self::runSynchronizedCase($caseId, $fixture, [
            'class_id' => $class->id,
            'period_id' => $period->id,
            'admin_ids' => [$adminA->id, $adminB->id],
            'teacher_ids' => [$teacher->id],
        ], function (array $workerA, array $workerB) use ($class, $period, $startYear): array {
            $assignmentCount = DB::table('riwayat_wali_kelas')->where('kelas_id', $class->id)->count();
            $freshPeriod = TahunAjaran::query()->findOrFail($period->id);
            $auditCount = DB::table('riwayat_wali_kelas_audit')
                ->whereIn('riwayat_wali_kelas_id', function ($query) use ($class): void {
                    $query->select('id')->from('riwayat_wali_kelas')->where('kelas_id', $class->id);
                })
                ->count();

            return [
                'assignment_count' => $assignmentCount,
                'audit_count' => $auditCount,
                'period_start_unchanged' => $freshPeriod->mulai_pada->toDateString() === $startYear.'-07-01',
                'worker_b_validation_fields' => $workerB['result']['validation_fields'] ?? [],
                'valid' => $workerA['result']['status'] === 'success'
                    && ($workerB['result']['exception'] ?? null) === ValidationException::class
                    && $assignmentCount === 1 && $auditCount === 1
                    && $freshPeriod->mulai_pada->toDateString() === $startYear.'-07-01',
            ];
        });
    }

    private static function runC04(): void
    {
        self::connectToTarget();

        $caseId = 'C04-'.bin2hex(random_bytes(4));
        $adminA = User::factory()->admin()->create();
        $adminB = User::factory()->admin()->create();
        $teacher = Guru::factory()->create();
        $class = Kelas::factory()->create();
        $startYear = self::availableStartYear();
        $period = self::makePeriod($startYear);
        $fixture = [
            'case_id' => $caseId,
            'locks' => [
                ['table' => 'kelas', 'id' => $class->id],
                ['table' => 'guru', 'id' => $teacher->id],
            ],
            'A' => [
                'type' => 'assign', 'case_id' => $caseId, 'actor_id' => $adminA->id,
                'class_id' => $class->id, 'teacher_id' => $teacher->id,
                'period_id' => $period->id, 'start_date' => $startYear.'-07-01',
            ],
            'B' => ['type' => 'delete_guru', 'teacher_id' => $teacher->id],
        ];

        self::runSynchronizedCase($caseId, $fixture, [
            'class_id' => $class->id, 'period_id' => $period->id,
            'admin_ids' => [$adminA->id, $adminB->id], 'teacher_id' => $teacher->id,
        ], function (array $workerA, array $workerB) use ($class, $teacher): array {
            $assignments = DB::table('riwayat_wali_kelas')->where('kelas_id', $class->id)->get();
            $auditCount = DB::table('riwayat_wali_kelas_audit')
                ->whereIn('riwayat_wali_kelas_id', $assignments->pluck('id'))->count();
            $teacherExists = DB::table('guru')->where('id', $teacher->id)->exists();

            return [
                'teacher_exists' => $teacherExists,
                'assignment_count' => $assignments->count(),
                'audit_count' => $auditCount,
                'valid' => $workerA['result']['status'] === 'success'
                    && $workerB['result']['status'] === 'returned'
                    && $workerB['result']['http_status'] === 302
                    && $teacherExists && $assignments->count() === 1 && $auditCount === 1,
            ];
        });
    }

    private static function runC05(string $parentType): void
    {
        self::connectToTarget();

        $caseId = 'C05-'.$parentType.'-'.bin2hex(random_bytes(3));
        $adminA = User::factory()->admin()->create();
        $adminB = User::factory()->admin()->create();
        $teacher = Guru::factory()->create();
        $class = Kelas::factory()->create();
        $startYear = self::availableStartYear();
        $period = self::makePeriod($startYear);
        $parentId = $parentType === 'class' ? $class->id : $period->id;
        $deleteAction = $parentType === 'class'
            ? ['type' => 'delete_class', 'class_id' => $class->id]
            : ['type' => 'delete_period', 'period_id' => $period->id];
        $fixture = [
            'case_id' => $caseId,
            'locks' => [
                ['table' => 'kelas', 'id' => $class->id],
                ['table' => 'tahun_ajaran', 'id' => $period->id],
            ],
            'A' => [
                'type' => 'assign', 'case_id' => $caseId, 'actor_id' => $adminA->id,
                'class_id' => $class->id, 'teacher_id' => $teacher->id,
                'period_id' => $period->id, 'start_date' => $startYear.'-07-01',
            ],
            'B' => $deleteAction,
        ];

        self::runSynchronizedCase($caseId, $fixture, [
            'parent_type' => $parentType, 'parent_id' => $parentId,
            'class_id' => $class->id, 'period_id' => $period->id,
            'admin_ids' => [$adminA->id, $adminB->id], 'teacher_id' => $teacher->id,
        ], function (array $workerA, array $workerB) use ($class, $period, $parentType): array {
            $parentExists = $parentType === 'class'
                ? DB::table('kelas')->where('id', $class->id)->exists()
                : DB::table('tahun_ajaran')->where('id', $period->id)->exists();
            $assignments = DB::table('riwayat_wali_kelas')->where('kelas_id', $class->id)->get();
            $auditCount = DB::table('riwayat_wali_kelas_audit')
                ->whereIn('riwayat_wali_kelas_id', $assignments->pluck('id'))->count();

            return [
                'parent_exists' => $parentExists,
                'assignment_count' => $assignments->count(),
                'audit_count' => $auditCount,
                'valid' => $workerA['result']['status'] === 'success'
                    && $workerB['result']['status'] === 'returned'
                    && $workerB['result']['http_status'] === 302
                    && $parentExists && $assignments->count() === 1 && $auditCount === 1,
            ];
        });
    }

    private static function runC06(): void
    {
        self::connectToTarget();

        $caseId = 'C06-'.bin2hex(random_bytes(4));
        $adminA = User::factory()->admin()->create();
        $adminB = User::factory()->admin()->create();
        $teacherA = Guru::factory()->create();
        $teacherB = Guru::factory()->create();
        $class = Kelas::factory()->create();
        $firstYear = self::availableStartYear();
        $firstPeriod = self::makePeriod($firstYear);
        $secondYear = self::availableStartYear();
        $secondPeriod = TahunAjaran::factory()->create([
            'tahun' => $secondYear.'/'.($secondYear + 1),
            'semester' => 'Ganjil',
            'aktif' => false,
            'mulai_pada' => $firstYear.'-07-01',
            'berakhir_pada' => ($firstYear + 1).'-06-30',
        ]);
        $fixture = [
            'case_id' => $caseId,
            'locks' => [['table' => 'kelas', 'id' => $class->id]],
            'A' => [
                'type' => 'assign', 'case_id' => $caseId, 'actor_id' => $adminA->id,
                'class_id' => $class->id, 'teacher_id' => $teacherA->id,
                'period_id' => $firstPeriod->id, 'start_date' => $firstYear.'-07-01',
            ],
            'B' => [
                'type' => 'assign', 'case_id' => $caseId, 'actor_id' => $adminB->id,
                'class_id' => $class->id, 'teacher_id' => $teacherB->id,
                'period_id' => $secondPeriod->id, 'start_date' => $firstYear.'-07-01',
            ],
        ];

        self::runSynchronizedCase($caseId, $fixture, [
            'class_id' => $class->id, 'period_ids' => [$firstPeriod->id, $secondPeriod->id],
            'admin_ids' => [$adminA->id, $adminB->id], 'teacher_ids' => [$teacherA->id, $teacherB->id],
        ], function (array $workerA, array $workerB) use ($class): array {
            $assignments = DB::table('riwayat_wali_kelas')->where('kelas_id', $class->id)->get();
            $auditCount = DB::table('riwayat_wali_kelas_audit')
                ->whereIn('riwayat_wali_kelas_id', $assignments->pluck('id'))->count();

            return [
                'assignment_count' => $assignments->count(),
                'audit_count' => $auditCount,
                'period_ids' => $assignments->pluck('tahun_ajaran_id')->all(),
                'valid' => $workerA['result']['status'] === 'success'
                    && ($workerB['result']['exception'] ?? null) === ValidationException::class
                    && $assignments->count() === 1 && $auditCount === 1,
            ];
        });
    }

    private static function runC07(): void
    {
        self::connectToTarget();

        $caseId = 'C07-'.bin2hex(random_bytes(4));
        $adminA = User::factory()->admin()->create();
        $adminB = User::factory()->admin()->create();
        $teacher = Guru::factory()->create();
        $class = Kelas::factory()->create(['wali_kelas_id' => $teacher->id]);
        $activeYear = self::availableStartYear();
        $activePeriod = self::makePeriod($activeYear);
        $activePeriod->update(['aktif' => true]);
        $futureYear = self::availableStartYear();
        $futurePeriod = self::makePeriod($futureYear);
        $fixture = [
            'case_id' => $caseId,
            'locks' => [
                ['table' => 'kelas', 'id' => $class->id],
                ['table' => 'tahun_ajaran', 'id' => $futurePeriod->id],
            ],
            'A' => [
                'type' => 'assign', 'case_id' => $caseId, 'actor_id' => $adminA->id,
                'class_id' => $class->id, 'teacher_id' => $teacher->id,
                'period_id' => $futurePeriod->id, 'start_date' => $futureYear.'-07-01',
            ],
            'B' => [
                'type' => 'update_period', 'case_id' => $caseId, 'actor_id' => $adminB->id,
                'period_id' => $futurePeriod->id, 'active' => true,
                'new_start' => $futureYear.'-07-01', 'new_end' => ($futureYear + 1).'-06-30',
            ],
        ];

        self::runSynchronizedCase($caseId, $fixture, [
            'class_id' => $class->id, 'active_period_id' => $activePeriod->id,
            'future_period_id' => $futurePeriod->id, 'admin_ids' => [$adminA->id, $adminB->id],
            'teacher_id' => $teacher->id,
        ], function (array $workerA, array $workerB) use ($class, $futurePeriod, $teacher): array {
            $activeCount = TahunAjaran::query()->where('aktif', true)->count();
            $updatedClass = Kelas::query()->findOrFail($class->id);
            $decision = app(HomeroomAuthorizationService::class)
                ->forCurrentClass($teacher->user()->firstOrFail(), $updatedClass);

            return [
                'active_period_count' => $activeCount,
                'future_period_active' => (bool) $futurePeriod->fresh()->aktif,
                'future_assignment_access_before_start' => $decision->canManage,
                'master_teacher_preserved' => (int) $updatedClass->wali_kelas_id === (int) $teacher->id,
                'valid' => $workerA['result']['status'] === 'success'
                    && $workerB['result']['status'] === 'success'
                    && $activeCount === 1 && $futurePeriod->fresh()->aktif
                    && ! $decision->canManage
                    && (int) $updatedClass->wali_kelas_id === (int) $teacher->id,
            ];
        });
    }

    private static function runC08(): void
    {
        $context = self::makeDecisionFixture('C08', false, true, true, 'naik');
        $sourceEnd = $context['target_start'].'-06-30';
        $targetStart = $context['target_start'].'-07-01';
        $payload = self::placementPayload($context, $sourceEnd, $targetStart);
        $fixture = [
            'case_id' => $context['case_id'],
            'test_now' => $context['test_now'],
            'locks' => [['table' => 'siswa', 'id' => $context['student']->id]],
            'A' => [
                'type' => 'place', 'actor_id' => $context['admin_a']->id,
                'test_now' => $context['test_now'], 'payload' => $payload,
            ],
            'B' => [
                'type' => 'place', 'actor_id' => $context['admin_b']->id,
                'test_now' => $context['test_now'], 'payload' => $payload,
            ],
        ];

        self::runSynchronizedCase($context['case_id'], $fixture, [
            'student_id' => $context['student']->id,
            'class_ids' => [$context['source_class']->id, $context['target_class']->id],
            'period_ids' => [$context['source_period']->id, $context['target_period']->id],
            'admin_ids' => [$context['admin_a']->id, $context['admin_b']->id],
        ], function (array $workerA, array $workerB) use ($context, $sourceEnd, $targetStart): array {
            $placements = RiwayatPenempatanSiswa::query()
                ->where('siswa_id', $context['student']->id)
                ->orderBy('id')
                ->get();
            $audits = DB::table('riwayat_penempatan_siswa_audit')
                ->whereIn('riwayat_penempatan_siswa_id', $placements->modelKeys())
                ->orderBy('id')
                ->get();
            $student = Siswa::query()->findOrFail($context['student']->id);

            return [
                'placement_count' => $placements->count(),
                'audit_count' => $audits->count(),
                'source_closed_at' => $placements->first()?->berakhir_pada?->toDateString(),
                'target_started_at' => $placements->last()?->mulai_pada?->toDateString(),
                'student_master_class_id' => $student->kelas_id,
                'decision' => DataRaporSiswa::query()
                    ->where('siswa_id', $student->id)
                    ->where('tahun_ajaran_id', $context['source_period']->id)
                    ->value('keputusan_kenaikan'),
                'valid' => $workerA['result']['http_status'] === 302
                    && ($workerB['result']['exception'] ?? null) === ValidationException::class
                    && $placements->count() === 2 && $audits->count() === 3
                    && $placements->first()->berakhir_pada->toDateString() === $sourceEnd
                    && $placements->last()->mulai_pada->toDateString() === $targetStart
                    && (int) $student->kelas_id === (int) $context['target_class']->id
                    && DataRaporSiswa::query()
                        ->where('siswa_id', $student->id)
                        ->where('tahun_ajaran_id', $context['source_period']->id)
                        ->value('keputusan_kenaikan') === 'naik',
            ];
        });
    }

    private static function runC09(string $order): void
    {
        $decisionFirst = $order === 'decision-first';
        $context = self::makeDecisionFixture(
            'C09-'.$order,
            $decisionFirst,
            ! $decisionFirst,
            true,
            'naik',
        );
        $sourceEnd = $context['target_start'].'-06-30';
        $targetStart = $context['target_start'].'-07-01';
        $payload = self::placementPayload($context, $sourceEnd, $targetStart);
        $decisionAction = [
            'type' => 'save_decision', 'actor_id' => $context['teacher']->user_id,
            'student_id' => $context['student']->id, 'test_now' => $context['test_now'],
            'payload' => [
                'tahun_ajaran_id' => $context['source_period']->id,
                'keputusan_kenaikan' => $order === 'decision-first' ? 'tidak_naik' : null,
            ],
        ];
        $placeAction = [
            'type' => 'place', 'actor_id' => $context['admin_a']->id,
            'test_now' => $context['test_now'], 'payload' => $payload,
        ];
        $fixture = [
            'case_id' => $context['case_id'],
            'test_now' => $context['test_now'],
            'locks' => [['table' => 'siswa', 'id' => $context['student']->id]],
            'A' => $decisionFirst ? $decisionAction : $placeAction,
            'B' => $decisionFirst ? $placeAction : $decisionAction,
        ];

        self::runSynchronizedCase($context['case_id'], $fixture, [
            'order' => $order, 'student_id' => $context['student']->id,
            'source_period_id' => $context['source_period']->id,
            'target_period_id' => $context['target_period']->id,
            'admin_ids' => [$context['admin_a']->id, $context['admin_b']->id],
        ], function (array $workerA, array $workerB) use ($context, $decisionFirst): array {
            $placements = RiwayatPenempatanSiswa::query()
                ->where('siswa_id', $context['student']->id)->orderBy('id')->get();
            $decision = DataRaporSiswa::query()
                ->where('siswa_id', $context['student']->id)
                ->where('tahun_ajaran_id', $context['source_period']->id)
                ->value('keputusan_kenaikan');
            $audits = DB::table('riwayat_penempatan_siswa_audit')
                ->whereIn('riwayat_penempatan_siswa_id', $placements->modelKeys())->count();

            $expectedDecision = $decisionFirst ? 'tidak_naik' : 'naik';
            $expectedPlacementCount = $decisionFirst ? 1 : 2;
            $expectedAuditCount = $decisionFirst ? 1 : 3;
            $workerBValid = $decisionFirst
                ? ($workerB['result']['validation_fields'] ?? []) === ['mulai_pada']
                : ($workerB['result']['http_status'] ?? null) === 403;

            return [
                'active_period_count' => TahunAjaran::query()->where('aktif', true)->count(),
                'decision' => $decision,
                'placement_count' => $placements->count(),
                'placement_audit_count' => $audits,
                'worker_results' => [
                    $workerA['result']['status'] ?? $workerA['result']['exception'] ?? null,
                    $workerB['result']['status'] ?? $workerB['result']['exception'] ?? null,
                ],
                'expected_worker_b_outcome' => $workerBValid,
                'valid' => $decision === $expectedDecision
                    && $placements->count() === $expectedPlacementCount
                    && $audits === $expectedAuditCount && $workerBValid
                    && TahunAjaran::query()->where('aktif', true)->count() === 1
                    && $workerA['database'] === self::TARGET_DATABASE
                    && $workerB['database'] === self::TARGET_DATABASE,
                'coverage_note' => 'The two operations cannot both satisfy their active-period guards simultaneously; whichever period state permits the winning operation remains authoritative after the lock wait.',
            ];
        });
    }

    private static function runC09PromotionLock(): void
    {
        $identity = self::connectToTarget();
        $activeTransactions = (int) DB::selectOne(
            'SELECT COUNT(*) AS transaction_count FROM information_schema.innodb_trx'
        )->transaction_count;

        if ($activeTransactions !== 0) {
            throw new RuntimeException('Unexpected active InnoDB transaction before focused test.');
        }

        $context = self::makeDecisionFixture('C09-promotion-lock', true, false, false, 'naik');
        Carbon::setTestNow($context['test_now']);
        $sourcePlacement = RiwayatPenempatanSiswa::query()
            ->where('siswa_id', $context['student']->id)
            ->where('tahun_ajaran_id', $context['source_period']->id)
            ->firstOrFail();
        $sourceEnd = $context['source_period']->berakhir_pada->toDateString();
        app(PlacementHistoryManager::class)->close(
            $context['admin_a'],
            $sourcePlacement->id,
            $sourceEnd,
            'Menutup periode sumber sebelum placement terjadwal '.$context['case_id'],
            'TEST-'.$context['case_id'].'-SOURCE-CLOSE',
        );
        $targetPlacement = app(PlacementHistoryManager::class)->record(
            $context['admin_a'],
            $context['student']->id,
            $context['target_class']->id,
            $context['target_period']->id,
            $context['target_start'].'-07-01',
            null,
            'Placement tujuan terjadwal untuk verifikasi lock '.$context['case_id'],
            'TEST-'.$context['case_id'].'-TARGET-PLACEMENT',
        );
        Pengampu::factory()->create([
            'kelas_id' => $context['source_class']->id,
            'tahun_ajaran_id' => $context['source_period']->id,
        ]);
        $report = DataRaporSiswa::query()
            ->where('siswa_id', $context['student']->id)
            ->where('tahun_ajaran_id', $context['source_period']->id)
            ->firstOrFail();
        $decisionBefore = $report->keputusan_kenaikan;
        $report->update([
            'sakit' => 2,
            'kokurikuler' => 'Data rapor awal '.$context['case_id'],
        ]);
        $homeroomDecision = app(HomeroomAuthorizationService::class)->forCurrentStudentManagement(
            $context['teacher']->user,
            $context['source_class'],
            $context['student'],
        );

        $attempts = [];

        foreach ([
            'tidak_naik' => 'TEST-'.$context['case_id'].'-CHANGE',
            '' => 'TEST-'.$context['case_id'].'-CLEAR',
        ] as $decision => $attemptReference) {
            try {
                $attempts[] = self::saveDecision([
                    'actor_id' => $context['teacher']->user_id,
                    'student_id' => $context['student']->id,
                    'test_now' => $context['test_now'],
                    'payload' => [
                        'tahun_ajaran_id' => $context['source_period']->id,
                        'keputusan_kenaikan' => $decision,
                        'sakit' => 99,
                        'kokurikuler' => 'Perubahan parsial harus ditolak '.$attemptReference,
                    ],
                ]);
            } catch (ValidationException $exception) {
                $attempts[] = [
                    'status' => 'validation_rejected',
                    'fields' => array_keys($exception->errors()),
                    'message' => $exception->errors()['keputusan_kenaikan'][0] ?? null,
                ];
            }
        }

        $finalReport = $report->fresh();
        $placements = RiwayatPenempatanSiswa::query()
            ->where('siswa_id', $context['student']->id)
            ->orderBy('mulai_pada')->get();
        $placementAudits = DB::table('riwayat_penempatan_siswa_audit')
            ->whereIn('riwayat_penempatan_siswa_id', $placements->modelKeys())->get();
        $sourcePlacement = $sourcePlacement->fresh();
        $targetPlacement = $targetPlacement->fresh();
        $targetClass = $context['target_class']->fresh();
        $activePeriodId = (int) TahunAjaran::query()->where('aktif', true)->value('id');
        $activeTransactionsAfter = (int) DB::selectOne(
            'SELECT COUNT(*) AS transaction_count FROM information_schema.innodb_trx'
        )->transaction_count;
        $validMessage = 'Keputusan kenaikan kelas tidak dapat diubah karena periode atau riwayat penempatan siswa tidak memenuhi ketentuan.';

        $valid = $identity->db === self::TARGET_DATABASE
            && $activeTransactions === 0
            && count($attempts) === 2
            && collect($attempts)->every(fn (array $attempt): bool => ($attempt['status'] ?? null) === 'validation_rejected'
                && ($attempt['fields'] ?? []) === ['keputusan_kenaikan']
                && ($attempt['message'] ?? null) === $validMessage)
            && $decisionBefore === 'naik'
            && $finalReport->keputusan_kenaikan === 'naik'
            && (int) $finalReport->keputusan_oleh === (int) $context['teacher']->user_id
            && (int) $finalReport->sakit === 2
            && $finalReport->kokurikuler === 'Data rapor awal '.$context['case_id']
            && $placements->count() === 2
            && $sourcePlacement->berakhir_pada->toDateString() === $sourceEnd
            && $targetPlacement->mulai_pada->toDateString() === $context['target_start'].'-07-01'
            && $homeroomDecision->canManage
            && (int) $context['student']->fresh()->kelas_id === (int) $context['source_class']->id
            && $placementAudits->count() === 3
            && $activeTransactionsAfter === 0
            && TahunAjaran::query()->where('aktif', true)->count() === 1
            && $activePeriodId === (int) $context['source_period']->id;

        fwrite(STDOUT, json_encode([
            'case_id' => $context['case_id'],
            'database' => $identity->db,
            'mysql_version' => $identity->version,
            'connection_id' => (int) $identity->connection_id,
            'isolation_level' => $identity->isolation_level,
            'active_transactions_before_fixture' => $activeTransactions,
            'active_transactions_after_test' => $activeTransactionsAfter,
            'test_now' => $context['test_now'],
            'periods' => [
                'source_active' => (bool) $context['source_period']->aktif,
                'target_active' => (bool) $context['target_period']->aktif,
            ],
            'attempts' => $attempts,
            'preconditions' => [
                'homeroom_can_manage_student' => $homeroomDecision->canManage,
                'source_period_is_only_active_period' => $activePeriodId === (int) $context['source_period']->id,
                'source_period_semester' => $context['source_period']->semester,
                'source_placement_matches_master_class' => (int) $sourcePlacement->kelas_id
                    === (int) $context['student']->kelas_id,
                'next_period_placement_exists' => $targetPlacement->exists,
                'target_grade' => $targetClass->tingkat,
            ],
            'final_report' => [
                'decision_before' => $decisionBefore,
                'decision' => $finalReport->keputusan_kenaikan,
                'decision_author_id' => (int) $finalReport->keputusan_oleh,
                'sakit' => (int) $finalReport->sakit,
                'kokurikuler' => $finalReport->kokurikuler,
            ],
            'placements' => $placements->map(fn (RiwayatPenempatanSiswa $placement): array => [
                'id' => (int) $placement->id,
                'class_id' => (int) $placement->kelas_id,
                'period_id' => (int) $placement->tahun_ajaran_id,
                'start' => $placement->mulai_pada->toDateString(),
                'end' => $placement->berakhir_pada?->toDateString(),
            ])->values(),
            'student_master_class_id' => (int) $context['student']->fresh()->kelas_id,
            'placement_audit_count' => $placementAudits->count(),
            'status' => $valid ? 'PASS' : 'FAIL',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
    }

    private static function runC10(string $order): void
    {
        $context = self::makeDecisionFixture('C10-'.$order, true, false, false, null);
        $decisionAction = [
            'type' => 'save_decision', 'actor_id' => $context['teacher']->user_id,
            'student_id' => $context['student']->id, 'test_now' => $context['test_now'],
            'payload' => [
                'tahun_ajaran_id' => $context['source_period']->id,
                'keputusan_kenaikan' => 'naik',
            ],
        ];
        $assignmentAction = [
            'type' => 'assign', 'case_id' => $context['case_id'],
            'actor_id' => $context['admin_a']->id,
            'class_id' => $context['source_class']->id,
            'teacher_id' => $context['replacement_teacher']->id,
            'period_id' => $context['source_period']->id,
            'start_date' => substr($context['test_now'], 0, 10),
        ];
        $decisionFirst = $order === 'decision-first';
        $fixture = [
            'case_id' => $context['case_id'],
            'test_now' => $context['test_now'],
            'locks' => $decisionFirst
                ? [
                    ['table' => 'siswa', 'id' => $context['student']->id],
                    ['table' => 'kelas', 'id' => $context['source_class']->id],
                ]
                : [['table' => 'kelas', 'id' => $context['source_class']->id]],
            'A' => $decisionFirst ? $decisionAction : $assignmentAction,
            'B' => $decisionFirst ? $assignmentAction : [
                ...$decisionAction,
                'payload' => [
                    'tahun_ajaran_id' => $context['source_period']->id,
                    'keputusan_kenaikan' => 'naik',
                ],
            ],
        ];

        self::runSynchronizedCase($context['case_id'], $fixture, [
            'order' => $order, 'class_id' => $context['source_class']->id,
            'student_id' => $context['student']->id, 'period_id' => $context['source_period']->id,
            'teacher_ids' => [$context['teacher']->id, $context['replacement_teacher']->id],
        ], function (array $workerA, array $workerB) use ($context, $decisionFirst): array {
            $assignments = DB::table('riwayat_wali_kelas')
                ->where('kelas_id', $context['source_class']->id)->orderBy('id')->get();
            $report = DataRaporSiswa::query()
                ->where('siswa_id', $context['student']->id)
                ->where('tahun_ajaran_id', $context['source_period']->id)->first();
            $auditCount = DB::table('riwayat_wali_kelas_audit')
                ->whereIn('riwayat_wali_kelas_id', $assignments->pluck('id'))->count();
            $expectedWorkerB = $decisionFirst
                ? ($workerB['result']['status'] ?? null) === 'success'
                : ($workerB['result']['http_status'] ?? null) === 403;

            return [
                'assignment_count' => $assignments->count(),
                'audit_count' => $auditCount,
                'master_teacher_id' => Kelas::query()->findOrFail($context['source_class']->id)->wali_kelas_id,
                'decision' => $report?->keputusan_kenaikan,
                'decision_author_id' => $report?->keputusan_oleh,
                'expected_worker_b_outcome' => $expectedWorkerB,
                'valid' => ($workerA['result']['status'] ?? null) !== 'exception'
                    && $expectedWorkerB && $assignments->count() === 2 && $auditCount === 3
                    && (int) $assignments->last()->guru_id === (int) $context['replacement_teacher']->id
                    && (int) Kelas::query()->findOrFail($context['source_class']->id)->wali_kelas_id
                        === (int) $context['replacement_teacher']->id
                    && ($decisionFirst
                        ? $report?->keputusan_kenaikan === 'naik'
                            && (int) $report?->keputusan_oleh === (int) $context['teacher']->user_id
                        : $report?->keputusan_kenaikan === null),
            ];
        });
    }

    private static function runC11(string $order): void
    {
        $context = self::makeDecisionFixture('C11-'.$order, true, false, false, null);
        $decisionAction = [
            'type' => 'save_decision', 'actor_id' => $context['teacher']->user_id,
            'student_id' => $context['student']->id, 'test_now' => $context['test_now'],
            'payload' => [
                'tahun_ajaran_id' => $context['source_period']->id,
                'keputusan_kenaikan' => 'naik',
            ],
        ];
        $activateAction = [
            'type' => 'update_period', 'case_id' => $context['case_id'],
            'actor_id' => $context['admin_a']->id,
            'period_id' => $context['target_period']->id,
            'active' => true,
            'new_start' => $context['target_period']->mulai_pada->toDateString(),
            'new_end' => $context['target_period']->berakhir_pada->toDateString(),
        ];
        $decisionFirst = $order === 'decision-first';
        $fixture = [
            'case_id' => $context['case_id'],
            'test_now' => $context['test_now'],
            'locks' => $decisionFirst
                ? [
                    ['table' => 'siswa', 'id' => $context['student']->id],
                    ['table' => 'kelas', 'id' => $context['source_class']->id],
                ]
                : [['table' => 'kelas', 'id' => $context['source_class']->id]],
            'A' => $decisionFirst ? $decisionAction : $activateAction,
            'B' => $decisionFirst ? $activateAction : $decisionAction,
        ];

        self::runSynchronizedCase($context['case_id'], $fixture, [
            'order' => $order, 'class_id' => $context['source_class']->id,
            'student_id' => $context['student']->id,
            'period_ids' => [$context['source_period']->id, $context['target_period']->id],
        ], function (array $workerA, array $workerB) use ($context, $decisionFirst): array {
            $report = DataRaporSiswa::query()
                ->where('siswa_id', $context['student']->id)
                ->where('tahun_ajaran_id', $context['source_period']->id)->first();
            $expectedB = $decisionFirst
                ? ($workerB['result']['status'] ?? null) === 'success'
                : ($workerB['result']['http_status'] ?? null) === 403;

            return [
                'source_period_active' => (bool) $context['source_period']->fresh()->aktif,
                'target_period_active' => (bool) $context['target_period']->fresh()->aktif,
                'active_period_count' => TahunAjaran::query()->where('aktif', true)->count(),
                'decision' => $report?->keputusan_kenaikan,
                'expected_worker_b_outcome' => $expectedB,
                'valid' => $expectedB && TahunAjaran::query()->where('aktif', true)->count() === 1
                    && (bool) $context['target_period']->fresh()->aktif
                    && ($decisionFirst
                        ? $report?->keputusan_kenaikan === 'naik'
                        : $report?->keputusan_kenaikan === null),
            ];
        });
    }

    private static function runC12(): void
    {
        $identity = self::connectToTarget();
        $caseId = 'C12-'.bin2hex(random_bytes(3));
        $admin = User::factory()->admin()->create();
        $teacher = Guru::factory()->create();
        $replacementTeacher = Guru::factory()->create();
        $year = self::availableStartYear();
        $period = self::makePeriod($year);
        $class = Kelas::factory()->create(['tingkat' => 'I', 'wali_kelas_id' => $teacher->id]);
        $initial = app(RiwayatWaliKelasManager::class)->assign(
            $admin, $class->id, $teacher->id, $period->id, $year.'-07-01',
            'Fixture pencatatan awal '.$caseId, 'TEST-'.$caseId.'-INITIAL',
        );
        $beforeAssignmentCount = DB::table('riwayat_wali_kelas')->where('kelas_id', $class->id)->count();
        $beforeAuditCount = DB::table('riwayat_wali_kelas_audit')
            ->where('riwayat_wali_kelas_id', $initial->id)->count();

        DB::unprepared(
            'CREATE TRIGGER v3d_c12_audit_failure BEFORE INSERT ON riwayat_wali_kelas_audit '
            .'FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'V3D controlled audit failure\''
        );

        $triggerFailureObserved = false;

        try {
            app(RiwayatWaliKelasManager::class)->assign(
                $admin, $class->id, $replacementTeacher->id, $period->id, $year.'-08-01',
                'Uji rollback '.$caseId, 'TEST-'.$caseId.'-FAIL',
            );
        } catch (QueryException) {
            $triggerFailureObserved = true;
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS v3d_c12_audit_failure');
        }

        $afterFailureAssignmentCount = DB::table('riwayat_wali_kelas')->where('kelas_id', $class->id)->count();
        $afterFailureAuditCount = DB::table('riwayat_wali_kelas_audit')
            ->where('riwayat_wali_kelas_id', $initial->id)->count();
        $retry = app(RiwayatWaliKelasManager::class)->assign(
            $admin, $class->id, $replacementTeacher->id, $period->id, $year.'-08-01',
            'Retry setelah trigger dilepas '.$caseId, 'TEST-'.$caseId.'-RETRY',
        );
        $finalAssignmentCount = DB::table('riwayat_wali_kelas')->where('kelas_id', $class->id)->count();
        $finalAssignmentIds = DB::table('riwayat_wali_kelas')->where('kelas_id', $class->id)->pluck('id');
        $finalAuditCount = DB::table('riwayat_wali_kelas_audit')
            ->whereIn('riwayat_wali_kelas_id', $finalAssignmentIds)->count();

        $result = [
            'case_id' => $caseId,
            'database' => $identity->db,
            'connection_id' => (int) $identity->connection_id,
            'failure_observed' => $triggerFailureObserved,
            'counts_before' => [$beforeAssignmentCount, $beforeAuditCount],
            'counts_after_failure' => [$afterFailureAssignmentCount, $afterFailureAuditCount],
            'final_counts' => [$finalAssignmentCount, $finalAuditCount],
            'retry_assignment_id' => $retry->id,
            'trigger_absent' => DB::selectOne("SHOW TRIGGERS LIKE 'riwayat_wali_kelas_audit'") !== null,
            'valid' => $identity->db === self::TARGET_DATABASE && $triggerFailureObserved
                && $beforeAssignmentCount === $afterFailureAssignmentCount
                && $beforeAuditCount === $afterFailureAuditCount
                && $finalAssignmentCount === $beforeAssignmentCount + 1
                && $finalAuditCount === $beforeAuditCount + 2,
        ];
        $result['trigger_absent'] = ! $result['trigger_absent'];
        $result['status'] = $result['valid'] && $result['trigger_absent'] ? 'PASS' : 'FAIL';
        fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
    }

    /** @return array<string, mixed> */
    private static function makeDecisionFixture(
        string $casePrefix,
        bool $sourceActive,
        bool $targetActive,
        bool $extendSourceThroughTargetDate,
        ?string $decision,
    ): array {
        self::connectToTarget();
        DB::table('tahun_ajaran')->where('aktif', true)->update(['aktif' => false]);

        $caseId = $casePrefix.'-'.bin2hex(random_bytes(3));
        $adminA = User::factory()->admin()->create();
        $adminB = User::factory()->admin()->create();
        $teacher = Guru::factory()->create();
        $replacementTeacher = Guru::factory()->create();
        [$sourceStart, $targetStart] = self::availablePromotionYears();
        $sourcePeriod = TahunAjaran::factory()->create([
            'tahun' => $sourceStart.'/'.$targetStart,
            'semester' => 'Genap',
            'aktif' => $sourceActive,
            'mulai_pada' => $sourceStart.'-07-01',
            'berakhir_pada' => $extendSourceThroughTargetDate
                ? $targetStart.'-12-31'
                : $targetStart.'-06-30',
        ]);
        $targetPeriod = TahunAjaran::factory()->create([
            'tahun' => $targetStart.'/'.($targetStart + 1),
            'semester' => 'Ganjil',
            'aktif' => $targetActive,
            'mulai_pada' => $targetStart.'-07-01',
            'berakhir_pada' => ($targetStart + 1).'-06-30',
        ]);
        $class = Kelas::factory()->create(['tingkat' => 'I', 'wali_kelas_id' => $teacher->id]);
        $targetClass = Kelas::factory()->create(['tingkat' => 'II']);
        $testNow = $extendSourceThroughTargetDate
            ? $targetStart.'-12-03 12:00:00'
            : $targetStart.'-03-15 12:00:00';
        $initialAssignment = app(RiwayatWaliKelasManager::class)->assign(
            $adminA,
            $class->id,
            $teacher->id,
            $sourcePeriod->id,
            $sourceStart.'-07-01',
            'Fixture penugasan '.$caseId,
            'TEST-'.$caseId.'-ASSIGN',
        );
        $student = Siswa::factory()->for($class)->create();
        app(PlacementHistoryManager::class)->record(
            $adminA,
            $student->id,
            $class->id,
            $sourcePeriod->id,
            $sourceStart.'-07-01',
            null,
            'Fixture placement '.$caseId,
            'TEST-'.$caseId.'-PLACEMENT',
        );
        $report = DataRaporSiswa::query()->create([
            'siswa_id' => $student->id,
            'tahun_ajaran_id' => $sourcePeriod->id,
            'keputusan_kenaikan' => $decision,
            'keputusan_oleh' => $decision === null ? null : $teacher->user_id,
        ]);

        return [
            'case_id' => $caseId,
            'admin_a' => $adminA,
            'admin_b' => $adminB,
            'teacher' => $teacher,
            'replacement_teacher' => $replacementTeacher,
            'source_class' => $class,
            'target_class' => $targetClass,
            'source_period' => $sourcePeriod,
            'target_period' => $targetPeriod,
            'student' => $student,
            'report' => $report,
            'initial_assignment' => $initialAssignment,
            'source_start' => $sourceStart,
            'target_start' => $targetStart,
            'test_now' => $testNow,
        ];
    }

    /** @param array<string, mixed> $context
     * @return array<string, int|string>
     */
    private static function placementPayload(array $context, string $sourceEnd, string $targetStart): array
    {
        return [
            'siswa_id' => $context['student']->id,
            'tahun_ajaran_id' => $context['source_period']->id,
            'kelas_id' => $context['source_class']->id,
            'tanggal_akhir' => $sourceEnd,
            'kelas_tujuan_id' => $context['target_class']->id,
            'mulai_pada' => $targetStart,
            'referensi_bukti' => 'TEST-'.$context['case_id'].'-PROMOTION',
            'konfirmasi' => '1',
        ];
    }

    /** @return array{0:int,1:int} */
    private static function availablePromotionYears(): array
    {
        for ($sourceStart = 2000; $sourceStart <= 2036; $sourceStart++) {
            $targetStart = $sourceStart + 1;
            $sourceExists = TahunAjaran::query()
                ->where('tahun', $sourceStart.'/'.$targetStart)
                ->where('semester', 'Genap')->exists();
            $targetExists = TahunAjaran::query()
                ->where('tahun', $targetStart.'/'.($targetStart + 1))
                ->where('semester', 'Ganjil')->exists();

            if (! $sourceExists && ! $targetExists) {
                return [$sourceStart, $targetStart];
            }
        }

        throw new RuntimeException('No unused synthetic promotion periods available.');
    }

    private static function makePeriod(int $startYear): TahunAjaran
    {
        return TahunAjaran::factory()->create([
            'tahun' => $startYear.'/'.($startYear + 1),
            'semester' => 'Ganjil',
            'aktif' => false,
            'mulai_pada' => $startYear.'-07-01',
            'berakhir_pada' => ($startYear + 1).'-06-30',
        ]);
    }

    private static function runSynchronizedCase(
        string $caseId,
        array $fixture,
        array $fixtureIds,
        Closure $assertInvariants,
    ): void {
        $directory = sys_get_temp_dir().'/raporku-v3d-'.$caseId;
        mkdir($directory, 0700, true);
        file_put_contents($directory.'/fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR));

        $workerA = self::startWorker('A', $caseId, $directory);

        if (! self::waitForEvent($directory, 'A-ready', 10)) {
            self::terminateWorker($workerA);
            throw new RuntimeException('Worker A did not acquire its lock.');
        }

        $workerB = self::startWorker('B', $caseId, $directory);

        if (! self::waitForEvent($directory, 'B-attempting', 10)) {
            file_put_contents($directory.'/release-A');
            self::terminateWorker($workerA);
            self::terminateWorker($workerB);
            throw new RuntimeException('Worker B did not start its operation.');
        }

        $eventA = self::readEvent($directory, 'A-ready');
        $eventB = self::readEvent($directory, 'B-attempting');
        $waitObservedAt = self::waitForDbLock($eventB['connection_id'], $eventA['connection_id'], 6);
        file_put_contents($directory.'/release-A', 'release');
        $doneA = self::waitForEvent($directory, 'A-done', 20);
        $doneB = self::waitForEvent($directory, 'B-done', 20);
        $workerResultA = self::readEvent($directory, 'A-done');
        $workerResultB = self::readEvent($directory, 'B-done');
        $invariants = $doneA && $doneB
            ? $assertInvariants($workerResultA, $workerResultB)
            : ['valid' => false, 'reason' => 'A worker did not finish before timeout.'];
        $output = [
            'case_id' => $caseId,
            'database' => self::TARGET_DATABASE,
            'fixture_ids' => $fixtureIds,
            'lock_wait_observed' => $waitObservedAt !== null,
            'wait_observed_at' => $waitObservedAt,
            'worker_a_ready' => $eventA,
            'worker_b_attempting' => $eventB,
            'worker_a' => $workerResultA,
            'worker_b' => $workerResultB,
            'invariants' => $invariants,
            'status' => $waitObservedAt !== null && $doneA && $doneB && ($invariants['valid'] ?? false)
                ? 'PASS'
                : 'FAIL',
        ];

        echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
        self::closeWorker($workerA);
        self::closeWorker($workerB);
    }

    /** @return resource */
    private static function startWorker(string $role, string $caseId, string $directory)
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open(
            [PHP_BINARY, __FILE__, 'worker', $role, $caseId, $directory],
            $descriptors,
            $pipes,
            dirname(__DIR__, 2),
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Unable to start a worker process.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        return ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }

    private static function closeWorker(array $worker): void
    {
        if (is_resource($worker['process'])) {
            proc_close($worker['process']);
        }

        foreach (['stdout', 'stderr'] as $stream) {
            if (is_resource($worker[$stream])) {
                fclose($worker[$stream]);
            }
        }
    }

    private static function terminateWorker(array $worker): void
    {
        if (is_resource($worker['process'])) {
            proc_terminate($worker['process']);
            self::closeWorker($worker);
        }
    }

    private static function waitForEvent(string $directory, string $event, int $timeoutSeconds): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (microtime(true) < $deadline) {
            if (self::readEvent($directory, $event) !== null) {
                return true;
            }

            usleep(10000);
        }

        return false;
    }

    private static function waitForDbLock(int $requesterConnectionId, int $blockerConnectionId, int $timeoutSeconds): ?float
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (microtime(true) < $deadline) {
            $waits = DB::selectOne(
                'SELECT COUNT(*) AS wait_count '
                .'FROM performance_schema.data_lock_waits AS waits '
                .'JOIN performance_schema.threads AS requesting '
                .'ON requesting.THREAD_ID = waits.REQUESTING_THREAD_ID '
                .'JOIN performance_schema.threads AS blocking '
                .'ON blocking.THREAD_ID = waits.BLOCKING_THREAD_ID '
                .'WHERE requesting.PROCESSLIST_ID = ? AND blocking.PROCESSLIST_ID = ?',
                [$requesterConnectionId, $blockerConnectionId],
            );

            if ((int) $waits->wait_count > 0) {
                return microtime(true);
            }

            usleep(10000);
        }

        return null;
    }

    private static function availableStartYear(): int
    {
        for ($year = 2080; $year <= 2099; $year++) {
            $exists = TahunAjaran::query()
                ->where('tahun', $year.'/'.($year + 1))
                ->where('semester', 'Ganjil')
                ->exists();

            if (! $exists) {
                return $year;
            }
        }

        throw new RuntimeException('No unused synthetic period name available.');
    }
}

$command = $argv[1] ?? '';

try {
    V3DConcurrencyHarness::runCommand($command, array_slice($argv, 2));
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode([
        'status' => 'HARNESS_ERROR',
        'exception' => $exception::class,
        'diagnostic' => $exception instanceof RuntimeException ? $exception->getMessage() : null,
    ], JSON_UNESCAPED_SLASHES).PHP_EOL);
    exit(1);
}
