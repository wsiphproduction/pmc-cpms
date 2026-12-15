<?php

namespace App\Http\Controllers;

use App\Models\ContractorEvaluation;
use App\Models\Project;
use App\Models\ProjectNtp;
use App\Models\ProjectRfq;
use App\Models\Setting;
use App\Models\User;
use App\Support\ContractorEvaluationScoring as Scoring;
use App\Support\PdfRenderer;
use Illuminate\Http\Response;

/**
 * Renders the controlled PMD forms as PDFs for preview in a new tab.
 *
 * The forms are built here from the record rather than from HTML the browser
 * sends up: a printed NTP carries approval stamps, and only the server may
 * decide what those say. Access is gated the same way the hub is.
 */
class PrintController extends Controller
{
    public function __construct(private readonly PdfRenderer $pdf) {}

    /** Request for Quotation — PMD-PRJ-FRM-03. */
    public function rfq(Project $project, ProjectRfq $rfq): Response
    {
        abort_unless((int) $rfq->project_id === (int) $project->id, 404);

        $rfq->load('items');

        return $this->pdf->stream('print.rfq', [
            'project'      => $project,
            'rfq'          => $rfq,
            'signatories'  => $this->signatories($project),
            'subProjectNo' => $project->parent_id ? $project->project_no : null,
        ], "RFQ {$project->project_no} {$rfq->contractor_name}");
    }

    /** Notice to Proceed — PMD-PRJ-FRM-04. */
    public function ntp(Project $project, ProjectNtp $ntp): Response
    {
        abort_unless((int) $ntp->project_id === (int) $project->id, 404);

        return $this->ntpForm($project, $ntp);
    }

    /**
     * The issued NTP, opened from the link in the vendor's email.
     *
     * The route's signature is what admits the contractor, and it expires on
     * its own (see NtpIssuedToVendor). Only an issued NTP is ever mailed, so
     * anything else is treated as not found rather than shown half-signed.
     */
    public function vendorNtp(ProjectNtp $ntp): Response
    {
        abort_unless($ntp->status === 'issued', 404);

        return $this->ntpForm($ntp->project, $ntp);
    }

    private function ntpForm(Project $project, ProjectNtp $ntp): Response
    {
        $ntp->load('rfq.items', 'creator', 'approvals.user');
        $project->loadMissing('ntpSignatories.user');

        return $this->pdf->stream('print.ntp', [
            'project'      => $project,
            'ntp'          => $ntp,
            'signatories'  => $this->signatories($project),
            // The people this project names for a step, which beat the
            // office-wide names until the step is signed and stamped.
            'named'        => $this->namedSignatories($project),
            'subProjectNo' => $project->parent_id ? $project->project_no : null,
        ], "NTP {$ntp->ntp_no}");
    }

    /**
     * Names keyed by step role: who the project names, and on a site a
     * division manager user has taken, them for the Division Manager's step.
     *
     * @return array<string, string>
     */
    private function namedSignatories(Project $project): array
    {
        $named = $project->ntpSignatories
            ->filter(fn ($row) => $row->user)
            ->mapWithKeys(fn ($row) => [$row->role => $row->user->name])
            ->all();

        $onSite = $project->siteManagers();

        if (! isset($named[User::ROLE_DIVISION_MANAGER]) && $onSite->isNotEmpty()) {
            $named[User::ROLE_DIVISION_MANAGER] = $onSite->pluck('name')->join(' / ');
        }

        return $named;
    }

    /** Project Completion and Acceptance Certificate — PMD-PRJ-FRM-06. */
    public function acceptance(Project $project): Response
    {
        return $this->pdf->stream('print.acceptance', [
            'project'     => $project,
            'completion'  => $project->completion,
            'signatories' => $this->signatories($project),
        ], "Acceptance Certificate {$project->project_no}");
    }

    /** Project Completion Summary — PMD-PRJ-FRM-12. */
    public function completionSummary(Project $project): Response
    {
        return $this->pdf->stream('print.completion-summary', [
            'project'     => $project,
            'completion'  => $project->completion,
            'signatories' => $this->signatories($project),
        ], "Completion Summary {$project->project_no}");
    }

    // ── Contractor Performance Evaluation (forms A–H) ────────────────────────

    /** The whole evaluation: the summary sheet, then forms A–H, as one document. */
    public function evaluation(Project $project, ContractorEvaluation $evaluation): Response
    {
        return $this->evaluationSheets($project, $evaluation, ['summary', ...array_keys(Scoring::categories())], 'All Forms');
    }

    /** The summary sheet alone: the eight category scores, the total and its classification. */
    public function evaluationSummary(Project $project, ContractorEvaluation $evaluation): Response
    {
        return $this->evaluationSheets($project, $evaluation, ['summary'], 'Summary');
    }

    /** One category's form (A–H), filled in from the evaluation. */
    public function evaluationForm(Project $project, ContractorEvaluation $evaluation, string $category): Response
    {
        abort_unless(Scoring::has($category), 404);

        return $this->evaluationSheets($project, $evaluation, [$category], 'Form ' . Scoring::categories()[$category]['letter']);
    }

    /**
     * Forms A–H with nothing rated, for scoring on paper at the site. The
     * project's own details are filled in; the contractor, period and
     * ratings are left for the evaluator. With a category, that form alone.
     */
    public function blankEvaluationForms(Project $project, ?string $category = null): Response
    {
        abort_unless($category === null || Scoring::has($category), 404);

        $sheets = $category ? [$category] : ['summary', ...array_keys(Scoring::categories())];
        $name   = $category ? 'Form ' . Scoring::categories()[$category]['letter'] : 'All Forms';

        return $this->pdf->stream('print.contractor-evaluation', [
            'project'    => $project,
            'evaluation' => null,
            'sheets'     => $sheets,
        ], "Blank Contractor Evaluation {$name} {$project->project_no}");
    }

    /** @param  array<int, string>  $sheets  'summary' and/or category keys, in print order */
    private function evaluationSheets(Project $project, ContractorEvaluation $evaluation, array $sheets, string $name): Response
    {
        abort_unless((int) $evaluation->project_id === (int) $project->id, 404);

        // A category with no row yet prints as unrated; printing never writes.
        $evaluation->load(['creator', 'categories.attachments', 'approvals.user', 'approvals.onBehalfOf']);

        return $this->pdf->stream('print.contractor-evaluation', [
            'project'    => $project,
            'evaluation' => $evaluation,
            'sheets'     => $sheets,
        ], "{$evaluation->control_no} {$name}");
    }

    /**
     * The names printed under each signature block. `prepared_by` is the
     * engineer who registered the project; the PMD and division offices are
     * whoever holds that role in the system, falling back to the configured
     * name while the seat is vacant; the rest are configured offices only.
     *
     * @return array<string, string>
     */
    private function signatories(Project $project): array
    {
        $office = fn (string $role, string $setting) => User::holderOf($role) ?? (string) Setting::get($setting, '');

        return [
            'prepared_by'           => $project->creator?->name ?? '',
            'pmd_assistant_manager' => $office(User::ROLE_PMD_ASST_MANAGER, 'signatory_pmd_assistant_manager'),
            'pmd_manager'           => $office(User::ROLE_PMD_DEPT_MANAGER, 'signatory_pmd_manager'),
            'ecs_division_manager'  => $office(User::ROLE_DIVISION_MANAGER, 'signatory_ecs_division_manager'),
            'operations_director'   => (string) Setting::get('signatory_operations_director', ''),
        ];
    }
}
