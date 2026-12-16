<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Reports\StudentResultReport;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * People to invite, for LCC Survey (scope sms.survey-people.read).
 *
 * Survey staff pick who to invite to an identified survey: employees by name,
 * department and active/inactive, as on HR Portal › All Employees; students by
 * the Student Search and Group Search of /student. LCC Survey then emails each
 * one a personal invitation, so this hands back a name and one email address
 * per person.
 *
 * Read-only and narrow. A row carries what is needed to tell two people apart
 * and to write to them: the id, the name, the email, and a line of context
 * (job title and department, or reference, course and status). No dates of
 * birth, addresses, phone numbers or identifiers beyond the reference staff
 * quote. The student search takes only the reference, name, email,
 * application number and status: a search box on another system is not the
 * place to confirm someone's date of birth or post code.
 *
 * Group Search goes intake, course, attendance semester, master group, then
 * module and tutor or personal tutor, each list narrowed by the choices before
 * it (groups(), classOptions()), as Course Management › Plans › Tree shows the
 * classes. Students are found through `assigns`: the students actively assigned
 * (attendance not 0, the tree's first count) to a class plan that matches every
 * class filter at once.
 *
 * Which email: for staff the college login (users.email), then the
 * employment's work address, then the personal one; for students the
 * institutional address, then the student login, then the personal one, the
 * order the college's own mail-outs use.
 */
class SurveyPeopleController extends Controller
{
    /** Rows per search when the caller does not say. */
    private const DEFAULT_LIMIT = 500;

    /** A whole year group fits; a search that matches more should be narrowed. */
    private const MAX_LIMIT = 1000;

    /** The dropdowns of both search forms. Departments, semesters, courses and statuses change rarely. */
    public function options(): JsonResponse
    {
        $list = fn (Builder $q) => $q->get(['id', 'name'])->map(fn ($r) => ['id' => (int) $r->id, 'name' => (string) $r->name])->values();

        return response()->json([
            'departments' => $list(DB::table('departments')->whereNull('deleted_at')->orderBy('name')),
            // As /student: only semesters someone was admitted for.
            'intake_semesters' => $list(DB::table('semesters as sm')->whereNull('sm.deleted_at')
                ->whereExists(fn ($s) => $s->from('student_proposed_courses as spc')->whereColumn('spc.semester_id', 'sm.id')->whereNull('spc.deleted_at'))
                ->orderByDesc('sm.id')->select('sm.id', 'sm.name')),
            'attendance_semesters' => $list(DB::table('term_declarations')->whereNull('deleted_at')->orderByDesc('id')),
            // Only courses still running; /student lists every course, past ones included.
            'courses' => $list(DB::table('courses')->whereNull('deleted_at')->where('active', 1)->orderBy('name')),
            'student_statuses' => $list(DB::table('statuses')->where('type', 'Student')->whereNull('deleted_at')->orderBy('name')),
            'student_types' => StudentResultReport::TYPES,
        ]);
    }

    /** Master group names with classes for the chosen intake, course and attendance semester (names repeat across terms). */
    public function groups(Request $request): JsonResponse
    {
        $data = $request->validate(array_intersect_key($this->classRules(), array_flip(['intake', 'intake.*', 'course', 'course.*', 'attendance', 'attendance.*'])));
        if (empty($data['intake']) && empty($data['attendance']) && empty($data['course'])) {
            throw ValidationException::withMessages(['attendance' => 'Choose an intake, a course or an attendance semester first.']);
        }

        $names = DB::table('groups')->whereNull('deleted_at')
            ->whereIn('id', $this->classPlans($data)->select('p.group_id'))
            ->whereNotNull('name')->where('name', '!=', '')
            ->distinct()->orderBy('name')->pluck('name');

        return response()->json(['data' => $names->values()]);
    }

    /**
     * Group Search's later lists: the modules taught to the chosen groups, then their tutors
     * and personal tutors, from the class plans that match the choices so far. A list is not
     * narrowed by its own choices. Tutors are listed as on the plans, past staff included, since
     * the search may be about an earlier term.
     */
    public function classOptions(Request $request): JsonResponse
    {
        $data = $request->validate(['level' => ['required', 'in:module,tutor,personal_tutor'], ...$this->classRules()]);
        if (empty($data['group']) && empty($data['attendance']) && empty($data['course']) && empty($data['intake'])) {
            throw ValidationException::withMessages(['group' => 'Choose a group first.']);
        }
        $plans = $this->classPlans([...$data, $data['level'] => []]);

        if ($data['level'] === 'module') {
            $rows = DB::table('course_modules as cm')->leftJoin('courses as c', 'c.id', '=', 'cm.course_id')
                ->whereIn('cm.id', DB::table('module_creations')->select('course_module_id')->whereIn('id', (clone $plans)->select('p.module_creation_id')))
                ->orderBy('cm.name')->orderBy('cm.id')->get(['cm.id', 'cm.name', 'cm.code', 'c.name as course'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'name' => trim((string) $r->name), 'hint' => implode(' · ', array_filter([trim((string) $r->code), trim((string) $r->course)]))])
                ->all();
        } else {
            $column = $data['level'] === 'tutor' ? 'p.tutor_id' : 'p.personal_tutor_id';
            $rows = DB::table('users as u')
                ->leftJoin('employees as e', fn ($j) => $j->on('e.user_id', '=', 'u.id')
                    ->whereRaw('e.id = (select max(e2.id) from employees e2 where e2.user_id = u.id)'))
                ->whereIn('u.id', (clone $plans)->where($column, '>', 0)->select($column))
                ->get(['u.id', 'u.name', 'e.first_name', 'e.last_name'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'name' => filled($r->first_name) ? trim($r->first_name.' '.$r->last_name) : trim((string) $r->name), 'hint' => ''])
                ->all();
            usort($rows, fn ($a, $b) => [mb_strtolower($a['name']), $a['id']] <=> [mb_strtolower($b['name']), $b['id']]);
        }

        return response()->json(['data' => array_values($rows)]);
    }

    /** HR Portal › All Employees: name or email, department, active / inactive. */
    public function employees(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'department' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:active,inactive,all'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ]);
        $status = $data['status'] ?? 'active';

        $query = DB::table('employees as emp')
            ->leftJoin('users as u', fn ($j) => $j->on('u.id', '=', 'emp.user_id')->whereNull('u.deleted_at'))
            // The current employment only (Employee::employment is latestOfMany).
            ->leftJoin('employments as empt', fn ($j) => $j->on('empt.employee_id', '=', 'emp.id')
                ->whereRaw('empt.id = (select max(e2.id) from employments e2 where e2.employee_id = emp.id and e2.deleted_at is null)'))
            ->leftJoin('departments as dpt', 'dpt.id', '=', 'empt.department_id')
            ->leftJoin('employee_job_titles as ejt', 'ejt.id', '=', 'empt.employee_job_title_id')
            ->whereNull('emp.deleted_at');

        $term = trim((string) ($data['q'] ?? ''));
        if ($term !== '') {
            $like = $this->like($term);
            $query->where(fn ($q) => $q->where('emp.first_name', 'LIKE', $like)
                ->orWhere('emp.last_name', 'LIKE', $like)
                ->orWhereRaw("CONCAT(COALESCE(emp.first_name, ''), ' ', COALESCE(emp.last_name, '')) LIKE ?", [$like])
                ->orWhere('emp.email', 'LIKE', $like)
                ->orWhere('u.email', 'LIKE', $like)
                ->orWhere('empt.email', 'LIKE', $like));
        }
        if (! empty($data['department'])) {
            $query->where('empt.department_id', (int) $data['department']);
        }
        // employees.status: 1 Active, 0 Inactive (HR Portal's own values; 2 Temporary and 4 Submitted come under "all").
        if ($status !== 'all') {
            $query->where('emp.status', $status === 'active' ? 1 : 0);
        }

        $total = (clone $query)->count();
        $rows = $query->orderBy('emp.first_name')->orderBy('emp.last_name')->orderBy('emp.id')
            ->limit($this->limit($data))
            ->get([
                'emp.id', 'emp.first_name', 'emp.last_name', 'emp.status',
                DB::raw("COALESCE(NULLIF(u.email, ''), NULLIF(empt.email, ''), NULLIF(emp.email, '')) as email"),
                'dpt.name as department', 'ejt.name as job_title',
            ]);

        return $this->people($rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'first_name' => $r->first_name,
            'last_name' => $r->last_name,
            'email' => $r->email,
            'detail' => implode(' · ', array_filter([$r->job_title, $r->department])),
            'status' => [1 => 'Active', 0 => 'Inactive', 2 => 'Temporary', 4 => 'Submitted'][(int) $r->status] ?? null,
        ]), $total);
    }

    /** /student › Student Search: reference, name, email, application number, status (all ANDed). */
    public function students(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ref' => ['nullable', 'string', 'max:64'],
            'name' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'string', 'max:255'],
            'application_no' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'array', 'max:100'],
            'status.*' => ['integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ]);
        $text = fn (string $key) => trim((string) ($data[$key] ?? ''));
        if ($text('ref') === '' && $text('name') === '' && $text('email') === '' && $text('application_no') === '' && empty($data['status'])) {
            throw ValidationException::withMessages(['ref' => 'Fill in at least one search field.']);
        }

        $query = $this->studentQuery();
        if ($text('ref') !== '') {
            $query->where('s.registration_no', 'LIKE', $this->like($text('ref')));
        }
        if ($text('name') !== '') {
            $query->whereRaw("CONCAT(COALESCE(s.first_name, ''), ' ', COALESCE(s.last_name, '')) LIKE ?", [$this->like($text('name'))]);
        }
        if ($text('email') !== '') {
            $email = $text('email');
            $query->whereExists(fn ($s) => $s->from('student_contacts as c2')->whereColumn('c2.student_id', 's.id')->whereNull('c2.deleted_at')
                ->where(fn ($q) => $q->where('c2.personal_email', $email)->orWhere('c2.institutional_email', $email)));
        }
        if ($text('application_no') !== '') {
            $query->where('s.application_no', $text('application_no'));
        }
        if (! empty($data['status'])) {
            $query->whereIn('s.status_id', array_map('intval', $data['status']));
        }

        return $this->studentPeople($query, $this->limit($data));
    }

    /**
     * /student › Group Search, in the order of the class plan tree: the students actively
     * assigned to a class plan that matches every class filter given (intake, course,
     * attendance semester, master group, module, tutor, personal tutor), so a group finds the
     * students the tree lists for it. Evening / weekend, student type and status narrow them
     * with the Student Result Report's rules; on their own they search as that report does.
     */
    public function groupStudents(Request $request, StudentResultReport $report): JsonResponse
    {
        $data = $request->validate([
            ...$this->classRules(),
            'evening' => ['nullable', 'in:Yes,No'],
            'type' => ['nullable', 'array', 'max:3'],
            'type.*' => ['in:'.implode(',', StudentResultReport::TYPES)],
            'status' => ['nullable', 'array', 'max:100'],
            'status.*' => ['integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ]);
        $byClass = array_filter(array_intersect_key($data, array_flip(['intake', 'course', 'attendance', 'group', 'module', 'tutor', 'personal_tutor'])));
        // Evening / weekend, type and status only: the report's student rules.
        $narrow = StudentResultReport::filters(array_intersect_key($data, array_flip(['evening', 'type', 'status'])));
        if ($byClass === [] && ! StudentResultReport::chosen($narrow)) {
            throw ValidationException::withMessages(['intake' => 'Choose at least one filter.']);
        }

        if ($byClass !== []) {
            // As the tree counts a class: everyone assigned whose attendance is not switched off.
            $ids = DB::table('assigns')->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereNull('attendance')->orWhere('attendance', '!=', 0))
                ->whereIn('plan_id', $this->classPlans($data)->select('p.id'))
                ->distinct()->pluck('student_id')->map(fn ($id) => (int) $id)->all();
            if ($ids !== [] && StudentResultReport::chosen($narrow)) {
                $ids = array_values(array_intersect($ids, array_keys($report->students($narrow))));
            }
        } else {
            $ids = array_keys($report->students($narrow));
        }
        if ($ids === []) {
            return $this->people(collect(), 0);
        }

        // whereIn in chunks of ids keeps each statement small for a large year group.
        $query = $this->studentQuery()->where(function ($q) use ($ids) {
            foreach (array_chunk($ids, 1000) as $chunk) {
                $q->orWhereIn('s.id', $chunk);
            }
        });

        return $this->studentPeople($query, $this->limit($data));
    }

    /** Group Search's class filters, in its order. Groups are names, as /student matches them. */
    private function classRules(): array
    {
        return [
            'intake' => ['nullable', 'array', 'max:50'],
            'intake.*' => ['integer', 'min:1'],
            'course' => ['nullable', 'array', 'max:100'],
            'course.*' => ['integer', 'min:1'],
            'attendance' => ['nullable', 'array', 'max:50'],
            'attendance.*' => ['integer', 'min:1'],
            'group' => ['nullable', 'array', 'max:100'],
            'group.*' => ['string', 'max:191'],
            'module' => ['nullable', 'array', 'max:200'],
            'module.*' => ['integer', 'min:1'],
            'tutor' => ['nullable', 'array', 'max:200'],
            'tutor.*' => ['integer', 'min:1'],
            'personal_tutor' => ['nullable', 'array', 'max:200'],
            'personal_tutor.*' => ['integer', 'min:1'],
        ];
    }

    /**
     * Class plans (not deleted) matching every class filter given: intake, attendance semester,
     * course, master group (by name), module (the course module, in whichever term), tutor and
     * personal tutor. The intake is the class's own: the semester of the course creation the
     * plan belongs to, which is how the tree files a class under "2026 September". It is not the
     * students' admission intake: a group of May starters is taught in the September run.
     */
    private function classPlans(array $data): Builder
    {
        $ints = fn (string $key) => array_map('intval', (array) ($data[$key] ?? []));
        $plans = DB::table('plans as p')->whereNull('p.deleted_at');
        foreach (['attendance' => 'p.term_declaration_id', 'course' => 'p.course_id', 'tutor' => 'p.tutor_id', 'personal_tutor' => 'p.personal_tutor_id'] as $key => $column) {
            if ($ints($key) !== []) {
                $plans->whereIn($column, $ints($key));
            }
        }
        if (! empty($data['group'])) {
            $plans->whereIn('p.group_id', DB::table('groups')->whereNull('deleted_at')->whereIn('name', array_map('strval', $data['group']))->select('id'));
        }
        if ($ints('module') !== []) {
            $plans->whereIn('p.module_creation_id', DB::table('module_creations')->whereNull('deleted_at')->whereIn('course_module_id', $ints('module'))->select('id'));
        }
        if ($ints('intake') !== []) {
            $plans->whereIn('p.course_creation_id', DB::table('course_creations')->whereNull('deleted_at')->whereIn('semester_id', $ints('intake'))->select('id'));
        }

        return $plans;
    }

    /** Students not deleted, with the contact row and login needed for the email. */
    private function studentQuery(): Builder
    {
        return DB::table('students as s')
            ->leftJoin('student_contacts as sc', fn ($j) => $j->on('sc.student_id', '=', 's.id')
                ->whereRaw('sc.id = (select max(c.id) from student_contacts c where c.student_id = s.id and c.deleted_at is null)'))
            ->leftJoin('student_users as su', fn ($j) => $j->on('su.id', '=', 's.student_user_id')->whereNull('su.deleted_at'))
            ->leftJoin('statuses as st', 'st.id', '=', 's.status_id')
            ->whereNull('s.deleted_at');
    }

    private function studentPeople(Builder $query, int $limit): JsonResponse
    {
        $total = (clone $query)->count();
        $rows = $query->orderBy('s.first_name')->orderBy('s.last_name')->orderBy('s.id')
            ->limit($limit)
            ->get([
                's.id', 's.first_name', 's.last_name', 's.registration_no', 's.application_no', 'st.name as status',
                DB::raw("COALESCE(NULLIF(sc.institutional_email, ''), NULLIF(su.email, ''), NULLIF(sc.personal_email, '')) as email"),
                // The course of the current enrolment (the latest active course relation).
                DB::raw('(select c.name from student_course_relations scr join course_creations cc on cc.id = scr.course_creation_id join courses c on c.id = cc.course_id'
                    .' where scr.student_id = s.id and scr.active = 1 and scr.deleted_at is null order by scr.id desc limit 1) as course'),
            ]);

        return $this->people($rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'first_name' => $r->first_name,
            'last_name' => $r->last_name,
            'email' => $r->email,
            'detail' => implode(' · ', array_filter([$r->registration_no ?: $r->application_no, $r->course])),
            'status' => $r->status,
        ]), $total);
    }

    private function people($rows, int $total): JsonResponse
    {
        return response()->json([
            'data' => $rows->map(fn (array $p) => [...$p, 'name' => trim(($p['first_name'] ?? '').' '.($p['last_name'] ?? ''))])->values(),
            'meta' => ['total' => $total, 'shown' => $rows->count()],
        ]);
    }

    private function like(string $term): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $term).'%';
    }

    private function limit(array $data): int
    {
        return (int) ($data['limit'] ?? self::DEFAULT_LIMIT);
    }
}
