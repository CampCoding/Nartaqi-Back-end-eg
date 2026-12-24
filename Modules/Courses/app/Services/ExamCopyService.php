<?php

namespace Modules\Courses\Services;

use Modules\Courses\Models\AdminExamModel;
use Modules\Courses\Models\AdminExamSectionModel;
use Modules\Courses\Models\AdminQuestionsModel;
use Modules\Courses\Models\QuestionAnswersModel;
use Modules\Courses\Models\QuestionOptionsModel;
use Modules\Courses\Models\QuestionParagraphsModel;

class ExamCopyService
{
    /**
     * Copy an exam with all its sections, paragraphs, questions, options and answers.
     * $examIdMap is shared across a single copy operation so the same source exam
     * is never copied twice (e.g. when it's assigned to more than one lesson).
     * $linked = false makes an independent exam: nothing in it points back at the original (exam, sections,
     * paragraphs, questions), so it is not in the original's family and the two never sync.
     */
    public function copyExamWithQuestions(int $examId, array &$examIdMap, bool $linked = true): ?AdminExamModel
    {
        if (isset($examIdMap[$examId])) {
            return AdminExamModel::find($examIdMap[$examId]);
        }

        $originalExam = AdminExamModel::find($examId);
        if (!$originalExam) {
            return null;
        }

        $newExam = $originalExam->replicate();
        $newExam->from_copy = '1';
        // Always point at the bank exam it all started from, also when copying a copy.
        if (AdminExamModel::tracksCopySource()) {
            $newExam->copied_from_id = $linked ? ($originalExam->copied_from_id ?: $originalExam->id) : null;
        }
        $newExam->created_at = now();
        $newExam->updated_at = now();
        $newExam->save();

        $examIdMap[$examId] = $newExam->id;

        $sections = AdminExamSectionModel::where('exam_id', $examId)->get();

        foreach ($sections as $section) {
            $newSection = $section->replicate();
            $newSection->exam_id = $newExam->id;
            // Remember the bank section, so questions added to it later reach this copy too.
            if (!$linked) {
                $this->unlink($newSection, $section);
            } elseif (ExamSyncService::enabled()) {
                $newSection->copied_from_id = $section->copied_from_id ?: $section->id;
            }
            $newSection->created_at = now();
            $newSection->updated_at = now();
            $newSection->save();

            $paragraphMap = [];
            $paragraphs = QuestionParagraphsModel::where('exam_section_id', $section->id)->get();
            foreach ($paragraphs as $paragraph) {
                $newParagraph = $paragraph->replicate();
                $newParagraph->exam_section_id = $newSection->id;
                // Legacy column, unused by the current paragraph->questions flow; replicate()
                // would otherwise carry over the source row's value and leave the copy's
                // paragraph pointing at the *original* question, which cascade-deletes the
                // copy if that original question (or its paragraph) is later removed.
                // Some environments already dropped this column manually, so only touch it
                // when it's actually present, otherwise the INSERT fails with "Unknown column".
                if (array_key_exists('question_id', $paragraph->getAttributes())) {
                    $newParagraph->question_id = null;
                }
                // Remember the bank paragraph, so editing it anywhere edits every copy.
                if (!$linked) {
                    $this->unlink($newParagraph, $paragraph);
                } elseif (QuestionSyncService::enabled()) {
                    $newParagraph->copied_from_id = QuestionSyncService::rootOf($paragraph);
                }
                $newParagraph->save();
                $paragraphMap[$paragraph->id] = $newParagraph->id;
            }

            $questions = AdminQuestionsModel::where('exam_section_id', $section->id)->get();
            foreach ($questions as $question) {
                $newQuestion = $question->replicate();
                $newQuestion->exam_section_id = $newSection->id;

                if ($question->paragraph_id && isset($paragraphMap[$question->paragraph_id])) {
                    $newQuestion->paragraph_id = $paragraphMap[$question->paragraph_id];
                } elseif ($question->paragraph_id) {
                    $newQuestion->paragraph_id = null;
                }

                // Remember the bank question, so editing it anywhere edits every copy.
                if (!$linked) {
                    $this->unlink($newQuestion, $question);
                } elseif (QuestionSyncService::enabled()) {
                    $newQuestion->copied_from_id = QuestionSyncService::rootOf($question);
                }
                $newQuestion->created_at = now();
                $newQuestion->updated_at = now();
                $newQuestion->save();

                $optionMap = [];
                $options = QuestionOptionsModel::where('question_id', $question->id)->get();
                foreach ($options as $option) {
                    $newOption = $option->replicate();
                    $newOption->question_id = $newQuestion->id;
                    $newOption->save();
                    $optionMap[$option->id] = $newOption->id;
                }

                $answer = QuestionAnswersModel::where('question_id', $question->id)->first();
                if ($answer) {
                    $newAnswer = $answer->replicate();
                    $newAnswer->question_id = $newQuestion->id;
                    $newAnswer->correct_option_id = $optionMap[$answer->correct_option_id] ?? null;
                    $newAnswer->save();
                }
            }
        }

        return $newExam;
    }

    /** An independent copy doesn't keep the link replicate() carried over (where the column exists). */
    private function unlink($copy, $original): void
    {
        if (array_key_exists('copied_from_id', $original->getAttributes())) {
            $copy->copied_from_id = null;
        }
    }
}
