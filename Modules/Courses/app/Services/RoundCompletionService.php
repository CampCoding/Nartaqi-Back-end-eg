<?php

namespace Modules\Courses\Services;

use Modules\Courses\Models\AssignExamModel;
use Modules\Courses\Models\ExamModel;
use Modules\Courses\Models\LessonsModel;
use Modules\Courses\Models\RoundContetModel;
use Modules\Courses\Models\RoundExamSectionModel;
use Modules\Courses\Models\StudentScoreModel;

/**
 * Single source of truth for a student's completion rate ("معدل الإنجاز") in a round,
 * shared by the student's completion page, their courses list and admin WhatsApp alerts.
 */
class RoundCompletionService
{
    /**
     * Exam slots counted toward completion, in page order. An exam assigned to several
     * lessons fills several slots, and each slot counts in the averages.
     */
    public function examSlots(int $roundId): array
    {
        $contents = RoundContetModel::where('round_id', $roundId)
            ->whereIn('type', ['basic', 'lecture'])
            ->orderBy('sort_number', 'asc')
            ->get();

        $lessonsByContent = LessonsModel::whereIn('round_content_id', $contents->pluck('id'))
            ->get()
            ->groupBy('round_content_id');

        $lessonAssignments = AssignExamModel::where('type', 'lesson')
            ->whereIn('lesson_or_round_id', $lessonsByContent->flatten()->pluck('id'))
            ->get()
            ->groupBy('lesson_or_round_id');

        // An exam assigned to the round twice must not count twice in the completion rate.
        $roundAssignments = AssignExamModel::uniqueByExam(
            AssignExamModel::where('type', 'full_round')
                ->where('lesson_or_round_id', $roundId)
                ->get()
        );

        // Same order as the round's exam sections in the admin ("الإدخال"): section by section in the
        // sections' order, each section's exams by sort_number. Exams with no section (or a section that
        // no longer exists) come last.
        $sectionPositions = RoundExamSectionModel::where('round_id', $roundId)
            ->orderBy('sort_number')
            ->orderBy('id')
            ->pluck('id')
            ->flip();
        $sectionOf = fn ($assignment) => $assignment->round_exam_section_id !== null && isset($sectionPositions[$assignment->round_exam_section_id])
            ? (int) $assignment->round_exam_section_id
            : null;
        $roundAssignments = $roundAssignments
            ->sortBy(fn ($assignment) => [
                $sectionOf($assignment) !== null ? $sectionPositions[$sectionOf($assignment)] : PHP_INT_MAX,
                (int) $assignment->sort_number,
                (int) $assignment->id,
            ])
            ->values();

        $exams = ExamModel::whereIn(
            'id',
            $lessonAssignments->flatten()->pluck('exam_id')->merge($roundAssignments->pluck('exam_id'))->unique()
        )->get()->keyBy('id');

        $slots = [];
        foreach ($contents as $content) {
            foreach ($lessonsByContent->get($content->id, []) as $lesson) {
                foreach ($lessonAssignments->get($lesson->id, []) as $assignment) {
                    $exam = $exams->get($assignment->exam_id);
                    if ($exam) {
                        $slots[] = $this->slot($content->type, $content->id, $lesson->id, $exam);
                    }
                }
            }
        }
        foreach ($roundAssignments as $assignment) {
            $exam = $exams->get($assignment->exam_id);
            if ($exam) {
                $slots[] = $this->slot('full_round', null, null, $exam, $sectionOf($assignment));
            }
        }

        return $slots;
    }

    /**
     * Best attempt per exam for each student: [studentId => [examId => ['percentage' => float, 'scored_at' => mixed]]].
     */
    public function bestScores(array $studentIds, array $examIds): array
    {
        $best = [];
        if (empty($studentIds) || empty($examIds)) {
            return $best;
        }

        $examIds = array_values(array_unique($examIds));
        foreach (array_chunk(array_values(array_unique($studentIds)), 500) as $chunk) {
            // Plain rows streamed in id order keep memory flat on large rounds.
            $rows = StudentScoreModel::query()
                ->toBase()
                ->select(['id', 'student_id', 'exam_id', 'score', 'created_at'])
                ->whereIn('student_id', $chunk)
                ->whereIn('exam_id', $examIds)
                ->lazyById(2000);
            $best = $this->pickBest($rows, $best);
        }

        return $best;
    }

    /**
     * Keeps each student's highest percentage per exam, comparing numerically (scores like
     * "18/20" must beat "9/20"). On ties the earliest attempt wins, so rows must come in id order.
     */
    public function pickBest(iterable $rows, array $best = []): array
    {
        foreach ($rows as $row) {
            $row = (object) $row;
            $percentage = self::scoreToPercentage($row->score);
            $current = $best[$row->student_id][$row->exam_id] ?? null;
            if ($current === null || $percentage > $current['percentage']) {
                $best[$row->student_id][$row->exam_id] = [
                    'percentage' => $percentage,
                    'scored_at' => $row->created_at ?? null,
                ];
            }
        }

        return $best;
    }

    /**
     * Per-exam items and category/total percentages for one student, given that student's best scores.
     */
    public function breakdown(array $slots, array $studentBest): array
    {
        $items = ['basic' => [], 'lecture' => [], 'full_round' => []];

        foreach ($slots as $slot) {
            $attempt = $studentBest[$slot['exam_id']] ?? null;
            $items[$slot['type']][] = [
                'content_id' => $slot['content_id'],
                'lesson_id' => $slot['lesson_id'],
                'exam_id' => $slot['exam_id'],
                'exam_name' => $slot['exam_name'],
                'exam_badge_text' => $slot['exam_badge_text'] ?? null,
                'type' => $slot['type'],
                'round_exam_section_id' => $slot['round_exam_section_id'] ?? null,
                'highest_score' => $attempt ? round($attempt['percentage'], 2) . '%' : '0%',
                'created_at' => $attempt ? self::formatDate($attempt['scored_at']) : null,
                'solved' => $attempt !== null,
            ];
        }

        $percentages = [];
        $categoryAverages = [];
        foreach ($items as $type => $typeItems) {
            $percentages[$type] = self::average($typeItems);
            if (!empty($typeItems)) {
                $categoryAverages[] = $percentages[$type];
            }
        }

        return [
            'items' => $items,
            'basic_percentage' => $percentages['basic'],
            'lecture_percentage' => $percentages['lecture'],
            'full_round_percentage' => $percentages['full_round'],
            'total_percentage' => empty($categoryAverages)
                ? 0
                : round(array_sum($categoryAverages) / count($categoryAverages), 2),
        ];
    }

    /**
     * The student's completion report for a round, in the exact shape getMyCompeletenessRoundByRoundID
     * returns (also used by the admin to look at one student). $slots can be passed in to avoid
     * rebuilding them for every student of the same round.
     */
    public function studentReport($roundId, int $studentId, ?array $slots = null): array
    {
        $slots ??= $this->examSlots((int) $roundId);
        $best = $this->bestScores([$studentId], array_column($slots, 'exam_id'));
        $completion = $this->breakdown($slots, $best[$studentId] ?? []);

        $basicContents = $completion['items']['basic'];
        $lectureContents = $completion['items']['lecture'];
        $fullRoundContents = $completion['items']['full_round'];
        $completed = fn ($items) => count(array_filter($items, fn ($i) => $i['highest_score'] !== "0%" && $i['highest_score'] !== 0));

        return [
            'round_id' => $roundId,
            'basic' => $basicContents,
            'lecture' => $lectureContents,
            'full_round' => $fullRoundContents,
            'basic_percentage' => $completion['basic_percentage'] . '%',
            'lecture_percentage' => $completion['lecture_percentage'] . '%',
            'full_round_percentage' => $completion['full_round_percentage'] . '%',
            'total_percentage' => $completion['total_percentage'] . '%',
            'total_completed_basic' => $completed($basicContents),
            'total_completed_lecture' => $completed($lectureContents),
            'total_completed_full_round' => $completed($fullRoundContents),
            'total_contents' => count($basicContents) + count($lectureContents) + count($fullRoundContents),
            'full_round_sections' => $this->fullRoundSections((int) $roundId, $fullRoundContents, $completed),
        ];
    }

    /**
     * The whole-round exams grouped under the round's exam sections, like the admin set them up
     * ("الإدخال"): each section with its own percentage. Sections with no exams are left out; exams with
     * no section are a last group with id null.
     */
    private function fullRoundSections(int $roundId, array $items, callable $completed): array
    {
        $grouped = collect($items)->groupBy(fn ($item) => $item['round_exam_section_id'] ?? 'none');
        $summary = fn ($section, array $sectionItems) => [
            'id' => $section?->id,
            'title' => $section?->title,
            'badge_text' => $section && filled($section->badge_text) ? trim($section->badge_text) : null,
            'sort_number' => $section?->sort_number,
            'percentage' => self::average($sectionItems) . '%',
            'total_completed' => $completed($sectionItems),
            'total_exams' => count($sectionItems),
            'items' => $sectionItems,
        ];

        $result = [];
        $sections = RoundExamSectionModel::where('round_id', $roundId)->orderBy('sort_number')->orderBy('id')->get();
        foreach ($sections as $section) {
            if (isset($grouped[$section->id])) {
                $result[] = $summary($section, $grouped[$section->id]->values()->all());
            }
        }
        if (isset($grouped['none'])) {
            $result[] = $summary(null, $grouped['none']->values()->all());
        }

        return $result;
    }

    public function totalPercentage(int $roundId, int $studentId): float
    {
        $slots = $this->examSlots($roundId);
        $best = $this->bestScores([$studentId], array_column($slots, 'exam_id'));

        return $this->breakdown($slots, $best[$studentId] ?? [])['total_percentage'];
    }

    /**
     * Scores are stored either as "obtained/total" or as a plain percentage.
     */
    public static function scoreToPercentage($score): float
    {
        $score = (string) $score;
        if (strpos($score, '/') !== false) {
            $parts = explode('/', $score);
            $obtained = (float) trim($parts[0]);
            $total = (float) trim($parts[1]);

            return $total > 0 ? ($obtained / $total) * 100 : 0.0;
        }

        return (float) $score;
    }

    private static function average(array $items): float
    {
        if (empty($items)) {
            return 0;
        }
        $sum = 0;
        foreach ($items as $item) {
            $sum += (float) str_replace('%', '', $item['highest_score']);
        }

        return round($sum / count($items), 2);
    }

    // Mirrors the page's original behavior: a missing date is parsed as "now".
    private static function formatDate($date): string
    {
        return $date instanceof \DateTimeInterface
            ? $date->format('Y-m-d H:i:s')
            : \Carbon\Carbon::parse($date)->format('Y-m-d H:i:s');
    }

    private function slot(string $type, $contentId, $lessonId, $exam, ?int $roundExamSectionId = null): array
    {
        return [
            'type' => $type,
            'content_id' => $contentId,
            'lesson_id' => $lessonId,
            'exam_id' => $exam->id,
            'exam_name' => $exam->title,
            'exam_badge_text' => filled($exam->badge_text) ? trim($exam->badge_text) : null,
            'round_exam_section_id' => $roundExamSectionId,
        ];
    }
}
