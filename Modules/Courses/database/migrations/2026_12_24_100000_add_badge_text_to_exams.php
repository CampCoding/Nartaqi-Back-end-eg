<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A short label the admin writes on an exam ("جديد", "مكرر"...). Empty = none.
    public function up(): void
    {
        if (!Schema::hasColumn('exams', 'badge_text')) {
            Schema::table('exams', function (Blueprint $table) {
                $table->string('badge_text', 50)->nullable()->after('title');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('exams', 'badge_text')) {
            Schema::table('exams', function (Blueprint $table) {
                $table->dropColumn('badge_text');
            });
        }
    }
};
