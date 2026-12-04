<?php

namespace Database\Factories;

use App\Enums\MediaStatus;
use App\Models\Media;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A row in the media library. No file is written to storage.
 *
 * @extends Factory<Media>
 */
class MediaFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'origin' => 'upload',
            'kind' => 'image',
            'status' => MediaStatus::Ready,
            'storage_key' => 'w0/'.Str::lower(Str::random(40)).'.jpg',
            'original_name' => fake()->unique()->word().'.jpg',
            'mime' => 'image/jpeg',
            'size_bytes' => 120_000,
            'width' => 1200,
            'height' => 800,
        ];
    }

    public function video(): static
    {
        return $this->state(fn () => [
            'kind' => 'video',
            'mime' => 'video/mp4',
            'storage_key' => 'w0/'.Str::lower(Str::random(40)).'.mp4',
            'original_name' => fake()->unique()->word().'.mp4',
            'width' => null,
            'height' => null,
        ]);
    }

    public function awaitingUpload(): static
    {
        return $this->state(fn () => [
            'status' => MediaStatus::AwaitingUpload,
            'upload_id' => Str::random(32),
            'upload_expires_at' => now()->addHour(),
        ]);
    }

    public function failed(string $code = 'unsupported_format'): static
    {
        return $this->state(fn () => ['status' => MediaStatus::Failed, 'error_code' => $code]);
    }

    public function deleted(): static
    {
        return $this->state(fn () => ['deleted_at' => now()]);
    }
}
