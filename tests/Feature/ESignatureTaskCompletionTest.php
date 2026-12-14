<?php

namespace Tests\Feature;

use App\Jobs\StoreSignedApplicationDocuments;
use App\Jobs\TaskAssignment\SendESignatureRequestJob;
use App\Models\AdminESignature;
use App\Models\Applicant;
use App\Models\ApplicantESignature;
use App\Models\ApplicantTask;
use App\Models\ApplicantTaskLog;
use App\Models\TaskAssignmentRule;
use App\Models\TaskList;
use App\Models\User;
use App\Services\Admission\ESignatureTask;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Submitting the e-signature completes the auto-assigned "Send E-Signature Request" task
 * as the system user, and still queues the signed documents (user, 14 Dec 2026).
 */
class ESignatureTaskCompletionTest extends TestCase
{
    use DatabaseTransactions;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('s3');
        Storage::fake('public');
        Bus::fake();
    }

    /** A "New" applicant without tasks or a signature, whose request is waiting to be signed. */
    private function applicant(): Applicant
    {
        $requested = AdminESignature::select('applicant_id')->union(ApplicantESignature::select('applicant_id'));
        $applicant = Applicant::whereNotNull('submission_date')->whereHas('users')->whereHas('course')
            ->whereNotIn('id', $requested)->orderBy('id', 'desc')->first();
        $this->assertNotNull($applicant);
        ApplicantTask::where('applicant_id', $applicant->id)->delete(); // rolled back with the test
        Applicant::where('id', $applicant->id)->update(['status_id' => 2]);
        AdminESignature::create(['user_id' => User::where('active', 1)->value('id'), 'applicant_id' => $applicant->id, 'smtp_email' => 'info@lcc.ac.uk', 'via_email' => 1, 'via_sms' => 0]);
        ApplicantESignature::create(['applicant_id' => $applicant->id, 'ip_address' => '127.0.0.1', 'device' => 'test', 'browser' => 'Chrome', 'os' => 'Mac', 'viewed_via' => 'email', 'status' => 'pending']);

        return $applicant;
    }

    private function rule(?string $job): TaskAssignmentRule
    {
        return TaskAssignmentRule::create([
            'task_list_id' => TaskList::orderBy('id')->value('id'), 'trigger' => 'application_submitted',
            'priority' => 1, 'active' => 1, 'after_assign_job' => $job, 'created_by' => 1,
        ]);
    }

    private function task(Applicant $applicant, ?TaskAssignmentRule $rule, array $with = []): ApplicantTask
    {
        return ApplicantTask::create($with + [
            'applicant_id' => $applicant->id, 'task_list_id' => TaskList::orderBy('id')->value('id'), 'status' => 'Pending',
            'assigned_via' => $rule ? 'auto' : null, 'rule_id' => $rule?->id, 'created_by' => 1,
        ]);
    }

    private function sign(Applicant $applicant)
    {
        return $this->postJson(route('applicant.e.signature.store', base64_encode($applicant->id)), [
            'applicant_id' => base64_encode($applicant->id), 'video_consent' => '1', 'declaration' => '1',
            'signature' => self::PNG, 'latitude' => '51.542305', 'longitude' => '0.032443',
        ]);
    }

    private function changes(ApplicantTask $task)
    {
        return ApplicantTaskLog::where('applicant_tasks_id', $task->id)->where('actions', 'Status Changed')->get();
    }

    public function test_signing_completes_the_auto_assigned_task_as_user_1_and_queues_the_documents(): void
    {
        $applicant = $this->applicant();
        $esign = $this->task($applicant, $this->rule(SendESignatureRequestJob::class));
        $other = $this->task($applicant, $this->rule(null));

        $this->sign($applicant)->assertOk();

        $esign->refresh();
        $this->assertSame('Completed', $esign->status);
        $this->assertSame(1, (int) $esign->updated_by);
        $log = $this->changes($esign);
        $this->assertCount(1, $log);
        $this->assertSame(['Pending', 'Completed', 1], [$log[0]->prev_field_value, $log[0]->current_field_value, (int) $log[0]->created_by]);
        $this->assertSame('Pending', $other->refresh()->status);
        $this->assertSame(3, (int) $applicant->refresh()->status_id); // New → In Progress, as on the process board
        Bus::assertDispatchedTimes(StoreSignedApplicationDocuments::class, 1);
    }

    public function test_a_task_staff_had_started_is_completed_and_signing_again_changes_nothing_more(): void
    {
        $applicant = $this->applicant();
        $rule = $this->rule(SendESignatureRequestJob::class);
        $task = $this->task($applicant, $rule, ['status' => 'In Progress']);
        $rule->delete(); // removed from Task Automation after the task was assigned

        $this->sign($applicant)->assertOk();
        $this->sign($applicant)->assertOk();

        $this->assertSame('Completed', $task->refresh()->status);
        $this->assertSame(['In Progress'], $this->changes($task)->pluck('prev_field_value')->all());
    }

    public function test_hand_added_canceled_and_other_applicants_tasks_are_left_alone(): void
    {
        $applicant = $this->applicant();
        $rule = $this->rule(SendESignatureRequestJob::class);
        $byHand = $this->task($applicant, null);
        $canceled = $this->task($applicant, $rule, ['status' => 'Canceled']);
        $someoneElse = $this->task(Applicant::where('id', '<>', $applicant->id)->first(), $rule);

        $this->sign($applicant)->assertOk();

        $this->assertSame('Pending', $byHand->refresh()->status);
        $this->assertSame('Canceled', $canceled->refresh()->status);
        $this->assertSame('Pending', $someoneElse->refresh()->status);
    }

    public function test_a_failed_signature_leaves_the_task_open(): void
    {
        $applicant = $this->applicant();
        $task = $this->task($applicant, $this->rule(SendESignatureRequestJob::class));

        $this->postJson(route('applicant.e.signature.store', base64_encode($applicant->id)), ['applicant_id' => base64_encode($applicant->id)])->assertStatus(422);

        $this->assertSame('Pending', $task->refresh()->status);
    }

    public function test_a_problem_with_the_task_never_blocks_the_signature_or_the_documents(): void
    {
        $applicant = $this->applicant();
        $task = $this->task($applicant, $this->rule(SendESignatureRequestJob::class));
        ApplicantTaskLog::creating(function () {
            throw new \RuntimeException('log table down');
        });

        try {
            $this->sign($applicant)->assertOk();
            $this->assertSame([], app(ESignatureTask::class)->completeOnSigning((int) $applicant->id));
        } finally {
            ApplicantTaskLog::flushEventListeners();
        }

        $this->assertSame('Pending', $task->refresh()->status);
        $this->assertSame('accepted', ApplicantESignature::where('applicant_id', $applicant->id)->value('status'));
        Bus::assertDispatchedTimes(StoreSignedApplicationDocuments::class, 1);
    }
}
