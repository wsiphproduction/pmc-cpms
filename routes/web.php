<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\ContractorEvaluationController;
use App\Http\Controllers\ContractorFindingController;
use App\Http\Controllers\ContractorFindingPortalController;
use App\Http\Controllers\ContractorPerformanceController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmsSurveyReportController;
use App\Http\Controllers\FileVersionController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\ManualController;
use App\Http\Controllers\MasterDataController;
use App\Http\Controllers\MepeoController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NtpReviewController;
use App\Http\Controllers\ProjectAssessmentController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectHubController;
use App\Http\Controllers\PrintController;
use App\Http\Controllers\ProjectRequestController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RosterBreakController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\SupplierQuotationController;
use App\Http\Controllers\TechnicalFeedbackController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WeeklyStatusController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return redirect()->route('login');
})->name('home');

Route::get('/about', function () {
    return Inertia::render('about');
});

// Supplier quotation portal. Suppliers have no accounts — the unguessable
// portal token in the link is what authorises them, and it scopes every action
// to the single RFQ it belongs to.
Route::prefix('quote/{token}')->group(function () {
    Route::get('/',                        [SupplierQuotationController::class, 'show'])->name('supplier-quote.show');
    Route::post('/',                       [SupplierQuotationController::class, 'store'])->name('supplier-quote.store');
    Route::patch('{quotation}',            [SupplierQuotationController::class, 'update'])->name('supplier-quote.update');
});

// A non-compliance record as the contractor sees it, and their response. As
// with quotations, the unguessable token in the emailed link is the whole of
// the authorisation, scoped to that one record.
Route::prefix('findings/{token}')->group(function () {
    Route::get('/',  [ContractorFindingPortalController::class, 'show'])->name('contractor-finding.show');
    Route::post('/', [ContractorFindingPortalController::class, 'respond'])->middleware('throttle:20,1')->name('contractor-finding.respond');
});

// The approved NTP as the contractor sees it. The vendor has no account, so
// the link mailed to them is a signed URL that expires on its own; the
// signature covers the path only, so it still verifies behind a proxy or a
// sub-path deployment where the host the app sees differs from the public one.
Route::get('ntp/{ntp}/document', [PrintController::class, 'vendorNtp'])
    ->middleware('signed:relative')
    ->name('ntp.vendor-document');

Route::middleware(['auth'])->group(function () {

    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // ── Notifications ────────────────────────────────────────────────────
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('notifications/{notification}/open', [NotificationController::class, 'open'])->name('notifications.open');
    Route::patch('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::patch('notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');

    // ── Impersonation ────────────────────────────────────────────────────
    // Open to any role: the impersonated user is the one signed in when this runs.
    Route::post('impersonate/leave', [ImpersonationController::class, 'leave'])->name('impersonate.leave');

    // ── Account ──────────────────────────────────────────────────────────
    Route::get('account', [AccountController::class, 'edit'])->name('account.edit');
    Route::patch('account/profile', [AccountController::class, 'updateProfile'])->name('account.update-profile');
    Route::put('account/password', [AccountController::class, 'updatePassword'])->name('account.update-password');
    // Move to the person's other account under the same email (another role).
    Route::post('account/switch/{user}', [AccountController::class, 'switchAccount'])->name('account.switch');
    // The first-login guided-tour offer has been answered; don't show it again.
    Route::patch('tour/seen', [AccountController::class, 'markTourSeen'])->name('tour.seen');

    // The text size picked from the top bar's font size control.
    Route::patch('account/font-scale', [AccountController::class, 'updateFontScale'])->name('account.font-scale');

    // ── User Manual ───────────────────────────────────────────────────────
    // The PDFs themselves are static files under public/manuals; this page is
    // the reader, and decides which booklets a given role is offered.
    Route::get('manual', [ManualController::class, 'index'])->name('manual.index');

    // ── Project Requests ──────────────────────────────────────────────────
    Route::resource('requests', ProjectRequestController::class)
        ->parameters(['requests' => 'projectRequest']);

    // The PMD Department Manager naming the engineer, at any point before registration.
    Route::patch('requests/{projectRequest}/engineer', [ProjectRequestController::class, 'assignEngineer'])
        ->name('requests.assign-engineer');

    // Replacing an attachment's file keeps the attachment and adds a version.
    Route::post('requests/{projectRequest}/attachments/{attachment}/replace', [ProjectRequestController::class, 'replaceAttachment'])
        ->name('requests.attachments.replace');

    // Putting one of that attachment's earlier versions back in front.
    Route::post('requests/{projectRequest}/attachments/{attachment}/versions/{version}/restore', [ProjectRequestController::class, 'restoreAttachmentVersion'])
        ->name('requests.attachments.restore');

    Route::get('requests/{projectRequest}/comments',  [CommentController::class, 'index'])->name('comments.index');
    Route::post('requests/{projectRequest}/comments', [CommentController::class, 'store'])->name('comments.store');
    Route::delete('comments/{comment}',               [CommentController::class, 'destroy'])->name('comments.destroy');

    Route::post('requests/{projectRequest}/feedback', [TechnicalFeedbackController::class, 'store'])->name('requests.feedback.store');
    Route::patch('feedback/{technicalFeedback}',      [TechnicalFeedbackController::class, 'update'])->name('requests.feedback.update');
    Route::delete('feedback/{technicalFeedback}',     [TechnicalFeedbackController::class, 'destroy'])->name('requests.feedback.destroy');

    // ── Reports ───────────────────────────────────────────────────────────
    Route::get('reports',                [ReportController::class, 'index'])->name('reports.index');
    Route::get('reports/accomplishment', [ReportController::class, 'accomplishment'])->name('reports.accomplishment');

    // ── NTP Reviews (department-user approval of NTPs) ─────────────────────
    Route::get('ntp-reviews',                 [NtpReviewController::class, 'index'])->name('ntp-reviews.index');
    Route::patch('ntp-reviews/{ntp}/approve', [NtpReviewController::class, 'approve'])->name('ntp-reviews.approve');
    Route::patch('ntp-reviews/{ntp}/reject',  [NtpReviewController::class, 'reject'])->name('ntp-reviews.reject');

    // ── For Approval portal (PMD Asst/Dept Manager, Division Manager) ──────
    // Admins are included so the flow stays administrable, though they hold no
    // queue of their own — the portal lists what the signed-in role is awaiting.
    Route::middleware(['role:pmd_asst_manager|pmd_dept_manager|division_manager|admin'])->group(function () {
        Route::get('approvals', [ApprovalController::class, 'index'])->name('approvals.index');
        Route::patch('approvals/requests/{projectRequest}/approve', [ApprovalController::class, 'approveRequest'])->name('approvals.requests.approve');
        Route::patch('approvals/requests/{projectRequest}/reject',  [ApprovalController::class, 'rejectRequest'])->name('approvals.requests.reject');
        Route::patch('approvals/ntps/{ntp}/approve',                [ApprovalController::class, 'approveNtp'])->name('approvals.ntps.approve');
        Route::patch('approvals/ntps/{ntp}/reject',                 [ApprovalController::class, 'rejectNtp'])->name('approvals.ntps.reject');
    });

    // ── Roster Break (a PMD or Department Manager names an OIC while away) ──
    Route::middleware(['role:pmd_dept_manager|pmd_asst_manager|requestor'])->group(function () {
        Route::get('roster-break',                  [RosterBreakController::class, 'index'])->name('roster-break.index');
        Route::post('roster-break',                 [RosterBreakController::class, 'store'])->name('roster-break.store');
        Route::put('roster-break/{rosterBreak}',    [RosterBreakController::class, 'update'])->name('roster-break.update');
        Route::delete('roster-break/{rosterBreak}', [RosterBreakController::class, 'destroy'])->name('roster-break.destroy');
    });

    // Project Management
    Route::get('projects/{project}/status', [ProjectController::class, 'status'])->name('projects.status');
    Route::patch('projects/{project}/status', [ProjectController::class, 'updateStatus'])->name('projects.update-status');
    Route::post('projects/{project}/completion', [ProjectController::class, 'saveCompletion'])
        ->middleware('can:update,project')->name('projects.completion.save');

    foreach (ProjectController::hubSections() as $section) {
        Route::get("projects/{project}/hub/{$section}", [ProjectController::class, 'hub'])
            ->defaults('section', $section)
            ->middleware('can:view,project')
            ->name("projects.hub.{$section}");
    }

    // Printed PMD forms, rendered server-side to PDF and previewed in a new tab.
    // Read-only, so they follow the hub's view permission rather than its edit one.
    Route::middleware('can:view,project')->group(function () {
        Route::get('projects/{project}/print/rfq/{rfq}', [PrintController::class, 'rfq'])->name('print.rfq');
        Route::get('projects/{project}/print/ntp/{ntp}', [PrintController::class, 'ntp'])->name('print.ntp');
        Route::get('projects/{project}/print/acceptance', [PrintController::class, 'acceptance'])->name('print.acceptance');
        Route::get('projects/{project}/print/completion-summary', [PrintController::class, 'completionSummary'])->name('print.completion-summary');

        // Contractor Performance Evaluation forms A–H: one evaluation filled
        // in (all, the summary, or one form), or blank for scoring on paper.
        Route::get('projects/{project}/print/evaluations/blank/{category?}', [PrintController::class, 'blankEvaluationForms'])->name('print.evaluation.blank');
        Route::get('projects/{project}/print/evaluations/{evaluation}', [PrintController::class, 'evaluation'])->name('print.evaluation');
        Route::get('projects/{project}/print/evaluations/{evaluation}/summary', [PrintController::class, 'evaluationSummary'])->name('print.evaluation.summary');
        Route::get('projects/{project}/print/evaluations/{evaluation}/{category}', [PrintController::class, 'evaluationForm'])->name('print.evaluation.form');
    });

    // Replacing the file on any project record — the slot names which module.
    Route::post('projects/{project}/files/{slot}/{id}/replace', [FileVersionController::class, 'replace'])
        ->middleware('can:update,project')
        ->name('files.replace');

    // Putting one of that file's earlier versions back in front.
    Route::post('projects/{project}/files/{slot}/{id}/versions/{version}/restore', [FileVersionController::class, 'restore'])
        ->middleware('can:update,project')
        ->name('files.restore');

    // Hub CRUD routes
    Route::prefix('projects/{project}/hub')->middleware('can:update,project')->group(function () {
        // RFQ
        Route::post('rfq',                     [ProjectHubController::class, 'storeRfq'])->name('hub.rfq.store');
        Route::patch('rfq/{rfq}',              [ProjectHubController::class, 'updateRfq'])->name('hub.rfq.update');
        Route::patch('rfq/{rfq}/status',       [ProjectHubController::class, 'updateRfqStatus'])->name('hub.rfq.update-status');
        Route::delete('rfq/{rfq}',             [ProjectHubController::class, 'destroyRfq'])->name('hub.rfq.destroy');
        Route::post('rfq/{rfq}/resend',        [ProjectHubController::class, 'resendRfq'])->name('hub.rfq.resend');
        // Quotations: a vendor may offer several against one RFQ, one of which is final.
        Route::post('rfq/{rfq}/quotations',                        [ProjectHubController::class, 'storeRfqQuotation'])->name('hub.rfq.quotations.store');
        Route::patch('rfq/{rfq}/quotations/{quotation}',           [ProjectHubController::class, 'updateRfqQuotation'])->name('hub.rfq.quotations.update');
        Route::patch('rfq/{rfq}/quotations/{quotation}/final',     [ProjectHubController::class, 'setFinalRfqQuotation'])->name('hub.rfq.quotations.final');
        Route::patch('rfq/{rfq}/quotations/{quotation}/received',  [ProjectHubController::class, 'receiveRfqQuotation'])->name('hub.rfq.quotations.received');
        Route::delete('rfq/{rfq}/quotations/{quotation}',          [ProjectHubController::class, 'destroyRfqQuotation'])->name('hub.rfq.quotations.destroy');
        // NTP
        Route::post('ntp',                     [ProjectHubController::class, 'storeNtp'])->name('hub.ntp.store');
        Route::post('ntp/{ntp}/send',          [ProjectHubController::class, 'sendNtp'])->name('hub.ntp.send');
        Route::delete('ntp/{ntp}',             [ProjectHubController::class, 'destroyNtp'])->name('hub.ntp.destroy');

        Route::put('signatories',              [ProjectHubController::class, 'updateNtpSignatories'])->name('hub.signatories.update');
        // Permits
        Route::post('permits',                 [ProjectHubController::class, 'storePermit'])->name('hub.permits.store');
        Route::delete('permits/{permit}',      [ProjectHubController::class, 'destroyPermit'])->name('hub.permits.destroy');
        // Variation Orders
        Route::post('vof',                     [ProjectHubController::class, 'storeVof'])->name('hub.vof.store');
        Route::patch('vof/{vof}',              [ProjectHubController::class, 'updateVof'])->name('hub.vof.update');
        Route::patch('vof/{vof}/status',       [ProjectHubController::class, 'updateVofStatus'])->name('hub.vof.update-status');
        Route::delete('vof/{vof}',             [ProjectHubController::class, 'destroyVof'])->name('hub.vof.destroy');
        // Quality Docs
        Route::post('contract',                [ProjectHubController::class, 'storeContract'])->name('hub.contract.store');
        Route::delete('contract/{contract}',   [ProjectHubController::class, 'destroyContract'])->name('hub.contract.destroy');

        Route::post('ems-register',            [ProjectHubController::class, 'storeEmsRegister'])->name('hub.ems-register.store');
        Route::delete('ems-register/{entry}',  [ProjectHubController::class, 'destroyEmsRegister'])->name('hub.ems-register.destroy');

        // Document-register sections (SOW, BOQ, as-built…) share these two.
        Route::post('docs/{section}',          [ProjectHubController::class, 'storeDocument'])->name('hub.docs.store');
        Route::delete('docs/{document}',       [ProjectHubController::class, 'destroyDocument'])->name('hub.docs.destroy');

        Route::post('qpp',                     [ProjectHubController::class, 'storeQpp'])->name('hub.qpp.store');
        Route::delete('qpp/{qpp}',             [ProjectHubController::class, 'destroyQpp'])->name('hub.qpp.destroy');
        // MTR
        Route::post('mtr',                     [ProjectHubController::class, 'storeMtr'])->name('hub.mtr.store');
        Route::delete('mtr/{mtr}',             [ProjectHubController::class, 'destroyMtr'])->name('hub.mtr.destroy');
        // Minutes of the Meeting
        Route::post('mom',                     [ProjectHubController::class, 'storeMinutes'])->name('hub.mom.store');
        Route::delete('mom/{minutes}',         [ProjectHubController::class, 'destroyMinutes'])->name('hub.mom.destroy');
        // Photos
        Route::post('photos',                  [ProjectHubController::class, 'storePhotos'])->name('hub.photos.store');
        Route::delete('photos/{album}',        [ProjectHubController::class, 'destroyPhotoAlbum'])->name('hub.photos.destroy');
        Route::delete('photos/{album}/{photo}', [ProjectHubController::class, 'destroyPhoto'])->name('hub.photos.destroy-photo');
        // Billing (RFP)
        Route::post('rfp',                     [ProjectHubController::class, 'storeBilling'])->name('hub.rfp.store');
        Route::patch('rfp/{billing}',          [ProjectHubController::class, 'updateBilling'])->name('hub.rfp.update');
        Route::delete('rfp/{billing}',         [ProjectHubController::class, 'destroyBilling'])->name('hub.rfp.destroy');
        // IOC / ACR
        Route::post('ioc',                     [ProjectHubController::class, 'storeIoc'])->name('hub.ioc.store');
        Route::patch('ioc/{ioc}',              [ProjectHubController::class, 'updateIoc'])->name('hub.ioc.update');
        Route::delete('ioc/{ioc}',             [ProjectHubController::class, 'destroyIoc'])->name('hub.ioc.destroy');
        // PSR
        Route::post('psr',                     [ProjectHubController::class, 'storePsr'])->name('hub.psr.store');
        Route::post('psr/import',              [ProjectHubController::class, 'importPsr'])->name('hub.psr.import');
        Route::get('psr/template',             [ProjectHubController::class, 'psrTemplate'])->name('hub.psr.template');
        Route::delete('psr/{psr}',             [ProjectHubController::class, 'destroyPsr'])->name('hub.psr.destroy');
        // Todo
        Route::post('todo',                    [ProjectHubController::class, 'storeTodo'])->name('hub.todo.store');
        Route::patch('todo/{task}/toggle',     [ProjectHubController::class, 'toggleTodo'])->name('hub.todo.toggle');
        Route::delete('todo/{task}',           [ProjectHubController::class, 'destroyTodo'])->name('hub.todo.destroy');
    });

    // EMS Survey Reports are raised by the project's assigned engineer — the
    // one who registered it or its named project manager — which is narrower
    // than the general hub-edit permission.
    Route::prefix('projects/{project}/hub/ems')->middleware('can:manageEmsReports,project')->group(function () {
        Route::post('/',               [EmsSurveyReportController::class, 'store'])->name('hub.ems.store');
        Route::patch('{report}',       [EmsSurveyReportController::class, 'update'])->name('hub.ems.update');
        Route::post('{report}/send',   [EmsSurveyReportController::class, 'send'])->name('hub.ems.send');
        Route::delete('{report}',      [EmsSurveyReportController::class, 'destroy'])->name('hub.ems.destroy');
    });

    // Signed by the MEPEO Manager from the MEPEO page and by the PMD managers
    // from For Approval; the flow checks the signer is the one waited on.
    Route::get('ems-reports/{report}/print',     [EmsSurveyReportController::class, 'print'])->name('ems.print');
    Route::patch('ems-reports/{report}/approve', [EmsSurveyReportController::class, 'approve'])->name('ems.approve');
    Route::patch('ems-reports/{report}/return',  [EmsSurveyReportController::class, 'returnForRevision'])->name('ems.return');

    // Contractor Performance Evaluation (hub group G): raised and rated by
    // whoever may edit the project's hub; signed by the PMD Assistant Manager
    // and PMD Department Manager — the controller checks the signer is the
    // one the chain waits on.
    Route::prefix('projects/{project}/hub/evaluations')->middleware('can:update,project')->group(function () {
        Route::post('/',                                [ContractorEvaluationController::class, 'store'])->name('hub.evaluations.store');
        Route::patch('{evaluation}',                    [ContractorEvaluationController::class, 'update'])->name('hub.evaluations.update');
        Route::post('{evaluation}/categories/{category}', [ContractorEvaluationController::class, 'saveCategory'])->name('hub.evaluations.category');
        Route::post('{evaluation}/submit',              [ContractorEvaluationController::class, 'submit'])->name('hub.evaluations.submit');
        Route::delete('{evaluation}',                   [ContractorEvaluationController::class, 'destroy'])->name('hub.evaluations.destroy');
    });

    // Hub documents with an electronic approver process (safety, geological,
    // billing validation, completion certificates). Prepared by whoever may
    // edit the hub; signed by the roles each type's chain names.
    Route::prefix('projects/{project}/hub/assessments')->middleware('can:update,project')->group(function () {
        Route::post('{type}',                    [ProjectAssessmentController::class, 'store'])->name('hub.assessments.store')
            ->where('type', 'safety-risk|geological|billing-validation|acceptance|completion-summary');
        Route::post('item/{assessment}',         [ProjectAssessmentController::class, 'update'])->name('hub.assessments.update');
        Route::post('item/{assessment}/submit',  [ProjectAssessmentController::class, 'submit'])->name('hub.assessments.submit');
        Route::delete('item/{assessment}',       [ProjectAssessmentController::class, 'destroy'])->name('hub.assessments.destroy');
    });
    Route::patch('assessments/{assessment}/approve', [ProjectAssessmentController::class, 'approve'])->name('assessments.approve');
    Route::patch('assessments/{assessment}/return',  [ProjectAssessmentController::class, 'returnForRevision'])->name('assessments.return');

    // Non-compliance records (hub group G), kept by whoever may edit the hub.
    // Updates are POSTs so they can carry files.
    Route::prefix('projects/{project}/hub/ncr')->middleware('can:update,project')->group(function () {
        Route::post('/',                  [ContractorFindingController::class, 'store'])->name('hub.ncr.store');
        Route::post('{finding}',          [ContractorFindingController::class, 'update'])->name('hub.ncr.update');
        Route::post('{finding}/send',     [ContractorFindingController::class, 'send'])->name('hub.ncr.send');
        Route::post('{finding}/response', [ContractorFindingController::class, 'recordResponse'])->name('hub.ncr.response');
        Route::post('{finding}/close',    [ContractorFindingController::class, 'close'])->name('hub.ncr.close');
        Route::post('{finding}/reopen',   [ContractorFindingController::class, 'reopen'])->name('hub.ncr.reopen');
        Route::delete('{finding}',        [ContractorFindingController::class, 'destroy'])->name('hub.ncr.destroy');
    });
    // Contractor-level consolidation: ranking, profiles and reports, for PMD
    // and management. Department users and MEPEO do not see contractor ratings.
    Route::middleware(['role:approver|assistant_manager|pmd_asst_manager|pmd_dept_manager|division_manager|admin'])->group(function () {
        Route::get('contractor-performance',            [ContractorPerformanceController::class, 'index'])->name('contractor-performance.index');
        Route::get('contractor-performance/contractor', [ContractorPerformanceController::class, 'show'])->name('contractor-performance.show');
        Route::get('contractor-performance/findings',   [ContractorPerformanceController::class, 'findings'])->name('contractor-performance.findings');
        Route::get('contractor-performance/export',     [ContractorPerformanceController::class, 'export'])->name('contractor-performance.export');
    });
    Route::patch('contractor-evaluations/{evaluation}/approve', [ContractorEvaluationController::class, 'approve'])->name('evaluations.approve');
    Route::patch('contractor-evaluations/{evaluation}/return',  [ContractorEvaluationController::class, 'returnForRevision'])->name('evaluations.return');

    // ── MEPEO (the environmental office's own page) ───────────────────────
    Route::middleware(['role:mepeo_rep|mepeo_manager|admin'])->group(function () {
        Route::get('mepeo',                          [MepeoController::class, 'index'])->name('mepeo.index');
        Route::get('mepeo/reports/{report}',         [MepeoController::class, 'show'])->name('mepeo.reports.show');
        Route::patch('mepeo/reports/{report}',       [MepeoController::class, 'update'])->name('mepeo.reports.update');
        Route::post('mepeo/reports/{report}/submit', [MepeoController::class, 'submit'])->name('mepeo.reports.submit');
    });

    // Billing status is editable by the assigned project manager or the
    // engineer who created the project — a different (and broader) set than the
    // general hub-edit (can:update) permission, so it lives outside that group.
    Route::patch('projects/{project}/hub/rfp/{billing}/status', [ProjectHubController::class, 'updateBillingStatus'])
        ->middleware('can:manageBillingStatus,project')
        ->name('hub.rfp.update-status');

    Route::resource('projects', ProjectController::class);

    // ── Weekly Status (engineers file across all the projects they handle) ──
    Route::middleware(['role:approver|assistant_manager|admin'])->group(function () {
        Route::get('weekly-status',                    [WeeklyStatusController::class, 'index'])->name('weekly-status.index');
        Route::get('weekly-status/template',           [WeeklyStatusController::class, 'template'])->name('weekly-status.template');
        Route::post('weekly-status/import',            [WeeklyStatusController::class, 'import'])->name('weekly-status.import');
        Route::post('weekly-status',                   [WeeklyStatusController::class, 'store'])->name('weekly-status.store');
        // Reached via a POST carrying _method=put, so the revision can attach a PDF.
        Route::put('weekly-status/{report}',           [WeeklyStatusController::class, 'update'])->name('weekly-status.update');
        Route::delete('weekly-status/{report}',        [WeeklyStatusController::class, 'destroy'])->name('weekly-status.destroy');
    });

    Route::middleware(['role:approver|assistant_manager|admin'])->group(function () {
        // ── Users (admin only) ────────────────────────────────────────────────
        Route::middleware(['role:admin'])->group(function () {
            Route::get('users', [UserController::class, 'index'])->name('users.index');
            Route::post('users', [UserController::class, 'store'])->name('users.store');
            Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
            Route::patch('users/{user}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset-password');
            Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
            Route::patch('users/{id}/restore', [UserController::class, 'restore'])->name('users.restore');
            Route::delete('users/{id}/force-delete', [UserController::class, 'forceDelete'])->name('users.force-delete');
            // Further limited to the IT support account inside the controller.
            Route::post('users/{user}/impersonate', [ImpersonationController::class, 'start'])->name('users.impersonate');
        });

    });

    // ── Master Data (not project engineers: they use it, but don't maintain it)
    Route::middleware(['role:assistant_manager|admin'])->group(function () {
        Route::get('master-data', [MasterDataController::class, 'index'])->name('master.index');

        // Generic active/inactive toggle for any master resource ({type} = slug).
        Route::patch('master/{type}/{id}/toggle', [MasterDataController::class, 'toggleActive'])->name('master.toggle');

        // Job Types
        Route::post('master/job-types',           [MasterDataController::class, 'storeJobType'])->name('master.job-types.store');
        Route::put('master/job-types/{jobType}',  [MasterDataController::class, 'updateJobType'])->name('master.job-types.update');
        Route::delete('master/job-types/{jobType}', [MasterDataController::class, 'destroyJobType'])->name('master.job-types.destroy');

        // Job Locations
        Route::post('master/job-locations',                [MasterDataController::class, 'storeJobLocation'])->name('master.job-locations.store');
        Route::put('master/job-locations/{jobLocation}',   [MasterDataController::class, 'updateJobLocation'])->name('master.job-locations.update');
        Route::delete('master/job-locations/{jobLocation}', [MasterDataController::class, 'destroyJobLocation'])->name('master.job-locations.destroy');

        // Cost Codes
        Route::post('master/cost-codes/import',       [MasterDataController::class, 'importCostCodes'])->name('master.cost-codes.import');
        Route::post('master/cost-codes',              [MasterDataController::class, 'storeCostCode'])->name('master.cost-codes.store');
        Route::put('master/cost-codes/{costCode}',    [MasterDataController::class, 'updateCostCode'])->name('master.cost-codes.update');
        Route::delete('master/cost-codes/{costCode}', [MasterDataController::class, 'destroyCostCode'])->name('master.cost-codes.destroy');

        // Sites
        Route::post('master/sites',          [MasterDataController::class, 'storeSite'])->name('master.sites.store');
        Route::put('master/sites/{site}',    [MasterDataController::class, 'updateSite'])->name('master.sites.update');
        Route::delete('master/sites/{site}', [MasterDataController::class, 'destroySite'])->name('master.sites.destroy');

        // Classes
        Route::post('master/classes',                    [MasterDataController::class, 'storeClass'])->name('master.classes.store');
        Route::put('master/classes/{masterClass}',       [MasterDataController::class, 'updateClass'])->name('master.classes.update');
        Route::delete('master/classes/{masterClass}',    [MasterDataController::class, 'destroyClass'])->name('master.classes.destroy');

        // Priorities
        Route::post('master/priorities',              [MasterDataController::class, 'storePriority'])->name('master.priorities.store');
        Route::put('master/priorities/{priority}',    [MasterDataController::class, 'updatePriority'])->name('master.priorities.update');
        Route::delete('master/priorities/{priority}', [MasterDataController::class, 'destroyPriority'])->name('master.priorities.destroy');

        // Statuses
        Route::post('master/statuses',                    [MasterDataController::class, 'storeStatus'])->name('master.statuses.store');
        Route::put('master/statuses/{masterStatus}',      [MasterDataController::class, 'updateStatus'])->name('master.statuses.update');
        Route::delete('master/statuses/{masterStatus}',   [MasterDataController::class, 'destroyStatus'])->name('master.statuses.destroy');

        // Departments
        Route::post('master/departments',                [MasterDataController::class, 'storeDepartment'])->name('master.departments.store');
        Route::put('master/departments/{department}',    [MasterDataController::class, 'updateDepartment'])->name('master.departments.update');
        Route::delete('master/departments/{department}', [MasterDataController::class, 'destroyDepartment'])->name('master.departments.destroy');

        // Divisions
        Route::post('master/divisions',              [MasterDataController::class, 'storeDivision'])->name('master.divisions.store');
        Route::put('master/divisions/{division}',    [MasterDataController::class, 'updateDivision'])->name('master.divisions.update');
        Route::delete('master/divisions/{division}', [MasterDataController::class, 'destroyDivision'])->name('master.divisions.destroy');

        // Categories
        Route::post('master/categories',              [MasterDataController::class, 'storeCategory'])->name('master.categories.store');
        Route::put('master/categories/{category}',    [MasterDataController::class, 'updateCategory'])->name('master.categories.update');
        Route::delete('master/categories/{category}', [MasterDataController::class, 'destroyCategory'])->name('master.categories.destroy');

        // Service Types
        Route::post('master/service-types',                [MasterDataController::class, 'storeServiceType'])->name('master.service-types.store');
        Route::put('master/service-types/{serviceType}',    [MasterDataController::class, 'updateServiceType'])->name('master.service-types.update');
        Route::delete('master/service-types/{serviceType}', [MasterDataController::class, 'destroyServiceType'])->name('master.service-types.destroy');

        // Work Forces
        Route::post('master/work-forces',              [MasterDataController::class, 'storeWorkForce'])->name('master.work-forces.store');
        Route::put('master/work-forces/{workForce}',    [MasterDataController::class, 'updateWorkForce'])->name('master.work-forces.update');
        Route::delete('master/work-forces/{workForce}', [MasterDataController::class, 'destroyWorkForce'])->name('master.work-forces.destroy');

        // Structures
        Route::post('master/structures',              [MasterDataController::class, 'storeStructure'])->name('master.structures.store');
        Route::put('master/structures/{structure}',    [MasterDataController::class, 'updateStructure'])->name('master.structures.update');
        Route::delete('master/structures/{structure}', [MasterDataController::class, 'destroyStructure'])->name('master.structures.destroy');

        // Suppliers
        Route::post('master/holidays/load-regular',  [MasterDataController::class, 'loadRegularHolidays'])->name('master.holidays.load-regular');
        Route::post('master/holidays',               [MasterDataController::class, 'storeHoliday'])->name('master.holidays.store');
        Route::put('master/holidays/{holiday}',      [MasterDataController::class, 'updateHoliday'])->name('master.holidays.update');
        Route::delete('master/holidays/{holiday}',   [MasterDataController::class, 'destroyHoliday'])->name('master.holidays.destroy');

        Route::get('master/suppliers/search',        [MasterDataController::class, 'searchSuppliers'])->name('master.suppliers.search');
        Route::post('master/suppliers/import',       [MasterDataController::class, 'importSuppliers'])->name('master.suppliers.import');
        Route::post('master/suppliers',              [MasterDataController::class, 'storeSupplier'])->name('master.suppliers.store');
        Route::put('master/suppliers/{supplier}',    [MasterDataController::class, 'updateSupplier'])->name('master.suppliers.update');
        Route::delete('master/suppliers/{supplier}', [MasterDataController::class, 'destroySupplier'])->name('master.suppliers.destroy');
    });

    // ── System Settings (admin only) ────────────────────────────────────────
    Route::middleware(['role:admin'])->group(function () {
        Route::get('system-settings', [SettingController::class, 'index'])->name('system-settings.index');
        Route::patch('system-settings', [SettingController::class, 'update'])->name('system-settings.update');
    });

});

require __DIR__ . '/settings.php';
require __DIR__ . '/auth.php';
