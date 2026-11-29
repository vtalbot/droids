<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meetings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('droid_id')->constrained()->cascadeOnDelete(); // the manager hosting it
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->date('held_on');
            $table->foreignId('run_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 12)->default('queued'); // queued, held, failed
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['droid_id', 'held_on']);
        });

        Schema::create('problems', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('droid_id')->nullable()->constrained()->nullOnDelete(); // who hit it
            $table->foreignId('owner_id')->nullable()->constrained('droids')->nullOnDelete(); // whose meeting takes it
            $table->string('kind', 20); // failed, escalation, request, recurring
            $table->text('summary');
            $table->string('signature', 40);
            $table->unsignedInteger('occurrences')->default(1);
            $table->string('status', 12)->default('open'); // open, fixed, escalated, dismissed
            $table->json('fix')->nullable();
            $table->json('history')->nullable();
            $table->foreignId('meeting_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('recurs_id')->nullable()->constrained('problems')->nullOnDelete(); // the fixed problem it came back from
            $table->timestamp('fixed_at')->nullable();
            $table->timestamps();
            $table->index(['owner_id', 'status']);
            $table->index(['signature', 'status']);
        });

        Schema::create('skills', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->string('description', 300);
            $table->text('body');
            $table->string('scope', 20); // droid, department, project
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('department', 20)->nullable();
            $table->foreignId('droid_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('droids')->nullOnDelete();
            $table->foreignId('problem_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('tool_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('droid_id')->nullable()->constrained()->cascadeOnDelete(); // who needs it
            $table->foreignId('requested_by_id')->nullable()->constrained('droids')->nullOnDelete(); // the manager asking for it
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('problem_id')->nullable()->constrained()->nullOnDelete();
            $table->string('tool', 120);
            $table->text('reason');
            $table->string('status', 12)->default('open'); // open, granted, dismissed
            $table->string('grant', 300)->nullable(); // the allowed-tools pattern the person granted
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });

        Schema::table('droids', function (Blueprint $table) {
            // Tools from the catalog (keys) or granted by the person (allowed-tools patterns).
            $table->json('tools')->nullable()->after('instructions');
        });
    }

    public function down(): void
    {
        Schema::table('droids', fn (Blueprint $table) => $table->dropColumn('tools'));
        Schema::dropIfExists('tool_requests');
        Schema::dropIfExists('skills');
        Schema::dropIfExists('problems');
        Schema::dropIfExists('meetings');
    }
};
