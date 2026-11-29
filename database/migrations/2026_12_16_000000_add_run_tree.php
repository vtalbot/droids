<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('runs', function (Blueprint $table) {
            // A run spawned by another: the CEO's look at the portfolio is the root of a tree of briefs.
            $table->foreignId('parent_run_id')->nullable()->after('task_id')->constrained('runs')->nullOnDelete();
            $table->unsignedTinyInteger('depth')->default(0)->after('parent_run_id');
            // null: a final answer; waiting: it spawned children and waits for their reports; continued: a later run carries on for it.
            $table->string('tree_state', 12)->nullable()->after('depth');
        });
        Schema::table('droids', function (Blueprint $table) {
            // A sub-droid spawned for one brief, retired when it is done.
            $table->boolean('temporary')->default(false)->after('department');
            $table->foreignId('spawned_by_id')->nullable()->after('temporary')->constrained('droids')->nullOnDelete();
            $table->timestamp('retired_at')->nullable()->after('spawned_by_id');
        });
    }

    public function down(): void
    {
        Schema::table('runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_run_id');
            $table->dropColumn(['depth', 'tree_state']);
        });
        Schema::table('droids', function (Blueprint $table) {
            $table->dropConstrainedForeignId('spawned_by_id');
            $table->dropColumn(['temporary', 'retired_at']);
        });
    }
};
