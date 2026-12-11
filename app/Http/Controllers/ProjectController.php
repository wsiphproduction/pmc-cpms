<?php

namespace App\Http\Controllers;

use App\Models\AuditTrail;
use App\Models\Category;
use App\Models\CostCode;
use App\Models\Department;
use App\Models\Holiday;
use App\Models\MasterClass;
use App\Models\MasterStatus;
use App\Models\Notification;
use App\Models\Priority;
use App\Models\Project;
use App\Models\ContractorEvaluation;
use App\Models\ContractorEvaluationCategory;
use App\Models\ContractorFinding;
use App\Models\ProjectAssessment;
use App\Models\ProjectCompletion;
use App\Models\ProjectDocument;
use App\Models\ProjectNtp;
use App\Models\ProjectRequest;
use App\Models\ServiceType;
use App\Models\Setting;
use App\Models\Site;
use App\Models\Structure;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WorkForce;
use App\Support\ContractorEvaluationScoring;
use App\Support\ContractorFindings;
use App\Support\EmsReportPresenter;
use App\Support\NtpSignatories;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    /** Defined on the model so exports and reports share one mapping. */
    private const STATUS_LABELS = Project::STATUS_LABELS;

    /**
     * Hub sections with a module of their own. The document-register sections
     * (ProjectDocument::SECTIONS) are added on top — see hubSections().
     */
    private const HUB_MODULE_SECTIONS = [
        'proposal',
        'rfq', 'ntp', 'signatories', 'contract', 'subprojects', 'permits', 'vof',
        'qpp', 'mtr', 'photos', 'ems', 'ems-register', 'mom', 'todo',
        'rfp', 'ioc', 'acr', 'psr', 'at',
        'acceptance', 'completion-summary',
        // Contractor Performance Evaluation: the summary, then one form per category.
        'eval-summary',
        'eval-schedule', 'eval-quality', 'eval-manpower', 'eval-equipment',
        'eval-hse', 'eval-contractual', 'eval-documentation', 'eval-coordination',
        // Non-compliance records and their corrective actions.
        'ncr',
        // Documents with an electronic approver process (config/project_assessments.php).
        'safety-risk', 'geological', 'billing-validation',
    ];

    /**
     * Menu items not built yet. They still get a page, so clicking one opens a
     * "Coming soon" workspace rather than nothing.
     */
    private const HUB_SOON_SECTIONS = [];

    /** Every hub section that has a page — the routes are registered from this. */
    public static function hubSections(): array
    {
        return [...self::HUB_MODULE_SECTIONS, ...array_keys(ProjectDocument::SECTIONS), ...self::HUB_SOON_SECTIONS];
    }

    public function index(Request $request): Response
    {
        // Sub-projects live under their parent's operations hub and are never
        // listed here — the management list only shows top-level projects.
        // Children are eager-loaded for the completion roll-up.
        $query = Project::with([
            'manager',
            'creator',
            'children:id,parent_id,project_no,title,completion_percent,status_key,source_ntp_id',
            'children.sourceNtp:id,ntp_no',
        ])
            ->whereNull('parent_id')->latest();

        // Department users see what they requested plus what their department owns.
        $query->visibleTo($request->user());

        // A project engineer's list holds only the projects they handle. The
        // dashboard still counts every project; this is just their worklist.
        $onlyMine = $request->user()->hasRole(User::ROLE_ENGINEER) && ! $request->user()->isAdmin();
        if ($onlyMine) {
            $query->handledBy($request->user());
        }

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where(function ($q) use ($search) {
                $q->where('project_no', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('project_manager_name', 'like', "%{$search}%")
                    ->orWhere('dept_owner', 'like', "%{$search}%")
                    // Whoever registered it counts only while no manager is
                    // named — else a reassigned project still turns up under
                    // its previous engineer's name.
                    ->orWhere(fn ($unassigned) => $unassigned
                        ->whereNull('project_manager_id')
                        ->whereHas('creator', fn ($creator) => $creator->where('name', 'like', "%{$search}%")));
            });
        }

        foreach ($this->filterableFields() as $field => $column) {
            if ($request->filled($field)) {
                $query->where($column, 'like', '%' . $request->input($field) . '%');
            }
        }

        foreach (['jip', 'need_civil', 'need_electrical', 'need_mechanical'] as $field) {
            if ($request->boolean($field)) {
                $query->where($field, true);
            }
        }

        // The engineer in charge now, not whoever first registered the project
        // — an exact id match, unlike the free-text fields above.
        if ($request->filled('engineer')) {
            $query->handledBy($request->integer('engineer'));
        }

        // The date the project was registered.
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date('date_to'));
        }

        $projects = $query->paginate(15)->withQueryString()
            ->through(fn (Project $project) => $this->projectListData($project));

        return Inertia::render('project-management/index', [
            'projects' => $projects,
            'filters' => $request->only([
                'search',
                ...array_keys($this->filterableFields()),
                'engineer',
                'date_from',
                'date_to',
                'jip',
                'need_civil',
                'need_electrical',
                'need_mechanical',
            ]),
            'canCreate' => $request->user()->can('create', Project::class),
            'onlyMine'  => $onlyMine,
            // The list's advanced search never filters by cost code, and that
            // list alone runs to thousands of rows — leave it off this page.
            ...Arr::except($this->masterDataOptions(), ['costCodes']),
            // Advanced search filters by the denormalized project_manager_name column, not the user id.
            'managers' => User::orderBy('name')->get(['name'])
                ->map(fn (User $user) => ['value' => (string) $user->name, 'label' => $user->name]),
            // Only engineers in charge of a listed project, so no choice in
            // the dropdown is guaranteed to come back empty.
            'engineers' => User::whereIn('id', Project::whereNull('parent_id')
                ->selectRaw('COALESCE(project_manager_id, created_by)'))
                ->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $user) => ['value' => (string) $user->id, 'label' => $user->name]),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize('create', Project::class);

        // Sub-project mode: raised under a parent project. Sub-projects are no
        // longer tied to an NTP — any project that has not hit the depth limit
        // can have them.
        if ($request->filled('parent')) {
            $parent = Project::findOrFail($request->integer('parent'));
            $this->authorize('view', $parent);

            abort_unless(
                $parent->canHaveSubProjects(),
                422,
                'Sub-projects can only go ' . Project::MAX_DEPTH . ' levels deep.',
            );

            $projectNo = $this->subProjectNo($parent);

            return Inertia::render('project-management/create', [
                'next_project_no' => $projectNo,
                'project' => $this->subProjectFormData($parent, $projectNo),
                'sub_context' => [
                    'parent_id'    => $parent->id,
                    'parent_no'    => $parent->project_no,
                    'parent_title' => $parent->title,
                    'depth'        => $parent->depth() + 1,
                ],
                ...$this->masterDataOptions($parent),
            ]);
        }

        $projectRequest = $request->filled('request_id')
            ? ProjectRequest::with(['project', 'requester', 'assignedEngineer'])->findOrFail($request->integer('request_id'))
            : null;

        abort_if($projectRequest?->project, 409, 'This project request already has a project.');

        // A request assigned to another engineer is theirs to register.
        if ($projectRequest) {
            $this->authorize('view', $projectRequest);
        }

        return Inertia::render('project-management/create', [
            'next_project_no' => $this->nextProjectNo(),
            'project' => $projectRequest ? $this->projectFormDataFromRequest($projectRequest) : null,
            'sub_context' => null,
            ...$this->masterDataOptions(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Project::class);

        $data = $this->validatedProjectData($request);
        $manager = User::find($data['project_manager']);
        $sourceRequest = !empty($data['project_request_id'])
            ? ProjectRequest::with('project')->findOrFail($data['project_request_id'])
            : null;

        abort_if($sourceRequest && $sourceRequest->status !== 'approved', 422, 'Only approved requests can be converted to projects.');
        abort_if($sourceRequest?->project, 409, 'This project request already has a project.');

        if ($sourceRequest) {
            $this->authorize('view', $sourceRequest);
        }

        // Sub-project mode: validate the parent and derive the number from it.
        $sub = $request->validate([
            'parent_id' => ['nullable', 'exists:projects,id'],
        ]);
        $parent = null;
        if (!empty($sub['parent_id'])) {
            $parent = Project::findOrFail($sub['parent_id']);
            $this->authorize('view', $parent);

            abort_unless(
                $parent->canHaveSubProjects(),
                422,
                'Sub-projects can only go ' . Project::MAX_DEPTH . ' levels deep.',
            );
        }

        // Major projects need an approved proposal — except sub-projects, which
        // inherit the parent's already-approved proposal.
        if (!$parent && $data['project_type'] === 'major' && !$request->hasFile('proposal_document')) {
            return back()->withErrors(['proposal_document' => 'Approved proposal document is required for major projects.'])->withInput();
        }

        $project = Project::create([
            'project_request_id' => $data['project_request_id'] ?? null,
            'parent_id' => $parent?->id,
            // Kept only for sub-projects raised the old way, from an NTP.
            'source_ntp_id' => null,
            'project_no' => $parent ? $this->subProjectNo($parent) : $this->nextProjectNo(),
            'title' => $data['title'],
            'project_manager_id' => $manager?->id,
            'project_manager_name' => $manager?->name,
            'site' => $data['site'],
            'asset_id' => $data['asset_id'],
            'class_name' => $data['cls'] ?? '',
            'priority' => $data['priority'],
            'status_key' => $data['status'],
            'work_force' => $data['work_force'],
            'wr_no' => $data['wr_no'],
            'wr_date' => $data['wr_date'],
            'dept_owner' => $data['dept_owner'],
            'cost_code' => $data['cost_code'],
            'category' => $data['category'],
            'service_type' => $data['service_type'],
            'deadline' => $data['deadline'],
            'duration_basis' => $data['duration_basis'] ?? $parent?->duration_basis ?? Project::BASIS_CALENDAR,
            'budget_base' => $data['project_cost'] ?? 0,
            'owner_email' => $data['owner_email'] ?? null,
            'structure_type' => $data['structure_type'] ?? null,
            'jip' => $request->boolean('jip'),
            'need_civil' => $request->boolean('need_civil'),
            'need_electrical' => $request->boolean('need_electrical'),
            'need_mechanical' => $request->boolean('need_mechanical'),
            'notes' => $data['notes'] ?? null,
            'project_type' => $data['project_type'],
            'created_by' => auth()->id(),
        ]);

        $project->refreshBudgetTotal();

        if ($request->hasFile('proposal_document')) {
            $version = $project->storeVersionedFile($request->file('proposal_document'), 'proposals');
            $project->update(['proposal_document' => $version->filepath]);
        }

        $project->statusLogs()->create([
            'user_id' => auth()->id(),
            'status_key' => $project->status_key,
            'status_label' => self::STATUS_LABELS[$project->status_key] ?? $project->status_key,
            'remarks' => 'Project registered.',
        ]);

        if ($sourceRequest && $sourceRequest->requester_id !== auth()->id()) {
            Notification::notifyAboutRequest(
                $sourceRequest,
                $sourceRequest->requester_id,
                "A Project has been created from your Project Request #{$sourceRequest->request_no}",
                route('projects.show', $project->id, absolute: false)
            );
        } elseif (!$sourceRequest && !$parent) {
            // Registered directly, with no request behind it — tell the owning
            // department, since no single requester is waiting on it.
            Notification::notify(
                $project->departmentAudience()->reject(fn (int $id) => $id === auth()->id()),
                "Project {$project->project_no} has been registered for {$project->dept_owner}.",
                route('projects.show', $project->id, absolute: false)
            );
        }

        return redirect()->route('projects.show', $project)
            ->with('success', $parent ? 'Sub-project created successfully.' : 'Project registered successfully.');
    }

    public function show(Project $project): Response
    {
        $this->authorize('view', $project);

        // Department users (requesters) get a read-only summary with the RFQ and
        // NTP lists only — the rest of the operations hub is hidden from them.
        $deptView = auth()->user()->hasRole(User::DEPARTMENT_ROLES);

        return Inertia::render('project-management/show', [
            'project'        => $this->projectDetailData($project->load(['manager', 'creator', 'statusLogs.user', 'completion', 'parent', 'children'])),
            'hub_counts'     => $this->hubCounts($project),
            'is_dept_view'   => $deptView,
            'active_section' => $deptView ? 'rfq' : null,
            'hub_data'       => $deptView ? $this->deptHubData($project) : [],
        ]);
    }

    public function edit(Project $project): Response
    {
        $this->authorize('update', $project);

        return Inertia::render('project-management/edit', [
            'next_project_no' => $project->project_no,
            'project' => $this->projectFormData($project),
            ...$this->masterDataOptions($project),
        ]);
    }

    public function update(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $data = $this->validatedProjectData($request);
        $manager = User::find($data['project_manager']);

        if ($data['project_type'] === 'major' && !$project->proposal_document && !$request->hasFile('proposal_document')) {
            return back()->withErrors(['proposal_document' => 'Approved proposal document is required for major projects.'])->withInput();
        }

        $project->update([
            'title' => $data['title'],
            'project_manager_id' => $manager?->id,
            'project_manager_name' => $manager?->name,
            'site' => $data['site'],
            'asset_id' => $data['asset_id'],
            'class_name' => $data['cls'] ?? '',
            'priority' => $data['priority'],
            'status_key' => $data['status'],
            'work_force' => $data['work_force'],
            'wr_no' => $data['wr_no'],
            'wr_date' => $data['wr_date'],
            'dept_owner' => $data['dept_owner'],
            'cost_code' => $data['cost_code'],
            'category' => $data['category'],
            'service_type' => $data['service_type'],
            'deadline' => $data['deadline'],
            'duration_basis' => $data['duration_basis'] ?? $project->duration_basis ?? Project::BASIS_CALENDAR,
            'budget_base' => $data['project_cost'] ?? 0,
            'owner_email' => $data['owner_email'] ?? null,
            'structure_type' => $data['structure_type'] ?? null,
            'jip' => $request->boolean('jip'),
            'need_civil' => $request->boolean('need_civil'),
            'need_electrical' => $request->boolean('need_electrical'),
            'need_mechanical' => $request->boolean('need_mechanical'),
            'notes' => $data['notes'] ?? null,
            'project_type' => $data['project_type'],
        ]);

        // Re-derive the total: the form moves the base, approved variations
        // still sit on top of it.
        $project->refreshBudgetTotal();

        // Actual start/end are known while work is ongoing, long before the
        // completion certificate opens up — so the edit form records them on
        // the same completion record the certificate reads. Only touched when
        // the form sent them, and no empty record is made for blank dates.
        if ($request->has('actual_start') || $request->has('actual_end')) {
            $dates = [
                'con_actual_start' => $data['actual_start'] ?? null,
                'con_actual_end'   => $data['actual_end'] ?? null,
            ];
            if ($project->completion || array_filter($dates)) {
                $project->completion()->updateOrCreate(['project_id' => $project->id], $dates);
            }
        }

        // The proposal a project was approved on is kept when a newer one is
        // uploaded — it becomes an earlier version rather than being deleted.
        if ($request->hasFile('proposal_document')) {
            $version = $project->storeVersionedFile($request->file('proposal_document'), 'proposals');
            $project->update(['proposal_document' => $version->filepath]);
        }

        AuditTrail::log('Project details updated', $project, ['module' => 'Project', 'type' => 'update']);

        return redirect()->route('projects.show', $project)
            ->with('success', 'Project updated successfully.');
    }

    public function destroy(Project $project): RedirectResponse
    {
        $this->authorize('delete', $project);

        $project->delete();

        return redirect()->route('projects.index')->with('success', 'Project deleted.');
    }

    public function status(Project $project): RedirectResponse
    {
        $this->authorize('view', $project);

        return redirect()->route('projects.show', $project);
    }

    public function updateStatus(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $data = $request->validate([
            'status_key' => ['required', 'string', 'max:80'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $label = self::STATUS_LABELS[$data['status_key']] ?? $data['status_key'];

        $project->update(['status_key' => $data['status_key']]);
        $project->statusLogs()->create([
            'user_id' => auth()->id(),
            'status_key' => $data['status_key'],
            'status_label' => $label,
            'remarks' => $data['remarks'] ?? 'No remarks.',
        ]);

        \App\Models\AuditTrail::log("Project status changed to: {$label}", $project, ['module' => 'Project', 'type' => 'update']);

        return back()->with('success', 'Project status updated.');
    }

    /**
     * Store/update the completion details used to print the Project Completion
     * & Acceptance Certificate (FRM-06) and Project Completion Summary (FRM-12).
     */
    public function saveCompletion(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $data = $request->validate([
            'reference_no'        => ['nullable', 'string', 'max:100'],
            'sub_project_title'   => ['nullable', 'string', 'max:191'],
            'classification'      => ['nullable', 'string', 'max:100'],
            'plan_baseline_start' => ['nullable', 'date'],
            'plan_baseline_end'   => ['nullable', 'date'],
            'plan_actual_start'   => ['nullable', 'date'],
            'plan_actual_end'     => ['nullable', 'date'],
            'con_baseline_start'  => ['nullable', 'date'],
            'con_baseline_end'    => ['nullable', 'date'],
            'con_actual_start'    => ['nullable', 'date'],
            'con_actual_end'      => ['nullable', 'date'],
            'contractor'          => ['nullable', 'string', 'max:191'],
            'baseline_amount'     => ['nullable', 'numeric'],
            'actual_amount'       => ['nullable', 'numeric'],
            'payment_status'      => ['nullable', 'string', 'max:100'],
            'completion_status'   => ['nullable', 'string', 'max:100'],
            'request_date'        => ['nullable', 'date'],
            'date_prepared'       => ['nullable', 'date'],
            'issued_on'           => ['nullable', 'date'],
            'received_by'         => ['nullable', 'string', 'max:191'],
            'accepted_by'         => ['nullable', 'string', 'max:191'],
            'acknowledged_by'     => ['nullable', 'string', 'max:191'],
            'keep_photos'         => ['nullable', 'array'],
            'keep_photos.*'       => ['string'],
            'photos'              => ['nullable', 'array', 'max:12'],
            'photos.*'            => ['image', 'max:5120'],
        ]);

        $existing = $project->completion;

        // Reconcile photos: keep the paths the client kept, delete the rest, add uploads.
        $keep    = $data['keep_photos'] ?? [];
        $current = $existing?->photos ?? [];
        foreach (array_diff($current, $keep) as $removed) {
            Storage::disk('public')->delete($removed);
        }
        $photos = array_values(array_intersect($current, $keep));

        foreach ($request->file('photos', []) as $file) {
            $photos[] = $file->store("projects/{$project->id}/completion", 'public');
        }

        $payload = collect($data)->except(['keep_photos', 'photos'])->all();
        $payload['photos']   = $photos;
        $payload['saved_by'] = auth()->id();

        $project->completion()->updateOrCreate(['project_id' => $project->id], $payload);

        AuditTrail::log('Completion certificate details saved', $project, ['module' => 'Project', 'type' => 'update']);

        return back()->with('success', 'Completion details saved.');
    }

    public function hub(Project $project, string $section): Response
    {
        $this->authorize('view', $project);

        abort_unless(in_array($section, self::hubSections(), true), 404);

        // Sub-projects run their own procurement now, so no section is off
        // limits to them — only the depth cap distinguishes what they can do.

        $project->load(['manager', 'creator', 'statusLogs.user', 'completion', 'parent', 'children']);

        // Department users only ever see the read-only RFQ and NTP lists, never
        // the rest of the hub — force that regardless of which URL they hit.
        $deptView = auth()->user()->hasRole(User::DEPARTMENT_ROLES);

        return Inertia::render('project-management/show', [
            'project'        => $this->projectDetailData($project),
            'active_section' => $deptView ? 'rfq' : $section,
            'hub_data'       => $deptView ? $this->deptHubData($project) : $this->hubSectionData($project, $section),
            'hub_counts'     => $this->hubCounts($project),
            'is_dept_view'   => $deptView,
        ]);
    }

    /**
     * The read-only slice of the hub a department user sees on a project: the
     * RFQ list plus the NTPs raised on it. NTP rows already carry the
     * sub-project each issued NTP spawned, which is how the requester follows a
     * notice through to the project it created.
     */
    private function deptHubData(Project $project): array
    {
        return [
            ...$this->hubSectionData($project, 'rfq'),
            ...$this->hubSectionData($project, 'ntp'),
        ];
    }

    private function hubCounts(Project $project): array
    {
        // Counts span the project and its sub-projects, matching the rolled-up
        // hub views so the sidebar badges agree with what's listed.
        $ids = collect([$project->id])->concat($project->children->pluck('id'))->all();
        $countAcross = fn (string $relation) => $project->newQuery()
            // withCount names its column in snake case (mtrDocs → mtr_docs_count).
            ->whereIn('id', $ids)->withCount($relation)->get()->sum(Str::snake($relation).'_count');

        // Document-register sections share one table, so they are counted in
        // one grouped query rather than one per section.
        $documentCounts = ProjectDocument::whereIn('project_id', $ids)
            ->selectRaw('section, count(*) as total')
            ->groupBy('section')
            ->pluck('total', 'section')
            ->map(fn ($n) => (int) $n);

        return [
            ...collect(ProjectDocument::SECTIONS)->map(fn ($label, $section) => $documentCounts->get($section, 0))->all(),
            'eval-summary' => $project->contractorEvaluations()->count(),
            // Still open — the badge is a to-do, not a total.
            // Documents still in draft or awaiting signatures.
            ...collect(['safety-risk', 'geological', 'billing-validation'])->mapWithKeys(fn ($t) => [$t => $project->assessments()->where('type', $t)->where('status', '!=', ProjectAssessment::STATUS_APPROVED)->count()])->all(),
            'ncr'          => $project->contractorFindings()->where('status', '!=', ContractorFinding::STATUS_CLOSED)->count(),
            'rfq'         => $countAcross('rfqs'),
            'ntp'         => $countAcross('ntps'),
            // Steps this project hands to someone other than the default.
            'signatories' => $project->ntpSignatories()->count(),
            'contract'    => $countAcross('contracts'),
            // Direct children only — that's what the Sub-Projects list shows.
            'subprojects' => $project->children->count(),
            'permits'     => $countAcross('permits'),
            'vof'         => $countAcross('variationOrders'),
            'qpp'         => $countAcross('qualityDocs'),
            'mtr'         => $countAcross('mtrDocs'),
            'rfp'         => $countAcross('billings'),
            'ioc'         => $countAcross('iocItems'),
            'acr'         => $countAcross('iocItems'),
            'psr'         => $countAcross('weeklyReports'),
            'mom'         => $countAcross('meetingMinutes'),
            'photos'      => $countAcross('photoAlbums'),
            'ems'         => $countAcross('emsSurveyReports'),
            'ems-register' => $countAcross('emsRegisterEntries'),
            'at'          => AuditTrail::where('reference_type', Project::class)->whereIn('reference_id', $ids)->count(),
            'todo'        => $countAcross('tasks'),
        ];
    }

    private function hubSectionData(Project $project, string $section): array
    {
        // Per-RFQ audit history: project audit entries tagged with an rfq_id,
        // grouped so each RFQ row can show its own trail.
        $rfqAudits = $section === 'rfq'
            ? AuditTrail::where('reference_type', Project::class)
                ->where('reference_id', $project->id)
                ->with('user')
                ->latest()
                ->get()
                ->filter(fn ($a) => !empty($a->changes['rfq_id']))
                ->groupBy(fn ($a) => (int) $a->changes['rfq_id'])
            : collect();

        // Sub-projects keyed by the NTP they were spawned from, so each NTP row
        // can show either a "Create Sub-Project" or "View Sub-Project" action.
        $subProjectsByNtp = $section === 'ntp'
            ? $project->children()->whereNotNull('source_ntp_id')->get()->keyBy('source_ntp_id')
            : collect();

        // The summary and all eight category forms share one payload: the
        // project's evaluations, each with every category's ratings and files.
        if (str_starts_with($section, 'eval-')) {
            return $this->contractorEvaluationData($project);
        }

        // Documents with an electronic approver process, including the
        // sign-off of the completion certificates.
        if (ProjectAssessment::isType($section)) {
            return $this->assessmentData($project, $section);
        }

        // Every document-register section reads the same table, narrowed to
        // its own slug; a parent lists its sub-projects' files too.
        if (isset(ProjectDocument::SECTIONS[$section])) {
            return [
                'documents' => $this->collectHubRows(
                    $project,
                    fn ($p) => $p->documents()->where('section', $section)->with('creator', 'fileVersions.uploader')->get(),
                    fn ($m, $sub) => $this->uploadRow($m, $sub, ['description' => $m->description]),
                ),
            ];
        }

        return match ($section) {
            'ncr' => [
                // The project's own records — a sub-project's contractor is tracked in its own hub.
                'findings'    => $project->contractorFindings()->with(ContractorFindings::WITH)->get()
                    ->map(fn (ContractorFinding $f) => ContractorFindings::row($f))->values(),
                'contractors' => $project->ntps()->where('status', '!=', 'rejected')->latest('id')->pluck('contractor_name')
                    ->filter()->unique()->values(),
                'categories'  => collect(ContractorEvaluationScoring::categories())
                    ->map(fn ($c, $key) => ['value' => $key, 'label' => "{$c['letter']}. {$c['title']}"])->values(),
            ],

            'proposal' => [
                // A sub-project goes ahead on its parent's approved proposal,
                // so that is the one it shows (read-only, from the parent).
                'proposal' => (function () use ($project) {
                    $owner = $project->parent && !$project->proposal_document ? $project->parent : $project;
                    $owner->load('fileVersions.uploader');
                    $current = $owner->latestFileVersion();

                    return [
                        'url'           => $owner->proposal_document ? Storage::disk('public')->url($owner->proposal_document) : null,
                        'filename'      => $current?->filename ?? ($owner->proposal_document ? basename($owner->proposal_document) : null),
                        'versions'      => $owner->fileVersionPayload(),
                        'inherited_from' => $owner->id === $project->id ? null : ['id' => $owner->id, 'project_no' => $owner->project_no],
                    ];
                })(),
            ],

            'rfq' => [
                // Own RFQs plus, for a parent, its sub-projects' RFQs (read-only,
                // tagged). NTP status is resolved against each row's owning project.
                'rfqs' => $this->collectHubRows(
                    $project,
                    fn ($p) => $p->rfqs()->with('items', 'quotations.items')->get(),
                    fn ($rfq, $sub) => $this->rfqRow($rfq, $sub ?? $project, $sub, $sub ? collect() : ($rfqAudits[$rfq->id] ?? collect())),
                ),
                // Only suppliers PMD put on its Master Data list are selectable
                // when dispatching RFQs, and of those only the accredited and
                // active ones. Bulk-imported rows stay out until PMD adds them.
                'suppliers' => Supplier::pmd()->where('is_active', true)->where('accredited', true)->orderBy('company')->get(['company', 'email'])
                    ->map(fn ($s) => ['name' => $s->company, 'email' => $s->email ?? ''])
                    ->values(),
            ],

            'ntp' => [
                'ntps' => $this->collectHubRows(
                    $project,
                    fn ($p) => $p->ntps()->with('rfq.items', 'reviewer', 'creator', 'approvals.user', 'project.ntpSignatories.user')->get(),
                    fn ($ntp, $sub) => $this->ntpRow($ntp, $sub, $subProjectsByNtp),
                ),
            ],

            'signatories' => [
                'steps' => NtpSignatories::forProject($project),
            ],

            'contract' => [
                'contracts' => $this->collectHubRows($project, fn ($p) => $p->contracts()->with('creator', 'fileVersions.uploader')->get(), fn ($m, $sub) => $this->uploadRow($m, $sub, ['label' => $m->label])),
            ],

            'ems-register' => [
                'entries' => $this->collectHubRows($project, fn ($p) => $p->emsRegisterEntries()->with('creator', 'fileVersions.uploader')->get(), fn ($m, $sub) => $this->uploadRow($m, $sub, ['description' => $m->description])),
            ],

            'subprojects' => [
                // Direct children only: each one runs its own hub, and its own
                // sub-projects are listed there rather than flattened in here.
                'subprojects' => $project->children()
                    ->with('children')
                    ->get()
                    ->map(fn (Project $child) => $this->subProjectRow($child))
                    ->values(),
                'depth'      => $project->depth(),
                'max_depth'  => Project::MAX_DEPTH,
                'can_add'    => $project->canHaveSubProjects(),
            ],

            'permits' => [
                'permits' => $this->collectHubRows($project, fn ($p) => $p->permits()->with('files.fileVersions.uploader')->get(), fn ($m, $sub) => $this->permitRow($m, $sub)),
            ],

            'vof' => [
                'vofs' => $this->collectHubRows($project, fn ($p) => $p->variationOrders()->with('fileVersions.uploader')->get(), fn ($m, $sub) => $this->vofRow($m, $sub)),
            ],

            'qpp' => [
                'qpps' => $this->collectHubRows($project, fn ($p) => $p->qualityDocs()->with('fileVersions.uploader')->get(), fn ($m, $sub) => $this->qppRow($m, $sub)),
            ],

            'mtr' => [
                'mtrs' => $this->collectHubRows($project, fn ($p) => $p->mtrDocs()->with('fileVersions.uploader')->get(), fn ($m, $sub) => $this->mtrRow($m, $sub)),
            ],

            'mom' => [
                'minutes' => $this->collectHubRows($project, fn ($p) => $p->meetingMinutes()->with('creator', 'fileVersions.uploader')->get(), fn ($m, $sub) => $this->minutesRow($m, $sub)),
            ],

            'photos' => [
                'albums' => $this->collectHubRows($project, fn ($p) => $p->photoAlbums()->with('creator', 'photos.uploader')->get(), fn ($a, $sub) => $this->photoAlbumRow($a, $sub)),
            ],

            'ems' => [
                // Only the project's assigned engineer raises and sends these.
                'can_manage' => auth()->user()->can('manageEmsReports', $project),
                'reports'    => $this->collectHubRows(
                    $project,
                    fn ($p) => $p->emsSurveyReports()->with(EmsReportPresenter::WITH)->get(),
                    fn ($r, $sub) => EmsReportPresenter::row($r, $sub),
                ),
                'options'    => EmsReportPresenter::options(),
                'mepeo_reps' => User::role(User::ROLE_MEPEO_REP)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (User $rep) => ['value' => (string) $rep->id, 'label' => $rep->name])
                    ->values(),
                // A new report's header starts from the project and its latest
                // live NTP, which names the contractor and the schedule.
                'defaults'   => (function () use ($project) {
                    $ntp = $project->ntps()->where('status', '!=', 'rejected')->latest('id')->first();

                    return [
                        'date_requested' => now()->toDateString(),
                        'location'       => $project->site,
                        'contractor'     => $ntp?->contractor_name,
                        'target_start'   => $ntp?->baseline_start?->toDateString(),
                        'target_end'     => $ntp?->baseline_end?->toDateString() ?? $project->deadline?->toDateString(),
                    ];
                })(),
            ],

            'rfp' => [
                'can_manage_status' => auth()->user()->can('manageBillingStatus', $project),
                // Every project raises its own NTPs now, sub-projects included,
                // so a billing picks from this project's own notices. Rows
                // spawned from an NTP the old way still offer that one too.
                'ntps'     => $project->ntps()->get()
                    ->concat(collect([$project->sourceNtp])->filter())
                    ->unique('id')
                    ->map(fn ($n) => [
                        'id'            => $n->id,
                        'ntp_no'        => $n->ntp_no,
                        'contractor'    => $n->contractor_name,
                        'approved_cost' => (float) $n->approved_cost,
                    ])->values(),
                'default_ntp_id' => $project->source_ntp_id,
                'ntp_locked'     => false,
                // The rate a new billing would pick up, and what is currently
                // held back across this project and its sub-projects — that
                // balance is billed once the project is completed.
                'retention_pct'  => (float) Setting::get('retention_pct', SettingController::DEFAULT_RETENTION_PCT),
                'retention_held' => (float) \App\Models\ProjectBilling::whereIn(
                        'project_id',
                        $project->subtreeIds()
                    )->where('status', 'approved')->sum('retention_amount'),
                // Own billings plus, for a parent, its sub-projects' billings
                // (read-only in the UI, tagged with their sub-project).
                'billings' => $this->collectHubRows($project, fn ($p) => $p->billings()->with(['ntp', 'statusLogs.user', 'fileVersions.uploader'])->get(), fn ($b, $sub) => $this->billingRow($b, $sub)),
            ],

            'ioc', 'acr' => [
                'cost_codes' => CostCode::where('is_active', true)->orderBy('name')->get()
                    ->map(fn (CostCode $row) => [
                        'value' => (string) $row->name,
                        'label' => $row->optionLabel(),
                        'displayLabel' => (string) $row->name,
                    ])
                    ->values(),
                'iocs' => $this->collectHubRows($project, fn ($p) => $p->iocItems()->with('fileVersions.uploader')->get(), fn ($m, $sub) => $this->iocRow($m, $sub)),
            ],

            'psr' => [
                // Form definition, so the submission form, the report view and the
                // import template all render the same checklist.
                'checklist'   => config('psr.checklist'),
                'issue_rows'  => config('psr.issue_rows'),
                'statuses'    => config('psr.statuses'),
                'ntps' => $project->ntps()->get()->map(fn ($n) => [
                    'id'         => $n->id,
                    'ntp_no'     => $n->ntp_no,
                    'contractor' => $n->contractor_name,
                ])->values(),
                // Own reports plus, for a parent, its sub-projects' reports
                // (read-only in the UI, tagged with their sub-project).
                'reports' => $this->collectHubRows($project, fn ($p) => $p->weeklyReports()->with(['ntp', 'fileVersions.uploader'])->get(), fn ($r, $sub) => $this->weeklyReportRow($r, $sub)),
            ],

            'at' => [
                // Own logs plus, for a parent, its sub-projects' logs, tagged with
                // the originating project. Combined and re-sorted, newest first.
                'logs' => (function () use ($project) {
                    $noById = collect([$project])->concat($project->children)
                        ->mapWithKeys(fn ($p) => [$p->id => $p->id === $project->id ? null : $p->project_no]);

                    return AuditTrail::where('reference_type', Project::class)
                        ->whereIn('reference_id', $noById->keys())
                        ->with('user')
                        ->latest()
                        ->limit(300)
                        ->get()
                        ->map(fn ($log) => [
                            'date'   => $log->created_at?->format('M d, Y') ?? '-',
                            'time'   => $log->created_at?->format('h:i A') ?? '-',
                            'user'   => $log->user?->name ?? 'System',
                            'action' => $log->action,
                            'module' => $log->changes['module'] ?? 'Project',
                            'ip'     => $log->ip_address ?? ($log->changes['ip'] ?? '—'),
                            'type'   => $log->changes['type'] ?? 'update',
                            'fields' => $log->changes['fields'] ?? [],
                            'sub_project_no' => $noById->get($log->reference_id),
                        ])->values();
                })(),
            ],

            'todo' => [
                'tasks' => $this->collectHubRows($project, fn ($p) => $p->tasks()->get(), fn ($m, $sub) => $this->todoRow($m, $sub)),
            ],

            default => [],
        };
    }

    /**
     * Contractor Performance Evaluation for the hub. Evaluations are the
     * project's own — a sub-project has its own contractor and NTPs, so it is
     * evaluated in its own hub.
     */
    private function contractorEvaluationData(Project $project): array
    {
        $user = auth()->user();

        $evaluations = $project->contractorEvaluations()
            ->with(['creator', 'supplier', 'categories.attachments.fileVersions.uploader', 'approvals.user', 'approvals.onBehalfOf'])
            ->get()
            ->map(function (ContractorEvaluation $evaluation) use ($user) {
                $classification = ContractorEvaluationScoring::classify($evaluation->total_score);

                return [
                    'id'              => $evaluation->id,
                    'control_no'      => $evaluation->control_no,
                    'period_type'     => $evaluation->period_type,
                    'period_label'    => $evaluation->period_label,
                    'period_start'    => $evaluation->period_start?->toDateString(),
                    'period_end'      => $evaluation->period_end?->toDateString(),
                    'contractor_name' => $evaluation->contractor_name,
                    // Matched to a contractor on Master Data — what consolidation keys on.
                    'supplier'        => $evaluation->supplier ? ['id' => $evaluation->supplier->id, 'company' => $evaluation->supplier->company] : null,
                    'status'          => $evaluation->status,
                    'status_label'    => $evaluation->statusLabel(),
                    'total_score'     => $evaluation->total_score,
                    'classification'  => $classification,
                    'return_remarks'  => $evaluation->return_remarks,
                    'evaluated_by'    => $evaluation->creator?->name,
                    'created'         => $evaluation->created_at?->format('M d, Y'),
                    'submitted_at'    => $evaluation->submitted_at?->format('M d, Y h:i A'),
                    'approved_at'     => $evaluation->approved_at?->format('M d, Y h:i A'),
                    'approvals'       => $evaluation->approvalTimeline(),
                    'can_sign'        => $evaluation->status === ContractorEvaluation::STATUS_FOR_APPROVAL
                        && ($user->hasRole(User::ROLE_ADMIN) || $evaluation->awaitingApprovalFrom($user)),
                    'categories'      => $evaluation->categories->mapWithKeys(fn ($row) => [$row->category => [
                        'ratings'            => (object) ($row->ratings ?? []),
                        'score'              => $row->score,
                        'complete'           => ContractorEvaluationScoring::isComplete($row->category, $row->ratings),
                        'comments'           => $row->comments,
                        'corrective_actions' => $row->corrective_actions,
                        'form'               => $row->attachments->where('type', ContractorEvaluationCategory::FILE_FORM)->map(fn ($a) => $this->evaluationFile($a))->values()->first(),
                        'evidence'           => $row->attachments->where('type', ContractorEvaluationCategory::FILE_EVIDENCE)->map(fn ($a) => $this->evaluationFile($a))->values(),
                    ]])->all(),
                ];
            })
            ->values();

        return [
            'evaluations' => $evaluations,
            'definition'  => [
                'categories'      => collect(ContractorEvaluationScoring::categories())->map(fn ($c, $key) => ['key' => $key, ...$c])->values(),
                'ratings'         => collect(config('contractor_evaluation.ratings'))->map(fn ($r, $value) => ['value' => $value, ...$r])->values(),
                'classifications' => config('contractor_evaluation.classifications'),
                'period_types'    => collect(config('contractor_evaluation.period_types'))->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            ],
            // The contractors on this project's live NTPs — the usual subject of an evaluation.
            'contractors' => $project->ntps()->where('status', '!=', 'rejected')->latest('id')->pluck('contractor_name')
                ->filter()->unique()->values(),
        ];
    }

    /** One approver-process document type on this project: its records, form and options. */
    private function assessmentData(Project $project, string $type): array
    {
        $user = auth()->user();
        $definition = ProjectAssessment::types()[$type];

        $billings = $type === 'billing-validation'
            ? $project->billings()->orderBy('id')->get()->map(fn ($b) => [
                'value'  => (string) $b->id,
                'label'  => trim(($b->stmt_no ?: 'Billing #' . $b->id) . ' — ' . ucfirst((string) $b->billing_type) . ' — PhP ' . number_format((float) $b->amount, 2)),
                'amount' => (float) $b->amount,
                'progress' => $b->progress_pct !== null ? (float) $b->progress_pct : null,
            ])->values()
            : [];

        return [
            'definition'  => ['type' => $type, ...collect($definition)->except('verbs')->all(), 'chain_labels' => array_map(fn ($r) => User::roleLabel($r), $definition['chain'])],
            'billings'    => $billings,
            'assessments' => $project->assessments()->where('type', $type)
                ->with(['creator:id,name', 'attachments', 'approvals.user', 'approvals.onBehalfOf'])
                ->get()
                ->map(fn (ProjectAssessment $a) => [
                    'id'             => $a->id,
                    'control_no'     => $a->control_no,
                    'title'          => $a->title,
                    'data'           => (object) ($a->data ?? []),
                    'status'         => $a->status,
                    'status_label'   => $a->statusLabel(),
                    'prepared_by'    => $a->creator?->name,
                    'created'        => $a->created_at?->format('M d, Y'),
                    'submitted_at'   => $a->submitted_at?->format('M d, Y h:i A'),
                    'approved_at'    => $a->approved_at?->format('M d, Y h:i A'),
                    'return_remarks' => $a->return_remarks,
                    'approvals'      => $a->approvalTimeline(),
                    'can_sign'       => $a->status === ProjectAssessment::STATUS_FOR_APPROVAL
                        && ($user->hasRole(User::ROLE_ADMIN) || $a->awaitingApprovalFrom($user)),
                    'files'          => $a->attachments->map(fn ($f) => ['id' => $f->id, 'filename' => $f->filename, 'url' => $f->url])->values(),
                ])->values(),
        ];
    }

    private function evaluationFile($attachment): array
    {
        return [
            'id'       => $attachment->id,
            'filename' => $attachment->filename,
            'url'      => $attachment->url,
            'versions' => $attachment->fileVersionPayload(),
        ];
    }

    /**
     * Collect a hub section's rows for a project and, when it's a parent, its
     * sub-projects too. Each sub-project's rows are tagged (via $mapRow's second
     * arg) so the UI can render them read-only. `$fetch` returns a project's raw
     * models; `$mapRow($model, ?Project $sub)` serializes one row.
     */
    /**
     * A project's own rows plus every descendant's, tagged with the sub-project
     * they belong to. Walking the whole subtree rather than just the direct
     * children keeps a sub-sub-project's rows from vanishing from the roll-up.
     */
    private function collectHubRows(Project $project, callable $fetch, callable $mapRow): array
    {
        $rows = $fetch($project)->map(fn ($m) => $mapRow($m, null));

        foreach ($project->descendants() as $descendant) {
            $rows = $rows->concat($fetch($descendant)->map(fn ($m) => $mapRow($m, $descendant)));
        }

        return $rows->values()->all();
    }

    private function billingRow($b, ?Project $sub): array
    {
        return [
            'id'              => $b->id,
            'stmt_no'         => $b->stmt_no,
            'billing_type'    => $b->billing_type,
            'period_from'     => optional($b->period_from)->format('M d, Y') ?? '-',
            'period_to'       => optional($b->period_to)->format('M d, Y') ?? '-',
            'period_from_raw' => optional($b->period_from)->format('Y-m-d'),
            'period_to_raw'   => optional($b->period_to)->format('Y-m-d'),
            'amount'          => (float) $b->amount,
            // Retention: the rate this billing was created with (null = none),
            // what it holds back, and what it actually releases.
            'retention_pct'    => $b->retention_pct !== null ? (float) $b->retention_pct : null,
            'retention_amount' => (float) $b->retention_amount,
            'net_amount'       => $b->net_amount,
            'progress_pct'    => $b->progress_pct !== null ? (float) $b->progress_pct : null,
            'summary'         => $b->summary,
            'remarks'         => $b->remarks,
            'status'          => ucfirst($b->status),
            'status_raw'      => $b->status,
            'filename'        => $b->filename,
            'url'             => $b->file_path ? Storage::disk('public')->url($b->file_path) : null,
            'versions'        => $b->fileVersionPayload(),
            'attachments'         => $b->attachments ?? [],
            'recommendation'      => $b->recommendation,
            'ntp_id'              => $b->project_ntp_id,
            'ntp_no'              => $b->ntp?->ntp_no,
            'ntp_date'            => optional($b->ntp?->issued_date)->format('M d, Y'),
            'ntp_contractor'      => $b->ntp?->contractor_name,
            'ntp_approved_cost'   => $b->ntp ? (float) $b->ntp->approved_cost : null,
            // null for the project's own rows; set for a sub-project's rows.
            'sub_project_id'      => $sub?->id,
            'sub_project_no'      => $sub?->project_no,
            'status_logs'         => $b->statusLogs->map(fn ($log) => [
                'id'      => $log->id,
                'date'    => $log->created_at?->format('M d, Y') ?? '-',
                'time'    => $log->created_at?->format('h:i A') ?? '-',
                'user'    => $log->user?->name ?? 'System',
                'status'  => ucfirst($log->status),
                'remarks' => $log->remarks ?? '—',
            ])->values(),
        ];
    }

    private function weeklyReportRow($r, ?Project $sub): array
    {
        return [
            'id'                => $r->id,
            'week_code'         => $r->week_code,
            'completion_pct'    => $r->completion_pct,
            'identified_issues' => $r->identified_issues,
            'progress_updates'  => $r->progress_updates,
            'checklist'         => $r->checklist ?? [],
            'issues'            => $r->issues ?? [],
            'submitted_date'    => optional($r->submitted_date)->format('M d, Y') ?? '-',
            'filename'          => $r->filename,
            'url'               => $r->file_path ? Storage::disk('public')->url($r->file_path) : null,
            'versions'          => $r->fileVersionPayload(),
            'ntp_id'            => $r->project_ntp_id,
            'ntp_no'            => $r->ntp?->ntp_no,
            'ntp_contractor'    => $r->ntp?->contractor_name,
            // null for the project's own rows; set for a sub-project's rows.
            'sub_project_id'    => $sub?->id,
            'sub_project_no'    => $sub?->project_no,
        ];
    }

    /** One sub-project as the hub lists it. */
    private function subProjectRow(Project $child): array
    {
        return [
            'id'             => $child->id,
            'project_no'     => $child->project_no,
            'title'          => $child->title,
            'status_key'     => $child->status_key,
            'completion'     => $child->effectiveCompletionPercent(),
            'budget_total'   => (float) $child->budget_total,
            'budget_paid'    => (float) $child->budget_paid,
            'deadline'       => optional($child->deadline)->format('M d, Y'),
            'contractor'     => $child->project_manager_name,
            'children_count' => $child->children->count(),
            'can_have_subs'  => $child->canHaveSubProjects(),
            // Set only on sub-projects raised the old way, from an issued NTP.
            'source_ntp_no'  => $child->sourceNtp?->ntp_no,
        ];
    }

    /** $owner is the project the row belongs to (parent or the sub itself). */
    private function rfqRow($rfq, Project $owner, ?Project $sub, $audits): array
    {
        $activeNtp = $owner->ntps()->where('project_rfq_id', $rfq->id)->where('status', '!=', 'rejected');

        return [
            'id'              => $rfq->id,
            'contractor'      => $rfq->contractor_name,
            'sent'            => optional($rfq->sent_date)->format('M d, Y') ?? '-',
            'due'             => optional($rfq->due_date)->format('M d, Y') ?? '-',
            'due_raw'         => optional($rfq->due_date)->format('Y-m-d'),
            'status'          => ucfirst($rfq->status),
            'scope_of_work'   => $rfq->scope_of_work,
            'duration_days'   => $rfq->duration_days,
            'terms'           => $rfq->terms_conditions,
            'inclusions'      => $rfq->inclusions,
            'exclusions'      => $rfq->exclusions,
            'quotation_file'  => $rfq->quotation_file ? Storage::disk('public')->url($rfq->quotation_file) : null,
            'recipient_email' => $rfq->recipient_email,
            // A rejected NTP no longer blocks the RFQ — treat it as "no NTP".
            'has_ntp'         => (clone $activeNtp)->exists(),
            'ntp_status'      => optional((clone $activeNtp)->first())->status,
            'audit_trail'     => collect($audits)->map(fn ($a) => [
                'action' => $a->action,
                'user'   => $a->user?->name ?? 'System',
                'date'   => $a->created_at?->format('M d, Y h:i A') ?? '-',
                'type'   => $a->changes['type'] ?? 'update',
                'fields' => $a->changes['fields'] ?? [],
            ])->values(),
            'sub_project_id'  => $sub?->id,
            'sub_project_no'  => $sub?->project_no,
            // The final quotation's items — what the row is costed and NTP'd on.
            'items'           => $this->rfqItems($rfq->items),
            'final_quotation_id' => $rfq->quotations->firstWhere('is_final', true)?->id,
            'quotations'      => $rfq->quotations->map(fn ($q) => [
                'id'            => $q->id,
                'seq'           => $q->seq,
                'label'         => $q->label,
                'name'          => $q->displayName(),
                'is_final'      => (bool) $q->is_final,
                'status'        => $q->status,
                'origin'        => $q->origin,
                'selectable'    => $q->isSelectable(),
                'submitted_at'  => optional($q->submitted_at)->format('M d, Y h:i A'),
                'received_at'   => optional($q->received_at)->format('M d, Y h:i A'),
                'due_raw'       => optional($q->due_date)->format('Y-m-d'),
                'due'           => optional($q->due_date)->format('M d, Y') ?? '-',
                'scope_of_work' => $q->scope_of_work,
                'duration_days' => $q->duration_days,
                'terms'         => $q->terms_conditions,
                'inclusions'    => $q->inclusions,
                'exclusions'    => $q->exclusions,
                'quotation_file'=> $q->quotation_file ? Storage::disk('public')->url($q->quotation_file) : null,
                'grand_total'   => (float) $q->items->sum('total_cost'),
                'created_at'    => $q->created_at?->format('M d, Y') ?? '-',
                'items'         => $this->rfqItems($q->items),
            ])->values(),
        ];
    }

    /** @param  \Illuminate\Support\Collection  $items */
    private function rfqItems($items)
    {
        return $items->map(fn ($item) => [
            'seq'         => $item->seq,
            'description' => $item->description,
            'qty'         => $item->qty,
            'unit'        => $item->unit,
            'unit_cost'   => $item->unit_cost,
            'total_cost'  => $item->total_cost,
        ])->values();
    }

    private function ntpRow($ntp, ?Project $sub, $spawnedByNtp): array
    {
        $spawned = $spawnedByNtp->get($ntp->id);

        return [
            'id'             => $ntp->id,
            'ntp_no'         => $ntp->ntp_no,
            'contractor'     => $ntp->contractor_name,
            'baseline_start' => optional($ntp->baseline_start)->format('M d, Y') ?? '-',
            'baseline_end'   => optional($ntp->baseline_end)->format('M d, Y') ?? '-',
            'approved_cost'  => (float) $ntp->approved_cost,
            'status'         => $ntp->status,
            'issued_date'    => optional($ntp->issued_date)->format('M d, Y') ?? '-',
            // Printed on the NTP form as "Baseline Project Duration"; it is
            // agreed on the source RFQ, not re-entered on the NTP.
            'duration_days'  => $ntp->rfq?->duration_days,
            'reviewed_by'    => $ntp->reviewer->name ?? null,
            'review_remarks' => $ntp->review_remarks,
            'prepared_by'    => $ntp->creator->name ?? null,
            // Who signed which step, so the printed form can stamp each
            // signatory block as approved and date it.
            'approvals'      => $ntp->approvalTimeline(),
            // Who may sign each step not yet signed, by role.
            'signers'        => $this->ntpSigners($ntp->project),
            // Telling the contractor is only possible once the chain is done.
            'vendor_email'       => $ntp->rfq?->recipient_email,
            'vendor_notified_at' => optional($ntp->vendor_notified_at)->format('M d, Y h:i A'),
            // The sub-project spawned FROM this issued NTP (parent rows only).
            'spawned_sub_id' => optional($spawned)->id,
            'spawned_sub_no' => optional($spawned)->project_no,
            // The sub-project this NTP itself belongs to (roll-up tag).
            'sub_project_id' => $sub?->id,
            'sub_project_no' => $sub?->project_no,
            'scope_items'    => $ntp->rfq
                ? $ntp->rfq->items->map(fn ($item) => [
                    'seq'         => $item->seq,
                    'description' => $item->description,
                    'qty'         => $item->qty,
                    'unit'        => $item->unit,
                    'unit_cost'   => $item->unit_cost !== null ? (float) $item->unit_cost : null,
                    'total_cost'  => $item->total_cost !== null ? (float) $item->total_cost : null,
                ])->values()->all()
                : [],
        ];
    }

    /** @var array<int, array<string, array<int, string>>> Per project, for the length of the request. */
    private array $ntpSignerCache = [];

    /**
     * The names that can sign each NTP step on a project: whoever it names,
     * else the step's default holders. Worked out once per project, however
     * many NTPs it has.
     *
     * @return array<string, array<int, string>>
     */
    private function ntpSigners(Project $project): array
    {
        return $this->ntpSignerCache[$project->id] ??= collect(ProjectNtp::APPROVAL_CHAIN)
            ->mapWithKeys(fn (string $role) => [$role => ($named = $project->ntpSignatoryFor($role))
                ? [$named->name]
                : NtpSignatories::defaultNames($project, $role)])
            ->all();
    }

    private function permitRow($permit, ?Project $sub): array
    {
        return [
            'id'       => $permit->id,
            'label'    => $permit->label,
            'doc_type' => $permit->doc_type,
            'sub_project_id' => $sub?->id,
            'sub_project_no' => $sub?->project_no,
            'files'    => $permit->files->map(fn ($f) => [
                'id'       => $f->id,
                'filename' => $f->filename,
                'url'      => Storage::disk('public')->url($f->path),
                'mime'     => $f->mime_type,
                'versions' => $f->fileVersionPayload(),
            ]),
        ];
    }

    private function vofRow($vo, ?Project $sub): array
    {
        return [
            'id'                => $vo->id,
            'vo_no'             => $vo->vo_no,
            'title'             => $vo->title,
            'description'       => $vo->description,
            'amount'            => (float) $vo->amount,
            'duration_days'     => $vo->duration_days,
            'status'            => ucfirst($vo->status),
            'submitted_date'    => optional($vo->submitted_date)->format('M d, Y') ?? '-',
            'approved_date'     => optional($vo->approved_date)->format('Y-m-d'),
            'requestor'         => $vo->requestor,
            'date_of_request'   => optional($vo->date_of_request)->format('Y-m-d'),
            'priority'          => $vo->priority,
            'attachment_url'    => $vo->attachment ? Storage::disk('public')->url($vo->attachment) : null,
            'versions'          => $vo->fileVersionPayload(),
            'scope_original'    => $vo->scope_original,
            'scope_proposed'    => $vo->scope_proposed,
            'scope_remark'      => $vo->scope_remark,
            'schedule_original' => $vo->schedule_original,
            'schedule_proposed' => $vo->schedule_proposed,
            'schedule_remark'   => $vo->schedule_remark,
            'cost_original'     => $vo->cost_original,
            'cost_proposed'     => $vo->cost_proposed,
            'cost_remark'       => $vo->cost_remark,
            'sub_project_id'    => $sub?->id,
            'sub_project_no'    => $sub?->project_no,
        ];
    }

    private function qppRow($doc, ?Project $sub): array
    {
        return [
            'id'       => $doc->id,
            'label'    => $doc->label,
            'doc_type' => $doc->doc_type,
            'filename' => $doc->filename,
            'url'      => Storage::disk('public')->url($doc->file_path),
            'versions' => $doc->fileVersionPayload(),
            'remarks'  => $doc->remarks,
            'created'  => $doc->created_at?->format('M d, Y') ?? '-',
            'sub_project_id' => $sub?->id,
            'sub_project_no' => $sub?->project_no,
        ];
    }

    /** A plain uploaded file — a contract or an EMS Register entry — plus its own fields. */
    private function uploadRow($doc, ?Project $sub, array $fields): array
    {
        return [
            'id'          => $doc->id,
            ...$fields,
            'filename'    => $doc->filename,
            'url'         => Storage::disk('public')->url($doc->file_path),
            'versions'    => $doc->fileVersionPayload(),
            'uploaded_by' => $doc->creator?->name,
            'created'     => $doc->created_at?->format('M d, Y') ?? '-',
            'sub_project_id' => $sub?->id,
            'sub_project_no' => $sub?->project_no,
        ];
    }

    private function mtrRow($doc, ?Project $sub): array
    {
        return [
            'id'            => $doc->id,
            'label'         => $doc->label,
            'material_type' => $doc->material_type,
            'test_date'     => optional($doc->test_date)->format('M d, Y') ?? '-',
            'filename'      => $doc->filename,
            'url'           => Storage::disk('public')->url($doc->file_path),
            'versions'      => $doc->fileVersionPayload(),
            'remarks'       => $doc->remarks,
            'sub_project_id' => $sub?->id,
            'sub_project_no' => $sub?->project_no,
        ];
    }

    private function minutesRow($minutes, ?Project $sub): array
    {
        return [
            'id'           => $minutes->id,
            'meeting_date' => $minutes->meeting_date->format('M d, Y'),
            'filename'     => $minutes->filename,
            'url'          => Storage::disk('public')->url($minutes->file_path),
            'versions'     => $minutes->fileVersionPayload(),
            'uploaded_by'  => $minutes->creator?->name ?? '-',
            'uploaded_at'  => $minutes->created_at?->format('M d, Y') ?? '-',
            'sub_project_id' => $sub?->id,
            'sub_project_no' => $sub?->project_no,
        ];
    }

    private function photoAlbumRow($album, ?Project $sub): array
    {
        return [
            'id'          => $album->id,
            'photo_date'  => $album->photo_date->format('M d, Y'),
            'uploaded_by' => $album->creator?->name ?? '-',
            'photos'      => $album->photos->map(fn ($photo) => [
                'id'          => $photo->id,
                'filename'    => $photo->filename,
                'url'         => Storage::disk('public')->url($photo->file_path),
                'uploaded_by' => $photo->uploader?->name ?? '-',
            ])->values()->all(),
            'sub_project_id' => $sub?->id,
            'sub_project_no' => $sub?->project_no,
        ];
    }

    private function iocRow($item, ?Project $sub): array
    {
        return [
            'id'          => $item->id,
            'description' => $item->description,
            'cost_code'   => $item->cost_code,
            'amount'      => (float) $item->amount,
            'filename'    => $item->filename,
            'url'         => $item->file_path ? Storage::disk('public')->url($item->file_path) : null,
            'versions'    => $item->fileVersionPayload(),
            'created'     => $item->created_at?->format('M d, Y') ?? '-',
            'sub_project_id' => $sub?->id,
            'sub_project_no' => $sub?->project_no,
        ];
    }

    private function todoRow($t, ?Project $sub): array
    {
        return [
            'id'          => $t->id,
            'task_name'   => $t->task_name,
            'target_date' => $t->target_date,
            'status'      => $t->status,
            'sub_project_id' => $sub?->id,
            'sub_project_no' => $sub?->project_no,
        ];
    }

    private function validatedProjectData(Request $request): array
    {
        return $request->validate([
            'project_type' => ['required', 'in:major,minor'],
            'title' => ['required', 'string', 'max:255'],
            'project_manager' => ['required', 'exists:users,id'],
            'site' => ['required', 'string', 'max:255'],
            'asset_id' => ['required', 'string', 'max:255'],
            // Class field is hidden in the UI; keep it optional. class_name is NOT NULL,
            // so an empty value is coalesced to '' on store/update.
            'cls' => ['nullable', 'string', 'max:255'],
            'priority' => ['required', 'string', 'max:255'],
            'status' => ['required', 'string', 'max:80'],
            'work_force' => ['required', 'string', 'max:255'],
            'wr_no' => ['required', 'string', 'max:255'],
            'wr_date' => ['required', 'date'],
            'dept_owner' => ['required', 'string', 'max:255'],
            'cost_code' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:255'],
            'service_type' => ['required', 'string', 'max:255'],
            'deadline' => ['required', 'date'],
            'duration_basis' => ['nullable', 'in:' . implode(',', Project::DURATION_BASES)],
            // Edit form only: the construction's actual dates, kept on the
            // completion record so the certificate and overview share them.
            'actual_start' => ['nullable', 'date'],
            'actual_end' => ['nullable', 'date', 'after_or_equal:actual_start'],
            'project_cost' => ['nullable', 'numeric', 'min:0'],
            'owner_email' => ['nullable', 'email', 'max:255'],
            'structure_type' => ['nullable', 'string', 'max:255'],
            'jip' => ['boolean'],
            'need_civil' => ['boolean'],
            'need_electrical' => ['boolean'],
            'need_mechanical' => ['boolean'],
            'notes' => ['nullable', 'string'],
            'project_request_id' => ['nullable', 'exists:project_requests,id', 'unique:projects,project_request_id'],
            'proposal_document' => ['nullable', 'file', 'max:20480', 'mimes:pdf,doc,docx'],
        ]);
    }

    /**
     * Dropdown options for the project form.
     *
     * `$assigned` is a project whose current manager must appear in the list
     * even if they no longer hold the Project Engineer role — the manager field
     * is keyed by user id, and a missing option makes the form fall back to
     * showing that raw id.
     */
    private function masterDataOptions(?Project $assigned = null): array
    {
        $option = fn ($row) => ['value' => (string) $row->name, 'label' => (string) $row->name];

        // Project Managers are drawn from Project Engineers (the "approver"
        // role), plus whoever is already assigned to the project being edited.
        $managers = User::role('approver')->orderBy('name')->get(['id', 'name']);

        if ($assigned?->project_manager_id && ! $managers->contains('id', $assigned->project_manager_id)) {
            if ($current = User::find($assigned->project_manager_id)) {
                $managers = $managers->push($current)->sortBy('name')->values();
            }
        }

        return [
            'managers' => $managers
                ->map(fn (User $user) => ['value' => (string) $user->id, 'label' => $user->name]),
            'sites' => Site::where('is_active', true)->orderBy('name')->get(['name'])->map($option),
            'assets' => Structure::where('is_active', true)->orderBy('name')->get(['name'])->map($option),
            'departments' => Department::where('is_active', true)->orderBy('name')->get(['name', 'description'])->map(fn ($row) => [
                'value' => (string) $row->name,
                'label' => $row->description ? "{$row->name} — {$row->description}" : (string) $row->name,
                'displayLabel' => (string) $row->name,
            ]),
            'classes' => MasterClass::where('is_active', true)->orderBy('name')->get(['name'])->map($option),
            'priorities' => Priority::where('is_active', true)
                ->orderByRaw('CASE WHEN sequence_no IS NULL THEN 1 ELSE 0 END, sequence_no ASC')
                ->orderBy('name')
                ->get(['name'])
                ->map($option),
            'statuses' => MasterStatus::where('is_active', true)->orderBy('name')->get(['name'])->map(fn ($row) => [
                'value' => $this->statusKeyFromName($row->name),
                'label' => $row->name,
            ])->values(),
            'workForces' => WorkForce::where('is_active', true)->orderBy('name')->get(['name'])->map($option),
            // Label carries the department and description; the field itself
            // still stores (and displays) just the code.
            'costCodes' => CostCode::where('is_active', true)->orderBy('name')->get(['name', 'cost_center', 'description'])->map(fn (CostCode $row) => [
                'value' => (string) $row->name,
                'label' => $row->optionLabel(),
                'displayLabel' => (string) $row->name,
            ]),
            'categories' => Category::where('is_active', true)->orderBy('name')->get(['name'])->map($option),
            'serviceTypes' => ServiceType::where('is_active', true)->orderBy('name')->get(['name'])->map($option),
            'structures' => Structure::where('is_active', true)->orderBy('name')->get(['name'])->map($option),
        ];
    }

    private function filterableFields(): array
    {
        return [
            'project_no' => 'project_no',
            'project_manager' => 'project_manager_name',
            'title' => 'title',
            'project_type' => 'project_type',
            'site' => 'site',
            'asset_id' => 'asset_id',
            'cls' => 'class_name',
            'priority_no' => 'priority',
            'status' => 'status_key',
            'wr_no' => 'wr_no',
            'wr_date_received' => 'wr_date',
            'dept_owner' => 'dept_owner',
            'cost_code' => 'cost_code',
            'category' => 'category',
            'service_type' => 'service_type',
            'work_force' => 'work_force',
            'structure_type' => 'structure_type',
        ];
    }

    private function nextProjectNo(): string
    {
        $year = now()->format('Y');
        // Exactly four characters after the year: a plain "%" would also match
        // sub-project numbers (PRJ-2026-0017-01), whose last four characters
        // ("7-01") read back as 7 and hand out a number that is already taken.
        $latest = Project::withTrashed()
            ->where('project_no', 'like', "PRJ-{$year}-____")
            ->orderByDesc('project_no')
            ->value('project_no');

        $next = $latest ? ((int) substr($latest, -4)) + 1 : 1;

        return 'PRJ-' . $year . '-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Sub-project numbers derive from the parent (e.g. PRJ-2026-0001 → …-01, -02),
     * making the relationship obvious at a glance. Sequence is per-parent.
     */
    private function subProjectNo(Project $parent): string
    {
        $latest = Project::withTrashed()
            ->where('parent_id', $parent->id)
            ->where('project_no', 'like', $parent->project_no . '-%')
            ->orderByDesc('project_no')
            ->value('project_no');

        $next = $latest ? ((int) substr($latest, -2)) + 1 : 1;

        return $parent->project_no . '-' . str_pad((string) $next, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Prefill the project form for a sub-project: carry the parent's details
     * over so only what differs has to be typed. The cost starts at zero rather
     * than inheriting the parent's — a sub-project is a slice of the work, not
     * a copy of the whole budget. Everything stays editable.
     */
    private function subProjectFormData(Project $parent, string $projectNo): array
    {
        return [
            ...$this->projectFormData($parent),
            'id' => null,
            'title' => $this->subProjectTitle($parent, $projectNo),
            'status' => 'PLANNING',
            'project_cost' => 0,
            'deadline' => optional($parent->deadline)->format('Y-m-d'),
            'duration_basis' => $parent->duration_basis ?? Project::BASIS_CALENDAR,
        ];
    }

    /**
     * The title a new sub-project opens with, built from the parent's title and
     * the sequence its number ends in, so a tree still reads as a tree when
     * nobody bothers to retype it. The field stays editable.
     */
    private function subProjectTitle(Project $parent, string $projectNo): string
    {
        // In capitals, as every title is stored (see Project::title()).
        $suffix = ' — SUB-PROJECT ' . substr($projectNo, -2);

        // Titles are capped at 255; trim the parent's so the suffix always fits
        // and the prefill can never be rejected by its own validation.
        $stem = mb_substr(trim($parent->title), 0, 255 - mb_strlen($suffix));

        return rtrim($stem) . $suffix;
    }

    private function projectListData(Project $project): array
    {
        return [
            'id' => $project->id,
            'project_no' => $project->project_no,
            'title' => $project->title,
            'type' => Project::typeLabel($project->project_type),
            'progress' => $project->effectiveCompletionPercent(),
            'project_manager' => $project->project_manager_name ?? $project->manager?->name ?? 'Unassigned',
            'encoded_by' => $project->creator?->name ?? 'Unassigned',
            'dept_owner' => $project->dept_owner,
            'status' => self::STATUS_LABELS[$project->status_key] ?? $project->status_key,
            'created_at' => $project->created_at?->format('M d, Y h:i A'),
            'budget_total' => (float) $project->budget_total,
            'budget_base' => (float) $project->budget_base,
            'budget_paid' => (float) $project->budget_paid,
            'deadline' => optional($project->deadline)->format('M d, Y') ?? '—',
            'days_remaining' => $project->deadline ? $project->daysUntilDeadline() : null,
            'duration_basis' => $project->duration_basis ?? Project::BASIS_CALENDAR,
            // Sub-projects are never rows of their own in this list; they are
            // listed under their parent's number, and only when asked for.
            'sub_projects' => $project->children->map(fn (Project $child) => [
                'id'         => $child->id,
                'project_no' => $child->project_no,
                // Sub-projects are listed by the NTP they came from; the
                // project number is the fallback for ones created by hand.
                'ntp_no'     => $child->sourceNtp?->ntp_no,
                'title'      => $child->title,
                'status'     => self::STATUS_LABELS[$child->status_key] ?? $child->status_key,
            ])->values(),
            'can' => [
                'update' => auth()->user()->can('update', $project),
                'delete' => auth()->user()->can('delete', $project),
            ],
        ];
    }

    private function projectDetailData(Project $project): array
    {
        $daysElapsed = $project->daysElapsed();
        $daysRemaining = $project->daysRemaining();

        return [
            'id' => $project->id,
            'project_no' => $project->project_no,
            'title' => $project->title,
            'site' => $project->site,
            'project_manager' => $project->project_manager_name ?? $project->manager?->name ?? 'Unassigned',
            'encoded_by' => $project->creator?->name ?? 'Unassigned',
            'encoded_at' => $project->created_at?->format('M d, Y h:i A') ?? '-',
            'status' => self::STATUS_LABELS[$project->status_key] ?? $project->status_key,
            'status_key' => $project->status_key,
            'deadline' => optional($project->deadline)->format('M d, Y') ?? '-',
            'days_elapsed' => $daysElapsed,
            'days_remaining' => $daysRemaining,
            'duration_basis' => $project->duration_basis ?? Project::BASIS_CALENDAR,
            // The days a working-days project skips besides Sundays, so the
            // NTP baseline end is suggested the way the server counts it.
            'holidays' => $project->usesWorkingDays() ? Holiday::activeDates() : [],
            'budget_total' => (float) $project->budget_total,
            'budget_base' => (float) $project->budget_base,
            'budget_paid' => (float) $project->budget_paid,
            'completion_percent' => $project->effectiveCompletionPercent(),
            'project_health' => $project->health(),
            'asset_id' => $project->asset_id,
            'cost_code' => $project->cost_code,
            'wr_no' => $project->wr_no,
            'wr_date' => optional($project->wr_date)->format('M d, Y') ?? '-',
            'priority' => $project->priority,
            'dept_owner' => $project->dept_owner,
            'owner_email' => $project->owner_email ?? '-',
            'cls' => $project->class_name,
            'category' => $project->category,
            'service_type' => $project->service_type,
            'work_force' => $project->work_force,
            'jip' => $project->jip ? 'Yes' : 'No',
            'structure_type' => $project->structure_type ?? '-',
            'technical_plans' => [
                'civil' => $project->need_civil,
                'electrical' => $project->need_electrical,
                'mechanical' => $project->need_mechanical,
            ],
            'admin_notes'          => $project->notes ?? 'No notes recorded.',
            'owner_name'           => $project->projectRequest?->requester?->name ?? $project->dept_owner,
            'project_request_id'   => $project->project_request_id,
            'project_type'         => $project->project_type ?? 'minor',
            'proposal_document_url'=> $project->proposal_document
                ? Storage::disk('public')->url($project->proposal_document)
                : null,
            'status_logs' => $project->statusLogs->map(fn ($log) => [
                'id' => $log->id,
                'date' => $log->created_at?->format('M d, Y') ?? '',
                'time' => $log->created_at?->format('h:i A') ?? '',
                'user' => $log->user?->name ?? 'System',
                'status' => $log->status_label,
                'status_key' => $log->status_key,
                'remarks' => $log->remarks ?? '',
            ]),
            'completion'  => $this->completionData($project),
            'schedule'    => $this->scheduleData($project),
            'signatories' => $this->signatoryData($project),
            // Sub-project links: the parent (if this is a sub-project) and any
            // children (if this is a parent). Hidden from the management list,
            // so this is the primary way to navigate between them.
            'parent' => $project->parent ? [
                'id'         => $project->parent->id,
                'project_no' => $project->parent->project_no,
                'title'      => $project->parent->title,
            ] : null,
            'sub_projects' => $project->children->map(fn (Project $child) => [
                'id'                 => $child->id,
                'project_no'         => $child->project_no,
                'title'              => $child->title,
                'status'             => self::STATUS_LABELS[$child->status_key] ?? $child->status_key,
                'completion_percent' => $child->completion_percent,
            ])->values(),
            'can' => [
                'update' => auth()->user()->can('update', $project),
                'delete' => auth()->user()->can('delete', $project),
            ],
        ];
    }

    /**
     * Duration and actual dates for the project overview, at a glance.
     *
     * The duration is the one quoted on the RFQ behind the latest live NTP —
     * the contract the work runs to — or else the newest RFQ that names one.
     * Actual dates only exist once the completion certificate's Construction
     * schedule is filled, so the NTP baseline rides along to show until then.
     *
     * @return array{duration_days: ?int, actual_start: ?string, actual_end: ?string, baseline_start: ?string, baseline_end: ?string}
     */
    private function scheduleData(Project $project): array
    {
        $ntp = $project->ntps()->where('status', '!=', 'rejected')->with('rfq')->first();
        $completion = $project->completion;
        $fmt = fn ($date) => $date?->format('M d, Y');

        return [
            'duration_days'  => $ntp?->rfq?->duration_days
                ?? $project->rfqs()->whereNotNull('duration_days')->value('duration_days'),
            'actual_start'   => $fmt($completion?->con_actual_start),
            'actual_end'     => $fmt($completion?->con_actual_end),
            'baseline_start' => $fmt($ntp?->baseline_start),
            'baseline_end'   => $fmt($ntp?->baseline_end),
        ];
    }

    /**
     * Serialize the saved completion record (dates as Y-m-d for form inputs),
     * or null if the project has not been completed/filled yet.
     */
    private function completionData(Project $project): ?array
    {
        $c = $project->completion;
        if (! $c) {
            return null;
        }

        $d = fn ($date) => optional($date)->format('Y-m-d');

        $certificateSaved = $c->isCertificateFilled();

        return [
            'certificate_saved'   => $certificateSaved,
            'reference_no'        => $c->reference_no,
            'sub_project_title'   => $c->sub_project_title,
            'classification'      => $c->classification,
            'plan_baseline_start' => $d($c->plan_baseline_start),
            'plan_baseline_end'   => $d($c->plan_baseline_end),
            'plan_actual_start'   => $d($c->plan_actual_start),
            'plan_actual_end'     => $d($c->plan_actual_end),
            'con_baseline_start'  => $d($c->con_baseline_start),
            'con_baseline_end'    => $d($c->con_baseline_end),
            'con_actual_start'    => $d($c->con_actual_start),
            'con_actual_end'      => $d($c->con_actual_end),
            'contractor'          => $c->contractor,
            'baseline_amount'     => $c->baseline_amount !== null ? (float) $c->baseline_amount : null,
            'actual_amount'       => $c->actual_amount !== null ? (float) $c->actual_amount : null,
            'payment_status'      => $c->payment_status,
            'completion_status'   => $c->completion_status,
            'request_date'        => $d($c->request_date),
            'date_prepared'       => $d($c->date_prepared),
            'issued_on'           => $d($c->issued_on),
            'received_by'         => $c->received_by,
            'accepted_by'         => $c->accepted_by,
            'acknowledged_by'     => $c->acknowledged_by,
            'photos'              => collect($c->photos ?? [])
                ->map(fn ($p) => ['path' => $p, 'url' => Storage::disk('public')->url($p)])
                ->values()
                ->all(),
        ];
    }

    /**
     * Names printed on the completion certificates. The three PMD-side roles
     * come from Signatory Settings; "Prepared by" is always the project creator.
     */
    private function signatoryData(Project $project): array
    {
        return [
            'prepared_by'           => $project->creator?->name ?? '',
            'pmd_assistant_manager' => (string) Setting::get('signatory_pmd_assistant_manager', ''),
            'pmd_manager'           => (string) Setting::get('signatory_pmd_manager', ''),
            'ecs_division_manager'  => (string) Setting::get('signatory_ecs_division_manager', ''),
            'operations_director'   => (string) Setting::get('signatory_operations_director', ''),
        ];
    }

    private function projectFormData(Project $project): array
    {
        return [
            'id' => $project->id,
            'title' => $project->title,
            'project_manager' => (string) $project->project_manager_id,
            'site' => $project->site,
            'asset_id' => $project->asset_id,
            'cls' => $project->class_name,
            'priority' => $project->priority,
            'status' => $project->status_key,
            'work_force' => $project->work_force,
            'wr_no' => $project->wr_no,
            'wr_date' => optional($project->wr_date)->format('Y-m-d'),
            'dept_owner' => $project->dept_owner,
            'cost_code' => $project->cost_code,
            'category' => $project->category,
            'service_type' => $project->service_type,
            'deadline' => optional($project->deadline)->format('Y-m-d'),
            'duration_basis' => $project->duration_basis ?? Project::BASIS_CALENDAR,
            'actual_start' => optional($project->completion?->con_actual_start)->format('Y-m-d') ?? '',
            'actual_end' => optional($project->completion?->con_actual_end)->format('Y-m-d') ?? '',
            'project_cost' => (float) $project->budget_base,
            'owner_email' => $project->owner_email ?? '',
            'structure_type' => $project->structure_type ?? '',
            'jip' => $project->jip,
            'need_civil' => $project->need_civil,
            'need_electrical' => $project->need_electrical,
            'need_mechanical' => $project->need_mechanical,
            'notes' => $project->notes ?? '',
            'project_type' => $project->project_type ?? 'minor',
            'proposal_document_url' => $project->proposal_document
                ? Storage::disk('public')->url($project->proposal_document)
                : null,
        ];
    }

    private function projectFormDataFromRequest(ProjectRequest $request): array
    {
        return [
            'project_request_id' => (string) $request->id,
            'title' => $request->title,
            // The engineer the PMD Department Manager assigned, while they are
            // still an engineer (and so in the dropdown). Left empty, the form
            // falls back to the engineer registering the project.
            'project_manager' => $request->assignedEngineer?->hasRole(User::ROLE_ENGINEER)
                ? (string) $request->assigned_engineer_id
                : '',
            'site' => $request->job_location ?? '',
            'asset_id' => '',
            'cls' => '',
            'priority' => '',
            'status' => 'PLANNING',
            'work_force' => '',
            'wr_no' => $request->request_no ?? '',
            'wr_date' => now()->format('Y-m-d'),
            'dept_owner' => $request->requester?->department ?? '',
            'cost_code' => $request->costcode ?? '',
            'category' => '',
            'service_type' => '',
            'deadline' => now()->addDays(30)->format('Y-m-d'),
            'owner_email' => $request->requester?->email ?? '',
            'structure_type' => '',
            'jip' => false,
            'need_civil' => false,
            'need_electrical' => false,
            'need_mechanical' => false,
            'notes' => '',
        ];
    }

    private function statusKeyFromName(string $name): string
    {
        $existing = array_search($name, self::STATUS_LABELS, true);

        return $existing ?: strtoupper(str_replace([' ', '-', '/', '&'], ['_', '_', '_', 'AND'], $name));
    }

}
