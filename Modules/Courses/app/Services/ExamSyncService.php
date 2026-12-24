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
 * An exam and its copies are one "family": a bank exam (or the first exam the copies came from) and every
 * exam whose copied_from_id points at it. Sections, paragraphs and questions are linked the same way, each
 * copy pointing at the one it came from (the root). A change made in any exam of the family reaches all the
 * others, the bank and every course: its settings, its sections, and the questions and paragraphs added
 * to, removed from or reordered in it. (Editing an existing question or paragraph is QuestionSyncService's:
 * it already edits the whole family.) Deleting an exam from a course is not a change to the family.
 */
class ExamSyncService
{
    /**
     * Exam fields the family takes from the exam that was edited (where they still had its old value).
     * badge_text is left out on purpose: each course keeps its own badge on its copy.
     */
    private const EXAM_FIELDS = ['title', 'description', 'time', 'success_percentage', 'level', 'type', 'exam_label_id'];

    /** Section fields the linked sections take from the section that was edited (same rule). */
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

    /** The id the whole family points at (an exam, section, paragraph or question). */
    public static function rootOf($model): int
    {
        return (int) ($model->copied_from_id ?: $model->id);
    }

    /** The other exams of this exam's family: its root and every copy of it, this one left out. */
    public function familyOf(?AdminExamModel $exam): Collection
    {
        if (!$exam || !self::enabled()) {
            return collect();
        }
        $root = self::rootOf($exam);

        return AdminExamModel::where(fn ($q) => $q->where('id', $root)->orWhere('copied_from_id', $root))
            ->where('id', '!=', $exam->id)
            ->orderBy('id')
            ->get();
    }

    /** The same section in the other exams of the family (sections of a deleted exam left out). */
    public function linkedSections(?AdminExamSectionModel $section): Collection
    {
        if (!$section || !self::enabled()) {
            return collect();
        }
        $root = self::rootOf($section);

        return AdminExamSectionModel::where(fn ($q) => $q->where('id', $root)->orWhere('copied_from_id', $root))
            ->where('id', '!=', $section->id)
            ->whereIn('exam_id', AdminExamModel::select('id'))
            ->orderBy('id')
            ->get();
    }

    // ------------------------------------------------------------------ exam and section settings

    /**
     * After an exam was saved. $before = its fields before the save. Every other exam of the family takes
     * each changed field only if it still had the old value (a course that renamed its copy keeps its own
     * title). Returns how many exams changed.
     */
    public function examEdited(AdminExamModel $exam, array $before): int
    {
        $changed = 0;
        foreach ($this->familyOf($exam) as $other) {
            $changes = $this->changesFor($other, $exam, $before, self::EXAM_FIELDS);
            if ($changes) {
                $other->update($changes);
                $changed++;
            }
        }

        return $changed;
    }

    /** A section just added to an exam: the same section in every other exam of the family. Returns their ids. */
    public function sectionAdded(AdminExamSectionModel $section): array
    {
        $examIds = [];
        foreach ($this->familyOf(AdminExamModel::find($section->exam_id)) as $other) {
            $copySection = $section->replicate();
            $copySection->exam_id = $other->id;
            $copySection->copied_from_id = self::rootOf($section);
            $copySection->save();
            $examIds[] = $other->id;
        }

        return $examIds;
    }

    /** After a section was saved ($before = its fields before). Returns the ids of the other exams changed. */
    public function sectionEdited(AdminExamSectionModel $section, array $before): array
    {
        $examIds = [];
        foreach ($this->linkedSections($section) as $linked) {
            $changes = $this->changesFor($linked, $section, $before, self::SECTION_FIELDS);
            if ($changes) {
                $linked->update($changes);
                $examIds[] = $linked->exam_id;
            }
        }

        return $examIds;
    }

    /**
     * A section about to be deleted: the same section in the other exams of the family is deleted the same
     * way. Call before deleting the section. Returns the ids of the other exams changed.
     */
    public function sectionDeleting(AdminExamSectionModel $section): array
    {
        $examIds = [];
        foreach ($this->linkedSections($section) as $linked) {
            $examIds[] = $linked->exam_id;
            $linked->delete();
        }

        return $examIds;
    }

    // ------------------------------------------------------------------ questions and paragraphs

    /**
     * A standalone question just added to a section (or a question added to a paragraph): the same question,
     * with its options and answer, in the same section of every other exam of the family. Returns how many.
     */
    public function questionAdded(AdminQuestionsModel $question): int
    {
        $added = 0;
        $paragraphRoot = $question->paragraph_id
            ? self::rootOf(QuestionParagraphsModel::find($question->paragraph_id))
            : null;

        foreach ($this->linkedSections(AdminExamSectionModel::find($question->exam_section_id)) as $linked) {
            $paragraphId = null;
            if ($paragraphRoot) {
                // That exam's own copy of the paragraph; an exam without it is left alone.
                $paragraphId = QuestionParagraphsModel::where('exam_section_id', $linked->id)
                    ->where(fn ($q) => $q->where('id', $paragraphRoot)->orWhere('copied_from_id', $paragraphRoot))
                    ->value('id');
                if (!$paragraphId) {
                    continue;
                }
            }
            $this->copyQuestion($question, $linked->id, $paragraphId);
            $added++;
        }

        return $added;
    }

    /** A paragraph just added to a section with its questions: the same in every other exam of the family. */
    public function paragraphAdded(QuestionParagraphsModel $paragraph): int
    {
        $questions = AdminQuestionsModel::where('paragraph_id', $paragraph->id)->orderBy('sort_order')->orderBy('id')->get();
        $added = 0;

        foreach ($this->linkedSections(AdminExamSectionModel::find($paragraph->exam_section_id)) as $linked) {
            $copyParagraph = $paragraph->replicate();
            $copyParagraph->exam_section_id = $linked->id;
            // Legacy column (see ExamCopyService): never point a copy at another exam's question.
            if (array_key_exists('question_id', $paragraph->getAttributes())) {
                $copyParagraph->question_id = null;
            }
            $copyParagraph->copied_from_id = self::rootOf($paragraph);
            $copyParagraph->save();

            foreach ($questions as $question) {
                $this->copyQuestion($question, $linked->id, $copyParagraph->id);
            }
            $added++;
        }

        return $added;
    }

    /**
     * Questions that were just moved to the trash: the same questions everywhere else in their family go to
     * the trash too, with the same deleted_at, so restoring or force deleting any of them finds exactly them.
     */
    public function questionsTrashed(Collection $questionIds, ?int $adminId): int
    {
        if (!self::enabled() || $questionIds->isEmpty()) {
            return 0;
        }
        $count = 0;

        foreach (AdminQuestionsModel::onlyTrashed()->whereIn('id', $questionIds)->get() as $question) {
            $root = self::rootOf($question);
            $count += AdminQuestionsModel::where(fn ($q) => $q->where('id', $root)->orWhere('copied_from_id', $root))
                ->update(['deleted_by' => $adminId, 'deleted_at' => $question->deleted_at]);
        }

        return $count;
    }

    /**
     * The rest of the family trashed together with these questions (same deleted_at). Read before the
     * questions are restored or force deleted (their deleted_at is gone after a restore).
     */
    public function copiesTrashedWith(Collection $trashedQuestions): Collection
    {
        if (!self::enabled() || $trashedQuestions->isEmpty()) {
            return collect();
        }
        $ids = collect();

        foreach ($trashedQuestions as $question) {
            $root = self::rootOf($question);
            $ids = $ids->merge(AdminQuestionsModel::onlyTrashed()
                ->where(fn ($q) => $q->where('id', $root)->orWhere('copied_from_id', $root))
                ->where('id', '!=', $question->id)
                ->where('deleted_at', $question->deleted_at)
                ->pluck('id'));
        }

        return $ids->diff($trashedQuestions->pluck('id'))->unique()->values();
    }

    /** After a section was reordered: the same order in the same section of every other exam of the family. */
    public function sectionSorted(AdminExamSectionModel $section): void
    {
        $positions = AdminQuestionsModel::where('exam_section_id', $section->id)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'copied_from_id'])
            ->values()
            ->mapWithKeys(fn ($question, $index) => [self::rootOf($question) => $index]);

        foreach ($this->linkedSections($section) as $linked) {
            $questions = AdminQuestionsModel::where('exam_section_id', $linked->id)
                ->orderBy('sort_order')->orderBy('id')
                ->get(['id', 'copied_from_id', 'sort_order'])
                ->values();

            // The new order first; a question the sorted section doesn't have keeps its place after them.
            $sorted = $questions
                ->map(fn ($question, $index) => [$question, $positions[self::rootOf($question)] ?? PHP_INT_MAX, $index])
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

    /** One question with its options and answer, into another exam's section (and paragraph). */
    private function copyQuestion(AdminQuestionsModel $question, int $sectionId, ?int $paragraphId): AdminQuestionsModel
    {
        $copy = $question->replicate();
        $copy->exam_section_id = $sectionId;
        $copy->paragraph_id = $paragraphId;
        $copy->copied_from_id = self::rootOf($question);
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

    /** The changed fields another exam (or section) takes: changed here, and it still had the old value. */
    private function changesFor($other, $edited, array $before, array $fields): array
    {
        $changes = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $before)) {
                continue;
            }
            $old = $before[$field];
            $new = $edited->{$field};
            if ((string) $old === (string) $new) {
                continue;
            }
            if ((string) $other->{$field} === (string) $old) {
                $changes[$field] = $new;
            }
        }

        return $changes;
    }
}
