<?php

use Illuminate\Support\Facades\Route;

use App\Modules\Authentication\Controllers\AuthController;
use App\Modules\Authentication\Controllers\GoogleAuthController;
use App\Modules\ReferenceData\Controllers\GeographyController;
use App\Modules\ReferenceData\Controllers\PollingUnitSubmissionController;
use App\Modules\Results\Controllers\ElectionResultController;
use App\Modules\Incidents\Controllers\IncidentController;
use App\Modules\Observers\Controllers\CheckInController;
use App\Modules\Observers\Controllers\LocationController;
use App\Modules\Assignments\Controllers\AssignmentController;
use App\Modules\Users\Controllers\UserController;
use App\Modules\GIS\Controllers\GISController;
use App\Modules\Reports\Controllers\ReportController;
use App\Modules\Notifications\Controllers\NotificationController;
use App\Modules\Audit\Controllers\AuditController;
use App\Modules\Roles\Controllers\RoleController;
use App\Modules\Roles\Controllers\PermissionController;
use App\Modules\Dashboard\Controllers\DashboardController;
use App\Modules\Inbox\Controllers\InboxController;
use App\Modules\Elections\Controllers\ElectionScheduleController;
use App\Modules\Elections\Controllers\ElectionBallotController;
use App\Modules\Elections\Controllers\StateElectionController;
use App\Modules\Elections\Controllers\StateElectionRegistrationController;
use App\Modules\Elections\Controllers\SuperAdminElectionController;
use App\Modules\Authentication\Controllers\StateAdminInvitationController;
use App\Modules\Authentication\Controllers\StateScopeController;

/*
|--------------------------------------------------------------------------
| API Routes - Election Intelligence Platform
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    // ── Public ───────────────────────────────────────────────────────
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/google', [GoogleAuthController::class, 'login']);
    Route::post('/auth/accept-state-admin-invitation', [StateAdminInvitationController::class, 'accept']);
    Route::get('/geography/states',      [GeographyController::class, 'states']);
    Route::get('/geography/categories',  [GeographyController::class, 'categories']);
    Route::match(['get', 'post'], '/system/sync', [\App\Http\Controllers\SystemMaintenanceController::class, 'sync']);

    // ── Protected ────────────────────────────────────────────────────
    Route::middleware(['auth:sanctum', 'device.bind', \App\Modules\Authentication\Middleware\SetPermissionsTeam::class, 'active.state'])->group(function () {

        // Auth
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/change-initial-password', [AuthController::class, 'changeInitialPassword']);

        // Multi-state scope (which states a master admin may operate)
        Route::get('/auth/state-scopes', [StateScopeController::class, 'index']);
        Route::patch('/auth/state-scopes/active', [StateScopeController::class, 'setActive']);

        // Geography (state-scoped)
        Route::prefix('geography')->group(function () {
            Route::get('/lgas',                  [GeographyController::class, 'lgas']);
            Route::get('/wards',                 [GeographyController::class, 'wards']);
            Route::get('/polling-units/stats',   [GeographyController::class, 'stats']);
            Route::get('/polling-units',         [GeographyController::class, 'pollingUnits']);
            Route::post('/polling-units/{id}/register', [GeographyController::class, 'register']);
        });

        // Polling unit public/authenticated image
        Route::get('/polling-units/{id}/image', [GeographyController::class, 'image']);

        // Incidents
        Route::prefix('incidents')->group(function () {
            Route::get('/',        [IncidentController::class, 'index']);
            Route::post('/report', [IncidentController::class, 'store']);
            Route::post('/media',  [IncidentController::class, 'uploadMedia']);
            Route::get('/{id}/media/{mediaId}', [IncidentController::class, 'showMedia'])->name('incidents.media.show');
            Route::get('/{id}',    [IncidentController::class, 'show']);
        });

        // Observers
        Route::prefix('observers')->group(function () {
            Route::post('/check-in', [CheckInController::class, 'store']);
            Route::post('/location', [LocationController::class, 'store']);
        });

        // Polling unit location submissions (observer capture → admin review)
        Route::prefix('polling-units/submissions')->group(function () {
            Route::get('/mine',             [PollingUnitSubmissionController::class, 'mine']);
            Route::get('/',                 [PollingUnitSubmissionController::class, 'index']);
            Route::post('/',                [PollingUnitSubmissionController::class, 'store']);
            Route::get('/{id}/photos/{photoId}', [PollingUnitSubmissionController::class, 'photo']);
            Route::post('/{id}/approve',    [PollingUnitSubmissionController::class, 'approve']);
            Route::post('/{id}/reject',     [PollingUnitSubmissionController::class, 'reject']);
        });

        // EC08 election results (observer capture → state reviewer verification + accumulation)
        Route::prefix('election-results')->group(function () {
            Route::get('/mine',                 [ElectionResultController::class, 'mine']);
            Route::get('/ballot',               [ElectionResultController::class, 'ballot']);
            Route::get('/',                     [ElectionResultController::class, 'index']);
            Route::post('/',                    [ElectionResultController::class, 'store']);
            Route::get('/{id}/photos/{photoId}', [ElectionResultController::class, 'photo']);
            Route::post('/{id}/verify',         [ElectionResultController::class, 'verify']);
            Route::post('/{id}/reject',         [ElectionResultController::class, 'reject']);
        });

        // Assignments
        Route::prefix('assignments')->group(function () {
            Route::get('/mine',    [AssignmentController::class, 'mine']);
            Route::get('/drilldown', [AssignmentController::class, 'drilldown']);
            Route::get('/',        [AssignmentController::class, 'index']);
            Route::post('/',       [AssignmentController::class, 'store']);
            Route::post('/bulk',   [AssignmentController::class, 'bulk']);
            Route::post('/{id}/respond', [AssignmentController::class, 'respond']);
            Route::delete('/{id}', [AssignmentController::class, 'destroy']);
        });

        // Users
        Route::prefix('users')->group(function () {
            Route::get('/',                  [UserController::class, 'index']);
            Route::post('/',                 [UserController::class, 'store']);
            Route::get('/{id}',              [UserController::class, 'show']);
            Route::put('/{id}',              [UserController::class, 'update']);
            Route::delete('/{id}',           [UserController::class, 'destroy']);
            Route::post('/{id}/suspend',     [UserController::class, 'suspend']);
            Route::post('/{id}/assign-role', [UserController::class, 'assignRole']);
        });

        // Roles & Permissions
        Route::prefix('roles')->group(function () {
            Route::get('/',        [RoleController::class, 'index']);
            Route::post('/',       [RoleController::class, 'store']);
            Route::get('/{id}',    [RoleController::class, 'show']);
            Route::put('/{id}',    [RoleController::class, 'update']);
            Route::delete('/{id}', [RoleController::class, 'destroy']);
        });
        Route::get('/permissions', [PermissionController::class, 'index']);

        // Dashboard
        Route::prefix('dashboard')->group(function () {
            Route::get('/metrics',        [DashboardController::class, 'metrics']);
            Route::get('/incidents',      [DashboardController::class, 'incidents']);
            Route::get('/activity',       [DashboardController::class, 'activity']);
            Route::get('/activity-chart', [DashboardController::class, 'activityChart']);
            Route::get('/status',         [DashboardController::class, 'status']);
        });

        // GIS
        Route::prefix('gis')->group(function () {
            Route::get('/polling-units', [GISController::class, 'pollingUnits']);
            Route::get('/observers',     [GISController::class, 'observers']);
            Route::get('/incidents',     [GISController::class, 'incidents']);
        });

        // Reports
        Route::prefix('reports')->group(function () {
            Route::get('/incidents', [ReportController::class, 'incidents']);
            Route::get('/observers', [ReportController::class, 'observers']);
            Route::get('/summary',   [ReportController::class, 'summary']);
        });

        // Inbox (tenant-scoped notifications)
        Route::prefix('inbox')->group(function () {
            Route::get('/',              [InboxController::class, 'index']);
            Route::post('/read-all',     [InboxController::class, 'markAllRead']);
            Route::post('/{id}/read',    [InboxController::class, 'markRead']);
            Route::delete('/{id}',       [InboxController::class, 'destroy']);
        });

        // Elections
        Route::get('/elections/upcoming', [ElectionScheduleController::class, 'upcoming']);
        Route::get('/elections/history', [ElectionScheduleController::class, 'history']);
        Route::get('/elections/catalog', [SuperAdminElectionController::class, 'catalog']);
        Route::get('/elections/schedules', [SuperAdminElectionController::class, 'schedules']);
        Route::post('/elections/schedules', [SuperAdminElectionController::class, 'storeSchedule']);
        Route::get('/elections/admin-options', [SuperAdminElectionController::class, 'options']);
        Route::post('/elections/organisation-deployments', [SuperAdminElectionController::class, 'storeOrganisationDeployment']);
        Route::get('/elections/state-admin-invitations', [SuperAdminElectionController::class, 'invitations']);
        Route::post('/elections/state-admin-invitations', [SuperAdminElectionController::class, 'storeInvitation']);
        Route::post('/elections/state-admins', [SuperAdminElectionController::class, 'provisionStateAdmin']);
        Route::post('/elections/state-admin-invitations/{id}/resend', [SuperAdminElectionController::class, 'resendInvitation']);

        // Election ballots (which parties contest a schedule) — platform superadmin
        Route::get('/elections/parties', [ElectionBallotController::class, 'parties']);
        Route::get('/elections/schedules/{id}/ballot', [ElectionBallotController::class, 'show']);
        Route::put('/elections/schedules/{id}/ballot', [ElectionBallotController::class, 'update']);

        // State elections (state master admin / state admin own their state's schedules)
        Route::prefix('state-elections')->group(function () {
            // Self-registration: the state admin creates their own elections
            // directly — no platform approval and no verify gate.
            Route::get('/registration-options', [StateElectionRegistrationController::class, 'options']);
            Route::post('/register', [StateElectionRegistrationController::class, 'register']);
            Route::get('/registrations', [StateElectionRegistrationController::class, 'index']);
            Route::patch('/registrations/{id}', [StateElectionRegistrationController::class, 'update']);
            Route::delete('/registrations/{id}', [StateElectionRegistrationController::class, 'destroy']);

            Route::get('/schedules',  [StateElectionController::class, 'schedules']);
            Route::get('/{id}/scope', [StateElectionController::class, 'scope']);
            Route::post('/{id}/verify', [StateElectionController::class, 'verify']);
        });

        // Notifications
        Route::prefix('notifications')->group(function () {
            Route::get('/',           [NotificationController::class, 'index']);
            Route::post('/{id}/read', [NotificationController::class, 'markRead']);
        });

        // Audit (super-admin only)
        Route::get('/audit/logs', [AuditController::class, 'index']);

    });

});
