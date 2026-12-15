<?php

namespace App\Services\Reports;

use App\Models\StudentAttendanceTermStatus;

/**
 * Continuation Rate for one intake (Reports › Intake Performance, new version).
 *
 * Same rules as the old report (ContinuationReportController::refineResult):
 * dropped out = registered students given a drop-out status between day 28
 * and day 380 after the course start, and a course is only counted once its
 * 380 days are over; before that it is listed as not due.
 */
class ContinuationRate extends IntakeRateReport
{
    const WINDOW_DAYS = 380;
    const KEPT_LABEL = 'Continued';

    protected function isDue(?string $start, ?string $end, string $today): bool
    {
        return ($start !== null && $this->dueDate($start, $end) < $today);
    }

    protected function dueDate(?string $start, ?string $end): ?string
    {
        return ($start !== null ? date('Y-m-d', strtotime($start.' + '.self::WINDOW_DAYS.' days')) : null);
    }

    /**
     * One cohort of registered students who started on the same date, counted
     * by the rules above: dropped out = a drop-out status between day 28 and
     * day 380; nothing is counted until the 380 days are over.
     *
     * For screens that work out their own cohort (the Group Leader dashboard
     * groups a class by its majority start date) instead of a whole intake.
     *
     * @param  int[]  $registered  student ids
     * @return array{due: bool, due_date: ?string, registered: int, dropped_out: int, kept: int, rate: ?float}
     */
    public function forCohort(array $registered, ?string $start): array
    {
        $due = $this->isDue($start, null, now()->toDateString());
        $dropped = ($due && !empty($registered)) ? $this->droppedOut($registered, $start, null) : [];
        $count = count($registered);
        $kept = $count - count($dropped);

        return [
            'due' => $due,
            'due_date' => $this->dueDate($start, null),
            'registered' => $count,
            'dropped_out' => count($dropped),
            'kept' => $kept,
            'rate' => ($due ? $this->rate($kept, $count) : null),
        ];
    }

    protected function droppedOut(array $registered, ?string $start, ?string $end): array
    {
        return $this->firstDates(StudentAttendanceTermStatus::whereIn('student_id', $registered)
            ->whereIn('status_id', self::DROPPED_OUT_STATUSES)->whereNotNull('status_change_date')
            ->whereDate('status_change_date', '>=', date('Y-m-d', strtotime($start.' + '.self::REFUND_DAYS.' days')))
            ->whereDate('status_change_date', '<=', $this->dueDate($start, $end))
            ->get(['student_id', 'status_change_date']));
    }
}
