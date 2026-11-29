<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            // The Product Owner plans cards and the Producer proposes what comes next, on their own.
            $table->boolean('auto_plan')->default(true)->after('auto_merge');
        });
        Schema::table('runs', function (Blueprint $table) {
            // Started by the factory, not asked by the person: its drafts and proposals are applied at once.
            $table->boolean('autonomous')->default(false)->after('kind');
        });
    }

    public function down(): void
    {
        Schema::table('runs', fn (Blueprint $table) => $table->dropColumn('autonomous'));
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('auto_plan'));
    }
};
