<?php

namespace Modules\Courses\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Courses\Models\AdminExamModel;
use Modules\Courses\Models\AdminExamSectionModel;
use Modules\Courses\Models\AdminQuestionsModel;
use Modules\Courses\Models\QuestionAnswersModel;
use Modules\Courses\Models\QuestionOptionsModel;
use Modules\Courses\Models\QuestionParagraphsModel;

/**
 * A question in the exam bank and its copies in courses are one "family": questions.copied_from_id
 * points every copy at the bank question it came from (the root). Editing a question or a paragraph
 * anywhere in the family edits all of them, so the bank and every course stay the same.
 */
class QuestionSyncService
{
    /** Whether the link columns exist yet (the migration may run after the code is uploaded). */
    public static function enabled(): bool
    {
        static $has = null;

        return $has ??= Schema::hasColumn('questions', 'copied_from_id')
            && Schema::hasColumn('question_paragraphs', 'copied_from_id');
    }

    /** Bank question id a question belongs to (its own id when it is the bank question). */
    public static function rootOf($model): int
    {
        return (int) ($model->copied_from_id ?: $model->id);
    }

    // ------------------------------------------------------------------ editing

    /**
     * Edit a question and every linked one (bank + course copies). Options are updated in place by
     * position (same ids), so students' saved answers stay attached to their options.
     * Returns how many other questions were updated.
     */
    public function editQuestion(AdminQuestionsModel $question, array $changes, array $options): int
    {
        $targets = collect([$question])->merge($this->linkedQuestions($question));

        DB::transaction(function () use ($targets, $changes, $options) {
            foreach ($targets as $target) {
                $target->update($changes);
                $this->syncOptions($target->id, $options);
            }
        });

        return $targets->count() - 1;
    }

    /** Edit a paragraph and every linked one. Returns how many other paragraphs were updated. */
    public function editParagraph(QuestionParagraphsModel $paragraph, array $changes): int
    {
        $targets = collect([$paragraph])->merge($this->linkedParagraphs($paragraph));

        DB::transaction(function () use ($targets, $changes) {
            foreach ($targets as $target) {
                $target->update($changes);
            }
        });

        return $targets->count() - 1;
    }

    /** The other questions of the family (not deleted). */
    public function linkedQuestions(AdminQuestionsModel $question): Collection
    {
        if (!self::enabled()) {
            return collect();
        }
        $root = self::rootOf($question);

        return AdminQuestionsModel::where(fn ($q) => $q->where('id', $root)->orWhere('copied_from_id', $root))
            ->where('id', '!=', $question->id)
            ->get();
    }

    public function linkedParagraphs(QuestionParagraphsModel $paragraph): Collection
    {
        if (!self::enabled()) {
            return collect();
        }
        $root = self::rootOf($paragraph);

        return QuestionParagraphsModel::where(fn ($q) => $q->where('id', $root)->orWhere('copied_from_id', $root))
            ->where('id', '!=', $paragraph->id)
            ->get();
    }

    /**
     * Options become exactly $options, matched by position: existing ones are updated (same id),
     * new ones added, extra old ones removed. question_answers follows the correct option.
     */
    private function syncOptions(int $questionId, array $options): void
    {
        $existing = QuestionOptionsModel::where('question_id', $questionId)->orderBy('id')->get()->values();

        foreach (array_values($options) as $i => $option) {
            $attributes = [
                'option_text' => $option['answer'],
                'is_correct' => $option['correct_or_not'] == '1' ? 1 : 0,
                'question_explanation' => !empty($option['question_explanation']) ? $option['question_explanation'] : '',
            ];
            if (isset($existing[$i])) {
                $existing[$i]->update($attributes);
            } else {
                QuestionOptionsModel::create(['question_id' => $questionId] + $attributes);
            }
        }

        $extra = $existing->slice(count($options))->pluck('id');
        if ($extra->isNotEmpty()) {
            QuestionOptionsModel::whereIn('id', $extra)->delete();
        }

        $correctId = QuestionOptionsModel::where('question_id', $questionId)->where('is_correct', 1)->orderBy('id')->value('id');
        QuestionAnswersModel::where('question_id', $questionId)->update(['correct_option_id' => $correctId]);
    }

    // ------------------------------------------------------------------ linking copies made before this existed

    /**
     * Link the questions (and paragraphs) of course copies to their bank question. A copy question is
     * linked when its text and options match a bank question exactly (first in the bank exam the copy
     * came from, then anywhere in the bank); a copy that was edited is linked by position when its exam
     * has the same shape as the bank exam it came from. Anything else stays unlinked (never guessed).
     */
    public function linkExistingCopies(bool $apply = true, ?callable $progress = null): array
    {
        $report = ['copy_exams' => 0, 'linked_by_text' => 0, 'linked_by_position' => 0, 'already_linked' => 0,
            'not_matched' => 0, 'paragraphs_linked' => 0, 'not_matched_examples' => []];
        if (!self::enabled()) {
            return $report + ['error' => 'run the migration first'];
        }

        // Every bank question by its content: only a short signature per question is kept in memory,
        // questions are read in small batches (their texts can be very large).
        $bankSectionIds = AdminExamSectionModel::select('id')->whereIn('exam_id',
            AdminExamModel::select('id')->where(fn ($q) => $q->whereNull('from_copy')->orWhere('from_copy', '!=', '1')));
        $bankBySignature = [];
        $this->questionsQuery($bankSectionIds)->whereNull('copied_from_id')
            ->chunkById(200, function ($questions) use (&$bankBySignature) {
                foreach ($questions as $question) {
                    $bankBySignature[$this->signature($question)] ??= $question->id;
                }
            });

        $report['copy_exams'] = AdminExamModel::where('from_copy', '1')->count();
        $done = 0;

        // One copy exam at a time.
        AdminExamModel::where('from_copy', '1')->select(['id', 'copied_from_id'])->chunkById(50, function ($exams) use (&$report, &$done, $bankBySignature, $apply, $progress) {
            foreach ($exams as $exam) {
                $this->linkCopyExam($exam, $bankBySignature, $apply, $report);
                $done++;
                if ($progress) {
                    $progress($done, $report['copy_exams']);
                }
            }
        });

        return $report;
    }

    private function linkCopyExam(AdminExamModel $exam, array $bankBySignature, bool $apply, array &$report): void
    {
        $sectionsOf = fn ($examId) => AdminExamSectionModel::select('id')->where('exam_id', $examId);
        $sourceBySignature = [];
        if ($exam->copied_from_id) {
            $this->questionsQuery($sectionsOf($exam->copied_from_id))->chunkById(100, function ($sources) use (&$sourceBySignature) {
                foreach ($sources as $source) {
                    $sourceBySignature[$this->signature($source)] ??= self::rootOf($source);
                }
            });
        }
        $positional = $this->positionalMap($exam->id, $exam->copied_from_id);

        $links = [];
        $this->questionsQuery($sectionsOf($exam->id))->chunkById(100, function ($questions) use (&$links, &$report, $exam, $sourceBySignature, $bankBySignature, $positional) {
            foreach ($questions as $question) {
                if ($question->copied_from_id) {
                    $report['already_linked']++;
                    continue;
                }
                $signature = $this->signature($question);
                $root = $sourceBySignature[$signature] ?? $bankBySignature[$signature] ?? null;

                if ($root) {
                    $report['linked_by_text']++;
                } elseif (isset($positional[$question->id])) {
                    $root = $positional[$question->id];
                    $report['linked_by_position']++;
                } else {
                    $report['not_matched']++;
                    if (count($report['not_matched_examples']) < 20) {
                        $report['not_matched_examples'][] = ['exam_id' => $exam->id, 'question_id' => $question->id];
                    }
                    continue;
                }
                if ($root !== $question->id) {
                    $links[$question->id] = $root;
                }
            }
        });

        if ($apply && $links) {
            DB::transaction(function () use ($links, &$report) {
                foreach ($links as $questionId => $root) {
                    AdminQuestionsModel::withTrashed()->where('id', $questionId)->update(['copied_from_id' => $root]);
                }
                $report['paragraphs_linked'] += $this->linkParagraphsOf(array_keys($links));
            });
        }
    }

    /** Link the paragraphs of just-linked copy questions to the bank question's paragraph. */
    private function linkParagraphsOf(array $questionIds): int
    {
        $linked = 0;
        $questions = AdminQuestionsModel::withTrashed()->whereIn('id', $questionIds)->whereNotNull('paragraph_id')->get(['id', 'paragraph_id', 'copied_from_id']);
        $roots = AdminQuestionsModel::withTrashed()->whereIn('id', $questions->pluck('copied_from_id'))->pluck('paragraph_id', 'id');

        foreach ($questions->unique('paragraph_id') as $question) {
            $sourceParagraphId = $roots[$question->copied_from_id] ?? null;
            if (!$sourceParagraphId || $sourceParagraphId == $question->paragraph_id) {
                continue;
            }
            $sourceRoot = QuestionParagraphsModel::where('id', $sourceParagraphId)->value('copied_from_id') ?: $sourceParagraphId;
            $linked += QuestionParagraphsModel::where('id', $question->paragraph_id)->whereNull('copied_from_id')
                ->update(['copied_from_id' => $sourceRoot]);
        }

        return $linked;
    }

    /**
     * Copy question id => bank question root, by position, only when the copy exam has exactly the
     * same shape as the bank exam it came from (same sections, same number of questions in each).
     */
    private function positionalMap(int $copyExamId, ?int $sourceExamId): array
    {
        if (!$sourceExamId) {
            return [];
        }
        $copySections = $this->sectionQuestionIds($copyExamId);
        $sourceSections = $this->sectionQuestionIds($sourceExamId);
        if (count($copySections) !== count($sourceSections)) {
            return [];
        }

        $map = [];
        foreach (array_values($copySections) as $i => $copyIds) {
            $sourceIds = array_values($sourceSections)[$i];
            if (count($copyIds) !== count($sourceIds)) {
                return [];
            }
            foreach ($copyIds as $j => $copyId) {
                $map[$copyId] = $sourceIds[$j];
            }
        }

        // Point at the bank root of each source question.
        $roots = AdminQuestionsModel::whereIn('id', array_values($map))->get(['id', 'copied_from_id'])->mapWithKeys(fn ($q) => [$q->id => self::rootOf($q)]);

        return array_map(fn ($sourceId) => $roots[$sourceId] ?? $sourceId, $map);
    }

    /** Section id => question ids in their order (sort_order, then id). */
    private function sectionQuestionIds(int $examId): array
    {
        $sectionIds = AdminExamSectionModel::where('exam_id', $examId)->orderBy('id')->pluck('id');
        $result = [];
        foreach ($sectionIds as $sectionId) {
            $result[$sectionId] = AdminQuestionsModel::where('exam_section_id', $sectionId)
                ->orderBy('sort_order')->orderBy('id')->pluck('id')->all();
        }

        return $result;
    }

    /** Questions of the given sections (a sub-query), with only the columns the matching needs. */
    private function questionsQuery($sectionIds)
    {
        return AdminQuestionsModel::select(['id', 'exam_section_id', 'question_text', 'copied_from_id'])
            ->with(['options' => fn ($q) => $q->select(['id', 'question_id', 'option_text', 'is_correct'])->orderBy('id')])
            ->whereIn('exam_section_id', $sectionIds)
            ->orderBy('id');
    }

    /** Same text and same options in the same order = same question. */
    private function signature(AdminQuestionsModel $question): string
    {
        $normalize = fn ($text) => trim((string) preg_replace('/\s+/u', ' ', (string) $text));

        return md5($normalize($question->question_text) . '||' . $question->options
            ->map(fn ($o) => $normalize($o->option_text) . '#' . (int) $o->is_correct)
            ->implode('|'));
    }
}
