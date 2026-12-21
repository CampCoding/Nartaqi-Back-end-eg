<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // How long the student took to solve the exam, in seconds (sent by the site with the score).
    public function up(): void
    {
        if (!Schema::hasColumn('student_scores', 'time_taken')) {
            Schema::table('student_scores', function (Blueprint $table) {
                $table->unsignedInteger('time_taken')->nullable()->after('score');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('student_scores', 'time_taken')) {
            Schema::table('student_scores', function (Blueprint $table) {
                $table->dropColumn('time_taken');
            });
        }
    }
};
