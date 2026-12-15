<?php

namespace App\Console\Commands;

use App\Models\Applicant;
use App\Models\ApplicantESignature;
use App\Models\ApplicantTaskDocument;
use App\Services\Admission\ESignatureTask;
use App\Services\Admission\SignedApplicationDocuments;
use Illuminate\Console\Command;
use Throwable;

/**
 * For applicants who have already signed: store the signed application form + audit trail if
 * missing, add them to the auto-assigned "Send E-Signature Request" task's uploads, and mark that
 * task Completed by the system user (user 1) — what signing now does by itself (user, 15 Dec 2026).
 * Safe to run again: nothing already done is done twice.
 */
class ESignatureSync extends Command
{
    protected $signature = 'esignature:sync
        {applicant* : Applicant id(s) or application number(s), e.g. 3946 or 203946}
        {--dry-run : Only show what would change}';

    protected $description = 'Sync a signed applicant\'s e-signature task: signed documents as task uploads, task marked Completed by user 1';

    public function handle(SignedApplicationDocuments $documents, ESignatureTask $tasks): int
    {
        $dry = (bool) $this->option('dry-run');
        $failed = false;
        $rows = [];

        foreach (array_unique($this->argument('applicant')) as $ref) {
            $applicant = ctype_digit((string) $ref)
                ? (Applicant::find((int) $ref) ?? Applicant::where('application_no', $ref)->first())
                : Applicant::where('application_no', $ref)->first();
            if (!$applicant) {
                $rows[] = [$ref, '-', 'Not found', ''];
                $failed = true;
                continue;
            }
            $id = (int) $applicant->id;
            $label = $id.' ('.$applicant->application_no.')';

            $esign = ApplicantESignature::where('applicant_id', $id)->first();
            if (!$esign || $esign->status !== 'accepted' || empty($esign->signature)) {
                $rows[] = [$label, '-', 'Skipped', 'not signed yet'];
                continue;
            }
            $task = $tasks->find($id);
            if (!$task) {
                $rows[] = [$label, '-', 'Skipped', 'no auto-assigned "Send E-Signature Request" task'];
                continue;
            }

            $existing = $documents->existing($id);
            $linked = ApplicantTaskDocument::where('applicant_task_id', $task->id)->pluck('applicant_document_id')->map(fn ($v) => (int) $v)->all();
            $toStore = count(array_filter($existing, fn ($docId) => $docId === null));
            $toLink = count(array_filter($existing, fn ($docId) => $docId === null || !in_array($docId, $linked, true)));
            $toComplete = in_array($task->status, ESignatureTask::OPEN, true);

            $plan = array_filter([
                $toStore ? "store {$toStore} document(s)" : null,
                $toLink ? "add {$toLink} document(s) to the task" : null,
                $toComplete ? "{$task->status} → Completed" : null,
            ]);
            if (!$plan) {
                $rows[] = [$label, $task->id, 'Nothing to do', 'task '.$task->status.', both documents on the task'];
                continue;
            }
            if ($dry) {
                $rows[] = [$label, $task->id, 'Would', implode('; ', $plan)];
                continue;
            }

            try {
                $result = $documents->store($id); // stores what is missing and adds both to the task
                $completed = $tasks->completeOnSigning($id);
            } catch (Throwable $e) {
                $rows[] = [$label, $task->id, 'Failed', $e->getMessage()];
                $failed = true;
                continue;
            }
            $done = array_filter([
                $result['stored'] ? 'stored '.count($result['stored']).' document(s)' : null,
                !empty($result['attached']) ? 'added '.count($result['attached']).' document(s) to the task' : null,
                $completed ? 'task Completed' : null,
            ]);
            $task->refresh();
            $short = $toLink > count($result['attached'] ?? []) || ($toComplete && $task->status !== 'Completed');
            $failed = $failed || $short;
            $rows[] = [$label, $task->id, $short ? 'Partly done (see log)' : 'Done', implode('; ', $done) ?: '-'];
        }

        $this->table(['Applicant', 'Task', 'Result', 'Detail'], $rows);
        if ($dry) {
            $this->line('Dry run: nothing was changed.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
