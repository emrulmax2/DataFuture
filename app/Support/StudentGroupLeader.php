<?php

namespace App\Support;

use App\Models\Assign;
use App\Models\Employee;
use App\Models\EmployeeEmailSignature;
use App\Models\Group;
use App\Models\GroupLeader;
use App\Models\Plan;

/**
 * The staff member who leads a student's group: the row on the portal
 * dashboard with their photo, name, desk extension and college email.
 *
 * The leader is the one assigned from the Class Plan tree (`group_leaders`),
 * for the groups the student is on in their latest term. A group can be held
 * as several `groups` rows with the same course, term and name, and the leader
 * may be recorded against any of them, so every row of the group is looked at
 * — the same folding the Group Leader dashboard does.
 *
 * Extension and email come from the same place the staff email signature
 * reads them: the HR record, with whatever the leader saved on their own
 * signature laid over it. A leader who blanked their extension there has
 * chosen not to publish it, and that choice holds here.
 */
class StudentGroupLeader
{
    /**
     * Usually one leader; empty when the group has none assigned.
     *
     * @param  \App\Models\Student  $student
     * @return array<int, array{name: string, photo: string, extension: string, email: string}>
     */
    public static function forStudent($student)
    {
        if (!isset($student->id)):
            return [];
        endif;

        $planIds = Assign::where('student_id', $student->id)->pluck('plan_id')->unique()->all();
        if (empty($planIds)):
            return [];
        endif;

        $plans = Plan::whereIn('id', $planIds)->whereNotNull('group_id')->get(['id', 'group_id', 'term_declaration_id']);
        $latest = $plans->max('term_declaration_id');
        $groupIds = $plans->where('term_declaration_id', $latest)->pluck('group_id')->unique()->all();
        if (empty($groupIds)):
            return [];
        endif;

        // Every row of each group: same course, term and name.
        $siblingIds = [];
        foreach (Group::whereIn('id', $groupIds)->get() as $group):
            $siblingIds = array_merge($siblingIds, Group::where('term_declaration_id', $group->term_declaration_id)
                ->where('course_id', $group->course_id)
                ->where('name', $group->name)
                ->pluck('id')->all());
        endforeach;

        $userIds = GroupLeader::whereIn('group_id', array_unique($siblingIds))
            ->where('term_declaration_id', $latest)
            ->orderBy('id')
            ->pluck('user_id')->unique()->all();

        $leaders = [];
        foreach ($userIds as $userId):
            $employee = Employee::with('employment')->where('user_id', $userId)->first();
            if (!$employee):
                continue;
            endif;

            $fields = EmployeeEmailSignature::defaultsFor($employee);
            $saved = EmployeeEmailSignature::where('employee_id', $employee->id)->first();
            foreach (['email', 'extension'] as $field):
                if ($saved && $saved->{$field} !== null):
                    $fields[$field] = trim((string) $saved->{$field});
                endif;
            endforeach;

            $name = trim((string) ($fields['display_name'] ?? ''));

            $leaders[] = [
                'name' => $name !== '' ? $name : trim($employee->first_name.' '.$employee->last_name),
                'photo' => $employee->photo_url,
                'extension' => (string) ($fields['extension'] ?? ''),
                'email' => (string) ($fields['email'] ?? ''),
            ];
        endforeach;

        return $leaders;
    }
}
