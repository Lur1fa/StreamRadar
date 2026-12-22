<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_rules', function (Blueprint $table) {
            $table->string('lost_category')->nullable()->after('category_ids');
        });

        // Rules whose categories were all unfollowed before: their names are gone.
        $categories = array_flip(DB::table('categories')->pluck('id')->all());
        foreach (DB::table('alert_rules')->whereNotNull('category_ids')->get(['id', 'category_ids']) as $rule) {
            $ids = json_decode($rule->category_ids, true);
            if (is_array($ids) && $ids !== [] && array_intersect_key($categories, array_flip($ids)) === []) {
                DB::table('alert_rules')->where('id', $rule->id)->update(['lost_category' => '', 'category_ids' => '[]']);
            }
        }
    }

    public function down(): void
    {
        Schema::table('alert_rules', function (Blueprint $table) {
            $table->dropColumn('lost_category');
        });
    }
};
