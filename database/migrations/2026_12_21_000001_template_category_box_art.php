<?php

use App\Support\Twitch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Categories followed through Twitch's old category search kept a fixed 52x72 box-art URL, which the larger
 * tiles stretched into a blur. Store them as `{width}x{height}` templates, as new follows are.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['categories' => 'box_art_url', 'streams' => 'game_box_art_url'] as $table => $column) {
            DB::table($table)->whereNotNull($column)->where($column, 'not like', '%{width}%')->orderBy('id')
                ->each(function (object $row) use ($table, $column) {
                    $template = Twitch::templateFromSized($row->{$column});
                    if ($template !== $row->{$column}) {
                        DB::table($table)->where('id', $row->id)->update([$column => $template]);
                    }
                });
        }
    }

    public function down(): void
    {
        // Templates serve every size; there is nothing to restore.
    }
};
