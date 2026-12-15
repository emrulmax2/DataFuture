<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The course catalogue, for LCC Survey questions (scope sms.survey-catalogue.read).
 *
 * A survey can ask "Which course, semester, group, module and tutor is this
 * about?" as a chain of dropdowns, in any order the survey author picks. Each
 * dropdown's choices come from here: the distinct values of one column of the
 * class plans that match the answers given so far, as on Course Management ›
 * Plans › Tree.
 *
 *   GET /api/survey/catalogue/options?level=group&year[]=14&course[]=3
 *
 * Levels: year, semester (the attendance term), course, group, module, tutor
 * and personal_tutor. Any level can also be a filter, so a survey can ask the
 * course before the semester or skip the year. A level's own filter limits it
 * to those ids, which is how LCC Survey checks a saved answer is still valid.
 *
 * Only live plans count: not deleted, and visible (`visibility = 1`, the eye on
 * the tree). Read-only and narrow: an id, a name and a short hint per choice,
 * never an email address or a student.
 *
 * Ids: years, semesters and courses use their own ids. A group is every group
 * with the same name in the same semester and course (the tree shows them as
 * one), identified by the lowest of their ids. A module is the course module
 * (`course_modules.id`), so a module taught in several terms is one choice.
 * Tutors and personal tutors are `users.id`.
 */
class SurveyCatalogueController extends Controller
{
    public const LEVELS = ['year', 'semester', 'course', 'group', 'module', 'tutor', 'personal_tutor'];

    /** Choices per answer when the caller does not say. */
    private const DEFAULT_LIMIT = 2000;

    /** Every group of every semester still fits. */
    private const MAX_LIMIT = 5000;

    public function options(Request $request): JsonResponse
    {
        $rules = [
            'level' => ['required', 'string', 'in:'.implode(',', self::LEVELS)],
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ];
        foreach (self::LEVELS as $level) {
            $rules[$level] = ['nullable', 'array', 'max:200'];
            $rules[$level.'.*'] = ['integer', 'min:1'];
        }
        $data = $request->validate($rules);

        $plans = $this->plans($data);
        $rows = match ($data['level']) {
            'year' => $this->years($plans),
            'semester' => $this->semesters($plans),
            'course' => $this->courses($plans),
            'group' => $this->groups($plans),
            'module' => $this->modules($plans),
            'tutor' => $this->staff($plans, 'p.tutor_id'),
            'personal_tutor' => $this->staff($plans, 'p.personal_tutor_id'),
        };

        $search = mb_strtolower(trim((string) ($data['q'] ?? '')));
        if ($search !== '') {
            $rows = array_values(array_filter($rows, fn ($row) => str_contains(mb_strtolower($row['name'].' '.$row['hint']), $search)));
        }
        $limit = (int) ($data['limit'] ?? self::DEFAULT_LIMIT);

        return response()->json([
            'data' => array_slice($rows, 0, $limit),
            'meta' => ['level' => $data['level'], 'total' => count($rows), 'shown' => min($limit, count($rows))],
        ]);
    }

    /** Live plans matching every filter given. */
    private function plans(array $data): Builder
    {
        $plans = DB::table('plans as p')->whereNull('p.deleted_at')->where('p.visibility', 1);
        $columns = ['year' => 'p.academic_year_id', 'semester' => 'p.term_declaration_id', 'course' => 'p.course_id', 'tutor' => 'p.tutor_id', 'personal_tutor' => 'p.personal_tutor_id'];
        foreach ($columns as $level => $column) {
            if (! empty($data[$level])) {
                $plans->whereIn($column, $data[$level]);
            }
        }
        if (! empty($data['group'])) {
            // Every group sharing a chosen group's name, semester and course.
            $plans->whereIn('p.group_id', DB::table('groups as g')->select('g.id')
                ->join('groups as chosen', fn ($j) => $j->on('chosen.term_declaration_id', '=', 'g.term_declaration_id')
                    ->on('chosen.course_id', '=', 'g.course_id')->on('chosen.name', '=', 'g.name'))
                ->whereIn('chosen.id', $data['group']));
        }
        if (! empty($data['module'])) {
            $plans->whereIn('p.module_creation_id', DB::table('module_creations')->select('id')->whereIn('course_module_id', $data['module']));
        }

        return $plans;
    }

    private function years(Builder $plans): array
    {
        return DB::table('academic_years')->whereIn('id', (clone $plans)->select('p.academic_year_id'))
            ->orderByDesc('from_date')->orderByDesc('id')->get(['id', 'name'])
            ->map(fn ($r) => $this->row($r->id, $r->name))->all();
    }

    private function semesters(Builder $plans): array
    {
        return DB::table('term_declarations as td')->leftJoin('term_types as tt', 'tt.id', '=', 'td.term_type_id')
            ->whereIn('td.id', (clone $plans)->select('p.term_declaration_id'))
            ->orderByDesc('td.start_date')->orderByDesc('td.id')->get(['td.id', 'td.name', 'tt.name as type'])
            ->map(fn ($r) => $this->row($r->id, $r->name, $r->type))->all();
    }

    private function courses(Builder $plans): array
    {
        return DB::table('courses')->whereIn('id', (clone $plans)->select('p.course_id'))
            ->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->map(fn ($r) => $this->row($r->id, $r->name))->all();
    }

    /** One choice per group name within a semester and course, as the tree shows them. */
    private function groups(Builder $plans): array
    {
        // The lowest id of all same-name groups, deleted or not, so the id stays put.
        $first = DB::table('groups')->selectRaw('min(id) as id')->addSelect(['term_declaration_id', 'course_id', 'name'])
            ->groupBy('term_declaration_id', 'course_id', 'name');

        return DB::table('groups as g')
            ->joinSub($first, 'first', fn ($j) => $j->on('first.term_declaration_id', '=', 'g.term_declaration_id')
                ->on('first.course_id', '=', 'g.course_id')->on('first.name', '=', 'g.name'))
            ->leftJoin('courses as c', 'c.id', '=', 'g.course_id')
            ->leftJoin('term_declarations as td', 'td.id', '=', 'g.term_declaration_id')
            ->whereIn('g.id', (clone $plans)->select('p.group_id'))
            ->whereNull('g.deleted_at')->whereNotNull('g.name')->where('g.name', '!=', '')
            ->groupBy('first.id', 'g.name', 'c.name', 'td.name', 'td.start_date')
            ->orderByDesc('td.start_date')->orderBy('c.name')->orderBy('g.name')
            ->select(['first.id', 'g.name', 'c.name as course', 'td.name as term', DB::raw('max(g.evening_and_weekend) as evening')])
            ->get()
            ->map(fn ($r) => $this->row($r->id, $r->name, implode(' · ', array_filter([$r->course, $r->term, (int) $r->evening === 1 ? 'Evening & weekend' : null]))))
            ->all();
    }

    private function modules(Builder $plans): array
    {
        return DB::table('course_modules as cm')->leftJoin('courses as c', 'c.id', '=', 'cm.course_id')
            ->whereIn('cm.id', DB::table('module_creations')->select('course_module_id')
                ->whereIn('id', (clone $plans)->select('p.module_creation_id')))
            ->orderBy('cm.name')->orderBy('cm.id')->get(['cm.id', 'cm.name', 'cm.code', 'c.name as course'])
            ->map(fn ($r) => $this->row($r->id, $r->name, implode(' · ', array_filter([$r->code, $r->course]))))->all();
    }

    /** Staff named as on their HR record (User::full_name), else their login name. */
    private function staff(Builder $plans, string $column): array
    {
        $rows = DB::table('users as u')
            ->leftJoin('employees as e', fn ($j) => $j->on('e.user_id', '=', 'u.id')
                ->whereRaw('e.id = (select max(e2.id) from employees e2 where e2.user_id = u.id)'))
            ->whereIn('u.id', (clone $plans)->where($column, '>', 0)->select($column))
            ->get(['u.id', 'u.name', 'e.first_name', 'e.last_name'])
            ->map(fn ($r) => $this->row($r->id, filled($r->first_name) ? strtoupper(trim($r->first_name.' '.$r->last_name)) : (string) $r->name))
            ->all();
        usort($rows, fn ($a, $b) => [mb_strtolower($a['name']), $a['id']] <=> [mb_strtolower($b['name']), $b['id']]);

        return $rows;
    }

    private function row(mixed $id, mixed $name, mixed $hint = null): array
    {
        return ['id' => (int) $id, 'name' => trim((string) $name), 'hint' => trim((string) $hint)];
    }
}
