<?php

namespace Modules\Courses\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Modules\Courses\Models\AdminExamModel;
use Modules\Courses\Models\AdminExamSectionModel;
use Modules\Courses\Models\AdminQuestionsModel;
use Modules\Courses\Models\QuestionAnswersModel;
use Modules\Courses\Models\QuestionOptionsModel;
use Modules\Courses\Models\QuestionParagraphsModel;

/**
 * Changes made to a bank exam reach its course copies (exams with from_copy = '1' and copied_from_id =
 * the bank exam): its settings, its sections, and the questions and paragraphs added to, removed from or
 * reordered in it. Changes made inside a course copy stay in that copy. (Editing an existing question or
 * paragraph is QuestionSyncService's: it already edits every copy.)
 */
class ExamSyncService
{
    /** Exam fields a copy takes from its bank exam (when the copy still had the bank's old value). */
    private const EXAM_FIELDS = ['title', 'description', 'time', 'success_percentage', 'level', 'type', 'exam_label_id'];

    /** Section fields a copy's section takes from its bank section (same rule). */
    private const SECTION_FIELDS = ['title', 'description', 'time_if_free', 'success_percentage'];

    /** Whether every link column exists (the migrations may run after the code is uploaded). */
    public static function enabled(): bool
    {
        static $has = null;

        return $has ??= QuestionSyncService::enabled()
            && AdminExamModel::tracksCopySource()
            && Schema::hasColumn('exam_sections', 'copied_from_id');
    }

    /** A bank exam: one made in the exam bank, not a course copy. */
    public static function isBankExam(?AdminExamModel $exam): bool
    {
        return $exam !== null && (string) $exam->from_copy !== '1';
    }

    /** The course copies of a bank exam (none for a copy). */
    public function copiesOf(?AdminExamModel $exam): Collection
    {
        if (!self::enabled() || !self::isBankExam($exam)) {
            return collect();
        }

        return AdminExamModel::where('from_copy', '1')->where('copied_from_id', $exam->id)->get();
    }

    /** The sections of the course copies that came from this bank section (none for a copy's section). */
    public function linkedSections(?AdminExamSectionModel $section): Collection
    {
        if (!$section || !self::enabled() || !self::isBankExam(AdminExamModel::find($section->exam_id))) {
            return collect();
        }

        return AdminExamSectionModel::where('copied_from_id', $section->id)->get();
    }

    // ------------------------------------------------------------------ exam and section settings

    /**
     * After a bank exam was saved. $before = its fields before the save. A copy takes each changed field
     * only if it still had the old value (a course that renamed its copy keeps its own title).
     * Returns how many copies changed.
     */
    public function examEdited(AdminExamModel $exam, array $before): int
    {
        $changed = 0;
        foreach ($this->copiesOf($exam) as $copy) {
            $changes = $this->changesFor($copy, $exam, $before, self::EXAM_FIELDS);
            if ($changes) {
                $copy->update($changes);
                $changed++;
            }
        }

        return $changed;
    }

    /** A section just added to a bank exam: the same section in every copy. Returns the copy exam ids. */
    public function sectionAdded(AdminExamSectionModel $section): array
    {
        $examIds = [];
        foreach ($this->copiesOf(AdminExamModel::find($section->exam_id)) as $copy) {
            $copySection = $section->replicate();
            $copySection->exam_id = $copy->id;
            $copySection->copied_from_id = $section->id;
            $copySection->save();
            $examIds[] = $copy->id;
        }

        return $examIds;
    }

    /** After a bank section was saved ($before = its fields before). Returns the copy exam ids changed. */
    public function sectionEdited(AdminExamSectionModel $section, array $before): array
    {
        $examIds = [];
        foreach ($this->linkedSections($section) as $copySection) {
            $changes = $this->changesFor($copySection, $section, $before, self::SECTION_FIELDS);
            if ($changes) {
                $copySection->update($changes);
                $examIds[] = $copySection->exam_id;
            }
        }

        return $examIds;
    }

    /**
     * A bank section about to be deleted: the copies' sections linked to it are deleted the same way.
     * Call before deleting the bank section. Returns the copy exam ids changed.
     */
    public function sectionDeleting(AdminExamSectionModel $section): array
    {
        $examIds = [];
        foreach ($this->linkedSections($section) as $copySection) {
            $examIds[] = $copySection->exam_id;
            $copySection->delete();
        }

        return $examIds;
    }

    // ------------------------------------------------------------------ questions and paragraphs

    /**
     * A standalone question just added to a bank section (or a question added to a bank paragraph):
     * the same question, with its options and answer, in every copy's linked section. Returns how many.
     */
    public function questionAdded(AdminQuestionsModel $question): int
    {
        $added = 0;
        $paragraphRoot = $question->paragraph_id
            ? QuestionSyncService::rootOf(QuestionParagraphsModel::find($question->paragraph_id))
            : null;

        foreach ($this->linkedSections(AdminExamSectionModel::find($question->exam_section_id)) as $copySection) {
            $paragraphId = null;
            if ($paragraphRoot) {
                // The copy's own paragraph for it; a copy without that paragraph is left alone.
                $paragraphId = QuestionParagraphsModel::where('exam_section_id', $copySection->id)
                    ->where('copied_from_id', $paragraphRoot)
                    ->value('id');
                if (!$paragraphId) {
                    continue;
                }
            }
            $this->copyQuestion($question, $copySection->id, $paragraphId);
            $added++;
        }

        return $added;
    }

    /** A paragraph just added to a bank section with its questions: the same in every copy. */
    public function paragraphAdded(QuestionParagraphsModel $paragraph): int
    {
        $questions = AdminQuestionsModel::where('paragraph_id', $paragraph->id)->orderBy('sort_order')->orderBy('id')->get();
        $added = 0;

        foreach ($this->linkedSections(AdminExamSectionModel::find($paragraph->exam_section_id)) as $copySection) {
            $copyParagraph = $paragraph->replicate();
            $copyParagraph->exam_section_id = $copySection->id;
            // Legacy column (see ExamCopyService): never point a copy at the bank's question.
            if (array_key_exists('question_id', $paragraph->getAttributes())) {
                $copyParagraph->question_id = null;
            }
            $copyParagraph->copied_from_id = QuestionSyncService::rootOf($paragraph);
            $copyParagraph->save();

            foreach ($questions as $question) {
                $this->copyQuestion($question, $copySection->id, $copyParagraph->id);
            }
            $added++;
        }

        return $added;
    }

    /**
     * Bank questions that were just moved to the trash: their copies in the courses go to the trash too,
     * with the same deleted_at, so restoring or force deleting the bank question finds exactly them.
     */
    public function questionsTrashed(Collection $questionIds, ?int $adminId): int
    {
        $bank = $this->bankQuestions(AdminQuestionsModel::onlyTrashed()->whereIn('id', $questionIds)->get());
        $count = 0;

        foreach ($bank as $question) {
            $count += AdminQuestionsModel::where('copied_from_id', QuestionSyncService::rootOf($question))
                ->update(['deleted_by' => $adminId, 'deleted_at' => $question->deleted_at]);
        }

        return $count;
    }

    /**
     * The copies trashed together with these bank questions (same deleted_at). Read before the bank
     * questions are restored or force deleted (their deleted_at is gone after a restore).
     */
    public function copiesTrashedWith(Collection $trashedQuestions): Collection
    {
        $ids = collect();
        foreach ($this->bankQuestions($trashedQuestions) as $question) {
            $ids = $ids->merge(AdminQuestionsModel::onlyTrashed()
                ->where('copied_from_id', QuestionSyncService::rootOf($question))
                ->where('deleted_at', $question->deleted_at)
                ->pluck('id'));
        }

        return $ids->unique()->values();
    }

    /** After a bank section was reordered: the same order in every copy's linked section. */
    public function sectionSorted(AdminExamSectionModel $section): void
    {
        $positions = AdminQuestionsModel::where('exam_section_id', $section->id)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'copied_from_id'])
            ->values()
            ->mapWithKeys(fn ($question, $index) => [QuestionSyncService::rootOf($question) => $index]);

        foreach ($this->linkedSections($section) as $copySection) {
            $questions = AdminQuestionsModel::where('exam_section_id', $copySection->id)
                ->orderBy('sort_order')->orderBy('id')
                ->get(['id', 'copied_from_id', 'sort_order'])
                ->values();

            // Bank order first; a question only this course has keeps its place after them.
            $sorted = $questions
                ->map(fn ($question, $index) => [$question, $positions[$question->copied_from_id] ?? PHP_INT_MAX, $index])
                ->sort(fn ($a, $b) => [$a[1], $a[2]] <=> [$b[1], $b[2]])
                ->values();

            foreach ($sorted as $position => [$question]) {
                if ((int) $question->sort_order !== $position + 1) {
                    AdminQuestionsModel::where('id', $question->id)->update(['sort_order' => $position + 1]);
                }
            }
        }
    }

    // ------------------------------------------------------------------ helpers

    /** One question with its options and answer, into a copy's section (and paragraph). */
    private function copyQuestion(AdminQuestionsModel $question, int $sectionId, ?int $paragraphId): AdminQuestionsModel
    {
        $copy = $question->replicate();
        $copy->exam_section_id = $sectionId;
        $copy->paragraph_id = $paragraphId;
        $copy->copied_from_id = QuestionSyncService::rootOf($question);
        $copy->created_at = now();
        $copy->updated_at = now();
        $copy->save();

        $optionMap = [];
        foreach (QuestionOptionsModel::where('question_id', $question->id)->orderBy('id')->get() as $option) {
            $copyOption = $option->replicate();
            $copyOption->question_id = $copy->id;
            $copyOption->save();
            $optionMap[$option->id] = $copyOption->id;
        }

        $answer = QuestionAnswersModel::where('question_id', $question->id)->first();
        if ($answer) {
            $copyAnswer = $answer->replicate();
            $copyAnswer->question_id = $copy->id;
            $copyAnswer->correct_option_id = $optionMap[$answer->correct_option_id] ?? null;
            $copyAnswer->save();
        }

        return $copy;
    }

    /** The questions of a list that belong to a bank exam. */
    private function bankQuestions(Collection $questions): Collection
    {
        if (!self::enabled() || $questions->isEmpty()) {
            return collect();
        }
        $bankSectionIds = AdminExamSectionModel::whereIn('id', $questions->pluck('exam_section_id')->unique())
            ->whereIn('exam_id', AdminExamModel::select('id')->where(fn ($q) => $q->whereNull('from_copy')->orWhere('from_copy', '!=', '1')))
            ->pluck('id')
            ->flip();

        return $questions->filter(fn ($question) => isset($bankSectionIds[$question->exam_section_id]))->values();
    }

    /** The changed fields a copy takes: changed in the bank, and the copy still had the bank's old value. */
    private function changesFor($copy, $bank, array $before, array $fields): array
    {
        $changes = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $before)) {
                continue;
            }
            $old = $before[$field];
            $new = $bank->{$field};
            if ((string) $old === (string) $new) {
                continue;
            }
            if ((string) $copy->{$field} === (string) $old) {
                $changes[$field] = $new;
            }
        }

        return $changes;
    }
}
