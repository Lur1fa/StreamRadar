<?php

namespace Database\Factories;

use App\Models\AlertPreset;
use Database\Factories\Concerns\HasOwner;
use Illuminate\Database\Eloquent\Factories\Factory;

class AlertPresetFactory extends Factory
{
    use HasOwner;

    protected $model = AlertPreset::class;

    public function definition(): array
    {
        return [
            'owner_id' => $this->defaultOwner(),
            'name' => 'No reruns',
            'parts' => ['dont_alert' => ['exclude' => [
                'titles' => [['text' => 'rerun', 'whole_word' => true, 'case' => false]],
                'tags' => ['Rerun'],
                'channels' => [],
            ]]],
        ];
    }
}
