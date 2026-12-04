<?php

namespace Tests\MySqlIntegration;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

abstract class MySqlIntegrationTestCase extends TestCase
{
    private const DATABASE = 'raporku_v3_concurrency';

    private const HOST = '127.0.0.1';

    private const PORT = 3306;

    private bool $fixtureTransactionStarted = false;

    /** @var array<string, int> */
    private array $baselineTableCounts = [];

    /** @var array{id: int, mulai_pada: ?string, berakhir_pada: ?string}|null */
    private ?array $activePeriodSnapshot = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSafeTarget();
        $this->baselineTableCounts = $this->tableCounts();
        DB::connection('mysql')->beginTransaction();
        $this->fixtureTransactionStarted = true;
        $this->travelTo('2026-12-04 12:00:00');
    }

    protected function tearDown(): void
    {
        try {
            if ($this->fixtureTransactionStarted) {
                $connection = DB::connection('mysql');
                $this->assertSame(1, $connection->transactionLevel(), 'Nested application transactions must be closed before test teardown.');
                $connection->rollBack();
                $this->assertSame(0, $connection->transactionLevel());
                $this->assertSame($this->baselineTableCounts, $this->tableCounts(), 'Fixture cleanup must restore every table row count.');
                $activePeriod = $connection->table('tahun_ajaran')->where('id', $this->activePeriodSnapshot['id'])->first();
                $this->assertNotNull($activePeriod);
                $this->assertSame($this->activePeriodSnapshot['mulai_pada'], $activePeriod->mulai_pada);
                $this->assertSame($this->activePeriodSnapshot['berakhir_pada'], $activePeriod->berakhir_pada);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function assertSafeTarget(): void
    {
        $connectionConfig = config('database.connections.mysql');
        $databaseName = (string) ($connectionConfig['database'] ?? '');
        $host = (string) ($connectionConfig['host'] ?? '');
        $port = (int) ($connectionConfig['port'] ?? 0);

        if (
            config('database.default') !== 'mysql'
            || $databaseName !== self::DATABASE
            || $host !== self::HOST
            || $port !== self::PORT
            || $databaseName === 'rapor_digital'
            || $databaseName === 'rapor_digital_uji_migrasi'
        ) {
            throw new RuntimeException('MySQL integration tests refused to run: configured connection is not the fixed isolated target.');
        }

        DB::purge('mysql');
        $identity = DB::connection('mysql')->selectOne('SELECT DATABASE() AS database_name, @@port AS port, VERSION() AS version');

        if (
            $identity->database_name !== self::DATABASE
            || (int) $identity->port !== self::PORT
            || ! str_starts_with((string) $identity->version, '8.0.43')
        ) {
            throw new RuntimeException('MySQL integration tests refused to run: actual server identity does not match the approved test target.');
        }

        $expectedMigrations = collect(glob(database_path('migrations/*.php')) ?: [])
            ->map(fn (string $path): string => pathinfo($path, PATHINFO_FILENAME))
            ->sort()
            ->values()
            ->all();
        $appliedMigrations = DB::connection('mysql')->table('migrations')
            ->orderBy('migration')
            ->pluck('migration')
            ->all();

        if ($appliedMigrations !== $expectedMigrations) {
            throw new RuntimeException('MySQL integration tests refused to run: target migrations do not exactly match this repository.');
        }

        $activePeriods = DB::connection('mysql')->table('tahun_ajaran')->where('aktif', true)->orderBy('id')->get(['id', 'mulai_pada', 'berakhir_pada']);

        if ($activePeriods->count() !== 1) {
            throw new RuntimeException('MySQL integration tests refused to run: target must have exactly one active academic period.');
        }

        $period = $activePeriods->first();
        $this->activePeriodSnapshot = [
            'id' => (int) $period->id,
            'mulai_pada' => $period->mulai_pada,
            'berakhir_pada' => $period->berakhir_pada,
        ];
    }

    /** @return array<string, int> */
    private function tableCounts(): array
    {
        $connection = DB::connection('mysql');
        $tableNames = $connection->getSchemaBuilder()->getTableListing();
        sort($tableNames);

        $counts = [];

        foreach ($tableNames as $tableName) {
            $counts[$tableName] = $connection->table($tableName)->count();
        }

        return $counts;
    }
}
