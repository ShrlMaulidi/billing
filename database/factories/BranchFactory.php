<?php

namespace Database\Factories;

use App\Models\Branch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kode' => 'BR'.fake()->unique()->numberBetween(100, 999),
            'nama' => 'Branch '.fake()->city(),
            'kepala' => fake()->name(),
            'status' => 'aktif',
        ];
    }
}
