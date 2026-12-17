<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\SurveyPeopleController;
use App\Services\Reports\StudentResultReport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The people search LCC Survey calls to pick who to invite (scope sms.survey-people.read).
 *
 * Like HrVacancySyncTest it runs on a private in-memory sqlite connection with just the
 * tables the controller reads, and calls the controller directly to bypass the Passport
 * client-credentials middleware. It never touches the dev database.
 */
class SurveyPeopleApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.connections.sqlite_testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        config()->set('database.default', 'sqlite_testing');
        DB::purge('sqlite_testing');

        $tables = [
            'users' => fn (Blueprint $t) => [$t->string('name')->nullable(), $t->string('email')->nullable()],
            'departments' => fn (Blueprint $t) => [$t->string('name')],
            'employee_job_titles' => fn (Blueprint $t) => [$t->string('name')],
            'employees' => fn (Blueprint $t) => [$t->unsignedBigInteger('user_id')->nullable(), $t->string('first_name'), $t->string('last_name'), $t->string('email')->nullable(), $t->tinyInteger('status')->default(1)],
            'employments' => fn (Blueprint $t) => [$t->unsignedBigInteger('employee_id'), $t->unsignedBigInteger('department_id')->nullable(), $t->unsignedBigInteger('employee_job_title_id')->nullable(), $t->string('email')->nullable()],
            'statuses' => fn (Blueprint $t) => [$t->string('name'), $t->string('type')],
            'student_users' => fn (Blueprint $t) => [$t->string('email')->nullable()],
            'students' => fn (Blueprint $t) => [$t->unsignedBigInteger('student_user_id')->nullable(), $t->unsignedBigInteger('status_id')->nullable(), $t->string('registration_no')->nullable(), $t->string('application_no')->nullable(), $t->string('first_name'), $t->string('last_name'), $t->date('date_of_birth')->nullable()],
            'student_contacts' => fn (Blueprint $t) => [$t->unsignedBigInteger('student_id'), $t->string('personal_email')->nullable(), $t->string('institutional_email')->nullable()],
            'semesters' => fn (Blueprint $t) => [$t->string('name')],
            'term_declarations' => fn (Blueprint $t) => [$t->string('name')],
            'courses' => fn (Blueprint $t) => [$t->string('name'), $t->tinyInteger('active')->default(1)],
            'course_creations' => fn (Blueprint $t) => [$t->unsignedBigInteger('semester_id'), $t->unsignedBigInteger('course_id')],
            'student_course_relations' => fn (Blueprint $t) => [$t->unsignedBigInteger('course_creation_id'), $t->unsignedBigInteger('student_id'), $t->string('type')->nullable(), $t->tinyInteger('active')->default(1)],
            'student_proposed_courses' => fn (Blueprint $t) => [$t->unsignedBigInteger('student_course_relation_id')->nullable(), $t->unsignedBigInteger('semester_id')->nullable(), $t->tinyInteger('full_time')->default(0)],
            'groups' => fn (Blueprint $t) => [$t->unsignedBigInteger('term_declaration_id'), $t->unsignedBigInteger('course_id'), $t->string('name')],
            'course_modules' => fn (Blueprint $t) => [$t->unsignedBigInteger('course_id'), $t->string('name'), $t->string('code')->nullable()],
            'module_creations' => fn (Blueprint $t) => [$t->unsignedBigInteger('course_module_id')],
            'plans' => fn (Blueprint $t) => [
                $t->unsignedBigInteger('term_declaration_id'), $t->unsignedBigInteger('course_id'), $t->unsignedBigInteger('group_id'),
                $t->unsignedBigInteger('course_creation_id')->nullable(), $t->unsignedBigInteger('module_creation_id')->nullable(), $t->unsignedBigInteger('tutor_id')->nullable(), $t->unsignedBigInteger('personal_tutor_id')->nullable(),
            ],
            'assigns' => fn (Blueprint $t) => [$t->unsignedBigInteger('plan_id'), $t->unsignedBigInteger('student_id'), $t->tinyInteger('attendance')->nullable()],
        ];
        foreach ($tables as $name => $columns) {
            Schema::create($name, function (Blueprint $t) use ($columns) {
                $t->id();
                $columns($t);
                $t->softDeletes();
                $t->timestamps();
            });
        }

        DB::table('departments')->insert([['id' => 1, 'name' => 'Registry'], ['id' => 2, 'name' => 'Finance']]);
        DB::table('employee_job_titles')->insert(['id' => 1, 'name' => 'Registry Officer']);
        DB::table('users')->insert([['id' => 10, 'email' => 'ada.lovelace@lcc.ac.uk'], ['id' => 11, 'email' => '']]);
        DB::table('employees')->insert([
            ['id' => 1, 'user_id' => 10, 'first_name' => 'ADA', 'last_name' => 'LOVELACE', 'email' => 'ada@home.example', 'status' => 1],
            ['id' => 2, 'user_id' => 11, 'first_name' => 'ALAN', 'last_name' => 'TURING', 'email' => 'alan@home.example', 'status' => 1],
            ['id' => 3, 'user_id' => null, 'first_name' => 'GRACE', 'last_name' => 'HOPPER', 'email' => 'grace@home.example', 'status' => 0],
        ]);
        DB::table('employees')->insert(['id' => 4, 'first_name' => 'GONE', 'last_name' => 'AWAY', 'status' => 1, 'deleted_at' => now()]);
        DB::table('employments')->insert([
            // An older employment in Finance, then the current one in Registry.
            ['id' => 1, 'employee_id' => 1, 'department_id' => 2, 'employee_job_title_id' => null, 'email' => null],
            ['id' => 2, 'employee_id' => 1, 'department_id' => 1, 'employee_job_title_id' => 1, 'email' => 'old.work@lcc.ac.uk'],
            ['id' => 3, 'employee_id' => 2, 'department_id' => 2, 'employee_job_title_id' => null, 'email' => 'alan.turing@lcc.ac.uk'],
        ]);

        DB::table('statuses')->insert([['id' => 1, 'name' => 'Active', 'type' => 'Student'], ['id' => 2, 'name' => 'Withdrawn', 'type' => 'Student'], ['id' => 3, 'name' => 'New', 'type' => 'Applicant']]);
        DB::table('student_users')->insert(['id' => 50, 'email' => 'lcc0002@lcc.ac.uk']);
        DB::table('students')->insert([
            ['id' => 1, 'student_user_id' => null, 'status_id' => 1, 'registration_no' => 'LCC0001', 'application_no' => 'A1', 'first_name' => 'Mary', 'last_name' => 'Seacole', 'date_of_birth' => '2001-02-03'],
            ['id' => 2, 'student_user_id' => 50, 'status_id' => 1, 'registration_no' => 'LCC0002', 'application_no' => 'A2', 'first_name' => 'Mary', 'last_name' => 'Anning', 'date_of_birth' => null],
            ['id' => 3, 'student_user_id' => null, 'status_id' => 2, 'registration_no' => 'LCC0003', 'application_no' => 'A3', 'first_name' => 'Isaac', 'last_name' => 'Newton', 'date_of_birth' => null],
            // Admitted in January 2020; back in the September 2026 run (BUS-A) as well.
            ['id' => 4, 'student_user_id' => null, 'status_id' => 1, 'registration_no' => 'LCC0004', 'application_no' => 'A4', 'first_name' => 'Ada', 'last_name' => 'Yonath', 'date_of_birth' => null],
        ]);
        DB::table('student_contacts')->insert([
            ['student_id' => 1, 'institutional_email' => 'lcc0001@lcc.ac.uk', 'personal_email' => 'mary.s@home.example'],
            ['student_id' => 2, 'institutional_email' => null, 'personal_email' => 'mary.a@home.example'],
            ['student_id' => 3, 'institutional_email' => null, 'personal_email' => 'isaac@home.example'],
        ]);
        DB::table('semesters')->insert([['id' => 1, 'name' => 'September 2026'], ['id' => 2, 'name' => 'January 2020']]);
        DB::table('term_declarations')->insert([['id' => 7, 'name' => 'Autumn 2026'], ['id' => 8, 'name' => 'Spring 2027'], ['id' => 9, 'name' => 'Spring 2020']]);
        DB::table('courses')->insert([['id' => 1, 'name' => 'HND Business', 'active' => 1], ['id' => 2, 'name' => 'HND Computing', 'active' => 1], ['id' => 3, 'name' => 'HND Art (closed)', 'active' => 0]]);
        DB::table('course_creations')->insert([['id' => 1, 'semester_id' => 1, 'course_id' => 1], ['id' => 2, 'semester_id' => 1, 'course_id' => 2], ['id' => 3, 'semester_id' => 2, 'course_id' => 1]]);
        DB::table('student_course_relations')->insert([
            ['id' => 1, 'course_creation_id' => 1, 'student_id' => 1, 'type' => 'UK', 'active' => 1],
            ['id' => 2, 'course_creation_id' => 1, 'student_id' => 2, 'type' => 'UK', 'active' => 1],
            ['id' => 3, 'course_creation_id' => 2, 'student_id' => 3, 'type' => 'OVERSEAS', 'active' => 1],
            ['id' => 4, 'course_creation_id' => 3, 'student_id' => 4, 'type' => 'BOTH', 'active' => 1],
        ]);
        DB::table('student_proposed_courses')->insert([['student_course_relation_id' => 1, 'semester_id' => 1, 'full_time' => 0]]);
        DB::table('groups')->insert([
            ['id' => 1, 'term_declaration_id' => 7, 'course_id' => 1, 'name' => 'BUS-A'],
            ['id' => 2, 'term_declaration_id' => 7, 'course_id' => 1, 'name' => 'BUS-B'],
            ['id' => 3, 'term_declaration_id' => 8, 'course_id' => 2, 'name' => 'COM-A'],
            ['id' => 4, 'term_declaration_id' => 9, 'course_id' => 1, 'name' => 'BUS-OLD'],
        ]);
        DB::table('course_modules')->insert([['id' => 201, 'course_id' => 1, 'name' => 'Business Environment', 'code' => 'BE5'], ['id' => 202, 'course_id' => 1, 'name' => 'Marketing', 'code' => 'MK5']]);
        // Business Environment runs in two terms: two creations, one module.
        DB::table('module_creations')->insert([['id' => 301, 'course_module_id' => 201], ['id' => 302, 'course_module_id' => 202], ['id' => 303, 'course_module_id' => 201]]);
        // Classes of the September 2026 run (course creation 1), and one of the January 2020 run (3).
        $plan = fn (array $row) => ['term_declaration_id' => 7, 'course_id' => 1, 'course_creation_id' => 1, 'module_creation_id' => null, 'tutor_id' => null, 'personal_tutor_id' => null, ...$row];
        DB::table('plans')->insert([
            // BUS-A: Business Environment with Ada, personal tutor Alan. BUS-B: Business Environment with Ada, Marketing with Alan.
            $plan(['id' => 1, 'group_id' => 1, 'module_creation_id' => 301, 'tutor_id' => 10, 'personal_tutor_id' => 11]),
            $plan(['id' => 2, 'group_id' => 2, 'module_creation_id' => 301, 'tutor_id' => 10]),
            $plan(['id' => 3, 'group_id' => 2, 'module_creation_id' => 302, 'tutor_id' => 11]),
            $plan(['id' => 4, 'term_declaration_id' => 9, 'course_creation_id' => 3, 'group_id' => 4, 'module_creation_id' => 303, 'tutor_id' => 10]),
        ]);
        $assign = fn (int $plan, int $student, ?int $attendance = null) => ['plan_id' => $plan, 'student_id' => $student, 'attendance' => $attendance];
        DB::table('assigns')->insert([
            $assign(1, 1), $assign(2, 2, 1), $assign(3, 2), $assign(4, 4), $assign(1, 4),
            // Isaac's attendance on BUS-B is switched off: the tree does not count him (0/1).
            $assign(2, 3, 0),
        ]);
    }

    private function search(string $method, array $query = [])
    {
        $controller = app(SurveyPeopleController::class);
        $request = Request::create('/api/survey/people/x', 'GET', $query);
        $response = $method === 'groupStudents' ? $controller->groupStudents($request, app(StudentResultReport::class)) : $controller->{$method}($request);

        return $response->getData(true);
    }

    public function test_active_employees_are_listed_with_their_college_login_email_and_current_department(): void
    {
        $result = $this->search('employees');

        $this->assertSame(['total' => 2, 'shown' => 2], $result['meta']);
        $this->assertSame([
            ['id' => 1, 'first_name' => 'ADA', 'last_name' => 'LOVELACE', 'email' => 'ada.lovelace@lcc.ac.uk', 'detail' => 'Registry Officer · Registry', 'status' => 'Active', 'name' => 'ADA LOVELACE'],
            // No login email: the work address comes next.
            ['id' => 2, 'first_name' => 'ALAN', 'last_name' => 'TURING', 'email' => 'alan.turing@lcc.ac.uk', 'detail' => 'Finance', 'status' => 'Active', 'name' => 'ALAN TURING'],
        ], $result['data']);
    }

    public function test_employees_are_found_by_full_name_department_and_inactive_status(): void
    {
        $this->assertSame([1], array_column($this->search('employees', ['q' => 'ada love'])['data'], 'id'));
        $this->assertSame([2], array_column($this->search('employees', ['department' => 2])['data'], 'id'));

        $inactive = $this->search('employees', ['status' => 'inactive'])['data'];
        $this->assertSame([3], array_column($inactive, 'id'));
        // Neither a login nor a work address: the personal one.
        $this->assertSame('grace@home.example', $inactive[0]['email']);

        // Deleted employees never appear, whatever the status.
        $this->assertSame([1, 2, 3], array_column($this->search('employees', ['status' => 'all'])['data'], 'id'));
    }

    public function test_students_are_found_by_name_and_status_with_the_institutional_email_first(): void
    {
        $result = $this->search('students', ['name' => 'mary']);

        $this->assertSame(2, $result['meta']['total']);
        $byId = array_column($result['data'], null, 'id');
        $this->assertSame('lcc0001@lcc.ac.uk', $byId[1]['email']);
        $this->assertSame('lcc0002@lcc.ac.uk', $byId[2]['email']);
        $this->assertSame('LCC0001 · HND Business', $byId[1]['detail']);
        $this->assertArrayNotHasKey('date_of_birth', $byId[1]);

        $this->assertSame([3], array_column($this->search('students', ['status' => [2]])['data'], 'id'));
        $this->assertSame([1], array_column($this->search('students', ['email' => 'mary.s@home.example'])['data'], 'id'));
        $this->assertSame([2], array_column($this->search('students', ['ref' => '0002'])['data'], 'id'));
    }

    public function test_a_student_search_with_no_field_filled_in_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        $this->search('students', ['name' => '  ']);
    }

    public function test_group_search_finds_the_students_assigned_to_a_master_group_in_a_term(): void
    {
        $result = $this->search('groupStudents', ['attendance' => [7], 'group' => ['BUS-A']]);
        $this->assertSame([4, 1], array_column($result['data'], 'id'));

        // By name: Ada, then Mary Anning before Mary Seacole. Isaac's attendance is switched off.
        $this->assertSame([4, 2, 1], array_column($this->search('groupStudents', ['attendance' => [7]])['data'], 'id'));
        $this->assertSame([3], array_column($this->search('groupStudents', ['type' => ['OVERSEAS']])['data'], 'id'));
        $this->assertSame(['total' => 0, 'shown' => 0], $this->search('groupStudents', ['attendance' => [8]])['meta']);
    }

    public function test_a_group_search_with_no_filter_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        $this->search('groupStudents', []);
    }

    public function test_master_groups_are_listed_for_the_chosen_terms_and_the_dropdowns_are_complete(): void
    {
        $this->assertSame(['BUS-A', 'BUS-B'], $this->search('groups', ['attendance' => [7]])['data']);

        $options = app(SurveyPeopleController::class)->options()->getData(true);
        $this->assertSame(['Finance', 'Registry'], array_column($options['departments'], 'name'));
        // Only semesters someone was admitted for.
        $this->assertSame([1], array_column($options['intake_semesters'], 'id'));
        $this->assertSame(['Active', 'Withdrawn'], array_column($options['student_statuses'], 'name'));
        // Inactive courses are left out of the dropdown.
        $this->assertSame(['HND Business', 'HND Computing'], array_column($options['courses'], 'name'));
        $this->assertSame(['UK', 'BOTH', 'OVERSEAS'], $options['student_types']);
    }

    public function test_groups_follow_intake_course_and_attendance_semester(): void
    {
        // Intake alone is enough now. It is the class's run, as on the plan tree: Ada (January
        // 2020 intake) sitting in BUS-A does not put BUS-A under January 2020.
        $this->assertSame(['BUS-OLD'], $this->search('groups', ['intake' => [2]])['data']);
        $this->assertSame(['BUS-A', 'BUS-B'], $this->search('groups', ['intake' => [1]])['data']);
        $this->assertSame(['BUS-A', 'BUS-B', 'BUS-OLD'], $this->search('groups', ['course' => [1]])['data']);
        $this->assertSame(['BUS-A', 'BUS-B'], $this->search('groups', ['intake' => [1], 'course' => [1], 'attendance' => [7]])['data']);
        $this->assertSame([], $this->search('groups', ['intake' => [2], 'attendance' => [7]])['data']);
    }

    public function test_modules_then_tutors_and_personal_tutors_follow_the_groups_chosen(): void
    {
        $this->assertSame(['Business Environment', 'Marketing'], array_column($this->search('classOptions', ['level' => 'module', 'attendance' => [7], 'group' => ['BUS-B']])['data'], 'name'));
        $this->assertSame([['id' => 201, 'name' => 'Business Environment', 'hint' => 'BE5 · HND Business']], $this->search('classOptions', ['level' => 'module', 'group' => ['BUS-A'], 'attendance' => [7]])['data']);
        // A list is not narrowed by its own choices.
        $this->assertCount(2, $this->search('classOptions', ['level' => 'module', 'group' => ['BUS-B'], 'module' => [202]])['data']);

        $tutors = fn (array $q) => array_column($this->search('classOptions', ['level' => 'tutor', 'group' => ['BUS-B'], ...$q])['data'], 'name');
        $this->assertSame(['ADA LOVELACE', 'ALAN TURING'], $tutors([]));
        $this->assertSame(['ALAN TURING'], $tutors(['module' => [202]]));
        $this->assertSame(['ALAN TURING'], array_column($this->search('classOptions', ['level' => 'personal_tutor', 'attendance' => [7]])['data'], 'name'));
    }

    public function test_class_lists_need_a_choice_before_them(): void
    {
        $this->expectException(ValidationException::class);
        $this->search('classOptions', ['level' => 'module']);
    }

    public function test_module_and_tutors_narrow_the_group_search_to_one_class_plan_each(): void
    {
        $found = fn (array $q) => array_column($this->search('groupStudents', ['attendance' => [7], ...$q])['data'], 'id');
        $this->assertSame([4, 2, 1], $found(['module' => [201]]));
        // Only Mary Anning (BUS-B) takes Marketing.
        $this->assertSame([2], $found(['module' => [202]]));
        $this->assertSame([2], $found(['tutor' => [11]]));
        $this->assertSame([4, 1], $found(['personal_tutor' => [11]]));
        // Together, on the same class: nobody has Marketing with Ada.
        $this->assertSame([], $found(['module' => [202], 'tutor' => [10]]));
        // Module alone is a filter: everyone taught Business Environment, in any term.
        $this->assertSame([4, 2, 1], array_column($this->search('groupStudents', ['module' => [201]])['data'], 'id'));
    }

    public function test_a_group_finds_the_students_the_tree_lists_for_it_whatever_their_own_intake(): void
    {
        $found = fn (array $q) => array_column($this->search('groupStudents', $q)['data'], 'id');
        // The September 2026 run's BUS-A: Ada (admitted January 2020) and Mary Seacole.
        $this->assertSame([4, 1], $found(['intake' => [1], 'group' => ['BUS-A']]));
        // The January 2020 run has only BUS-OLD.
        $this->assertSame([4], $found(['intake' => [2]]));
        // Switched-off attendance is left out, as the tree's first count does.
        $this->assertSame([], $found(['group' => ['BUS-B'], 'status' => [2]]));
        // Type and status narrow a class with the report's rules; on their own they search as before.
        $this->assertSame([4], $found(['attendance' => [7], 'type' => ['BOTH']]));
        $this->assertSame([3], $found(['type' => ['OVERSEAS']]));
    }

    public function test_every_route_needs_a_client_token_with_the_survey_people_scope(): void
    {
        foreach (['options', 'groups', 'class-options', 'employees', 'students', 'group-students'] as $path) {
            $route = Route::getRoutes()->match(Request::create("/api/survey/people/{$path}", 'GET'));
            $this->assertContains('client.credentials:sms.survey-people.read', $route->gatherMiddleware(), $path);
        }

        $this->getJson('/api/survey/people/employees')->assertUnauthorized();
    }
}
