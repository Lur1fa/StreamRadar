<?php

use App\Models\AlertRule;
use App\Models\Category;

test('a rule whose categories were unfollowed before is paused', function () {
    $category = Category::factory()->create();
    $gone = Category::factory()->create();
    $lost = AlertRule::factory()->create(['category_ids' => [$gone->id]]);
    $partly = AlertRule::factory()->create(['category_ids' => [$gone->id, $category->id]]);
    $any = AlertRule::factory()->create(['category_ids' => []]);
    $gone->delete();

    $migration = require database_path('migrations/2026_12_22_000002_add_lost_category_to_alert_rules.php');
    $migration->down();
    $migration->up();

    expect($lost->fresh()->lost_category)->toBe('')
        ->and($partly->fresh()->lost_category)->toBeNull()
        ->and($any->fresh()->lost_category)->toBeNull();
});
