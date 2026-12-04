<?php

namespace Database\Factories;

use App\Models\Deskripsi;
use App\Models\Nilai;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Deskripsi>
 */
class DeskripsiFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nilai_id' => Nilai::factory(),
            'rekomendasi' => fake()->optional()->sentence(),
            'deskripsi_akhir' => null,
            'status' => 'draft',
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Deskripsi $description): void {
            if ($description->nilai_id === null) {
                return;
            }

            $score = Nilai::query()->with('penilaian:id,pengampu_id')->find($description->nilai_id);

            if ($score === null) {
                return;
            }

            $description->siswa_id ??= $score->siswa_id;
            $description->pengampu_id ??= $score->penilaian?->pengampu_id;
        });
    }
}
