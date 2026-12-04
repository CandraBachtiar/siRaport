<?php

namespace Tests\Unit;

use App\Services\ScoreTrendService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\TestCase;

class ScoreTrendServiceTest extends TestCase
{
    public function test_classifies_increasing_decreasing_stable_volatile_and_reversing_patterns(): void
    {
        $service = new ScoreTrendService;
        $patterns = [
            'increasing' => ['scores' => [60, 70, 80, 90], 'status' => 'increasing'],
            'decreasing' => ['scores' => [90, 80, 70, 60], 'status' => 'decreasing'],
            'stable' => ['scores' => [78, 79, 78, 80], 'status' => 'stable'],
            'volatile' => ['scores' => [60, 90, 65, 88], 'status' => 'volatile'],
            'recovery' => ['scores' => [90, 75, 60, 78, 95], 'status' => 'recovering_after_decline'],
            'decline after increase' => ['scores' => [60, 75, 90, 78, 65], 'status' => 'declining_after_increase'],
            'all equal' => ['scores' => [70, 70, 70, 70], 'status' => 'stable'],
        ];

        foreach ($patterns as $name => $pattern) {
            $result = $service->summarize($this->points($pattern['scores']));

            $this->assertSame($pattern['status'], $result['status'], $name);
        }
    }

    public function test_reports_insufficient_data_for_zero_through_three_scores_and_counts_zero_as_valid(): void
    {
        $service = new ScoreTrendService;

        foreach ([0, 1, 2, 3] as $scoreCount) {
            $result = $service->summarize($this->points(array_fill(0, $scoreCount, 0)));

            $this->assertSame('insufficient_data', $result['status']);
            $this->assertSame($scoreCount, $result['scoreCount']);

            if ($scoreCount === 0) {
                $this->assertSame('tidak_ada', $result['dataQuality']);
            }
        }

        $result = $service->summarize($this->points([0, 0, 0, 0]));

        $this->assertSame('stable', $result['status']);
        $this->assertSame(0.0, $result['average']);
        $this->assertSame(0.0, $result['firstScore']);
    }

    public function test_applies_strict_documented_system_thresholds(): void
    {
        $service = new ScoreTrendService;

        $exactThreshold = $service->summarize($this->points([60, 63, 64, 65]));
        $belowThreshold = $service->summarize($this->points([60, 62, 63, 64.99]));
        $aboveThreshold = $service->summarize($this->points([60, 63, 64, 65.01]));

        $this->assertSame('stable', $exactThreshold['status']);
        $this->assertSame(5.0, $exactThreshold['change']);
        $this->assertSame('stable', $belowThreshold['status']);
        $this->assertSame('increasing', $aboveThreshold['status']);
    }

    public function test_sorts_scores_by_date_and_uses_order_then_id_for_same_day(): void
    {
        $service = new ScoreTrendService;
        $unsorted = collect([
            $this->point(4, '2026-10-04', 4, 90),
            $this->point(2, '2026-10-02', 2, 70),
            $this->point(1, '2026-10-01', 1, 60),
            $this->point(3, '2026-10-03', 3, 80),
        ]);
        $sameDay = collect([
            $this->point(2, '2026-10-01', 2, 80),
            $this->point(1, '2026-10-01', 1, 60),
            $this->point(3, '2026-10-01', 3, 90),
            $this->point(4, '2026-10-02', 1, 95),
        ]);

        $this->assertSame('increasing', $service->summarize($unsorted)['status']);
        $this->assertSame(60.0, $service->summarize($sameDay)['firstScore']);
        $this->assertSame(95.0, $service->summarize($sameDay)['latestScore']);
    }

    public function test_ignores_null_scores_and_does_not_count_duplicate_assessments_twice(): void
    {
        $service = new ScoreTrendService;
        $points = collect([
            $this->point(1, '2026-10-01', 1, 40),
            $this->point(2, '2026-10-02', 2, 50),
            $this->point(2, '2026-10-03', 2, 99),
            $this->point(3, '2026-10-04', 3, null),
            $this->point(4, '2026-10-05', 4, 70),
            $this->point(5, '2026-10-06', 5, 80),
        ]);
        $result = $service->summarize($points);

        $this->assertSame('increasing', $result['status']);
        $this->assertSame(5, $result['assessmentCount']);
        $this->assertSame(4, $result['scoreCount']);
        $this->assertSame(1, $result['missingScoreCount']);
        $this->assertSame('terbatas', $result['dataQuality']);
    }

    public function test_marks_missing_or_invalid_dates_out_of_range_scores_and_mixed_scopes_not_comparable(): void
    {
        $service = new ScoreTrendService;
        $missingDate = $this->points([60, 70, 80, 90])->map(function (array $point, int $index): array {
            if ($index === 2) {
                $point['date'] = null;
            }

            return $point;
        });
        $invalidDate = $this->points([60, 70, 80, 90])->map(function (array $point, int $index): array {
            if ($index === 2) {
                $point['date'] = '2026-02-30';
            }

            return $point;
        });
        $invalidScore = $this->points([60, 70, 80, 101]);
        $mixedScopes = $this->points([60, 70, 80, 90])->map(function (array $point, int $index): array {
            $point['scope'] = $index < 2 ? 10 : 11;

            return $point;
        });

        foreach ([$missingDate, $invalidDate, $invalidScore, $mixedScopes] as $points) {
            $this->assertSame('not_comparable', $service->summarize($points)['status']);
        }
    }

    /** @param array<int, int|float|null> $scores */
    private function points(array $scores): Collection
    {
        return collect($scores)->values()->map(fn (int|float|null $score, int $index): array => $this->point(
            $index + 1,
            CarbonImmutable::parse('2026-10-01')->addDays($index)->toDateString(),
            $index + 1,
            $score,
        ));
    }

    /** @return array{assessmentId: int, date: string|null, order: int, score: int|float|null} */
    private function point(int $assessmentId, ?string $date, int $order, int|float|null $score): array
    {
        return [
            'assessmentId' => $assessmentId,
            'date' => $date,
            'order' => $order,
            'score' => $score,
        ];
    }
}
