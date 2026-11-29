<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('escalations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('from_droid_id')->nullable()->constrained('droids')->nullOnDelete();
            $table->foreignId('to_droid_id')->nullable()->constrained('droids')->nullOnDelete();
            $table->string('department', 20)->nullable();
            $table->string('kind', 20); // stuck, question, blocked, review
            $table->text('problem');
            $table->text('tried')->nullable();
            $table->json('options')->nullable(); // [{option, tradeoffs}]
            $table->unsignedTinyInteger('recommend')->nullable();
            $table->json('history')->nullable(); // seats it passed: [{droid, level, note, at}]
            $table->json('consult')->nullable(); // {droid, question, answer}
            $table->json('decision')->nullable(); // {verb, by, ...}
            $table->string('status', 20)->default('open'); // open, deciding, consulting, decided, parked
            $table->string('signature', 64);
            $table->foreignId('run_id')->nullable()->constrained('runs')->nullOnDelete();
            $table->timestamp('routed_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'to_droid_id']);
            $table->index(['task_id', 'signature']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('escalations');
    }
};
