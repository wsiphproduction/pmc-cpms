<?php

namespace App\Models;

use App\Models\Concerns\HasFileVersions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class Project extends Model
{
    use HasFactory, SoftDeletes, HasFileVersions;

    /**
     * How deep the project tree may go: a project, its sub-projects, and
     * theirs. `depth()` is 1-based, so the deepest allowed project is at 3.
     */
    public const MAX_DEPTH = 3;

    /** Human-readable label for each status_key. */
    public const STATUS_LABELS = [
        'PLANNING' => 'For Planning',
        'RFQ_SUBMITTED' => 'RFQ/RFP Submitted',
        'PROPOSAL_REVIEW' => 'Proposal Under Review',
        'DESIGN_REVIEW' => 'Detailed Design Under Review',
        'EXEC_ENDORSED' => 'Endorsed for Executive Approval',
        'NTP_PROCESSING' => 'NTP & Contract Processing',
        'SCHEDULING' => 'For Scheduling',
        'ONGOING' => 'Ongoing',
        'ON_HOLD' => 'On Hold',
        'COMPLETED' => 'Completed',
        'CLOSED' => 'Closed',
        'CANCELED' => 'Canceled',
    ];

    /**
     * How a project counts its days. Calendar days count every day; working
     * days are Monday to Saturday, less the holidays on the Holidays master
     * list. Durations, the NTP baseline end and the timeline all follow the
     * project's basis.
     */
    public const BASIS_CALENDAR = 'calendar';
    public const BASIS_WORKING = 'working';
    public const DURATION_BASES = [self::BASIS_CALENDAR, self::BASIS_WORKING];

    protected $fillable = [
        'project_no',
        'parent_id',
        'source_ntp_id',
        'project_request_id',
        'title',
        'project_manager_id',
        'project_manager_name',
        'site',
        'asset_id',
        'class_name',
        'priority',
        'status_key',
        'work_force',
        'wr_no',
        'wr_date',
        'dept_owner',
        'cost_code',
        'category',
        'service_type',
        'deadline',
        'duration_basis',
        'owner_email',
        'structure_type',
        'jip',
        'need_civil',
        'need_electrical',
        'need_mechanical',
        'notes',
        'budget_total',
        'budget_base',
        'budget_paid',
        'completion_percent',
        'created_by',
        'project_type',
        'proposal_document',
    ];

    protected $casts = [
        'wr_date' => 'date',
        'deadline' => 'date',
        'jip' => 'boolean',
        'need_civil' => 'boolean',
        'need_electrical' => 'boolean',
        'need_mechanical' => 'boolean',
        'budget_total' => 'decimal:2',
        'budget_base' => 'decimal:2',
        'budget_paid' => 'decimal:2',
        'completion_percent' => 'integer',
        'created_by' => 'integer',
        'project_manager_id' => 'integer',
        'parent_id' => 'integer',
        'source_ntp_id' => 'integer',
    ];

    /** Titles are kept in capitals, however they were typed or imported. */
    protected function title(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => $value === null ? null : mb_strtoupper(trim($value)));
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'project_manager_id');
    }

    // ── Sub-project relations ─────────────────────────────────────────────

    /** The main project this sub-project belongs to (null for main projects). */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'parent_id');
    }

    /** Sub-projects spawned from this project's issued NTPs. */
    public function children(): HasMany
    {
        return $this->hasMany(Project::class, 'parent_id')->latest();
    }

    // ── Walking the tree ──────────────────────────────────────────────────

    /**
     * Where this project sits in its tree, counting from 1: a top-level
     * project is 1, its sub-project 2, and a sub-sub-project 3.
     */
    public function depth(): int
    {
        $depth   = 1;
        $ancestor = $this->parent;

        while ($ancestor !== null) {
            $depth++;
            $ancestor = $ancestor->parent;
        }

        return $depth;
    }

    /** Whether the tree has room for another level under this project. */
    public function canHaveSubProjects(): bool
    {
        return $this->depth() < self::MAX_DEPTH;
    }

    /**
     * The top-level project this one hangs from — itself, when it is already
     * the root. A sub-project carries no request of its own, so ownership
     * questions resolve here.
     */
    public function rootAncestor(): self
    {
        $project = $this;

        while ($project->parent !== null) {
            $project = $project->parent;
        }

        return $project;
    }

    /** Every project below this one, at any depth. */
    public function descendants(): Collection
    {
        return $this->children->flatMap(
            fn (self $child) => collect([$child])->concat($child->descendants())
        );
    }

    /**
     * This project's id together with every descendant's — what a roll-up
     * across the whole subtree filters on.
     */
    public function subtreeIds(): array
    {
        return collect([$this->id])
            ->concat($this->descendants()->pluck('id'))
            ->all();
    }

    /** The issued NTP a sub-project was created from (null for main projects). */
    public function sourceNtp(): BelongsTo
    {
        return $this->belongsTo(ProjectNtp::class, 'source_ntp_id');
    }

    public function projectRequest(): BelongsTo
    {
        return $this->belongsTo(ProjectRequest::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(ProjectStatusLog::class)->latest();
    }

    public function completion(): HasOne
    {
        return $this->hasOne(ProjectCompletion::class);
    }

    // ── Hub relations ─────────────────────────────────────────────────────

    public function rfqs(): HasMany
    {
        return $this->hasMany(ProjectRfq::class)->latest();
    }

    public function ntps(): HasMany
    {
        return $this->hasMany(ProjectNtp::class)->latest();
    }

    public function permits(): HasMany
    {
        return $this->hasMany(ProjectPermit::class)->latest();
    }

    public function variationOrders(): HasMany
    {
        return $this->hasMany(ProjectVariationOrder::class)->latest();
    }

    public function qualityDocs(): HasMany
    {
        return $this->hasMany(ProjectQualityDoc::class)->latest();
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(ProjectContract::class)->latest();
    }

    public function emsRegisterEntries(): HasMany
    {
        return $this->hasMany(ProjectEmsRegisterEntry::class)->latest();
    }

    /** Contractor Performance Evaluations, one per evaluation period. */
    public function contractorEvaluations(): HasMany
    {
        return $this->hasMany(ContractorEvaluation::class)->latest('id');
    }

    /** Hub documents with an electronic approver process (safety, geological, billing validation, completion). */
    public function assessments(): HasMany
    {
        return $this->hasMany(ProjectAssessment::class)->latest('id');
    }

    /** Non-compliance records against the project's contractors. */
    public function contractorFindings(): HasMany
    {
        return $this->hasMany(ContractorFinding::class)->latest('id');
    }

    /** Files across the hub's document-register sections (SOW, BOQ, as-built…). */
    public function documents(): HasMany
    {
        return $this->hasMany(ProjectDocument::class)->latest();
    }

    public function mtrDocs(): HasMany
    {
        return $this->hasMany(ProjectMtrDoc::class)->latest();
    }

    public function meetingMinutes(): HasMany
    {
        return $this->hasMany(ProjectMeetingMinute::class)->orderByDesc('meeting_date')->orderByDesc('id');
    }

    public function photoAlbums(): HasMany
    {
        return $this->hasMany(ProjectPhotoAlbum::class)->orderByDesc('photo_date')->orderByDesc('id');
    }

    public function emsSurveyReports(): HasMany
    {
        return $this->hasMany(EmsSurveyReport::class)->latest('id');
    }

    public function billings(): HasMany
    {
        return $this->hasMany(ProjectBilling::class)->latest();
    }

    public function iocItems(): HasMany
    {
        return $this->hasMany(ProjectIocItem::class)->latest();
    }

    public function weeklyReports(): HasMany
    {
        return $this->hasMany(ProjectWeeklyReport::class)->latest('submitted_date');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(ProjectTask::class)->orderBy('target_date');
    }

    /**
     * "Major" or "Minor" for display, from the project type chosen on the
     * form. (The hidden Class field is no guide: it is usually blank.)
     */
    public static function typeLabel(?string $projectType): string
    {
        return $projectType === 'major' ? 'Major' : 'Minor';
    }

    /** The NTP steps this project names somebody other than the default to sign. */
    public function ntpSignatories(): HasMany
    {
        return $this->hasMany(ProjectNtpSignatory::class);
    }

    /**
     * Whoever this project names to sign the given NTP step, or null when the
     * step stays with its default holder. A named account since removed
     * counts as no one, so the step falls back rather than stalling.
     */
    public function ntpSignatoryFor(string $role): ?User
    {
        return $this->ntpSignatories->firstWhere('role', $role)?->user;
    }

    // ── Sub-project roll-ups ──────────────────────────────────────────────
    //
    // A project always reports its own physical completion (its own weekly
    // reports). When it also has sub-projects, its headline completion blends
    // the project's own value with each sub-project's, equally weighted — but
    // entries still at 0% (not yet started/reported) are skipped so a freshly
    // created sub-project doesn't drag the number down (own 40% + sub 0% → 40%;
    // own 40% + subs 30% & 60% → 43%). Financials stay independent.

    /** Children used for roll-ups; prefers the eager-loaded relation to avoid N+1. */
    private function rollupChildren()
    {
        return $this->relationLoaded('children') ? $this->children : $this->children()->get();
    }

    public function hasSubProjects(): bool
    {
        return $this->rollupChildren()->isNotEmpty();
    }

    /**
     * Physical completion. With no sub-projects it's the project's own value;
     * with sub-projects it's the equal-weighted average of the project's own
     * value and each sub-project's, ignoring entries that are still at 0%.
     * When every entry is 0%, the result is 0%.
     */
    public function effectiveCompletionPercent(): int
    {
        $children = $this->rollupChildren();

        if ($children->isEmpty()) {
            return (int) $this->completion_percent;
        }

        // Each child contributes its own rolled-up figure, not its raw one, so
        // the tree folds one level at a time: a sub-sub-project's progress
        // reaches the root through its parent rather than being averaged in
        // flat beside it.
        $reported = $children->map(fn (self $child) => (float) $child->effectiveCompletionPercent())
            ->push((float) $this->completion_percent)
            ->filter(fn ($v) => $v > 0);

        return $reported->isEmpty() ? 0 : (int) round($reported->avg());
    }

    /**
     * Re-derive the project's own completion from its latest weekly report.
     * Called whenever a report is added or removed, from either the operations
     * hub or the Weekly Status module.
     */
    public function refreshCompletionFromReports(): void
    {
        $this->update(['completion_percent' => $this->weeklyReports()->first()?->completion_pct ?? 0]);
    }

    /**
     * Re-derive the project cost: the contracted base plus every approved
     * variation order. Pending and rejected variations are not authorised
     * spend, so they leave the figure alone — the same rule billings use,
     * where only an approved statement counts as paid.
     *
     * Called whenever a variation is raised, edited, re-statused or removed,
     * and whenever the project form re-saves the base cost.
     */
    public function refreshBudgetTotal(): void
    {
        $approvedVariations = (float) $this->variationOrders()
            ->where('status', 'approved')
            ->sum('amount');

        $this->update(['budget_total' => (float) $this->budget_base + $approvedVariations]);
    }

    // ── Health / KPI ──────────────────────────────────────────────────────

    public function usesWorkingDays(): bool
    {
        return $this->duration_basis === self::BASIS_WORKING;
    }

    /** "71 calendar days" / "1 working day", per the project's basis. */
    public function durationLabel(?int $days): string
    {
        if ($days === null) {
            return '';
        }

        return $days . ' ' . ($this->usesWorkingDays() ? 'working' : 'calendar') . ' day' . ($days === 1 ? '' : 's');
    }

    /**
     * Signed day count from $from to $to (both taken at start of day). With
     * working days, Sundays and the active holidays on the Holidays master
     * list are skipped — matching the calendar diff when none falls between.
     */
    public static function countDays(Carbon $from, Carbon $to, bool $workingDays): int
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();

        if (! $workingDays) {
            return (int) $from->diffInDays($to, false);
        }

        // Sundays after a fixed Sunday (1970-01-04) up to and including $d, so
        // the Sundays in (from, to] are the difference of two of these.
        $sundaysUpTo = fn (Carbon $d) => intdiv((int) Carbon::create(1970, 1, 4)->diffInDays($d), 7);

        $sign = $to->lt($from) ? -1 : 1;
        [$start, $end] = $sign === 1 ? [$from, $to] : [$to, $from];

        return $sign * ((int) $start->diffInDays($end)
            - ($sundaysUpTo($end) - $sundaysUpTo($start))
            - Holiday::workingDaysOffBetween($start, $end));
    }

    public function daysElapsed(): int
    {
        if (! $this->created_at) {
            return 0;
        }

        return max(0, self::countDays($this->created_at, now(), $this->usesWorkingDays()));
    }

    public function daysRemaining(): int
    {
        return max(0, $this->daysUntilDeadline());
    }

    /**
     * Signed counterpart to daysRemaining(): negative once the deadline has
     * passed, so callers can tell "due today" apart from "already delayed".
     */
    public function daysUntilDeadline(): int
    {
        $deadline = $this->deadline ? Carbon::parse($this->deadline) : now();

        return self::countDays(now(), $deadline, $this->usesWorkingDays());
    }

    /**
     * "On-Time" requires actual completion to be at least the admin-configured
     * `project_completion_kpi` percentage of the completion expected from time elapsed
     * (e.g. 50% of the timeline elapsed with an 80% KPI expects >= 40% actual completion).
     */
    public function health(): string
    {
        $completion = $this->effectiveCompletionPercent();

        if ($completion >= 100) {
            // Finished on or before the deadline is "Ahead"; finished after
            // (or with no deadline to beat) is simply "Completed".
            if ($this->deadline && now()->startOfDay()->lte(Carbon::parse($this->deadline)->startOfDay())) {
                return 'Ahead';
            }

            return 'Completed';
        }

        $daysElapsed = $this->daysElapsed();
        $daysRemaining = $this->daysRemaining();
        $totalDays = $daysElapsed + $daysRemaining;

        if ($totalDays <= 0) {
            return $daysRemaining === 0 ? 'Delayed' : 'On-Time';
        }

        $expectedPercent = min(100, ($daysElapsed / $totalDays) * 100);
        if ($expectedPercent <= 0) {
            return 'On-Time';
        }

        $kpiThreshold = (float) Setting::get('project_completion_kpi', 80);
        $onTrackRatio = ($completion / $expectedPercent) * 100;

        return $onTrackRatio < $kpiThreshold ? 'Delayed' : 'On-Time';
    }

    // ── Engineer in charge ────────────────────────────────────────────────
    //
    // The project manager named on the project. Only a project that names
    // nobody falls back to whoever registered it, so handing a project to
    // another engineer moves it off the previous one's hands entirely —
    // `created_by` keeps recording who encoded it, and nothing more.

    public function engineerInChargeId(): ?int
    {
        return $this->project_manager_id ?? $this->created_by;
    }

    public function isHandledBy(User $user): bool
    {
        return $this->engineerInChargeId() === $user->id;
    }

    /** Query counterpart of isHandledBy(). */
    public function scopeHandledBy(Builder $query, User|int $user): Builder
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $query->where(fn (Builder $q) => $q
            ->where('project_manager_id', $userId)
            ->orWhere(fn (Builder $unassigned) => $unassigned
                ->whereNull('project_manager_id')
                ->where('created_by', $userId)));
    }

    // ── Department ownership ──────────────────────────────────────────────

    /**
     * Narrow a project query to what a user is allowed to see. Internal roles
     * run the whole portfolio, so for them this is a no-op; a department user
     * sees only their own department's work.
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user === null || $user->hasRole(User::INTERNAL_ROLES)) {
            return $query;
        }

        return $query->forDepartmentUser($user);
    }

    /**
     * Projects a department user owns: the ones they raised the request for,
     * plus the ones their department is down as owner of. Applied on its own
     * (rather than through `visibleTo`) where even an internal user should be
     * held to their own department's queue.
     *
     * A sub-project carries no request of its own, so the filter also reaches
     * up the tree — bounded by MAX_DEPTH, since each level nests another
     * `whereHas`.
     */
    public function scopeForDepartmentUser(Builder $query, ?User $user, int $levels = self::MAX_DEPTH): Builder
    {
        if ($user === null) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user, $levels) {
            $q->whereHas('projectRequest', fn (Builder $r) => $r->where('requester_id', $user->id));

            if (filled($user->department)) {
                $q->orWhere('dept_owner', $user->department);
            }

            if ($levels > 1) {
                $q->orWhereHas('parent', fn (Builder $p) => $p->forDepartmentUser($user, $levels - 1));
            }
        });
    }

    /**
     * Whether the project belongs to the user's department. Sub-projects
     * inherit the owner from their parent, so a blank one falls back to the
     * root's.
     */
    public function belongsToDepartmentOf(User $user): bool
    {
        if (blank($user->department)) {
            return false;
        }

        $owner = $this->dept_owner ?: $this->rootAncestor()->dept_owner;

        // Case-insensitive, to match how the SQL Server comparison behaves in
        // `scopeForDepartmentUser`.
        return filled($owner) && strcasecmp((string) $owner, (string) $user->department) === 0;
    }

    /**
     * Projects owned by a department in the user's division. Like
     * `forDepartmentUser`, a sub-project inherits its owner from up the tree.
     */
    public function scopeForDivisionUser(Builder $query, ?User $user, int $levels = self::MAX_DEPTH): Builder
    {
        if ($user === null || blank($user->division)) {
            return $query->whereRaw('1 = 0');
        }

        $departments = Department::where('division', $user->division)->pluck('name');

        return $query->where(function (Builder $q) use ($user, $departments, $levels) {
            $q->whereIn('dept_owner', $departments);

            if ($levels > 1) {
                $q->orWhereHas('parent', fn (Builder $p) => $p->forDivisionUser($user, $levels - 1));
            }
        });
    }

    /**
     * Whether the project's owning department sits in the user's division.
     * The department carries its division by name on the master list.
     */
    public function belongsToDivisionOf(User $user): bool
    {
        $division = $this->owningDivision();

        return filled($division) && filled($user->division)
            && strcasecmp((string) $division, (string) $user->division) === 0;
    }

    /** The division of the department that owns this project, if it has one. */
    public function owningDivision(): ?string
    {
        $owner = $this->dept_owner ?: $this->rootAncestor()->dept_owner;

        if (blank($owner)) {
            return null;
        }

        return Department::where('name', $owner)->value('division');
    }

    /**
     * The division manager users waiting on this project's last NTP
     * signature: the manager users of the owning department's division,
     * whatever site the work is on.
     */
    public function divisionAudience(): Collection
    {
        $division = $this->owningDivision();

        if (blank($division)) {
            return collect();
        }

        return User::whereHas('roles', fn (Builder $q) => $q->where('name', User::ROLE_DIVISION_MANAGER_USER))
            ->where('division', $division)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values();
    }

    /**
     * The division manager users who have taken this project's site. They
     * sign the Division Manager's step of its NTPs in place of the office
     * holder; the last step stays with the owning division. Empty on a site
     * nobody has taken.
     */
    public function siteManagers(): Collection
    {
        return User::whereHas('roles', fn (Builder $q) => $q->where('name', User::ROLE_DIVISION_MANAGER_USER))
            ->whereNotNull('sites')
            ->orderBy('name')
            ->get(['id', 'name', 'sites'])
            ->filter(fn (User $manager) => $manager->claimsSite($this->site))
            ->values();
    }

    /**
     * The ids of everyone in the department that owns this project — who to
     * tell when there is no single requester waiting on it.
     */
    public function departmentAudience(): Collection
    {
        $owner = $this->dept_owner ?: $this->rootAncestor()->dept_owner;

        if (blank($owner)) {
            return collect();
        }

        return User::where('department', $owner)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values();
    }

    /**
     * The engineers behind this project. The manager and the creator are
     * usually the same person, so they are de-duplicated and hear about a
     * thing once.
     */
    public function team(): Collection
    {
        return collect([$this->manager, $this->creator])
            ->filter()
            ->unique('id')
            ->values();
    }

    // ── Notifications ─────────────────────────────────────────────────────

    public function notifyRequester(string $message, ?string $link = null): void
    {
        $requesterId = $this->projectRequest?->requester_id;

        if ($requesterId && $requesterId !== auth()->id()) {
            Notification::notify($requesterId, $message, $link ?? route('projects.show', $this->id, absolute: false));
        }
    }
}
