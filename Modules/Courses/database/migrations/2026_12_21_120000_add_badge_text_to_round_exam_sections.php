<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A short label the admin writes on a course's exam section ("جديد", "مكرر"...). Empty = none.
    public function up(): void
    {
        if (!Schema::hasColumn('round_exam_sections', 'badge_text')) {
            Schema::table('round_exam_sections', function (Blueprint $table) {
                $table->string('badge_text', 50)->nullable()->after('description');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('round_exam_sections', 'badge_text')) {
            Schema::table('round_exam_sections', function (Blueprint $table) {
                $table->dropColumn('badge_text');
            });
        }
    }
};
