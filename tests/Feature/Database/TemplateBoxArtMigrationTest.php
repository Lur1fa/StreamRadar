<?php

use App\Models\Category;
use Illuminate\Support\Facades\DB;

test('the box-art migration turns stored 52x72 URLs into size templates', function () {
    $category = Category::factory()->create();
    DB::table('categories')->where('id', $category->id)->update(['box_art_url' => 'https://static-cdn.jtvnw.net/ttv-boxart/33214-52x72.jpg']);
    $other = Category::factory()->create(['box_art_url' => null]);

    (require database_path('migrations/2026_12_21_000001_template_category_box_art.php'))->up();

    expect(DB::table('categories')->where('id', $category->id)->value('box_art_url'))
        ->toBe('https://static-cdn.jtvnw.net/ttv-boxart/33214-{width}x{height}.jpg')
        ->and(DB::table('categories')->where('id', $other->id)->value('box_art_url'))->toBeNull();
});
