<?php

use App\Factory\Hierarchy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('droids', function (Blueprint $table) {
            // 0 executor … 5 CEO; null is staff (HR, Triager, Mechanic).
            $table->unsignedTinyInteger('level')->nullable()->after('role');
            $table->string('department', 20)->nullable()->after('level');
        });
        foreach (Hierarchy::SEATS as $role => [$level, $department]) {
            DB::table('droids')->where('role', $role)->update(['level' => $level, 'department' => $department]);
        }

        Schema::create('memories', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 20); // project, department, level, droid
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('department', 20)->nullable();
            $table->unsignedTinyInteger('level')->default(0); // read at this level and above
            $table->foreignId('droid_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('droids')->nullOnDelete();
            $table->text('text');
            $table->timestamps();
            $table->index(['scope', 'project_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memories');
        Schema::table('droids', fn (Blueprint $table) => $table->dropColumn(['level', 'department']));
    }
};
