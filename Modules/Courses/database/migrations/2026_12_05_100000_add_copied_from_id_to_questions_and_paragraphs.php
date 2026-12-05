<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each copied question/paragraph remembers the bank one it came from, so editing a question
     * anywhere edits the bank and every course copy.
     * Copies made before this are linked by: php artisan questions:link-copies
     */
    public function up(): void
    {
        foreach (['questions', 'question_paragraphs'] as $tableName) {
            if (!Schema::hasColumn($tableName, 'copied_from_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->unsignedBigInteger('copied_from_id')->nullable()->index();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['questions', 'question_paragraphs'] as $tableName) {
            if (Schema::hasColumn($tableName, 'copied_from_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropIndex(['copied_from_id']);
                    $table->dropColumn('copied_from_id');
                });
            }
        }
    }
};
