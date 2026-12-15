<?php

namespace App\Services\Admission;

use App\Jobs\TaskAssignment\SendESignatureRequestJob;
use App\Models\ApplicantTask;
use App\Models\ApplicantTaskLog;
use App\Models\TaskAssignmentRule;
use App\Support\ApplicantTaskStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * When the applicant submits the e-signature, the "Send E-Signature Request" task that Task
 * Automation assigned is marked Completed by the system user (user, 14 Dec 2026). The task is
 * found by its rule's action (SendESignatureRequestJob), never by a name or a task id. Tasks
 * added by hand, already completed or canceled are left alone.
 */
class ESignatureTask
{
    /**
     * Never throws: the signature is already saved, so a problem here must not fail the submission.
     *
     * @return int[] ids of the tasks completed now
     */
    public function completeOnSigning(int $applicantId): array
    {
        $userId = (int) config('tasks.system_user_id', 1);

        try {
            $completed = DB::transaction(function () use ($applicantId, $userId) {
                $done = [];
                foreach ($this->openTasks($applicantId) as $task) {
                    $previous = $task->status;
                    $task->update(['status' => 'Completed', 'updated_by' => $userId]);
                    ApplicantTaskLog::create([
                        'applicant_tasks_id' => $task->id,
                        'actions' => 'Status Changed',
                        'field_name' => 'status',
                        'prev_field_value' => $previous,
                        'current_field_value' => 'Completed',
                        'created_by' => $userId,
                    ]);
                    $done[] = (int) $task->id;
                }

                return $done;
            });

            if ($completed) {
                // first completed task → In Progress, nothing left open → Awaiting Decision, as on the process board
                ApplicantTaskStatus::sync($applicantId, $userId);
            }

            return $completed;
        } catch (Throwable $e) {
            Log::error('[E-Signature] Task not completed for applicant #'.$applicantId.': '.$e->getMessage());

            return [];
        }
    }

    private function openTasks(int $applicantId)
    {
        // a rule deleted or switched off since still assigned the task
        $ruleIds = TaskAssignmentRule::withTrashed()
            ->forSubject(TaskAssignmentRule::SUBJECT_APPLICANT)
            ->where('after_assign_job', SendESignatureRequestJob::class)
            ->pluck('id');

        return ApplicantTask::where('applicant_id', $applicantId)
            ->where('assigned_via', 'auto')
            ->whereIn('rule_id', $ruleIds)
            ->whereIn('status', ['Pending', 'In Progress'])
            ->lockForUpdate()
            ->get();
    }
}
