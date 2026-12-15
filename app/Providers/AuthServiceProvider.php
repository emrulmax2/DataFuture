<?php

namespace App\Providers;

use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;
use Laravel\Passport\Passport;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        // 'App\Models\Model' => 'App\Policies\ModelPolicy',
    ];

    /**
     * Register any authentication / authorization services.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerPolicies();

        Passport::tokensCan([
            'sms.budget.read' => 'Export budget management data for external synchronization.',
            'sms.acc-transactions.read' => 'Search accounts transactions for budget requisition settlement.',
            'sms.acc-transactions.write' => 'Link and release accounts transactions against external budget requisitions.',
            'sms.users.sync' => 'Read users for SMS system synchronization.',
            'sms.applicants.read' => 'Read current applicants for external synchronization.',
            'sms.courses.read' => 'Read courses for external synchronization.',
            'sms.academic-years.read' => 'Read academic years for external synchronization.',
            'sms.terms.read' => 'Read terms for external synchronization.',
            'sms.applicants.write' => 'Attach documents and complete tasks for applicants from external systems.',
            'sms.course-modules.read' => 'Read course modules for external synchronization.',
            'sms.departments.read' => 'Read HR departments for external synchronization.',
            'sms.venues.read' => 'Read venues for external synchronization.',
            'sms.rooms.read' => 'Read rooms for external synchronization.',
            'sms.book-locations.read' => 'Read book locations for external synchronization.',
            'sms.library-books.read' => 'Read library books for external synchronization.',
            'sms.file-manager.read' => 'Read file manager folders and documents for external synchronization.',
            'sms.user-mobiles.read' => 'Read staff mobile numbers for external synchronization.',
            'sms.working-patterns.read' => 'Read employees\' contracted hours for external synchronization.',
            'sms.students.read' => 'Search students, so external systems can record which student a record concerns.',
            'sms.survey-people.read' => 'Search staff and students with their names and email addresses, so LCC Survey can invite them.',
            'sms.survey-catalogue.read' => 'Read years, semesters, courses, groups, modules and tutors from the class plans, so LCC Survey questions can offer them as choices.',
            'sms.hr-pay-claims.write' => 'Receive paid HR payment claims from the Operations pay portal.',
            'sms.hr-vacancies.write' => 'Receive internal vacancies published in the Operations recruitment module.',
        ]);
        
        Passport::tokensExpireIn(now()->addDays(15));
        Passport::refreshTokensExpireIn(now()->addDays(30));
        Passport::personalAccessTokensExpireIn(now()->addMonths(6));
    }
}
