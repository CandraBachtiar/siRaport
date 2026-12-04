<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;

class ScoreTrendService
{
    public const MINIMUM_SCORES = 4;

    public const MATERIAL_STEP_THRESHOLD = 3.0;

    public const MATERIAL_NET_CHANGE_THRESHOLD = 5.0;

    /**
     * @param  Collection<int, array{assessmentId?: int|string|null, date?: DateTimeInterface|string|null, order?: int|null, score?: int|float|string|null, value?: int|float|string|null, scope?: int|string|null}|int|float|null>  $points
     * @return array{status: string, label: string, scoreCount: int, assessmentCount: int, missingScoreCount: int, firstScore: float|null, latestScore: float|null, average: float|null, change: float|null, difference: float|null, dataQuality: string, explanation: string}
     */
    public function summarize(Collection $points): array
    {
        $normalized = $this->normalize($points);
        $scores = $normalized['points'];
        $scoreCount = $scores->count();
        $assessmentCount = $normalized['assessmentCount'];
        $missingScoreCount = max($assessmentCount - $scoreCount, 0);
        $average = $scoreCount === 0 ? null : round((float) $scores->avg('score'), 2);
        $firstScore = $scores->first()['score'] ?? null;
        $latestScore = $scores->last()['score'] ?? null;
        $change = $firstScore === null || $latestScore === null
            ? null
            : round($latestScore - $firstScore, 2);
        $dataQuality = $scoreCount === 0 && $assessmentCount === 0
            ? 'tidak_ada'
            : ($scoreCount < self::MINIMUM_SCORES || $missingScoreCount > 0 ? 'terbatas' : 'cukup');

        if ($normalized['invalidCount'] > 0 || $normalized['missingDateCount'] > 0 || $normalized['mixedScope']) {
            return $this->result(
                'not_comparable',
                'Tidak dapat dibandingkan',
                $scoreCount,
                $assessmentCount,
                $missingScoreCount,
                $firstScore,
                $latestScore,
                $average,
                null,
                'terbatas',
                $this->comparisonIssueExplanation($normalized),
            );
        }

        if ($scoreCount < self::MINIMUM_SCORES) {
            $explanation = $scoreCount === 0
                ? 'Belum ada skor valid untuk menyimpulkan perkembangan.'
                : 'Terdapat '.$scoreCount.' skor valid; diperlukan sedikitnya '.self::MINIMUM_SCORES.' skor untuk membaca pola perkembangan.';

            if ($missingScoreCount > 0) {
                $explanation .= ' Ada '.$missingScoreCount.' asesmen tanpa skor.';
            }

            return $this->result(
                'insufficient_data',
                $scoreCount === 0 ? 'Belum ada data' : 'Belum cukup data',
                $scoreCount,
                $assessmentCount,
                $missingScoreCount,
                $firstScore,
                $latestScore,
                $average,
                null,
                $dataQuality,
                $explanation,
            );
        }

        $directions = $scores
            ->pluck('score')
            ->sliding(2)
            ->map(function (Collection $pair): int {
                $difference = (float) $pair->last() - (float) $pair->first();

                return $difference > self::MATERIAL_STEP_THRESHOLD
                    ? 1
                    : ($difference < -self::MATERIAL_STEP_THRESHOLD ? -1 : 0);
            })
            ->filter(fn (int $direction): bool => $direction !== 0)
            ->values();
        $reversals = $directions->sliding(2)
            ->filter(fn (Collection $pair): bool => $pair->first() !== $pair->last())
            ->count();

        if ($reversals >= 2) {
            return $this->classifiedResult('volatile', 'Fluktuatif', $scores, $assessmentCount, $missingScoreCount, $average, $change, $dataQuality,
                'Nilai bergerak naik dan turun secara bermakna beberapa kali; pola ini diklasifikasikan fluktuatif, bukan sebagai tren satu arah.');
        }

        if ($reversals === 1) {
            $initialDirection = $directions->first();
            $latestDirection = $directions->last();
            $isRecovery = $initialDirection === -1 && $latestDirection === 1;

            if ($isRecovery) {
                return $this->classifiedResult('recovering_after_decline', 'Meningkat setelah penurunan', $scores, $assessmentCount, $missingScoreCount, $average, $change, $dataQuality,
                    'Nilai sempat menurun lalu meningkat kembali; perubahan terbaru menunjukkan pemulihan setelah penurunan sebelumnya.');
            }

            return $this->classifiedResult('declining_after_increase', 'Menurun setelah peningkatan', $scores, $assessmentCount, $missingScoreCount, $average, $change, $dataQuality,
                'Nilai sempat meningkat lalu menurun; pantau perubahan terbaru setelah peningkatan sebelumnya.');
        }

        if ($change > self::MATERIAL_NET_CHANGE_THRESHOLD) {
            return $this->classifiedResult('increasing', 'Meningkat', $scores, $assessmentCount, $missingScoreCount, $average, $change, $dataQuality,
                'Nilai meningkat secara bermakna dari skor awal ke skor terbaru.');
        }

        if ($change < -self::MATERIAL_NET_CHANGE_THRESHOLD) {
            return $this->classifiedResult('decreasing', 'Menurun', $scores, $assessmentCount, $missingScoreCount, $average, $change, $dataQuality,
                'Nilai menurun secara bermakna dari skor awal ke skor terbaru.');
        }

        return $this->classifiedResult('stable', 'Stabil', $scores, $assessmentCount, $missingScoreCount, $average, $change, $dataQuality,
            'Perubahan skor awal ke skor terbaru belum melewati ambang perubahan bermakna sistem.');
    }

    /**
     * @param  Collection<int, array{assessmentId?: int|string|null, date?: DateTimeInterface|string|null, order?: int|null, score?: int|float|string|null, value?: int|float|string|null, scope?: int|string|null}|int|float|null>  $points
     * @return array{points: Collection<int, array{assessmentId: string, date: CarbonImmutable, order: int, score: float}>, assessmentCount: int, invalidCount: int, missingDateCount: int, mixedScope: bool}
     */
    private function normalize(Collection $points): array
    {
        $normalized = [];
        $seenAssessmentIds = [];
        $scopes = [];
        $assessmentCount = 0;
        $invalidCount = 0;
        $missingDateCount = 0;

        foreach ($points as $index => $point) {
            $data = is_array($point) ? $point : ['score' => $point];
            $assessmentId = (string) ($data['assessmentId'] ?? $index);

            if (isset($seenAssessmentIds[$assessmentId])) {
                continue;
            }

            $seenAssessmentIds[$assessmentId] = true;
            $assessmentCount++;
            $score = $data['score'] ?? $data['value'] ?? null;

            if ($score === null) {
                continue;
            }

            $scope = $data['scope'] ?? null;

            if ($scope !== null) {
                $scopes[(string) $scope] = true;
            }

            if (! is_numeric($score) || (float) $score < 0 || (float) $score > 100) {
                $invalidCount++;

                continue;
            }

            $date = $this->parseDate($data['date'] ?? null);

            if ($date === null) {
                $missingDateCount++;

                continue;
            }

            $normalized[] = [
                'assessmentId' => $assessmentId,
                'date' => $date,
                'order' => (int) ($data['order'] ?? 0),
                'score' => (float) $score,
            ];
        }

        usort($normalized, function (array $left, array $right): int {
            $dateAndOrderComparison = [$left['date']->format('Y-m-d'), $left['order']]
                <=> [$right['date']->format('Y-m-d'), $right['order']];

            if ($dateAndOrderComparison !== 0) {
                return $dateAndOrderComparison;
            }

            if (is_numeric($left['assessmentId']) && is_numeric($right['assessmentId'])) {
                return (int) $left['assessmentId'] <=> (int) $right['assessmentId'];
            }

            return strcmp($left['assessmentId'], $right['assessmentId']);
        });

        return [
            'points' => collect($normalized),
            'assessmentCount' => $assessmentCount,
            'invalidCount' => $invalidCount,
            'missingDateCount' => $missingDateCount,
            'mixedScope' => count($scopes) > 1,
        ];
    }

    private function parseDate(DateTimeInterface|string|null $date): ?CarbonImmutable
    {
        if ($date instanceof DateTimeInterface) {
            return CarbonImmutable::instance($date)->startOfDay();
        }

        if (! is_string($date) || trim($date) === '') {
            return null;
        }

        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);

            return $parsed !== false && $parsed->format('Y-m-d') === $date ? $parsed : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param Collection<int, array{assessmentId: string, date: CarbonImmutable, order: int, score: float}> $scores */
    private function classifiedResult(string $status, string $label, Collection $scores, int $assessmentCount, int $missingScoreCount, float $average, float $change, string $dataQuality, string $explanation): array
    {
        if ($missingScoreCount > 0) {
            $explanation .= ' Ada '.$missingScoreCount.' asesmen tanpa skor yang tidak ikut dihitung.';
        }

        return $this->result($status, $label, $scores->count(), $assessmentCount, $missingScoreCount,
            (float) $scores->first()['score'], (float) $scores->last()['score'], $average, $change, $dataQuality, $explanation);
    }

    private function comparisonIssueExplanation(array $normalized): string
    {
        $issues = [];

        if ($normalized['invalidCount'] > 0) {
            $issues[] = $normalized['invalidCount'].' skor di luar rentang 0–100 atau bukan angka';
        }

        if ($normalized['missingDateCount'] > 0) {
            $issues[] = $normalized['missingDateCount'].' skor tidak memiliki tanggal asesmen yang valid';
        }

        if ($normalized['mixedScope']) {
            $issues[] = 'data berasal dari cakupan penugasan berbeda';
        }

        return 'Tren tidak disimpulkan karena '.implode('; ', $issues).'.';
    }

    private function result(string $status, string $label, int $scoreCount, int $assessmentCount, int $missingScoreCount, ?float $firstScore, ?float $latestScore, ?float $average, ?float $change, string $dataQuality, string $explanation): array
    {
        return [
            'status' => $status,
            'label' => $label,
            'scoreCount' => $scoreCount,
            'assessmentCount' => $assessmentCount,
            'missingScoreCount' => $missingScoreCount,
            'firstScore' => $firstScore,
            'latestScore' => $latestScore,
            'average' => $average,
            'change' => $change,
            'difference' => $change,
            'dataQuality' => $dataQuality,
            'explanation' => $explanation,
        ];
    }
}
