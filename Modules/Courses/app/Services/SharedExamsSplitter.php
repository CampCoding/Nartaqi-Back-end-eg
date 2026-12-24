<?php

namespace Modules\Courses\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Courses\Models\AdminExamModel;
use Modules\Courses\Models\AssignExamModel;

/**
 * Exams that two or more rounds share: the same exam assigned to two rounds, or to lessons of two rounds.
 * Students' results (scores, answers, scratch paper) are kept per exam, so a student who solved it in one
 * round shows as having solved it in the other. Each shared exam stays with the round that got it first,
 * with all its results; every other round gets its own copy, and its students start the exam from zero
 * there. The copies stay in the exam's family (ExamSyncService), so editing any of them still edits all.
 */
class SharedExamsSplitter
{
    public function __construct(private ExamCopyService $copies)
    {
    }

    /** Without $apply it only reports what it would do. */
    public function run(bool $apply, ?callable $progress = null): array
    {
        $roundNames = DB::table('rounds')->pluck('name', 'id');
        $shared = $this->assignmentsWithRound()
            ->filter(fn ($row) => isset($roundNames[$row->round_id]))
            ->groupBy('exam_id')
            ->filter(fn (Collection $rows) => $rows->pluck('round_id')->unique()->count() > 1);

        $report = [
            'shared_exams' => 0,
            'of_them_bank_exams' => 0,
            ($apply ? 'copies_made' : 'copies_to_make') => 0,
            ($apply ? 'assignments_moved' : 'assignments_to_move') => 0,
            'students_starting_over' => 0,
            'exams' => [],
        ];
        $done = 0;

        foreach ($shared as $examId => $rows) {
            $exam = AdminExamModel::find($examId);
            if (!$exam) {
                continue;
            }

            $rows = $rows->sortBy('id')->values();
            $keepRound = $rows->first()->round_id;
            $others = $rows->where('round_id', '!=', $keepRound)->groupBy('round_id');
            $isBank = (string) $exam->from_copy !== '1';
            $startingOver = $this->studentsStartingOver((int) $examId, $keepRound, $others->keys()->map(fn ($id) => (int) $id)->all());

            $entry = [
                'exam_id' => (int) $examId,
                'title' => $exam->title,
                'bank_exam' => $isBank,
                'kept_by' => ['round_id' => $keepRound, 'name' => $roundNames[$keepRound] ?? null],
                'copies_for' => $others->keys()->map(fn ($id) => ['round_id' => (int) $id, 'name' => $roundNames[$id] ?? null])->values()->all(),
                'students_starting_over' => $startingOver,
            ];

            if ($apply) {
                $entry['new_copies'] = DB::transaction(fn () => $this->split((int) $examId, $others));
            }

            $report['shared_exams']++;
            $report['of_them_bank_exams'] += $isBank ? 1 : 0;
            $report[$apply ? 'copies_made' : 'copies_to_make'] += $others->count();
            $report[$apply ? 'assignments_moved' : 'assignments_to_move'] += $others->flatten(1)->count();
            $report['students_starting_over'] += $startingOver;
            $report['exams'][] = $entry;

            if ($progress) {
                $progress(++$done, $shared->count());
            }
        }

        return $report;
    }

    /** Every other round gets one copy of the exam, and all its assignments (round and lessons) move to it. */
    private function split(int $examId, Collection $others): array
    {
        $made = [];
        foreach ($others as $roundId => $rows) {
            $examIdMap = [];
            $copy = $this->copies->copyExamWithQuestions($examId, $examIdMap);
            AssignExamModel::whereIn('id', $rows->pluck('id'))->update(['exam_id' => $copy->id]);
            $made[] = ['round_id' => (int) $roundId, 'exam_id' => $copy->id, 'assignments' => $rows->count()];
        }

        return $made;
    }

    /**
     * Students with results on the exam who are in one of the other rounds but not in the round that keeps
     * it: they will see the exam as not solved there.
     */
    private function studentsStartingOver(int $examId, int $keepRound, array $otherRounds): int
    {
        $students = DB::table('student_scores')->where('exam_id', $examId)->distinct()->pluck('student_id');
        if ($students->isEmpty()) {
            return 0;
        }

        return DB::table('student_rounds')
            ->whereIn('student_id', $students)
            ->whereIn('round_id', array_merge([$keepRound], $otherRounds))
            ->get(['student_id', 'round_id'])
            ->groupBy('student_id')
            ->filter(fn (Collection $rows) => !$rows->pluck('round_id')->map(fn ($id) => (int) $id)->contains($keepRound))
            ->count();
    }

    /** Every exam assignment with the round it belongs to (a lesson's round through its content). */
    private function assignmentsWithRound(): Collection
    {
        $table = (new AssignExamModel())->getTable();
        $fullRound = DB::table($table)
            ->where('type', 'full_round')
            ->get(['id', 'exam_id', 'lesson_or_round_id as round_id']);
        $lesson = DB::table($table)
            ->join('lessons', 'lessons.id', '=', $table . '.lesson_or_round_id')
            ->join('round_contents', 'round_contents.id', '=', 'lessons.round_content_id')
            ->where($table . '.type', 'lesson')
            ->get([$table . '.id', $table . '.exam_id', 'round_contents.round_id']);

        return $fullRound->merge($lesson)->map(fn ($row) => (object) [
            'id' => (int) $row->id,
            'exam_id' => (int) $row->exam_id,
            'round_id' => (int) $row->round_id,
        ]);
    }
}
