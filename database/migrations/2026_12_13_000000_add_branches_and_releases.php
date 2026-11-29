<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            // Card pull requests merge into the work branch; releases take it to the release branch.
            $table->string('work_branch', 100)->default('develop')->after('auto_merge');
            // Null means the repository's default branch.
            $table->string('release_branch', 100)->nullable()->after('work_branch');
        });

        Schema::create('releases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('milestone_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('number');
            $table->string('title');
            $table->string('tag', 100);
            $table->text('notes')->nullable();
            $table->string('state', 20)->default('open'); // open, merged, closed
            $table->string('head_sha', 64)->nullable();
            $table->json('checks')->nullable();
            $table->timestamp('merged_at')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('releases');
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn(['work_branch', 'release_branch']));
    }
};
