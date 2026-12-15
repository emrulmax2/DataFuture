<?php

namespace App\Http\Controllers\GroupLeader;

use App\Http\Controllers\Controller;
use App\Models\Assign;
use App\Models\AssessmentPlan;
use App\Models\AttendanceFeedStatus;
use App\Models\Employee;
use App\Models\Group;
use App\Models\GroupLeader;
use App\Models\Grade;
use App\Models\GroupLeaderContact;
use App\Models\Plan;
use App\Models\PlansDateList;
use App\Models\Result;
use App\Models\Student;
use App\Models\TermDeclaration;
use App\Models\User;
use App\Services\PassRate;
use App\Services\Reports\ContinuationRate;
use App\Services\Reports\TermRetention;
use App\Services\StudentResultSummary;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Group Leader dashboard.
 *
 * Two levels:
 *
 *   index()  "My groups" - every group this person leads, per term, as cards
 *   show()   one group   - Overview (KPIs, worklist, modules, staff) and
 *                          Today's classes (the live day view)
 *
 * The leader oversees rather than teaches, so the only thing this screen
 * writes is a contact log entry against a student. Everything else is read.
 *
 * Every action is behind the Group Leader "view" privilege AND the person's
 * own assignments: a group id in a request that they do not lead is a 403, not
 * a filtered-out row.
 */

class DashboardController extends Controller
{
    /**
     * Attendance feed statuses, by meaning.
     *
     * 1 Present, 2 Online, 5 Late count as attendance; 6/7/8 are excused
     * absences. The college's headline figure counts excused absence as
     * attended, which is what the personal tutor and programme dashboards
     * report, so this one matches them.
     */
    private const PRESENT_STATUSES = [1, 2, 5];
    private const EXCUSED_STATUSES = [6, 7, 8];

    /** Student statuses that leave the cohort - excluded from every count. */
    private const EXCLUDED_STUDENT_STATUSES = [22, 27, 31, 33, 14, 17, 30, 36];

    /** The thresholds the whole screen is coloured by. */
    private const AT_RISK = 75;
    private const CRITICAL = 60;
    private const ON_TRACK_SUBMISSION = 75;

    /**
     * Grades that count a module as submitted: pass, merit, distinction and
     * withhold. Referred, fail, absent, plagiarised and "submitted but not yet
     * graded" are not an outcome, so they do not count towards a student's
     * submission figure.
     */
    private const COMPLETED_GRADES = ['P', 'M', 'D', 'W'];

    /** What completes a unit on the Completion card: Pass, Merit or Distinction. */
    private const COMPLETION_GRADES = ['P', 'M', 'D'];

    /**
     * The grade that means nothing was handed in. The submission rate card
     * counts every other grade as a submission: a referral or a fail is work
     * that came in, just not work that passed.
     */
    private const NOT_SUBMITTED_GRADES = ['A'];

    /* ------------------------------------------------------------------ *
     * Guards
     * ------------------------------------------------------------------ */

    /**
     * The dashboard tile is hidden without the "view" privilege, but a hidden
     * link is not a lock: every entry point refuses the request itself.
     */
    private function guardView(): void
    {
        abort_unless(GroupLeader::can('view'), 403, 'You are not permitted to view the Group Leader dashboard.');
    }

    /**
     * Resolves and authorises the (group, term) an ajax call asks about.
     *
     * Returns the resolved ids, or the 403 response to hand straight back —
     * every ajax entry point begins with this, so none of them can be pointed
     * at a group the caller does not lead.
     */
    private function scopeOrFail(Request $request)
    {
        $userId = auth()->user()->id;
        $termId = (int) $request->term_id;
        $groupId = (int) $request->group_id;

        $groupIds = $this->groupIdsForNode($userId, $termId, $groupId);
        if (empty($groupIds)) {
            return response()->json(['message' => 'That group is not assigned to you.'], 403);
        }

        return [
            'groupId' => $groupId,
            'termId' => $termId,
            'groupIds' => $groupIds,
            'planIds' => $this->planIds($groupIds, $termId),
        ];
    }

    /* ------------------------------------------------------------------ *
     * Level 1 — My groups
     * ------------------------------------------------------------------ */

    public function index(Request $request)
    {
        $this->guardView();

        $userId = auth()->user()->id;
        $terms = $this->leaderTerms($userId);

        // "all" is a real choice here, not a fallback: a leader carrying groups
        // in two terms wants both on one screen.
        $requested = (string) $request->query('term', '');
        $termId = $terms->pluck('id')->map(fn ($id) => (string) $id)->contains($requested)
            ? (int) $requested
            : (int) (optional($this->currentTerm($terms))->id ?? 0);
        $selected = ($requested === 'all') ? 'all' : $termId;

        return view('pages.group-leader.dashboard.index', [
            'title' => 'Group Leader Dashboard - London Churchill College',
            'breadcrumbs' => [
                ['label' => 'Group Leader', 'href' => route('gl.dashboard')],
            ],
            'leaderName' => $this->leaderName($userId),
            'terms' => $terms,
            'selected' => $selected,
            'cards' => $this->groupCards($userId, $selected === 'all' ? null : $termId),
        ]);
    }

    /** The card grid and head stats on their own, when the term changes. */
    public function getGroups(Request $request)
    {
        $this->guardView();

        $userId = auth()->user()->id;
        $termId = $request->term_id === 'all' ? null : (int) $request->term_id;

        if ($termId !== null && !$this->leadsTerm($userId, $termId)) {
            return response()->json(['message' => 'You do not lead any group in that term.'], 403);
        }

        $cards = $this->groupCards($userId, $termId);

        return response()->json([
            'cards' => view('pages.group-leader.dashboard.partials.group-cards', ['cards' => $cards])->render(),
            'stats' => view('pages.group-leader.dashboard.partials.head-stats', ['cards' => $cards])->render(),
        ], 200);
    }

    /* ------------------------------------------------------------------ *
     * Level 2 — one group
     * ------------------------------------------------------------------ */

    public function show(Request $request, $groupId)
    {
        $this->guardView();

        $userId = auth()->user()->id;
        $termId = (int) $request->query('term', 0);

        // Without a term in the URL, use the one this group is actually led in.
        if ($termId <= 0) {
            $ledTermIds = GroupLeader::where('user_id', $userId)->where('group_id', $groupId)
                ->pluck('term_declaration_id')->unique()->filter()->toArray();

            $ledTerms = empty($ledTermIds) ? collect() : TermDeclaration::whereIn('id', $ledTermIds)->get()
                ->sortByDesc(fn ($term) => [$this->termTime($term->start_date), $term->id])
                ->values();

            $termId = (int) (optional($this->currentTerm($ledTerms))->id ?? 0);
        }

        $groupIds = $this->groupIdsForNode($userId, $termId, (int) $groupId);
        abort_if(empty($groupIds), 403, 'That group is not assigned to you.');

        $group = Group::with('course')->find($groupId);
        $term = TermDeclaration::with('termType')->find($termId);
        $planIds = $this->planIds($groupIds, $termId);

        $students = $this->studentRows($groupIds, $termId, $planIds);
        $modules = $this->moduleRows($groupIds, $termId);
        $lists = $this->worklists($students);

        return view('pages.group-leader.dashboard.group', [
            'title' => 'Group Leader - '.($group->name ?? '').' - London Churchill College',
            'breadcrumbs' => [
                ['label' => 'Group Leader', 'href' => route('gl.dashboard')],
            ],
            'group' => $group,
            'term' => $term,
            'termId' => $termId,
            'progress' => $this->termProgress($term),
            'kpis' => $this->kpis($students, $planIds),
            'lists' => $lists,
            'modules' => $modules,
            'staff' => $this->staffRows($modules, count($students)),
            'alerts' => $this->alerts($students, $modules),
            'glance' => $this->glance($students, $modules, $groupIds, $termId),
            'day' => $this->dayView($planIds, date('Y-m-d')),
            'today' => date('d-m-Y'),
        ]);
    }

    /** One worklist tab's rows. */
    public function getStudents(Request $request)
    {
        $this->guardView();

        $scope = $this->scopeOrFail($request);
        if (!is_array($scope)) {
            return $scope;
        }

        $students = $this->studentRows($scope['groupIds'], $scope['termId'], $scope['planIds']);
        $lists = $this->worklists($students);
        $tab = array_key_exists((string) $request->tab, $lists) ? $request->tab : 'risk';

        return response()->json([
            'htm' => view('pages.group-leader.dashboard.partials.worklist-rows', [
                'rows' => $lists[$tab],
                'groupId' => $scope['groupId'],
                'termId' => $scope['termId'],
            ])->render(),
        ], 200);
    }

    /** The live day view for one date. */
    public function getToday(Request $request)
    {
        $this->guardView();

        $scope = $this->scopeOrFail($request);
        if (!is_array($scope)) {
            return $scope;
        }

        $date = !empty($request->date) ? date('Y-m-d', strtotime($request->date)) : date('Y-m-d');

        return response()->json([
            'htm' => view('pages.group-leader.dashboard.partials.day', [
                'day' => $this->dayView($scope['planIds'], $date),
                'group' => Group::find($scope['groupId']),
            ])->render(),
        ], 200);
    }

    /** The slide-over for one student. */
    public function getStudent(Request $request)
    {
        $this->guardView();

        $scope = $this->scopeOrFail($request);
        if (!is_array($scope)) {
            return $scope;
        }

        $students = $this->studentRows($scope['groupIds'], $scope['termId'], $scope['planIds']);
        $student = collect($students)->firstWhere('id', (int) $request->student_id);

        if (empty($student)) {
            return response()->json(['message' => 'That student is not in this group.'], 403);
        }

        // Only the drawer needs the dates behind the counts, so they are read
        // here rather than for every row in the list behind it.
        $student['absences'] = $this->absenceSessions($scope['planIds'], (int) $student['id']);

        return response()->json([
            'htm' => view('pages.group-leader.dashboard.partials.drawer', [
                'student' => $student,
                'groupId' => $scope['groupId'],
                'termId' => $scope['termId'],
            ])->render(),
        ], 200);
    }

    /**
     * Records a conversation with a student — the only write on this screen.
     *
     * It needs `view` like everything else: chasing attendance is what the
     * dashboard is for, not a separate power.
     */
    public function storeContact(Request $request)
    {
        $this->guardView();

        $scope = $this->scopeOrFail($request);
        if (!is_array($scope)) {
            return $scope;
        }

        $studentId = (int) $request->student_id;

        // The student has to be in this leader's group, or the log becomes a
        // way to write notes onto arbitrary student records.
        if (!Assign::whereIn('plan_id', $scope['planIds'])->where('student_id', $studentId)->exists()) {
            return response()->json(['message' => 'That student is not in this group.'], 403);
        }

        $data = $request->validate([
            'method' => 'required|string|in:'.implode(',', GroupLeaderContact::METHODS),
            'reason' => 'nullable|string|in:'.implode(',', GroupLeaderContact::REASONS),
            'note' => 'nullable|string|max:2000',
            'follow_up_date' => 'nullable|date',
        ]);

        if (empty($data['reason']) && trim((string) ($data['note'] ?? '')) === '') {
            return response()->json([
                'errors' => ['reason' => 'Give a reason or a note, otherwise there is nothing to record.'],
            ], 422);
        }

        $actor = auth()->user();

        GroupLeaderContact::create([
            'student_id' => $studentId,
            'group_id' => $scope['groupId'],
            'term_declaration_id' => $scope['termId'],
            'method' => $data['method'],
            'reason' => $data['reason'] ?? null,
            'note' => $data['note'] ?? null,
            'follow_up_date' => !empty($data['follow_up_date']) ? date('Y-m-d', strtotime($data['follow_up_date'])) : null,
            'logged_by' => $actor->id,
            'logged_by_name' => $actor->full_name,
        ]);

        // Logging contact moves the student out of "uncontacted", so the list
        // behind the drawer is stale the moment this saves.
        $students = $this->studentRows($scope['groupIds'], $scope['termId'], $scope['planIds']);
        $lists = $this->worklists($students);
        $tab = array_key_exists((string) $request->tab, $lists) ? $request->tab : 'risk';

        $student = collect($students)->firstWhere('id', $studentId);
        if (!empty($student)) {
            $student['absences'] = $this->absenceSessions($scope['planIds'], $studentId);
        }

        return response()->json([
            'message' => 'Saved to the student record.',
            'drawer' => view('pages.group-leader.dashboard.partials.drawer', [
                'student' => $student,
                'groupId' => $scope['groupId'],
                'termId' => $scope['termId'],
            ])->render(),
            'rows' => view('pages.group-leader.dashboard.partials.worklist-rows', [
                'rows' => $lists[$tab],
                'groupId' => $scope['groupId'],
                'termId' => $scope['termId'],
            ])->render(),
            'counts' => array_map('count', $lists),
        ], 200);
    }

    /* ------------------------------------------------------------------ *
     * Scope
     * ------------------------------------------------------------------ */

    private function leaderName($userId): string
    {
        $employee = Employee::with('title')->where('user_id', $userId)->first();
        $name = trim(($employee->title->name ?? '').' '.($employee->first_name ?? '').' '.($employee->last_name ?? ''));

        return $name !== '' ? $name : (User::find($userId)->full_name ?? 'Group Leader');
    }

    /** The terms this user leads a group in, most recent first. */
    /**
     * The term a leader should land on: the one running today, else the most
     * recent one that has already started, else the soonest upcoming.
     *
     * Ids are not chronological, so "latest term" has to be decided on dates.
     */
    private function currentTerm($terms)
    {
        if ($terms->isEmpty()) {
            return null;
        }

        $today = strtotime(date('Y-m-d'));

        $running = $terms->first(function ($term) use ($today) {
            $start = $this->termTime($term->start_date);
            $end = $this->termTime($term->end_date);

            return $start > 0 && $end > 0 && $start <= $today && $end >= $today;
        });

        if ($running) {
            return $running;
        }

        // Sorted newest-first, so the first already-started term is the most
        // recent one and the last is the soonest still to come.
        $started = $terms->first(function ($term) use ($today) {
            $start = $this->termTime($term->start_date);

            return $start > 0 && $start <= $today;
        });

        return $started ?: ($terms->last() ?: $terms->first());
    }

    /**
     * A term date as a timestamp.
     *
     * TermDeclaration's accessors reformat these to `d-m-Y` on read, so they
     * cannot be compared or sorted as strings.
     */
    private function termTime($value): int
    {
        $ts = empty($value) ? false : strtotime($value);

        return $ts === false ? 0 : (int) $ts;
    }

    private function leaderTerms($userId)
    {
        $termIds = GroupLeader::where('user_id', $userId)->pluck('term_declaration_id')->unique()->toArray();

        if (empty($termIds)) {
            return collect();
        }

        return TermDeclaration::with('termType')->whereIn('id', $termIds)->get()
            ->sortByDesc(fn ($term) => [$this->termTime($term->start_date), $term->id])
            ->values();
    }

    private function leadsTerm($userId, $termId): bool
    {
        return $termId > 0 && GroupLeader::where('user_id', $userId)->where('term_declaration_id', $termId)->exists();
    }

    /** Every (group, term) pair this user leads; null `$termId` means all. */
    private function leaderAssignments($userId, $termId = null)
    {
        $query = GroupLeader::where('user_id', $userId);
        if ($termId !== null) {
            $query->where('term_declaration_id', $termId);
        }

        return $query->get();
    }

    private function leaderGroupIds($userId, $termId): array
    {
        if ($termId <= 0) {
            return [];
        }

        return GroupLeader::where('user_id', $userId)->where('term_declaration_id', $termId)
            ->pluck('group_id')->unique()->values()->toArray();
    }

    /**
     * The group ids behind one node, restricted to what this user leads.
     *
     * A group node is (course + term + name) and can map to several `groups`
     * rows. Intersecting with the leader's own set is what stops a hand-edited
     * group id from reaching someone else's cohort.
     */
    private function groupIdsForNode($userId, $termId, $groupId): array
    {
        $mine = $this->leaderGroupIds($userId, $termId);
        if (empty($mine) || !in_array($groupId, $mine)) {
            return [];
        }

        $group = Group::find($groupId);
        if (empty($group)) {
            return [];
        }

        $sameName = Group::where('term_declaration_id', $termId)
            ->where('course_id', $group->course_id)
            ->where('name', $group->name)
            ->pluck('id')->unique()->toArray();

        return array_values(array_intersect($sameName, $mine));
    }

    private function planIds(array $groupIds, $termId): array
    {
        if (empty($groupIds) || $termId <= 0) {
            return [];
        }

        return Plan::whereIn('group_id', $groupIds)->where('term_declaration_id', $termId)
            ->pluck('id')->unique()->values()->toArray();
    }

    /* ------------------------------------------------------------------ *
     * Level 1 data — the cards
     * ------------------------------------------------------------------ */

    /**
     * One card per group node the leader holds.
     *
     * Same-name duplicate `groups` rows collapse into a single card, the way
     * the Class Plan tree presents them.
     */
    private function groupCards($userId, $termId = null): array
    {
        $assignments = $this->leaderAssignments($userId, $termId);
        if ($assignments->isEmpty()) {
            return [];
        }

        $groups = Group::with('course')->whereIn('id', $assignments->pluck('group_id')->unique())->get()->keyBy('id');
        $terms = TermDeclaration::with('termType')
            ->whereIn('id', $assignments->pluck('term_declaration_id')->unique())->get()->keyBy('id');

        // Fold the duplicates: one node per term + course + group name.
        $nodes = [];
        foreach ($assignments as $row) {
            $group = $groups->get($row->group_id);
            if (empty($group)) {
                continue;
            }

            $key = $row->term_declaration_id.'|'.$group->course_id.'|'.strtolower(trim((string) $group->name));
            if (!isset($nodes[$key])) {
                $nodes[$key] = [
                    'group' => $group,
                    'term' => $terms->get($row->term_declaration_id),
                    'termId' => (int) $row->term_declaration_id,
                    'groupIds' => [],
                ];
            }

            $nodes[$key]['groupIds'][] = (int) $row->group_id;
        }

        $cards = [];
        foreach ($nodes as $node) {
            $planIds = $this->planIds($node['groupIds'], $node['termId']);
            $summary = $this->attendanceSummary($planIds);
            $rates = $this->studentRates($planIds);
            $activeIds = $this->activeStudentIds($planIds);

            $below = 0;
            foreach ($activeIds as $studentId) {
                $rate = $rates[$studentId] ?? null;
                if ($rate && (float) $rate->rate < self::CRITICAL) {
                    $below++;
                }
            }

            $cards[] = [
                'id' => $node['groupIds'][0],
                'name' => $node['group']->name,
                'course' => $node['group']->course->name ?? '',
                'term' => $node['term']->name ?? '',
                'termType' => $node['term']->termType->name ?? '',
                'termId' => $node['termId'],
                'evening' => ((int) $node['group']->evening_and_weekend === 1),
                'modules' => $this->theoryModuleCount($planIds),
                'students' => count($activeIds),
                'below60' => $below,
                'attendance' => $summary['total'] > 0 ? (int) round($summary['percentage']) : null,
                // The counts behind it, so the header can average over every
                // register rather than average the rounded group figures.
                'marks' => $summary['total'],
                'attended' => $summary['present'] + $summary['late'] + $summary['excused'],
            ];
        }

        // The card that needs attention leads the grid.
        usort($cards, function ($a, $b) {
            return [$b['below60'], $a['attendance'] ?? 101] <=> [$a['below60'], $b['attendance'] ?? 101];
        });

        return $cards;
    }

    /* ------------------------------------------------------------------ *
     * Level 2 data — students
     * ------------------------------------------------------------------ */

    /** Actively assigned students on a set of plans, cohort leavers removed. */
    private function activeStudentIds(array $planIds): array
    {
        if (empty($planIds)) {
            return [];
        }

        $ids = Assign::whereIn('plan_id', $planIds)->where(function ($q) {
            $q->whereNull('attendance')->orWhere('attendance', 1);
        })->pluck('student_id')->unique()->values()->toArray();

        if (empty($ids)) {
            return [];
        }

        return Student::whereIn('id', $ids)->whereNotIn('status_id', self::EXCLUDED_STUDENT_STATUSES)
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->toArray();
    }

    /**
     * Every row the worklist and the drawer are built from.
     *
     * Assembled once per request and filtered in memory afterwards: the four
     * worklist tabs are four views of the same set, and re-querying per tab
     * would run the same six queries four times.
     */
    private function studentRows(array $groupIds, $termId, array $planIds): array
    {
        $studentIds = $this->activeStudentIds($planIds);
        if (empty($studentIds)) {
            return [];
        }

        // `full_name` reads the title, so without this it is one query per row.
        $students = Student::with('title')->whereIn('id', $studentIds)->get()->keyBy('id');
        $rates = $this->studentRates($planIds);
        $consecutive = $this->consecutiveAbsences($this->theoryModulePlanIds($planIds), $studentIds);
        $tutors = $this->personalTutors($planIds, $studentIds);
        // Subs is the student's Results tab, counted the same way: completed
        // modules over every module they hold a result on.
        $results = StudentResultSummary::forStudents($studentIds);
        $contacts = $this->contactLogs($groupIds, $termId, $studentIds);

        $rows = [];
        foreach ($studentIds as $studentId) {
            $student = $students->get($studentId);
            if (empty($student)) {
                continue;
            }

            $rate = $rates[$studentId] ?? null;
            $log = $contacts[$studentId] ?? [];
            $submitted = $results[$studentId]['completed'] ?? 0;
            $due = $results[$studentId]['total'] ?? 0;

            $rows[] = [
                'id' => $student->id,
                'name' => $student->full_name,
                'registration_no' => $student->registration_no,
                // No attendance rows yet is "no data", not 0%.
                'attendance' => $rate ? (float) $rate->rate : null,
                'marks' => $rate ? (int) $rate->total : 0,
                'submitted' => $submitted,
                'due' => $due,
                'submissionPct' => $due > 0 ? (int) round($submitted * 100 / $due) : null,
                'personalTutor' => $tutors[$studentId] ?? '',
                'consecutive' => $consecutive[$studentId] ?? 0,
                'lastContact' => $log[0]['date'] ?? null,
                'log' => $log,
            ];
        }

        // Worst attendance first; "no data" sorts last rather than as zero.
        usort($rows, function ($a, $b) {
            return ($a['attendance'] ?? 101) <=> ($b['attendance'] ?? 101);
        });

        return $rows;
    }

    /** Per-student attendance rate across a set of plans, keyed by student id. */
    private function studentRates(array $planIds): array
    {
        if (empty($planIds)) {
            return [];
        }

        $counted = implode(',', array_merge(self::PRESENT_STATUSES, self::EXCUSED_STATUSES));

        return DB::table('attendances as atn')
            ->select(
                'atn.student_id',
                DB::raw('COUNT(*) as total'),
                DB::raw('ROUND(SUM(CASE WHEN atn.attendance_feed_status_id IN ('.$counted.') THEN 1 ELSE 0 END) * 100 / COUNT(*), 2) as rate')
            )
            ->whereNull('atn.deleted_at')
            ->whereIn('atn.plan_id', $planIds)
            ->groupBy('atn.student_id')
            ->get()
            ->keyBy('student_id')
            ->toArray();
    }

    /**
     * How many of the most recent teaching days each student missed in a row.
     *
     * Three in a row is the signal a leader acts on, and it cannot be read off
     * a percentage — a student at 70% who has missed the last four weeks is a
     * different problem from one who missed four scattered days.
     *
     * Counted in days, not registers: a group that teaches three modules on a
     * Monday would otherwise report "3 in a row" for one missed Monday, and
     * the count would mean something different in every group. A day counts
     * only if every Theory class on it was missed.
     *
     * Theory only, so it counts the same days the drawer lists underneath it:
     * a missed group tutorial is not the module falling behind.
     */
    private function consecutiveAbsences(array $planIds, array $studentIds): array
    {
        if (empty($planIds) || empty($studentIds)) {
            return [];
        }

        $counted = array_merge(self::PRESENT_STATUSES, self::EXCUSED_STATUSES);

        $rows = DB::table('attendances')
            ->select('student_id', 'attendance_date', 'attendance_feed_status_id')
            ->whereNull('deleted_at')
            ->whereIn('plan_id', $planIds)
            ->whereIn('student_id', $studentIds)
            // No ordering: the fold below is by date, so the order the rows
            // arrive in cannot change the answer.
            ->get();

        // Fold the registers into days first: a day the student turned up to
        // any part of is a day they were seen.
        $days = [];
        foreach ($rows as $row) {
            $date = (string) $row->attendance_date;
            $missed = !in_array((int) $row->attendance_feed_status_id, $counted, true);

            $days[$row->student_id][$date] = ($days[$row->student_id][$date] ?? true) && $missed;
        }

        $streaks = [];
        foreach ($days as $studentId => $byDate) {
            // Dates are stored sortable, so this is newest first.
            krsort($byDate);

            $run = 0;
            foreach ($byDate as $allMissed) {
                if (!$allMissed) {
                    break;
                }

                $run++;
            }

            if ($run > 0) {
                $streaks[$studentId] = $run;
            }
        }

        return $streaks;
    }

    /**
     * Each student's personal tutor within this group.
     *
     * Tutorials carry the personal tutor, so the tutorial plan wins over its
     * parent when both name someone.
     */
    private function personalTutors(array $planIds, array $studentIds): array
    {
        if (empty($planIds) || empty($studentIds)) {
            return [];
        }

        $plans = Plan::with(['personalTutor.employee', 'tutorial.personalTutor.employee'])
            ->whereIn('id', $planIds)->get();

        $namesByPlan = [];
        foreach ($plans as $plan) {
            $name = $plan->tutorial->personalTutor->full_name ?? ($plan->personalTutor->full_name ?? null);
            if (!empty($name)) {
                $namesByPlan[$plan->id] = $name;
            }
        }

        if (empty($namesByPlan)) {
            return [];
        }

        $assigns = Assign::whereIn('plan_id', array_keys($namesByPlan))
            ->whereIn('student_id', $studentIds)->get();

        $out = [];
        foreach ($assigns as $assign) {
            if (!isset($out[$assign->student_id])) {
                $out[$assign->student_id] = $namesByPlan[$assign->plan_id];
            }
        }

        return $out;
    }

    /**
     * The Theory plans out of a set.
     *
     * A module is delivered as a Theory plan plus its tutorial and seminar
     * plans, but the assessed work hangs off Theory. Counting the others in
     * would inflate what is "due" for a student who has one piece to hand in.
     * Their rows still appear in the module table.
     *
     * Resolution matches `moduleRows()`: the plan's own class type, falling
     * back to the creation record, since `plans.class_type` is often null.
     */
    private function theoryModulePlanIds(array $planIds): array
    {
        if (empty($planIds)) {
            return [];
        }

        return $this->theoryPlanIds(Plan::whereIn('id', $planIds));
    }

    /** The Theory plans a query resolves to, by the rule above. */
    private function theoryPlanIds($query): array
    {
        return $query->with('creations')->where('parent_id', 0)->get()
            ->filter(fn ($plan) => $this->isTheory($this->planClassType($plan)))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->toArray();
    }

    /** How many modules a set of plans represents. */
    private function theoryModuleCount(array $planIds): int
    {
        return count($this->theoryModulePlanIds($planIds));
    }

    /** `plans.class_type` is often null, so fall back to the creation record. */
    private function planClassType($plan): string
    {
        return (string) ($plan->class_type ?: ($plan->creations->class_type ?? ''));
    }

    /**
     * The attendance feed page for one session.
     *
     * The trailing 4 is the "opened from the Group Leader dashboard" marker the
     * feed page uses to send its Back button here. The feed page itself decides
     * whether the register can be edited, so a leader without edit rights only
     * reads it.
     */
    private function feedUrl($plan, $sessionId): string
    {
        return route('tutor-dashboard.attendance', [$plan->tutor_id > 0 ? $plan->tutor_id : auth()->id(), $sessionId, 4]);
    }

    private function isTheory(?string $type): bool
    {
        return strtolower(trim((string) $type)) === 'theory';
    }

    /**
     * The module each plan delivers, keyed by plan id.
     *
     * A retake, or a module a student sat again in a later term, is a second
     * plan for the same course module; a submission figure spanning terms has
     * to count that module once. A plan with no creation record keys on itself,
     * so it still counts as one module rather than merging with another.
     */
    private function planModuleKeys(array $planIds): array
    {
        $keys = [];

        $plans = Plan::with('creations')->whereIn('id', $planIds)->get(['id', 'module_creation_id']);
        foreach ($plans as $plan) {
            $moduleId = $plan->creations->course_module_id ?? 0;
            $keys[$plan->id] = $moduleId > 0 ? 'module:'.$moduleId : 'plan:'.$plan->id;
        }

        return $keys;
    }

    /**
     * Submissions expected and made, student by student.
     *
     * A student's denominator is their own modules — the ones out of this set
     * of plans they are actively assigned to — and their numerator is how many
     * of those they hold a completed grade on (see COMPLETED_GRADES). A group
     * does not hand every student the same modules, so a group-wide denominator
     * reads 0/5 against a student who only takes one of them.
     *
     * Grades on modules a student is not assigned to are ignored, which is
     * what keeps the numerator inside the denominator.
     */
    private function studentSubmissions(array $planIds, array $studentIds, ?array $gradeIds = null): array
    {
        $blank = ['due' => [], 'byStudent' => [], 'byPlan' => [], 'plansWithAssessment' => []];

        if (empty($planIds) || empty($studentIds)) {
            return $blank;
        }

        $modules = $this->planModuleKeys($planIds);

        // The modules each student actually carries.
        $assigned = [];
        $assigns = Assign::whereIn('plan_id', $planIds)->whereIn('student_id', $studentIds)
            ->where(function ($q) {
                $q->whereNull('attendance')->orWhere('attendance', 1);
            })->get(['student_id', 'plan_id']);

        foreach ($assigns as $assign) {
            $assigned[$assign->student_id][$modules[$assign->plan_id] ?? 'plan:'.$assign->plan_id] = true;
        }

        // The grades that count; completed ones unless the caller says otherwise.
        $gradeIds = $gradeIds ?? Grade::whereIn('code', self::COMPLETED_GRADES)->pluck('id')->toArray();

        $results = empty($gradeIds) ? collect() : Result::whereIn('plan_id', $planIds)
            ->whereIn('student_id', $studentIds)
            ->whereIn('grade_id', $gradeIds)
            // A grade the student cannot see yet is not a submission here
            // either. The comparison also drops null and scheduled dates.
            ->where('published_at', '<', Carbon::now())
            ->get(['student_id', 'plan_id']);

        $byStudent = [];
        $byPlan = [];
        $seen = [];
        foreach ($results as $result) {
            // Only against a module the student is on.
            $module = $modules[$result->plan_id] ?? 'plan:'.$result->plan_id;
            if (!isset($assigned[$result->student_id][$module])) {
                continue;
            }

            // The module table counts heads per plan, so this one is set
            // whichever plan of the module the grade landed on.
            $byPlan[$result->plan_id][$result->student_id] = true;

            // The student's own figure counts the module once, however many
            // assessments or retakes carry it: a re-mark must not inflate it.
            $key = $result->student_id.'|'.$module;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $byStudent[$result->student_id] = ($byStudent[$result->student_id] ?? 0) + 1;
        }

        return [
            // Modules, not the assessments hanging off them: that is what
            // makes 2/2 mean the same thing wherever it is read.
            'due' => array_map('count', $assigned),
            'byStudent' => $byStudent,
            'byPlan' => array_map('count', $byPlan),
            'plansWithAssessment' => AssessmentPlan::whereIn('plan_id', $planIds)
                ->where('upload_user_type', 'staff')->where('is_it_final', 1)
                ->pluck('plan_id')->unique()->values()->toArray(),
        ];
    }

    /**
     * The Theory classes a student was marked down on, newest first.
     *
     * Theory only, matching the "Consec. abs" tile above it and the Subs
     * figure: the tutorial and seminar plans hanging off a module are not the
     * module, so a missed group tutorial does not belong beside a missed one.
     *
     * Only the marks that count against them: an excused absence reads as
     * attended everywhere else on this screen, so listing it here would not
     * explain the figures the leader is looking at.
     *
     * Returns the missed days plus the totals behind them: how many Theory
     * classes were missed, and how many were taken in all.
     *
     * `run` flags the rows making up the consecutive streak — the same walk
     * `consecutiveAbsences()` does, stopping at the first attended mark — so
     * the drawer can show which dates the "Consec. abs" tile is counting.
     */
    private function absenceSessions(array $planIds, int $studentId): array
    {
        $planIds = $this->theoryModulePlanIds($planIds);

        // A student on no Theory module at all still gets the shape back, so
        // the caller never has to tell "no classes" from "no answer".
        $blank = ['days' => [], 'missed' => 0, 'run' => 0, 'total' => 0];

        if (empty($planIds) || $studentId <= 0) {
            return $blank;
        }

        $rows = DB::table('attendances')
            ->select('attendance_date', 'attendance_feed_status_id', 'plan_id')
            ->whereNull('deleted_at')
            ->whereIn('plan_id', $planIds)
            ->where('student_id', $studentId)
            // Two classes can share a date, so id breaks the tie and keeps the
            // walk below in the order the registers were taken.
            ->orderBy('attendance_date', 'DESC')->orderBy('id', 'DESC')
            ->get();

        if ($rows->isEmpty()) {
            return $blank;
        }

        $counted = array_merge(self::PRESENT_STATUSES, self::EXCUSED_STATUSES);
        $plans = Plan::with('creations')->whereIn('id', $rows->pluck('plan_id')->unique()->toArray())
            ->get()->keyBy('id');
        $statuses = AttendanceFeedStatus::pluck('name', 'id')->toArray();

        // Grouped by day: a day carries two classes of the same module name,
        // and two identical rows read as a duplicate rather than as two
        // classes. Rows arrive newest first, so insertion order is the order
        // the days are shown in.
        $days = [];
        foreach ($rows as $row) {
            $key = (string) $row->attendance_date;

            if (!isset($days[$key])) {
                $date = strtotime($key);

                $days[$key] = [
                    // The weekday earns its place: a student who only ever
                    // misses Tuesdays has a timetable problem, not an
                    // attitude one.
                    'date' => $date ? date('D d M Y', $date) : $key,
                    'modules' => [],
                    'statuses' => [],
                    'count' => 0,
                    'allMissed' => true,
                ];
            }

            if (in_array((int) $row->attendance_feed_status_id, $counted, true)) {
                // Seen that day, so the day is not a missed one — but it still
                // has to be walked over below to break the streak.
                $days[$key]['allMissed'] = false;
                continue;
            }

            $plan = $plans->get($row->plan_id);
            $module = $plan->creations->module_name ?? ($plan ? $this->planClassType($plan) : '');
            if ($module !== '') {
                $days[$key]['modules'][$module] = true;
            }

            $days[$key]['statuses'][$statuses[$row->attendance_feed_status_id] ?? 'Absence'] = true;
            $days[$key]['count']++;
        }

        // The same walk `consecutiveAbsences()` does, so the rows marked here
        // are exactly the days the "Consec. abs" tile counts.
        $inRun = true;
        $out = [];
        foreach ($days as $day) {
            $inRun = $inRun && $day['allMissed'];

            if ($day['count'] === 0) {
                continue;
            }

            $out[] = [
                'date' => $day['date'],
                'classes' => implode(', ', array_keys($day['modules'])),
                'status' => implode(' · ', array_keys($day['statuses'])),
                'count' => $day['count'],
                'run' => $inRun,
            ];
        }

        return [
            'days' => $out,
            'missed' => array_sum(array_column($out, 'count')),
            // The "Consec. abs" tile counts days and this panel counts classes,
            // so the panel states the streak in the tile's own unit — without
            // it the two numbers sit side by side with no way to read one
            // against the other.
            'run' => count(array_filter($out, fn ($day) => $day['run'])),
            // Every Theory register taken for this student, missed or not. The
            // Attendance tile beside this panel is the college figure — all
            // class types, excused absence counted as attended — so without a
            // denominator of its own the panel reads as a contradiction of it.
            'total' => $rows->count(),
        ];
    }

    /** The contact history for each student, newest first. */    private function contactLogs(array $groupIds, $termId, array $studentIds): array
    {
        if (empty($groupIds) || empty($studentIds)) {
            return [];
        }

        $rows = GroupLeaderContact::whereIn('group_id', $groupIds)
            ->where('term_declaration_id', $termId)
            ->whereIn('student_id', $studentIds)
            ->orderBy('id', 'DESC')->get();

        $out = [];
        foreach ($rows as $row) {
            $out[$row->student_id][] = [
                'method' => $row->method,
                'reason' => $row->reason,
                'note' => $row->note,
                'followUp' => $row->follow_up_date ? $row->follow_up_date->format('d M Y') : null,
                'date' => $row->created_at ? $row->created_at->format('d M Y') : '',
                'by' => $row->logged_by_name,
            ];
        }

        return $out;
    }

    /* ------------------------------------------------------------------ *
     * Level 2 data — headline figures
     * ------------------------------------------------------------------ */

    /**
     * The five KPI cards.
     *
     * Attendance and submission are the group's live figures. Pass rate is
     * measured against the same expected submissions as the submission card;
     * continuation is measured on the registered students' majority start date
     * and completion on the units assigned to them.
     */
    private function kpis(array $students, array $planIds): array
    {
        $summary = $this->attendanceSummary($planIds);
        $subs = $this->termSubmissionRate($planIds, array_column($students, 'id'));
        $pass = $this->termPassRate($planIds, array_column($students, 'id'), $subs['handedIn']);
        $starts = $this->registeredStarts($planIds);
        $completion = $this->completionFigures($starts);
        $continuation = $this->continuationFigures($starts);

        return [
            'attendance' => $summary['total'] > 0 ? (int) round($summary['percentage']) : null,
            'attendanceTrend' => $this->attendanceTrend($planIds),
            'belowRisk' => count(array_filter($students, fn ($s) => $s['attendance'] !== null && $s['attendance'] < self::AT_RISK)),
            'submission' => $subs['rate'],
            'submissionOutstanding' => $subs['outstanding'],
            'pass' => $pass['rate'],
            'passed' => $pass['passed'],
            'passExpected' => $pass['expected'],
            'registered' => $completion['registered'],
            'continuation' => $continuation['rate'],
            'continuationDue' => $continuation['due'],
            'continuationDueDate' => $continuation['dueDate'],
            'continuationStart' => $continuation['start'],
            'continuationRegistered' => $continuation['registered'],
            'continuationDropped' => $continuation['dropped'],
            'continuationBreakdown' => $continuation['breakdown'],
            'continuationUndated' => $continuation['undated'],
            'completion' => $completion['rate'],
            'completed' => $completion['completed'],
            'completionAssigned' => $completion['assigned'],
        ];
    }

    /**
     * The group's registered students, each with the date they started.
     *
     * Registered means an awarding body reference on an active course
     * relation — the same test the Intake Performance reports use. Unlike the
     * rest of this screen, students who have left stay in: a rate that drops
     * the people who left would read 100% for every group.
     *
     * The start date is the student's own on that relation, else the date the
     * course was made available; null when neither is set.
     *
     * @return array<int, ?string> student id => 'Y-m-d' start date
     */
    private function registeredStarts(array $planIds): array
    {
        if (empty($planIds)) {
            return [];
        }

        $assigned = DB::table('assigns')->whereIn('plan_id', $planIds)->whereNull('deleted_at')
            ->pluck('student_id')->unique()->values()->toArray();

        if (empty($assigned)) {
            return [];
        }

        $rows = DB::table('student_awarding_body_details as abd')
            ->join('student_course_relations as rel', 'rel.id', '=', 'abd.student_course_relation_id')
            ->leftJoin('course_creation_availabilities as av', function ($join) {
                $join->on('av.course_creation_id', '=', 'rel.course_creation_id')->whereNull('av.deleted_at');
            })
            ->whereIn('abd.student_id', $assigned)
            ->where('rel.active', 1)
            ->whereNull('rel.deleted_at')
            ->whereNotNull('abd.reference')
            ->whereNull('abd.deleted_at')
            ->orderBy('start')
            ->get(['abd.student_id', DB::raw('COALESCE(rel.course_start_date, av.course_start_date) AS start')]);

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row->student_id;
            // Earliest date wins when a student carries more than one.
            if (!array_key_exists($id, $out) || $out[$id] === null) {
                $out[$id] = $row->start ?: null;
            }
        }

        return $out;
    }

    /**
     * Completion (on track): units completed over units assigned, for the
     * group's registered students.
     *
     * A unit is a top-level module on the student's active course (the window
     * the Results tab reads), counted once however many plans or attempts
     * carry it. It is assigned when the student holds an assignment on it, and
     * completed when they hold a published Pass, Merit or Distinction on it.
     *
     * Theory modules are always units. Any other type (a graded Group Tutorial,
     * say) is a unit only once the student has a result recorded on it — most
     * seminars and tutorials carry no assessment, and counting them as owed
     * would mark every student down for work that was never set.
     *
     * Students who have left stay in, with every unit they were assigned:
     * leaving flags their assignments as inactive, so counting only active
     * ones would quietly drop exactly the units they did not finish.
     */
    private function completionFigures(array $starts): array
    {
        $blank = ['registered' => count($starts), 'assigned' => 0, 'completed' => 0, 'rate' => null];

        if (empty($starts)) {
            return $blank;
        }

        $ids = array_map('intval', array_keys($starts));
        $windows = StudentResultSummary::courseWindows($ids);
        $leavers = DB::table('students')->whereIn('id', $ids)->whereIn('status_id', TermRetention::DROPPED)
            ->pluck('id')->map(fn ($id) => (int) $id)->flip()->all();

        $assigns = Assign::whereIn('student_id', $ids)->get(['student_id', 'plan_id', 'attendance'])
            ->filter(fn ($a) => isset($leavers[(int) $a->student_id]) || $a->attendance === null || (int) $a->attendance === 1);

        $plans = Plan::with('creations')->whereIn('id', $assigns->pluck('plan_id')->unique()->all())
            ->where('parent_id', 0)->get()->keyBy('id');

        // Every result the students hold on those plans, whatever the grade:
        // it says a non-Theory module was assessed, and it is what completion
        // is then counted from.
        $results = DB::table('results')
            ->whereIn('student_id', $ids)
            ->whereIn('plan_id', $plans->keys()->all())
            ->whereNull('deleted_at')
            ->get(['student_id', 'plan_id', 'grade_id', 'published_at']);

        $assessed = [];
        foreach ($results as $result) {
            $assessed[(int) $result->student_id.'|'.(int) $result->plan_id] = true;
        }

        $assigned = [];
        foreach ($assigns as $assign) {
            $plan = $plans->get($assign->plan_id);
            $window = $windows[(int) $assign->student_id] ?? null;
            if (empty($plan) || empty($window)) {
                continue;
            }

            if (!$this->isTheory($this->planClassType($plan)) && !isset($assessed[(int) $assign->student_id.'|'.(int) $assign->plan_id])) {
                continue;
            }

            $creation = (int) $plan->course_creation_id;
            if ($creation < $window['from'] || ($window['to'] !== null && $creation >= $window['to'])) {
                continue;
            }

            $moduleId = $plan->creations->course_module_id ?? 0;
            $assigned[(int) $assign->student_id][$moduleId > 0 ? 'module:'.$moduleId : 'plan:'.$plan->id] = true;
        }

        $totalAssigned = array_sum(array_map('count', $assigned));
        if ($totalAssigned === 0) {
            return $blank;
        }

        $passIds = DB::table('grades')->whereIn(DB::raw('TRIM(code)'), self::COMPLETION_GRADES)
            ->pluck('id')->map(fn ($id) => (int) $id)->toArray();

        $now = Carbon::now();
        $done = [];
        foreach ($results as $result) {
            // A grade the student cannot see yet is not a completion.
            if (!in_array((int) $result->grade_id, $passIds, true) || empty($result->published_at) || Carbon::parse($result->published_at)->gte($now)) {
                continue;
            }

            $plan = $plans->get($result->plan_id);
            $moduleId = $plan->creations->course_module_id ?? 0;
            $key = $moduleId > 0 ? 'module:'.$moduleId : 'plan:'.$plan->id;

            // Only against a unit the student is assigned.
            if (isset($assigned[(int) $result->student_id][$key])) {
                $done[(int) $result->student_id][$key] = true;
            }
        }

        $completed = array_sum(array_map('count', $done));

        return [
            'registered' => count($starts),
            'assigned' => $totalAssigned,
            'completed' => $completed,
            'rate' => (int) round($completed * 100 / $totalAssigned),
        ];
    }
    /**
     * Continuation, worked out on the class's majority start date.
     *
     * A class is meant to start together, so its rate is the Intake Performance
     * report's rule applied to the date most of its registered students
     * started on: dropped out = a drop-out status between day 28 and day 380,
     * nothing counted until the 380 days are over ("Not due until …").
     *
     * Students who started on another date (late joiners, a different intake)
     * are not in that rate. They are returned in `breakdown`, a cohort per start
     * date with its own figures, so the card can show what was left out. A tie
     * for the majority goes to the earlier date, the one furthest along.
     * Students with no start date at all cannot be dated and are only counted.
     */
    private function continuationFigures(array $starts): array
    {
        $blank = ['rate' => null, 'due' => false, 'dueDate' => null, 'start' => null, 'registered' => 0,
            'dropped' => 0, 'undated' => 0, 'breakdown' => []];

        if (empty($starts)) {
            return $blank;
        }

        $byDate = [];
        $undated = 0;
        foreach ($starts as $studentId => $start) {
            if ($start === null) {
                $undated++;
            } else {
                $byDate[$start][] = (int) $studentId;
            }
        }

        if (empty($byDate)) {
            return ['undated' => $undated] + $blank;
        }

        // Most students first; the earlier date on a tie.
        uksort($byDate, fn ($a, $b) => [count($byDate[$b]), $a] <=> [count($byDate[$a]), $b]);

        $report = app(ContinuationRate::class);
        $cohorts = [];
        foreach ($byDate as $start => $ids) {
            $cohorts[$start] = $report->forCohort($ids, $start) + ['start' => $start];
        }

        $majorityStart = array_key_first($byDate);
        $main = $cohorts[$majorityStart];
        $fmt = fn ($date) => $date ? date('d M Y', strtotime($date)) : null;

        return [
            'rate' => $main['rate'],
            'due' => $main['due'],
            'dueDate' => $fmt($main['due_date']),
            'start' => $fmt($majorityStart),
            'registered' => $main['registered'],
            'dropped' => $main['dropped_out'],
            'undated' => $undated,
            // Only worth showing when someone started on a different date.
            'breakdown' => (count($cohorts) > 1 || $undated > 0) ? array_values(array_map(fn ($c, $date) => [
                'start' => $fmt($date),
                'majority' => $date === $majorityStart,
                'registered' => $c['registered'],
                'dropped' => $c['dropped_out'],
                'rate' => $c['rate'],
                'due' => $c['due'],
                'dueDate' => $fmt($c['due_date']),
            ], $cohorts, array_keys($cohorts))) : [],
        ];
    }
    /**
     * The pass rate card: modules passed over modules expected.
     *
     * "Expected" is exactly the submission card's denominator — every Theory
     * module owed by every student — so the two cards read as a pair. A pass is
     * Pass, Merit, Distinction or Unclassified/Compensated (PassRate::GRADE_CODES),
     * counted once per module, and only once the grade is published.
     *
     * Null until any work has been handed in: before the first results are
     * published 0% would read as every student failing.
     */
    private function termPassRate(array $planIds, array $studentIds, int $handedIn): array
    {
        $blank = ['rate' => null, 'passed' => 0, 'expected' => 0];

        if ($handedIn <= 0 || empty($planIds) || empty($studentIds)) {
            return $blank;
        }

        $passIds = DB::table('grades')->whereIn(DB::raw('TRIM(code)'), PassRate::GRADE_CODES)
            ->pluck('id')->map(fn ($id) => (int) $id)->toArray();

        $subs = $this->studentSubmissions($this->theoryModulePlanIds($planIds), $studentIds, $passIds);

        $expected = array_sum($subs['due']);
        $passed = array_sum($subs['byStudent']);

        return $expected > 0
            ? ['rate' => (int) round($passed * 100 / $expected), 'passed' => $passed, 'expected' => $expected]
            : $blank;
    }

    /**
     * The submission rate card: this term's modules, across the whole group.
     *
     * The term's Theory modules only — a module completed last term is not
     * this term's submission, and counting it reads the group as further ahead
     * than it is. The Subs figure on the rows is the student's whole Results
     * tab, so the two answer different questions.
     *
     * A module is submitted once it carries any grade but Absent (see
     * NOT_SUBMITTED_GRADES). This card asks whether the work came in, not
     * whether it passed — that is the Subs figure's question.
     *
     * The rate is the group's own ratio — every module owed by every student
     * over every one handed in — not the average of the students'
     * percentages, which would let a student on one module weigh as heavily as
     * one on five.
     *
     * A module counts once whatever it took to get there: `studentSubmissions()`
     * folds retakes and re-marks into the module, so an Absent first attempt
     * followed by a referral is one module handed in.
     */
    private function termSubmissionRate(array $planIds, array $studentIds): array
    {
        $blank = ['rate' => null, 'outstanding' => 0, 'handedIn' => 0];

        if (empty($planIds) || empty($studentIds)) {
            return $blank;
        }

        // Straight off the table rather than the model: a grade retired since
        // (Fail) still marks work that was handed in at the time. The blank
        // grade row is not a result anyone entered.
        $handedIn = DB::table('grades')
            ->whereNotNull('code')->where('code', '!=', '')
            ->whereNotIn('code', self::NOT_SUBMITTED_GRADES)
            ->pluck('id')->map(fn ($id) => (int) $id)->toArray();

        $subs = $this->studentSubmissions($this->theoryModulePlanIds($planIds), $studentIds, $handedIn);

        $due = 0;
        $done = 0;
        $outstanding = 0;

        foreach ($subs['due'] as $studentId => $studentDue) {
            if ($studentDue <= 0) {
                continue;
            }

            $studentDone = $subs['byStudent'][$studentId] ?? 0;

            $due += $studentDue;
            $done += $studentDone;

            if ($studentDone * 100 / $studentDue < self::ON_TRACK_SUBMISSION) {
                $outstanding++;
            }
        }

        return $due > 0
            ? ['rate' => (int) round($done * 100 / $due), 'outstanding' => $outstanding, 'handedIn' => $done]
            : $blank;
    }

    /**
     * Change in attendance over the last four weeks against the four before.
     *
     * Null when either window is empty — a term two weeks old has no trend,
     * and inventing one from a single window would read as a real movement.
     */
    private function attendanceTrend(array $planIds)
    {
        if (empty($planIds)) {
            return null;
        }

        $counted = implode(',', array_merge(self::PRESENT_STATUSES, self::EXCUSED_STATUSES));

        $window = function ($from, $to) use ($planIds, $counted) {
            $row = DB::table('attendances')
                ->select(
                    DB::raw('COUNT(*) as total'),
                    DB::raw('SUM(CASE WHEN attendance_feed_status_id IN ('.$counted.') THEN 1 ELSE 0 END) as counted')
                )
                ->whereNull('deleted_at')
                ->whereIn('plan_id', $planIds)
                ->where('attendance_date', '>=', $from)
                ->where('attendance_date', '<', $to)
                ->first();

            return ((int) ($row->total ?? 0)) > 0 ? $row->counted * 100 / $row->total : null;
        };

        $recent = $window(date('Y-m-d', strtotime('-28 days')), date('Y-m-d', strtotime('+1 day')));
        $prior = $window(date('Y-m-d', strtotime('-56 days')), date('Y-m-d', strtotime('-28 days')));

        if ($recent === null || $prior === null) {
            return null;
        }

        return (int) round($recent - $prior);
    }

    /**
     * Present / late / excused / absent split across a set of plans.
     *
     * `percentage` counts excused absence as attended, matching the figure the
     * other staff dashboards report.
     */
    private function attendanceSummary(array $planIds): array
    {
        $blank = ['total' => 0, 'present' => 0, 'late' => 0, 'excused' => 0, 'absent' => 0, 'percentage' => 0.0];

        if (empty($planIds)) {
            return $blank;
        }

        $present = implode(',', self::PRESENT_STATUSES);
        $excused = implode(',', self::EXCUSED_STATUSES);

        $row = DB::table('attendances as atn')
            ->select(
                DB::raw('COUNT(*) AS total'),
                DB::raw('SUM(CASE WHEN atn.attendance_feed_status_id IN (1,2) THEN 1 ELSE 0 END) AS present'),
                DB::raw('SUM(CASE WHEN atn.attendance_feed_status_id = 5 THEN 1 ELSE 0 END) AS late'),
                DB::raw('SUM(CASE WHEN atn.attendance_feed_status_id IN ('.$excused.') THEN 1 ELSE 0 END) AS excused'),
                DB::raw('SUM(CASE WHEN atn.attendance_feed_status_id NOT IN ('.$present.','.$excused.') THEN 1 ELSE 0 END) AS absent')
            )
            ->whereNull('atn.deleted_at')
            ->whereIn('atn.plan_id', $planIds)
            ->first();

        $total = (int) ($row->total ?? 0);
        if ($total === 0) {
            return $blank;
        }

        $attended = (int) $row->present + (int) $row->late + (int) $row->excused;

        return [
            'total' => $total,
            'present' => (int) $row->present,
            'late' => (int) $row->late,
            'excused' => (int) $row->excused,
            'absent' => (int) $row->absent,
            'percentage' => round($attended * 100 / $total, 2),
        ];
    }

    /**
     * The same split as attendanceSummary(), for many plans at once.
     *
     * The module table needs a figure per plan; asking per plan was one query
     * each, so they are aggregated together and grouped in the database.
     */
    private function attendanceSummaryByPlan(array $planIds): array
    {
        if (empty($planIds)) {
            return [];
        }

        $present = implode(',', self::PRESENT_STATUSES);
        $excused = implode(',', self::EXCUSED_STATUSES);

        $rows = DB::table('attendances as atn')
            ->select(
                'atn.plan_id',
                DB::raw('COUNT(*) AS total'),
                DB::raw('SUM(CASE WHEN atn.attendance_feed_status_id IN ('.$present.','.$excused.') THEN 1 ELSE 0 END) AS attended')
            )
            ->whereNull('atn.deleted_at')
            ->whereIn('atn.plan_id', $planIds)
            ->groupBy('atn.plan_id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $total = (int) $row->total;
            $out[$row->plan_id] = [
                'total' => $total,
                'percentage' => $total > 0 ? round($row->attended * 100 / $total, 2) : 0.0,
            ];
        }

        return $out;
    }

    /** The four worklist tabs, from one already-built student set. */
    private function worklists(array $students): array
    {
        return [
            'risk' => array_values(array_filter($students, fn ($s) => $s['attendance'] !== null && $s['attendance'] < self::AT_RISK)),
            'subs' => array_values(array_filter($students, fn ($s) => $s['submissionPct'] !== null && $s['submissionPct'] < self::ON_TRACK_SUBMISSION)),
            'uncontacted' => array_values(array_filter($students, fn ($s) => $s['attendance'] !== null && $s['attendance'] < self::AT_RISK && empty($s['log']))),
            'all' => $students,
        ];
    }

    /* ------------------------------------------------------------------ *
     * Level 2 data — modules and staff
     * ------------------------------------------------------------------ */

    /**
     * One row per class plan: who runs it, how much has been delivered, and
     * whether the record-keeping behind those numbers is complete.
     */
    private function moduleRows(array $groupIds, $termId): array
    {
        if (empty($groupIds) || $termId <= 0) {
            return [];
        }

        $plans = Plan::with([
                'creations', 'room', 'venu', 'tutorial',
                'tutor.employee', 'personalTutor.employee', 'tutorial.personalTutor.employee',
            ])
            ->whereIn('group_id', $groupIds)->where('term_declaration_id', $termId)
            ->where('parent_id', 0)
            ->orderBy('id', 'DESC')->get();

        if ($plans->isEmpty()) {
            return [];
        }

        $planIds = $plans->pluck('id')->toArray();
        $sessions = PlansDateList::whereIn('plan_id', $planIds)->get()->groupBy('plan_id');
        $attendance = $this->attendanceSummaryByPlan($planIds);
        $activeIds = $this->activeStudentIds($planIds);
        $submissions = $this->studentSubmissions($planIds, $activeIds);
        $assigned = Assign::whereIn('plan_id', $planIds)->where(function ($q) {
            $q->whereNull('attendance')->orWhere('attendance', 1);
        })->get()->groupBy('plan_id');

        $rows = [];
        foreach ($plans as $plan) {
            $planSessions = $sessions->get($plan->id, collect());
            $summary = $attendance[$plan->id] ?? ['total' => 0, 'percentage' => 0.0];
            $cohort = $assigned->get($plan->id, collect())->count();

            $hasAssessment = in_array($plan->id, $submissions['plansWithAssessment']);
            $submitted = $submissions['byPlan'][$plan->id] ?? 0;

            // The register most recently taken, so the leader can open it.
            // Dates are compared raw: the model reformats them on read.
            $latestFed = $planSessions->filter(fn ($session) => (int) $session->feed_given === 1)
                ->sortByDesc(fn ($session) => $session->getRawOriginal('date').sprintf('%010d', $session->id))
                ->first();

            $rows[] = [
                'id' => $plan->id,
                'code' => $plan->id.(isset($plan->tutorial->id) ? '–'.$plan->tutorial->id : ''),
                'module' => $plan->creations->module_name ?? '',
                'type' => $this->planClassType($plan),
                'tutor' => $plan->tutor->full_name ?? '',
                'tutorialTutor' => $plan->tutorial->personalTutor->full_name ?? ($plan->personalTutor->full_name ?? ''),
                'delivered' => $planSessions->whereIn('status', ['Completed', 'Ongoing'])->count(),
                'planned' => $planSessions->count(),
                // A plan with no generated dates has not been built out yet.
                'planCreated' => $planSessions->count() > 0,
                'latestFeedUrl' => $latestFed ? $this->feedUrl($plan, $latestFed->id) : null,
                'latestFeedDate' => $latestFed ? date('d M Y', strtotime($latestFed->getRawOriginal('date'))) : null,
                'attendanceGaps' => $planSessions->where('status', 'Completed')->filter(function ($session) {
                    return (int) $session->feed_given !== 1;
                })->count(),
                'attendance' => $summary['total'] > 0 ? (int) round($summary['percentage']) : null,
                'submissionDue' => $hasAssessment,
                'submissionPct' => ($hasAssessment && $cohort > 0) ? (int) round($submitted * 100 / $cohort) : null,
                'students' => $cohort,
            ];
        }

        return $rows;
    }

    /**
     * Tutors and personal tutors folded out of the module rows.
     *
     * Their standing is the worst thing true of any module they hold: a missing
     * class plan outranks a missed register, which outranks low attendance,
     * because that is the order a leader can act on them.
     */
    private function staffRows(array $modules, int $studentCount): array
    {
        $staff = [];

        foreach ($modules as $module) {
            foreach ([$module['tutor'], $module['tutorialTutor']] as $name) {
                if (empty($name)) {
                    continue;
                }

                if (!isset($staff[$name])) {
                    $staff[$name] = ['name' => $name, 'modules' => 0, 'gaps' => 0, 'noPlan' => false, 'lowest' => null];
                }

                $staff[$name]['modules']++;
                $staff[$name]['gaps'] += $module['attendanceGaps'];
                $staff[$name]['noPlan'] = $staff[$name]['noPlan'] || !$module['planCreated'];

                if ($module['attendance'] !== null) {
                    $staff[$name]['lowest'] = $staff[$name]['lowest'] === null
                        ? $module['attendance']
                        : min($staff[$name]['lowest'], $module['attendance']);
                }
            }
        }

        if (empty($staff)) {
            return [];
        }

        $share = (int) round($studentCount / max(1, count($staff)));

        $rows = [];
        foreach ($staff as $person) {
            if ($person['noPlan']) {
                $status = 'behind';
                $detail = 'Class plan not created for a module';
            } elseif ($person['gaps'] > 0) {
                $status = 'behind';
                $detail = $person['gaps'].' attendance not taken';
            } elseif ($person['lowest'] !== null && $person['lowest'] < self::AT_RISK) {
                $status = 'attention';
                $detail = 'Attendance below '.self::AT_RISK.'% in a module';
            } else {
                $status = 'on-track';
                $detail = 'All attendance taken';
            }

            $rows[] = [
                'name' => $person['name'],
                'modules' => $person['modules'],
                'tutees' => $share,
                'status' => $status,
                'detail' => $detail,
            ];
        }

        usort($rows, function ($a, $b) {
            $order = ['behind' => 0, 'attention' => 1, 'on-track' => 2];

            return [$order[$a['status']], $a['name']] <=> [$order[$b['status']], $b['name']];
        });

        return $rows;
    }

    /* ------------------------------------------------------------------ *
     * Level 2 data — panels
     * ------------------------------------------------------------------ */

    /** "Needs action now" — only things that are actually outstanding. */
    private function alerts(array $students, array $modules): array
    {
        $alerts = [];

        $uncontacted = count(array_filter($students, function ($s) {
            return $s['attendance'] !== null && $s['attendance'] < self::AT_RISK && empty($s['log']);
        }));
        if ($uncontacted > 0) {
            $alerts[] = [
                'tone' => 'red',
                'title' => $uncontacted.' absence'.($uncontacted > 1 ? 's' : '').' not yet contacted',
                'detail' => 'Students below '.self::AT_RISK.'% with no note logged',
            ];
        }

        $gaps = array_sum(array_column($modules, 'attendanceGaps'));
        if ($gaps > 0) {
            $alerts[] = [
                'tone' => 'amber',
                'title' => $gaps.' attendance not taken',
                'detail' => 'Attendance figures may be understated',
            ];
        }

        foreach (array_filter($modules, fn ($m) => !$m['planCreated']) as $module) {
            $alerts[] = [
                'tone' => 'amber',
                'title' => ($module['module'] ?: 'A module').' — plan missing',
                'detail' => ($module['tutor'] ?: 'No tutor').' · class days not generated',
            ];
        }

        $behind = array_values(array_filter($modules, function ($m) {
            return $this->isTheory($m['type'])
                && $m['submissionDue'] && $m['submissionPct'] !== null
                && $m['submissionPct'] < self::ON_TRACK_SUBMISSION;
        }));
        if (!empty($behind)) {
            $alerts[] = [
                'tone' => 'red',
                'title' => count($behind).' submission deadline'.(count($behind) > 1 ? 's' : '').' behind target',
                'detail' => implode(', ', array_map(function ($m) {
                    return preg_replace('/\s*\(.*\)/', '', $m['module']);
                }, array_slice($behind, 0, 3))),
            ];
        }

        return $alerts;
    }

    /** "Group at a glance" — the flat counts under the alerts. */
    private function glance(array $students, array $modules, array $groupIds, $termId): array
    {
        $thisWeek = GroupLeaderContact::whereIn('group_id', $groupIds)
            ->where('term_declaration_id', $termId)
            ->where('created_at', '>=', date('Y-m-d', strtotime('monday this week')))
            ->distinct()->count('student_id');

        $tutors = [];
        foreach ($modules as $module) {
            if (!empty($module['tutorialTutor'])) {
                $tutors[$module['tutorialTutor']] = true;
            }
        }

        return [
            'students' => count($students),
            'contacted' => $thisWeek,
            'modules' => count(array_filter($modules, fn ($m) => $this->isTheory($m['type']))),
            'personalTutors' => count($tutors),
            'below60' => count(array_filter($students, fn ($s) => $s['attendance'] !== null && $s['attendance'] < self::CRITICAL)),
        ];
    }

    /** Week N of M through the term, for the progress bar in the header. */
    private function termProgress($term): array
    {
        $blank = ['week' => null, 'total' => null, 'percent' => 0];

        if (empty($term)) {
            return $blank;
        }

        $start = $term->teaching_start_date ?: $term->start_date;
        $end = $term->teaching_end_date ?: $term->end_date;

        if (empty($start) || empty($end)) {
            return $blank;
        }

        $startTs = strtotime($start);
        $endTs = strtotime($end);
        if (!$startTs || !$endTs || $endTs <= $startTs) {
            return $blank;
        }

        $total = (int) ($term->total_teaching_weeks ?: max(1, ceil(($endTs - $startTs) / 604800)));
        $elapsed = (int) floor((time() - $startTs) / 604800) + 1;
        $week = max(1, min($total, $elapsed));

        return [
            'week' => $week,
            'total' => $total,
            'percent' => (int) round($week * 100 / $total),
        ];
    }

    /* ------------------------------------------------------------------ *
     * Level 2 data — the live day
     * ------------------------------------------------------------------ */

    /**
     * Every session of this group on one date, grouped by start time.
     *
     * The state is scheduled-versus-actual, which is the whole point of the
     * view: a class due at 09:00 with nobody marked in at 09:40 is what the
     * leader has to chase, and no status column in the database says so.
     */
    private function dayView(array $planIds, $date): array
    {
        $empty = ['date' => $date, 'classes' => [], 'slots' => [], 'counts' => [
            'live' => 0, 'late' => 0, 'finished' => 0, 'upcoming' => 0,
            'cancelled' => 0, 'feedMissing' => 0, 'cover' => 0, 'rooms' => 0,
        ]];

        if (empty($planIds)) {
            return $empty;
        }

        $sessions = PlansDateList::with([
                'plan.creations', 'plan.group', 'plan.course', 'plan.room', 'plan.venu',
                'plan.tutor.employee', 'proxy.employee', 'attendanceInformation',
            ])
            ->whereIn('plan_id', $planIds)
            ->where('date', $date)
            ->get()
            ->filter(fn ($s) => !empty($s->plan));

        if ($sessions->isEmpty()) {
            return $empty;
        }

        $now = time();
        $isToday = ($date === date('Y-m-d'));

        $classes = [];
        foreach ($sessions as $session) {
            $plan = $session->plan;
            $info = $session->attendanceInformation;

            $scheduled = !empty($plan->start_time) ? substr($plan->start_time, 0, 5) : '';
            $started = !empty($info->start_time) ? date('H:i', strtotime($info->start_time)) : null;
            $ended = !empty($info->end_time) ? date('H:i', strtotime($info->end_time)) : null;

            // Scheduled-versus-actual, resolved in one place.
            if ($session->status === 'Canceled') {
                $state = 'cancelled';
            } elseif ($ended || $session->status === 'Completed') {
                $state = 'finished';
            } elseif ($started) {
                $state = 'live';
            } elseif ($isToday && $scheduled !== '' && strtotime($date.' '.$scheduled) < $now) {
                $state = 'late';
            } else {
                $state = 'upcoming';
            }

            $cover = $session->proxy->full_name ?? null;

            $classes[] = [
                'id' => $session->id,
                'scheduled' => $scheduled,
                'module' => $plan->creations->module_name ?? 'Unknown module',
                'type' => $this->planClassType($plan),
                'group' => $plan->group->name ?? '',
                'course' => $plan->course->name ?? '',
                // On cover the proxy runs it and the named tutor is the one
                // being replaced — shown struck through beside them.
                'tutor' => $cover ?: ($plan->tutor->full_name ?? ''),
                'replacing' => $cover ? ($plan->tutor->full_name ?? '') : null,
                'room' => trim(($plan->venu->name ?? '').' '.($plan->room->name ?? '')) ?: 'Online',
                'start' => $started,
                'end' => $ended,
                'state' => $state,
                'feedGiven' => ((int) $session->feed_given === 1),
                'feedUrl' => ((int) $session->feed_given === 1) ? $this->feedUrl($plan, $session->id) : null,
            ];
        }

        usort($classes, fn ($a, $b) => [$a['scheduled'], $a['module']] <=> [$b['scheduled'], $b['module']]);

        $slots = [];
        foreach ($classes as $class) {
            $slots[$class['scheduled'] ?: '—'][] = $class;
        }

        $of = fn ($state) => count(array_filter($classes, fn ($c) => $c['state'] === $state));

        return [
            'date' => $date,
            'classes' => $classes,
            'slots' => $slots,
            'counts' => [
                'live' => $of('live'),
                'late' => $of('late'),
                'finished' => $of('finished'),
                'upcoming' => $of('upcoming'),
                'cancelled' => $of('cancelled'),
                // A class that ran without a register is the one gap that
                // silently distorts every attendance figure above.
                'feedMissing' => count(array_filter($classes, function ($c) {
                    return in_array($c['state'], ['finished', 'live']) && !$c['feedGiven'];
                })),
                'cover' => count(array_filter($classes, fn ($c) => !empty($c['replacing']))),
                'rooms' => count(array_unique(array_column($classes, 'room'))),
            ],
        ];
    }
}
