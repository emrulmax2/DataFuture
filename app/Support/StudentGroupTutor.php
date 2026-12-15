<?php

namespace App\Support;

use App\Models\Assign;
use App\Models\Employee;
use App\Models\EmployeeEmailSignature;
use App\Models\Plan;

/**
 * The tutor who runs a student's group: the one row on the portal dashboard
 * with their photo, name, desk extension and college email.
 *
 * The group tutor is the personal tutor set on the student's plans for their
 * latest term. The Group Tutorial module carries them, and so does each
 * module's tutorial session, so a plan named Group Tutorial counts double and
 * settles a split between two names.
 *
 * Extension and email come from the same place the staff email signature
 * reads them: the HR record, with whatever the tutor saved on their own
 * signature laid over it. A tutor who blanked their extension there has chosen
 * not to publish it, and that choice holds here.
 */
class StudentGroupTutor
{
    /**
     * @param  \App\Models\Student  $student
     * @return array{name: string, photo: string, extension: string, email: string}|null
     */
    public static function forStudent($student)
    {
        if (!isset($student->id)):
            return null;
        endif;

        $planIds = Assign::where('student_id', $student->id)->pluck('plan_id')->unique()->all();
        if (empty($planIds)):
            return null;
        endif;

        $plans = Plan::with('creations')->whereIn('id', $planIds)->get();
        $latest = $plans->max('term_declaration_id');

        $weights = [];
        foreach ($plans->where('term_declaration_id', $latest) as $plan):
            $tutorId = (int) $plan->personal_tutor_id;
            if ($tutorId <= 0):
                continue;
            endif;

            $isGroupTutorial = (bool) preg_match('/group\s*tutorial/i', (string) ($plan->creations->module_name ?? ''));
            $weights[$tutorId] = ($weights[$tutorId] ?? 0) + ($isGroupTutorial ? 2 : 1);
        endforeach;

        if (empty($weights)):
            return null;
        endif;

        arsort($weights);
        $employee = Employee::with('employment')->where('user_id', array_key_first($weights))->first();
        if (!$employee):
            return null;
        endif;

        $fields = EmployeeEmailSignature::defaultsFor($employee);
        $saved = EmployeeEmailSignature::where('employee_id', $employee->id)->first();
        foreach (['email', 'extension'] as $field):
            if ($saved && $saved->{$field} !== null):
                $fields[$field] = trim((string) $saved->{$field});
            endif;
        endforeach;

        $name = trim((string) ($fields['display_name'] ?? ''));

        return [
            'name' => $name !== '' ? $name : trim($employee->first_name.' '.$employee->last_name),
            'photo' => $employee->photo_url,
            'extension' => (string) ($fields['extension'] ?? ''),
            'email' => (string) ($fields['email'] ?? ''),
        ];
    }
}
