<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\SurveyCatalogueController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The course catalogue LCC Survey questions read their choices from (scope
 * sms.survey-catalogue.read).
 *
 * Like SurveyPeopleApiTest it runs on a private in-memory sqlite connection with
 * just the tables the controller reads, and calls the controller directly to
 * bypass the Passport client-credentials middleware. It never touches the dev
 * database.
 */
class SurveyCatalogueApiTest extends TestCase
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
            'academic_years' => fn (Blueprint $t) => [$t->string('name'), $t->date('from_date')->nullable()],
            'term_types' => fn (Blueprint $t) => [$t->string('name')],
            // The status columns as in the SMS, every record switched on unless a test says otherwise.
            'term_declarations' => fn (Blueprint $t) => [$t->string('name'), $t->unsignedBigInteger('term_type_id')->nullable(), $t->date('start_date')->nullable(), $t->string('is_active')->default('1')],
            'courses' => fn (Blueprint $t) => [$t->string('name'), $t->smallInteger('active')->default(1)],
            'groups' => fn (Blueprint $t) => [$t->unsignedBigInteger('term_declaration_id'), $t->unsignedBigInteger('course_id'), $t->string('name'), $t->tinyInteger('evening_and_weekend')->default(0), $t->tinyInteger('active')->default(1)],
            'course_modules' => fn (Blueprint $t) => [$t->unsignedBigInteger('course_id'), $t->string('name'), $t->string('code')->nullable(), $t->tinyInteger('active')->default(1)],
            'module_creations' => fn (Blueprint $t) => [$t->unsignedBigInteger('course_module_id')],
            'users' => fn (Blueprint $t) => [$t->string('name')->nullable(), $t->integer('active')->default(1)],
            'employees' => fn (Blueprint $t) => [$t->unsignedBigInteger('user_id')->nullable(), $t->string('first_name'), $t->string('last_name'), $t->smallInteger('status')->default(1)],
            'plans' => fn (Blueprint $t) => [
                $t->unsignedBigInteger('academic_year_id'), $t->unsignedBigInteger('term_declaration_id'), $t->unsignedBigInteger('course_id'),
                $t->unsignedBigInteger('group_id'), $t->unsignedBigInteger('module_creation_id'),
                $t->unsignedBigInteger('tutor_id')->nullable(), $t->unsignedBigInteger('personal_tutor_id')->nullable(), $t->tinyInteger('visibility')->default(1),
            ],
        ];
        foreach ($tables as $name => $columns) {
            Schema::create($name, function (Blueprint $t) use ($columns) {
                $t->id();
                $columns($t);
                $t->softDeletes();
                $t->timestamps();
            });
        }

        DB::table('academic_years')->insert([['id' => 13, 'name' => '2025/26', 'from_date' => '2025-09-01'], ['id' => 14, 'name' => '2026/27', 'from_date' => '2026-09-01']]);
        DB::table('term_types')->insert([['id' => 1, 'name' => 'Autumn Term'], ['id' => 2, 'name' => 'Spring Term']]);
        DB::table('term_declarations')->insert([
            ['id' => 60, 'name' => '2025 September', 'term_type_id' => 1, 'start_date' => '2025-09-15'],
            ['id' => 64, 'name' => '2026 September', 'term_type_id' => 1, 'start_date' => '2026-09-14'],
            ['id' => 65, 'name' => '2027 January', 'term_type_id' => 2, 'start_date' => '2027-01-11'],
        ]);
        DB::table('courses')->insert([['id' => 1, 'name' => 'HND Business'], ['id' => 2, 'name' => 'HND Computing']]);
        DB::table('groups')->insert([
            ['id' => 101, 'term_declaration_id' => 64, 'course_id' => 1, 'name' => 'A', 'evening_and_weekend' => 0],
            ['id' => 102, 'term_declaration_id' => 64, 'course_id' => 1, 'name' => 'A', 'evening_and_weekend' => 0],
            ['id' => 103, 'term_declaration_id' => 64, 'course_id' => 1, 'name' => 'B', 'evening_and_weekend' => 1],
            ['id' => 104, 'term_declaration_id' => 64, 'course_id' => 2, 'name' => 'A', 'evening_and_weekend' => 0],
            ['id' => 105, 'term_declaration_id' => 60, 'course_id' => 1, 'name' => 'A', 'evening_and_weekend' => 0],
            ['id' => 106, 'term_declaration_id' => 65, 'course_id' => 1, 'name' => 'A', 'evening_and_weekend' => 0],
        ]);
        DB::table('course_modules')->insert([
            ['id' => 201, 'course_id' => 1, 'name' => 'Business Environment', 'code' => 'BE5'],
            ['id' => 202, 'course_id' => 1, 'name' => 'Marketing', 'code' => 'MK5'],
            ['id' => 203, 'course_id' => 2, 'name' => 'Programming', 'code' => 'PR4'],
        ]);
        // Business Environment runs in two terms: two creations, one module.
        DB::table('module_creations')->insert([['id' => 301, 'course_module_id' => 201], ['id' => 302, 'course_module_id' => 201], ['id' => 303, 'course_module_id' => 202], ['id' => 304, 'course_module_id' => 203]]);
        DB::table('users')->insert([['id' => 10, 'name' => 'ada.login'], ['id' => 11, 'name' => 'alan.t'], ['id' => 12, 'name' => 'grace.h']]);
        DB::table('employees')->insert([
            ['id' => 1, 'user_id' => 10, 'first_name' => 'Ada', 'last_name' => 'Lovelace'],
            ['id' => 2, 'user_id' => 10, 'first_name' => 'Ada', 'last_name' => 'Byron'],
            ['id' => 3, 'user_id' => 12, 'first_name' => 'Grace', 'last_name' => 'Hopper'],
        ]);

        $plan = fn (array $row) => [
            'academic_year_id' => 14, 'term_declaration_id' => 64, 'course_id' => 1, 'tutor_id' => null, 'personal_tutor_id' => null, 'visibility' => 1, 'deleted_at' => null, ...$row,
        ];
        DB::table('plans')->insert([
            $plan(['id' => 1, 'group_id' => 101, 'module_creation_id' => 301, 'tutor_id' => 10, 'personal_tutor_id' => 12]),
            $plan(['id' => 2, 'group_id' => 102, 'module_creation_id' => 303, 'tutor_id' => 11, 'personal_tutor_id' => 0]),
            $plan(['id' => 3, 'group_id' => 103, 'module_creation_id' => 301, 'tutor_id' => 11]),
            $plan(['id' => 4, 'course_id' => 2, 'group_id' => 104, 'module_creation_id' => 304, 'tutor_id' => 12]),
            $plan(['id' => 5, 'academic_year_id' => 13, 'term_declaration_id' => 60, 'group_id' => 105, 'module_creation_id' => 302, 'tutor_id' => 10]),
            // Hidden from students on the tree, and deleted: neither counts.
            $plan(['id' => 6, 'term_declaration_id' => 65, 'group_id' => 106, 'module_creation_id' => 303, 'tutor_id' => 10, 'visibility' => 0]),
            $plan(['id' => 7, 'term_declaration_id' => 65, 'group_id' => 106, 'module_creation_id' => 303, 'tutor_id' => 10, 'deleted_at' => now()]),
        ]);
    }

    private function choices(array $query): array
    {
        $response = app(SurveyCatalogueController::class)->options(Request::create('/api/survey/catalogue/options', 'GET', $query));

        return $response->getData(true);
    }

    private function names(array $query): array
    {
        return array_column($this->choices($query)['data'], 'name');
    }

    public function test_years_semesters_and_courses_come_from_live_visible_plans_only(): void
    {
        $this->assertSame(['2026/27', '2025/26'], $this->names(['level' => 'year']));

        $semesters = $this->choices(['level' => 'semester'])['data'];
        // The January term has only a hidden and a deleted plan.
        $this->assertSame([['id' => 64, 'name' => '2026 September', 'hint' => 'Autumn Term'], ['id' => 60, 'name' => '2025 September', 'hint' => 'Autumn Term']], $semesters);

        $this->assertSame(['HND Business', 'HND Computing'], $this->names(['level' => 'course']));
        $this->assertSame(['HND Business'], $this->names(['level' => 'course', 'semester' => [60]]));
        // Any order: the year can be asked after the course.
        $this->assertSame(['2026/27'], $this->names(['level' => 'year', 'course' => [2]]));
    }

    public function test_same_name_groups_in_a_semester_and_course_are_one_choice_and_filter_together(): void
    {
        $groups = $this->choices(['level' => 'group', 'semester' => [64], 'course' => [1]])['data'];
        $this->assertSame([
            ['id' => 101, 'name' => 'A', 'hint' => 'HND Business · 2026 September'],
            ['id' => 103, 'name' => 'B', 'hint' => 'HND Business · 2026 September · Evening & weekend'],
        ], $groups);

        // Group A covers plans on both group 101 and group 102.
        $this->assertSame(['Business Environment', 'Marketing'], $this->names(['level' => 'module', 'group' => [101]]));
        $this->assertSame([10, 11], array_column($this->choices(['level' => 'tutor', 'group' => [101]])['data'], 'id'));
    }

    public function test_a_module_is_the_course_module_once_however_many_terms_it_runs_in(): void
    {
        $modules = $this->choices(['level' => 'module', 'course' => [1]])['data'];
        $this->assertSame([
            ['id' => 201, 'name' => 'Business Environment', 'hint' => 'BE5 · HND Business'],
            ['id' => 202, 'name' => 'Marketing', 'hint' => 'MK5 · HND Business'],
        ], $modules);
        $this->assertSame(['2026 September', '2025 September'], $this->names(['level' => 'semester', 'module' => [201]]));
    }

    public function test_tutors_are_named_from_their_latest_hr_record_and_personal_tutors_are_separate(): void
    {
        $this->assertSame(['ADA BYRON', 'alan.t', 'GRACE HOPPER'], $this->names(['level' => 'tutor']));
        // A personal tutor of 0 or none is not a person.
        $this->assertSame([['id' => 12, 'name' => 'GRACE HOPPER', 'hint' => '']], $this->choices(['level' => 'personal_tutor'])['data']);
        $this->assertSame(['HND Business'], $this->names(['level' => 'course', 'personal_tutor' => [12]]));
    }

    public function test_only_active_courses_semesters_groups_and_modules_are_offered(): void
    {
        // Group B switched off: only group A is left for HND Business in 2026 September.
        DB::table('groups')->where('id', 103)->update(['active' => 0]);
        $this->assertSame(['A'], $this->names(['level' => 'group', 'semester' => [64], 'course' => [1]]));

        // Marketing switched off: gone, and so are the plans that taught it.
        DB::table('course_modules')->where('id', 202)->update(['active' => 0]);
        $this->assertSame(['Business Environment'], $this->names(['level' => 'module', 'course' => [1]]));
        $this->assertSame(['ADA BYRON', 'GRACE HOPPER'], $this->names(['level' => 'tutor']));

        // 2025 September not active (the SMS stores an empty value): its year has no plans left.
        DB::table('term_declarations')->where('id', 60)->update(['is_active' => '']);
        $this->assertSame(['2026/27'], $this->names(['level' => 'year']));
        $this->assertSame(['2026 September'], $this->names(['level' => 'semester']));

        // HND Computing switched off: its course, group and tutor go with it.
        DB::table('courses')->where('id', 2)->update(['active' => 0]);
        $this->assertSame(['HND Business'], $this->names(['level' => 'course']));
        $this->assertSame([], $this->names(['level' => 'group', 'course' => [2]]));
        $this->assertSame(['ADA BYRON'], $this->names(['level' => 'tutor']));
    }

    public function test_only_active_staff_are_offered_as_tutors_and_personal_tutors(): void
    {
        // Ada's latest HR record is no longer Active; Alan has no HR record and goes by his account.
        DB::table('employees')->where('id', 2)->update(['status' => 0]);
        $this->assertSame(['alan.t', 'GRACE HOPPER'], $this->names(['level' => 'tutor']));

        DB::table('users')->where('id', 11)->update(['active' => 0]);
        DB::table('users')->where('id', 12)->update(['deleted_at' => now()]);
        $this->assertSame([], $this->names(['level' => 'tutor']));
        $this->assertSame([], $this->names(['level' => 'personal_tutor']));

        // The classes themselves stay: a tutor leaving does not hide the group.
        $this->assertSame(['A', 'B'], $this->names(['level' => 'group', 'semester' => [64], 'course' => [1]]));
    }

    public function test_a_levels_own_filter_says_whether_an_answer_still_fits(): void
    {
        $this->assertSame([], $this->names(['level' => 'course', 'course' => [2], 'semester' => [60]]));
        $this->assertSame(['HND Computing'], $this->names(['level' => 'course', 'course' => [2], 'semester' => [64]]));
    }

    public function test_search_and_limit(): void
    {
        $this->assertSame(['HND Computing'], $this->names(['level' => 'course', 'q' => 'comp']));
        $this->assertSame(['Marketing'], $this->names(['level' => 'module', 'q' => 'mk5']));

        $result = $this->choices(['level' => 'course', 'limit' => 1]);
        $this->assertSame(['level' => 'course', 'total' => 2, 'shown' => 1], $result['meta']);
    }

    public function test_an_unknown_level_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        $this->choices(['level' => 'student']);
    }

    public function test_filters_must_be_lists_of_ids(): void
    {
        $this->expectException(ValidationException::class);
        $this->choices(['level' => 'course', 'semester' => ['2026 September']]);
    }

    public function test_the_route_needs_a_client_token_with_the_survey_catalogue_scope(): void
    {
        $route = Route::getRoutes()->match(Request::create('/api/survey/catalogue/options', 'GET'));
        $this->assertContains('client.credentials:sms.survey-catalogue.read', $route->gatherMiddleware());
        $this->assertNotContains('client.credentials:sms.survey-people.read', $route->gatherMiddleware());

        $this->getJson('/api/survey/catalogue/options?level=course')->assertUnauthorized();
    }
}
