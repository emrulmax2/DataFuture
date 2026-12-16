<?php

use App\Http\Controllers\Api\Auth\GoogleSocialiteStudentController as APIAuthGoogleSocialiteStudentController;
use App\Http\Controllers\Api\ApplicantInterviewDocumentSyncController;
use App\Http\Controllers\Api\LibraryCoverController;
use App\Http\Controllers\Api\BudgetSyncController;
use App\Http\Controllers\Api\BudgetTransactionController;
use App\Http\Controllers\Api\FileManagerSyncController;
use App\Http\Controllers\Api\UserMobileSyncController;
use App\Http\Controllers\Api\WorkingPatternSyncController;
use App\Http\Controllers\Api\ApplicantSyncController;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Auth\SsoServerController;
use App\Http\Controllers\Api\AcademicYearSyncController;
use App\Http\Controllers\Api\BookLocationSyncController;
use App\Http\Controllers\Api\CourseSyncController;
use App\Http\Controllers\Api\LibraryBookSyncController;
use App\Http\Controllers\Api\TermSyncController;
use App\Http\Controllers\Api\CourseModuleSyncController;
use App\Http\Controllers\Api\HrDepartmentSyncController;
use App\Http\Controllers\Api\HrPayClaimSyncController;
use App\Http\Controllers\Api\HrVacancySyncController;
use App\Http\Controllers\Api\RoomSyncController;
use App\Http\Controllers\Api\VenueSyncController;
use App\Http\Controllers\Api\StudentSearchController;
use App\Http\Controllers\Api\SurveyCatalogueController;
use App\Http\Controllers\Api\SurveyPeopleController;
use App\Http\Controllers\Api\UserSyncController;
use App\Http\Controllers\Api\Student\AttendanceExcuseController;
use App\Http\Controllers\Api\Student\DashboardController as ApiDashboardController;
use App\Http\Controllers\Api\Student\ClassRoutineController;
use App\Http\Controllers\Api\Student\DocumentOrderController;
use App\Http\Controllers\Api\Student\DocumentPaymentReturnController;
use App\Http\Controllers\Api\Student\DocumentRequestController;
use App\Http\Controllers\Api\Student\DoItOnlineController;
use App\Http\Controllers\Api\Student\Forms\AcademicAppealFormController;
use App\Http\Controllers\Api\Student\Forms\ComplaintFormController;
use App\Http\Controllers\Api\Student\Forms\CourseChangeFormController;
use App\Http\Controllers\Api\Student\Forms\ItReportFormController;
use App\Http\Controllers\Api\Student\Forms\MitigatingAttendanceFormController;
use App\Http\Controllers\Api\Student\Forms\MitigatingCircumstancesFormController;
use App\Http\Controllers\Api\Student\Forms\RefundFormController;
use App\Http\Controllers\Api\Student\Forms\RegistrationDiscontinuationFormController;
use App\Http\Controllers\Api\Student\ModuleListController;
use App\Http\Controllers\Api\Student\PerformanceController;
use App\Http\Controllers\Api\Student\PlanDetailsController;
use App\Http\Controllers\Api\Student\ResultController;
use App\Http\Controllers\Api\Student\StudentProfileController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Stripe\Stripe;
use Stripe\PaymentIntent;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

// Single sign-on back-channel. Relying applications redeem the ticket they
// received at /sso/authorize here, authenticating with their client secret.
// Stateless by design - no session, no CSRF token.
Route::post('sso/token', [SsoServerController::class, 'token'])
    ->middleware('throttle:120,1')
    ->name('sso.token');
// Route::post('/create-payment-intent', function (\Illuminate\Http\Request $request) {
//     Stripe::setApiKey(env('STRIPE_SECRET'));

//     $intent = PaymentIntent::create([
//         'amount' => $request->amount,
//         'currency' => $request->currency,
//         'automatic_payment_methods' => ['enabled' => true],
//     ]);

//     return response()->json(['clientSecret' => $intent->client_secret]);
// });
// For client_credentials grants, enforce scope via client.credentials itself.
Route::middleware(['client.credentials:sms.users.sync'])->get('/users/sync', [UserSyncController::class, 'index']);
Route::middleware(['client.credentials:sms.applicants.read'])->get('/applicants/current', [ApplicantSyncController::class, 'index']);
Route::middleware(['client.credentials:sms.courses.read'])->get('/courses/sync', [CourseSyncController::class, 'index']);
Route::middleware(['client.credentials:sms.academic-years.read'])->get('/academic-years/sync', [AcademicYearSyncController::class, 'index']);
Route::middleware(['client.credentials:sms.terms.read'])->get('/terms/sync', [TermSyncController::class, 'index']);
Route::middleware(['client.credentials:sms.course-modules.read'])->get('/course-modules/sync', [CourseModuleSyncController::class, 'index']);
Route::middleware(['client.credentials:sms.departments.read'])->get('/departments/sync', [HrDepartmentSyncController::class, 'index']);
Route::middleware(['client.credentials:sms.venues.read'])->get('/venues/sync', [VenueSyncController::class, 'index']);
Route::middleware(['client.credentials:sms.rooms.read'])->get('/rooms/sync', [RoomSyncController::class, 'index']);
Route::middleware(['client.credentials:sms.book-locations.read'])->get('/book-locations/sync', [BookLocationSyncController::class, 'index']);
Route::middleware(['client.credentials:sms.library-books.read'])->get('/library/books/sync', [LibraryBookSyncController::class, 'index']);
Route::middleware(['client.credentials:sms.user-mobiles.read', 'throttle:sms-sync'])->withoutMiddleware('throttle:api')->get('/users/mobiles/sync', [UserMobileSyncController::class, 'index']);
// Contracted hours, read off each employee's current working pattern.
Route::middleware(['client.credentials:sms.working-patterns.read', 'throttle:sms-sync'])->withoutMiddleware('throttle:api')->get('/employees/working-patterns/sync', [WorkingPatternSyncController::class, 'index']);
Route::middleware(['client.credentials:sms.file-manager.read', 'throttle:sms-sync'])->withoutMiddleware('throttle:api')->get('/file-manager/sync', [FileManagerSyncController::class, 'index']);

/* Book covers for the Operations library sync. Taken by query parameter
   because many filenames contain a literal "%", which no amount of encoding
   gets past the web server in a path. */
Route::middleware(['client.credentials:sms.library-books.read', 'throttle:sms-sync'])
    ->withoutMiddleware('throttle:api')
    ->get('/library/books/cover', [LibraryCoverController::class, 'show']);

/* Student lookup for the Operations Service Desk, which tags a student on a
   ticket to record who it concerns. Searched live rather than synced: it is
   asked as a name is typed, and a copy of every enrolment held over there
   would only be a second thing to keep current. */
Route::middleware(['client.credentials:sms.students.read', 'throttle:sms-sync'])
    ->withoutMiddleware('throttle:api')
    ->get('/students/search', [StudentSearchController::class, 'search']);

/* People to invite, for LCC Survey: employees as HR Portal › All Employees
   finds them, students as /student's Student Search and Group Search do, each
   with one email address. Searched live, as staff fill in the form. */
Route::middleware(['client.credentials:sms.survey-people.read', 'throttle:sms-sync'])->withoutMiddleware('throttle:api')->prefix('survey/people')->group(function () {
    Route::get('/options', [SurveyPeopleController::class, 'options']);
    Route::get('/groups', [SurveyPeopleController::class, 'groups']);
    Route::get('/class-options', [SurveyPeopleController::class, 'classOptions']);
    Route::get('/employees', [SurveyPeopleController::class, 'employees']);
    Route::get('/students', [SurveyPeopleController::class, 'students']);
    Route::get('/group-students', [SurveyPeopleController::class, 'groupStudents']);
});

/* Course catalogue choices, for LCC Survey questions: years, semesters, courses,
   groups, modules and tutors from the live class plans, filtered by the answers
   given so far. Read-only; its own scope, so the people search scope cannot read it. */
Route::middleware(['client.credentials:sms.survey-catalogue.read', 'throttle:sms-sync'])->withoutMiddleware('throttle:api')->prefix('survey/catalogue')->group(function () {
    Route::get('/options', [SurveyCatalogueController::class, 'options']);
});

/* One-off (and repeatable) export of the Budget Management data set, for the
   Operations rebuild of this module. */
Route::middleware(['client.credentials:sms.budget.read', 'throttle:sms-sync'])->withoutMiddleware('throttle:api')->group(function () {
    Route::get('/budget/sync', [BudgetSyncController::class, 'index']);
    Route::get('/budget/sync/document/{id}', [BudgetSyncController::class, 'download'])->whereNumber('id');
});

/* Accounts transactions for the Operations Budget Management module: search
   what is still unspent, then claim it when a requisition is settled. */
Route::middleware(['client.credentials:sms.acc-transactions.read', 'throttle:sms-sync'])->withoutMiddleware('throttle:api')->group(function () {
    Route::get('/budget/transactions/search',  [BudgetTransactionController::class, 'search']);
    Route::get('/budget/transactions/{id}',    [BudgetTransactionController::class, 'show'])->whereNumber('id');
});

Route::middleware(['client.credentials:sms.acc-transactions.write', 'throttle:sms-sync'])->withoutMiddleware('throttle:api')->group(function () {
    Route::post('/budget/transactions/link',   [BudgetTransactionController::class, 'link']);
    Route::post('/budget/transactions/unlink', [BudgetTransactionController::class, 'unlink']);
});
Route::middleware(['client.credentials:sms.file-manager.read', 'throttle:sms-sync'])->withoutMiddleware('throttle:api')->get('/file-manager/sync/download/{type}/{id}', [FileManagerSyncController::class, 'download'])
    ->whereIn('type', ['info', 'version', 'attachment'])->whereNumber('id');

/* Paid payment claims from the Operations HR pay portal. Accounts settles a
   batch over there and pushes it here, so the HR attendance report can show
   what someone claimed in a month beside what they worked. Idempotent on the
   claim reference — a retried push must not double a figure on that report. */
Route::middleware(['client.credentials:sms.hr-pay-claims.write', 'throttle:sms-sync'])
    ->withoutMiddleware('throttle:api')
    ->post('/hr/pay-claims/push', [HrPayClaimSyncController::class, 'store']);

/* Internal vacancies published in the Operations recruitment module, listed
   under HR Portal > Vacancies so staff can find them here. Idempotent on the
   requisition reference — publishing, or a retry, never adds a second row. */
Route::middleware(['client.credentials:sms.hr-vacancies.write', 'throttle:sms-sync'])
    ->withoutMiddleware('throttle:api')
    ->post('/hr/vacancies/push', [HrVacancySyncController::class, 'store']);

// Attach a finalised interview-outcome PDF to an applicant and complete their
// interview task (task_list_id = 7). Called by the LCC Operations app.
Route::middleware(['client.credentials:sms.applicants.write'])
    ->post('/applicants/{applicant}/interview-document', [ApplicantInterviewDocumentSyncController::class, 'store']);

// Temporary diagnostics for Authorization header and token parsing.
Route::get('/users/sync/auth-diagnostic', function (Request $request) {
    $authorizationHeader = $request->headers->get('authorization')
        ?? $request->server('HTTP_AUTHORIZATION')
        ?? $request->server('REDIRECT_HTTP_AUTHORIZATION')
        ?? $request->server('X_FORWARDED_AUTHORIZATION');

    return response()->json([
        'has_authorization_header' => !empty($authorizationHeader),
        'bearer_token_present' => !empty($request->bearerToken()),
        'current_authenticated_user_id' => Auth::id(),
    ]);
    
});

Route::prefix('/v1')->name('api.')->group(function() {    

    

    // Test route to check StudentUser authentication via student guard
    Route::middleware('auth:student-api')->get('/profile', function (Request $request) {
        return $request->user(); // This will be a StudentUser instance
    });
    Route::post('/login', [LoginController::class, 'login']);

    Route::post('auth/google/callback', [APIAuthGoogleSocialiteStudentController::class, 'handleGoogleCallbackAPI']);

    /* Where Stripe sends the app's in-app browser after the card payment page.
       Deliberately outside the token guard: the caller is a browser arriving
       from Stripe, which cannot carry a bearer token. The link names one
       payment attempt by a random token and the result is read from Stripe,
       never from the request. */
    Route::controller(DocumentPaymentReturnController::class)->prefix('student/document-requests/payments')->group(function() {
        Route::get('{token}/return', 'success')->name('user.document-requests.payment.return');
        Route::get('{token}/cancel', 'cancel')->name('user.document-requests.payment.cancel');
    });

    // Protected routes (require Bearer Token)
    Route::middleware('auth.api:student-api')->prefix('student')->group(function() {
        //dashboard works
        Route::controller(ApiDashboardController::class)->group(function() {
            Route::get('dashboard', 'index')->name('user.dashboard');
        });

        Route::controller(ResultController::class)->group(function() {
            Route::get('results', 'index')->name('user.results');
        });

        Route::controller(DoItOnlineController::class)->group(function() {
            Route::get('do-it-online/forms', 'formsList')->name('user.doitonline.forms');
        });

        /*
         * The "Do it online" forms the College now takes in-house.
         *
         * One pair of endpoints per form, because they are different forms and
         * not variations of one: GET hands over what the app cannot know - the
         * student's own record and the lists it must choose from - and POST
         * takes the submission. The app draws its own screens.
         *
         * A submission is stored here and raised as a Service Desk ticket in
         * Operations, which issues the reference the student is emailed. That
         * is the same code the website runs; nothing about it is duplicated.
         */
        Route::prefix('forms')->name('user.forms.')->group(function() {
            Route::controller(CourseChangeFormController::class)->group(function() {
                Route::get('course-change', 'show')->name('course-change.show');
                Route::post('course-change', 'store')->name('course-change.store');
            });

            Route::controller(RegistrationDiscontinuationFormController::class)->group(function() {
                Route::get('registration-discontinuation', 'show')->name('registration-discontinuation.show');
                Route::post('registration-discontinuation', 'store')->name('registration-discontinuation.store');
            });

            Route::controller(RefundFormController::class)->group(function() {
                Route::get('refund-request', 'show')->name('refund-request.show');
                Route::post('refund-request', 'store')->name('refund-request.store');
            });

            Route::controller(AcademicAppealFormController::class)->group(function() {
                Route::get('academic-appeal', 'show')->name('academic-appeal.show');
                Route::post('academic-appeal', 'store')->name('academic-appeal.store');
            });

            Route::controller(ComplaintFormController::class)->group(function() {
                Route::get('complaint', 'show')->name('complaint.show');
                Route::post('complaint', 'store')->name('complaint.store');
            });

            Route::controller(MitigatingCircumstancesFormController::class)->group(function() {
                Route::get('mitigating-circumstances', 'show')->name('mitigating-circumstances.show');
                Route::post('mitigating-circumstances', 'store')->name('mitigating-circumstances.store');
            });

            Route::controller(MitigatingAttendanceFormController::class)->group(function() {
                Route::get('mitigating-attendance', 'show')->name('mitigating-attendance.show');
                Route::post('mitigating-attendance', 'store')->name('mitigating-attendance.store');
            });

            Route::controller(ItReportFormController::class)->group(function() {
                Route::get('it-report', 'show')->name('it-report.show');
                Route::post('it-report', 'store')->name('it-report.store');
            });
        });

        Route::controller(ModuleListController::class)->group(function() {
            Route::get('modules', 'index')->name('user.modules.list');
        });

        Route::controller(PlanDetailsController::class)->group(function() {
            Route::get('plan/{plan}', 'show')->name('user.plan.details');
        });

        Route::controller(ClassRoutineController::class)->group(function() {
            Route::get('class-routine', 'index')->name('user.class.routine');
        });

        Route::controller(PerformanceController::class)->group(function() {
            Route::get('academic-performance', 'index')->name('user.performance');
        });

        Route::controller(StudentProfileController::class)->group(function() {
            Route::get('profile', 'index')->name('user.profile');
        });

        Route::controller(AttendanceExcuseController::class)->group(function() {
            Route::get('attendance-excuses/sessions', 'sessions')->name('user.attendance-excuses.sessions');
            Route::get('attendance-excuses', 'index')->name('user.attendance-excuses');
            Route::post('attendance-excuses', 'store')->name('user.attendance-excuses.store');
            Route::get('attendance-excuses/{excuseId}', 'show')->name('user.attendance-excuses.show');
        });

        Route::controller(DocumentRequestController::class)->prefix('document-requests')->group(function() {
            Route::get('products', 'products')->name('user.document-requests.products');
            Route::get('basket', 'basket')->name('user.document-requests.basket');
            Route::delete('basket', 'clearBasket')->name('user.document-requests.basket.clear');
            Route::post('basket/items', 'addItem')->name('user.document-requests.basket.items.store');
            Route::patch('basket/items/{itemId}', 'updateItem')->name('user.document-requests.basket.items.update');
            Route::delete('basket/items/{itemId}', 'removeItem')->name('user.document-requests.basket.items.destroy');
            Route::get('checkout', 'checkout')->name('user.document-requests.checkout');
        });

        Route::controller(DocumentOrderController::class)->prefix('document-requests')->group(function() {
            Route::get('orders', 'index')->name('user.document-requests.orders');
            Route::post('orders', 'store')->name('user.document-requests.orders.store');
            Route::get('orders/{orderId}', 'show')->name('user.document-requests.orders.show');
            Route::get('orders/{orderId}/invoice', 'invoice')->name('user.document-requests.orders.invoice');
            Route::post('orders/{orderId}/payment', 'startPayment')->name('user.document-requests.orders.payment.start');
            Route::get('orders/{orderId}/payment', 'payment')->name('user.document-requests.orders.payment');
        });

        Route::post('/logout', [LoginController::class, 'logout']);
    });
});
