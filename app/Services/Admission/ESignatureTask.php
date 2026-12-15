<?php

namespace App\Services\Admission;

use App\Jobs\TaskAssignment\SendESignatureRequestJob;
use App\Models\ApplicantDocument;
use App\Models\ApplicantTask;
use App\Models\ApplicantTaskDocument;
use App\Models\ApplicantTaskLog;
use App\Models\TaskAssignmentRule;
use App\Support\ApplicantTaskStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The "Send E-Signature Request" task that Task Automation assigned (user, 14–15 Dec 2026):
 * - completed by the system user when the applicant submits the e-signature;
 * - given the signed application form + audit trail PDFs as task uploads, so they show in the
 *   task's Uploads on the process board.
 * The task is found by its rule's action (SendESignatureRequestJob), never by a name or a task id.
 * Tasks added by hand and canceled tasks are left alone.
 */
class ESignatureTask
{
    public const OPEN = ['Pending', 'In Progress'];

    /** The applicant's auto-assigned e-signature task: an open one first, else the latest. */
    public function find(int $applicantId): ?ApplicantTask
    {
        return $this->query($applicantId)
            ->where('status', '!=', 'Canceled')
            ->orderByRaw("status = 'Completed'")
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Never throws: the signature is already saved, so a problem here must not fail the submission.
     *
     * @return int[] ids of the tasks completed now
     */
    public function completeOnSigning(int $applicantId): array
    {
        $userId = $this->systemUser();

        try {
            $completed = DB::transaction(function () use ($applicantId, $userId) {
                $done = [];
                foreach ($this->query($applicantId)->whereIn('status', self::OPEN)->lockForUpdate()->get() as $task) {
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

    /**
     * Add the documents to the task's uploads, as an upload on the process board does (link + "Document"
     * log line). A document already on the task is not added again. Never throws.
     *
     * @param  int[]  $documentIds
     * @return int[] ids of the documents added now
     */
    public function attachDocuments(int $applicantId, array $documentIds): array
    {
        $task = $this->find($applicantId);
        $documentIds = array_values(array_unique(array_map('intval', $documentIds)));
        if (!$task || !$documentIds) {
            return [];
        }
        $userId = $this->systemUser();

        try {
            return DB::transaction(function () use ($task, $applicantId, $documentIds, $userId) {
                $linked = ApplicantTaskDocument::where('applicant_task_id', $task->id)->pluck('applicant_document_id')->map(fn ($v) => (int) $v)->all();
                // only this applicant's own documents
                $ids = ApplicantDocument::where('applicant_id', $applicantId)->whereIn('id', $documentIds)->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
                $added = [];
                foreach (array_diff($ids, $linked) as $documentId) {
                    ApplicantTaskDocument::create(['applicant_task_id' => $task->id, 'applicant_document_id' => $documentId, 'created_by' => $userId]);
                    ApplicantTaskLog::create([
                        'applicant_tasks_id' => $task->id,
                        'actions' => 'Document',
                        'field_name' => '',
                        'prev_field_value' => '',
                        'current_field_value' => $documentId,
                        'created_by' => $userId,
                    ]);
                    $added[] = $documentId;
                }

                return $added;
            });
        } catch (Throwable $e) {
            Log::error('[E-Signature] Signed documents not added to the task for applicant #'.$applicantId.': '.$e->getMessage());

            return [];
        }
    }

    private function query(int $applicantId)
    {
        // a rule deleted or switched off since still assigned the task
        $ruleIds = TaskAssignmentRule::withTrashed()
            ->forSubject(TaskAssignmentRule::SUBJECT_APPLICANT)
            ->where('after_assign_job', SendESignatureRequestJob::class)
            ->pluck('id');

        return ApplicantTask::where('applicant_id', $applicantId)
            ->where('assigned_via', 'auto')
            ->whereIn('rule_id', $ruleIds);
    }

    private function systemUser(): int
    {
        return (int) config('tasks.system_user_id', 1);
    }
}
