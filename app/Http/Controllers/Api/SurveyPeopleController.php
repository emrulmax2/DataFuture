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

    /** Master group names taught in the chosen attendance semesters and/or courses (names repeat across terms). */
    public function groups(Request $request): JsonResponse
    {
        $data = $request->validate([
            'attendance' => ['nullable', 'array', 'max:50'],
            'attendance.*' => ['integer', 'min:1'],
            'course' => ['nullable', 'array', 'max:100'],
            'course.*' => ['integer', 'min:1'],
        ]);
        if (empty($data['attendance']) && empty($data['course'])) {
            throw ValidationException::withMessages(['attendance' => 'Choose an attendance semester or a course first.']);
        }

        $names = DB::table('groups')->whereNull('deleted_at')
            ->when($data['attendance'] ?? [], fn ($q, $ids) => $q->whereIn('term_declaration_id', $ids))
            ->when($data['course'] ?? [], fn ($q, $ids) => $q->whereIn('course_id', $ids))
            ->whereNotNull('name')->where('name', '!=', '')
            ->distinct()->orderBy('name')->pluck('name');

        return response()->json(['data' => $names->values()]);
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
     * /student › Group Search: intake semester, attendance semester, course, master group,
     * evening / weekend, student type and status. Students are picked by the Student Result
     * Report's query, which is the old group search with its known bugs fixed.
     */
    public function groupStudents(Request $request, StudentResultReport $report): JsonResponse
    {
        $data = $request->validate([
            'intake' => ['nullable', 'array', 'max:50'],
            'intake.*' => ['integer', 'min:1'],
            'attendance' => ['nullable', 'array', 'max:50'],
            'attendance.*' => ['integer', 'min:1'],
            'course' => ['nullable', 'array', 'max:100'],
            'course.*' => ['integer', 'min:1'],
            'group' => ['nullable', 'array', 'max:100'],
            'group.*' => ['string', 'max:191'],
            'evening' => ['nullable', 'in:Yes,No'],
            'type' => ['nullable', 'array', 'max:3'],
            'type.*' => ['in:'.implode(',', StudentResultReport::TYPES)],
            'status' => ['nullable', 'array', 'max:100'],
            'status.*' => ['integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ]);
        $filters = StudentResultReport::filters($data);
        if (! StudentResultReport::chosen($filters)) {
            throw ValidationException::withMessages(['intake' => 'Choose at least one filter.']);
        }

        $ids = array_keys($report->students($filters));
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
