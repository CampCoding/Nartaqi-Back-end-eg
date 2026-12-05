<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Courses\Services\QuestionSyncService;

return new class extends Migration
{
    /**
     * Each copied question/paragraph remembers the bank one it came from, so editing a question
     * anywhere edits the bank and every course copy. Existing copies are linked right away.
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

        // Link the copies made before this. A failure here only leaves copies unlinked (re-run it from
        // POST admin/questions/linkCopiedQuestions); the columns above stay.
        try {
            $report = app(QuestionSyncService::class)->linkExistingCopies(true);
            unset($report['not_matched_examples']);
            Log::info('Linked copied questions to the bank', $report);
            echo '  Linked copied questions: ' . json_encode($report) . PHP_EOL;
        } catch (\Throwable $e) {
            Log::error('Linking copied questions failed: ' . $e->getMessage());
            echo '  Linking copied questions failed (run POST admin/questions/linkCopiedQuestions): ' . $e->getMessage() . PHP_EOL;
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
