<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A section in a course copy of an exam points at the bank section it came from (like questions
    // and paragraphs do), so a question added to a bank section can be added to the same section of
    // every copy. Existing copies are linked by position: a copy keeps its bank exam's section order.
    public function up(): void
    {
        if (!Schema::hasColumn('exam_sections', 'copied_from_id')) {
            Schema::table('exam_sections', function (Blueprint $table) {
                $table->unsignedBigInteger('copied_from_id')->nullable()->index()->after('exam_id');
            });
        }

        if (!Schema::hasColumn('exams', 'copied_from_id')) {
            return;
        }

        $copies = DB::table('exams')
            ->where('from_copy', '1')
            ->whereNotNull('copied_from_id')
            ->get(['id', 'copied_from_id']);

        foreach ($copies as $copy) {
            $copySections = DB::table('exam_sections')->where('exam_id', $copy->id)->orderBy('id')->get(['id', 'copied_from_id']);
            $bankSections = DB::table('exam_sections')->where('exam_id', $copy->copied_from_id)->orderBy('id')->pluck('id');

            // Only a copy with exactly as many sections as its bank exam: anything else is never guessed.
            if ($copySections->count() !== $bankSections->count()) {
                continue;
            }
            foreach ($copySections->values() as $i => $section) {
                if ($section->copied_from_id === null) {
                    DB::table('exam_sections')->where('id', $section->id)->update(['copied_from_id' => $bankSections[$i]]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('exam_sections', 'copied_from_id')) {
            Schema::table('exam_sections', function (Blueprint $table) {
                $table->dropIndex(['copied_from_id']);
                $table->dropColumn('copied_from_id');
            });
        }
    }
};
