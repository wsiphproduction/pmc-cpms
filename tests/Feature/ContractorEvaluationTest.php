<?php

use App\Models\ContractorEvaluation;
use App\Models\Project;
use App\Models\ProjectNtp;
use App\Models\Supplier;
use App\Models\User;
use App\Support\ContractorEvaluationScoring as Scoring;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

function cpeUser(string $role): User
{
    Role::firstOrCreate(['name' => $role]);

    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

/** A project whose contractor, Acme Builders, holds an NTP on it and is on Master Data. */
function cpeProject(User $engineer): Project
{
    $project = cpeBareProject($engineer);

    cpeNtp($project, 'Acme Builders');
    Supplier::firstOrCreate(['company' => 'Acme Builders'], ['is_active' => true]);

    return $project;
}

function cpeNtp(Project $project, string $contractor, string $status = 'issued'): ProjectNtp
{
    return ProjectNtp::create([
        'project_id'      => $project->id,
        'ntp_no'          => 'NTP-' . uniqid(),
        'contractor_name' => $contractor,
        'baseline_start'  => '2026-01-01',
        'baseline_end'    => '2026-06-01',
        'approved_cost'   => 100000,
        'status'          => $status,
    ]);
}

function cpeBareProject(User $engineer): Project
{
    return Project::create([
        'project_no'           => 'PRJ-CPE-' . uniqid(),
        'title'                => 'Evaluated Project',
        'project_manager_id'   => $engineer->id,
        'project_manager_name' => $engineer->name,
        'site'                 => 'Main Plant',
        'asset_id'             => 'A1',
        'class_name'           => 'Minor',
        'priority'             => '1',
        'status_key'           => 'ONGOING',
        'work_force'           => 'Contractor',
        'wr_no'                => 'WR-1',
        'wr_date'              => now(),
        'dept_owner'           => 'Engineering',
        'cost_code'            => 'CC-001',
        'category'             => 'General',
        'service_type'         => 'Repair',
        'deadline'             => now()->addDays(30),
        'created_by'           => $engineer->id,
    ]);
}

/** Every criterion of a category given the same rating. */
function cpeRatings(string $category, int $rating): array
{
    return array_fill_keys(Scoring::criterionKeys($category), $rating);
}

function cpeCreate($test, User $engineer, Project $project, array $overrides = []): ContractorEvaluation
{
    $test->actingAs($engineer)->post(route('hub.evaluations.store', $project), [
        'period_type'     => 'monthly',
        'period_label'    => 'October 2026',
        'contractor_name' => 'Acme Builders',
        ...$overrides,
    ])->assertSessionHasNoErrors();

    return ContractorEvaluation::latest('id')->firstOrFail();
}

/** Rate every category at the given rating, each with one piece of evidence. */
function cpeRateAll($test, User $engineer, Project $project, ContractorEvaluation $evaluation, int $rating = 4): void
{
    foreach (array_keys(Scoring::categories()) as $category) {
        $test->actingAs($engineer)->post(route('hub.evaluations.category', [$project, $evaluation, $category]), [
            'ratings'  => cpeRatings($category, $rating),
            'evidence' => [UploadedFile::fake()->create("{$category}.pdf", 20, 'application/pdf')],
        ])->assertSessionHasNoErrors();
    }
}

// ── Scoring ──────────────────────────────────────────────────────────────

it('defines eight categories whose criterion weights add up to 100', function () {
    $categories = Scoring::categories();

    expect($categories)->toHaveCount(8);

    $total = 0;
    foreach ($categories as $category) {
        $sum = array_sum(array_column($category['criteria'], 'weight'));
        expect(round($sum, 2))->toBe(round((float) $category['weight'], 2));
        $total += $sum;
    }

    expect(round($total, 2))->toBe(100.0);
});

it('scores a category as (rating / 5) x weight and leaves a partly rated one unscored', function () {
    // The framework's worked example: a 4 across Schedule (20%) is 16 points.
    expect(Scoring::categoryScore('schedule', cpeRatings('schedule', 4)))->toBe(16.0);

    $partial = cpeRatings('schedule', 5);
    array_pop($partial);
    expect(Scoring::categoryScore('schedule', $partial))->toBeNull();
});

it('classifies a project score by the framework bands', function () {
    expect(Scoring::classify(94)['label'])->toBe('Excellent')
        ->and(Scoring::classify(89.99)['label'])->toBe('Very Good')
        ->and(Scoring::classify(70)['label'])->toBe('Satisfactory')
        ->and(Scoring::classify(65)['label'])->toBe('Needs Improvement')
        ->and(Scoring::classify(59.99)['label'])->toBe('Unsatisfactory')
        ->and(Scoring::classify(null))->toBeNull();
});

// ── Raising and rating ───────────────────────────────────────────────────

it('creates an evaluation with all eight categories and links the contractor on master data', function () {
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);
    $supplier = Supplier::where('company', 'Acme Builders')->firstOrFail();

    $evaluation = cpeCreate($this, $engineer, $project, ['contractor_name' => '  acme builders ']);

    expect($evaluation->control_no)->toStartWith('CPE-')
        ->and($evaluation->status)->toBe(ContractorEvaluation::STATUS_DRAFT)
        ->and($evaluation->contractor_name)->toBe('Acme Builders')
        ->and($evaluation->supplier_id)->toBe($supplier->id)
        ->and($evaluation->categories()->count())->toBe(8);
});

it('refuses a contractor that has no NTP on the project', function () {
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);
    Supplier::create(['company' => 'Other Builders', 'is_active' => true]);

    // On Master Data, but its only NTP is on another project or was rejected.
    cpeNtp(cpeBareProject($engineer), 'Other Builders');
    cpeNtp($project, 'Other Builders', 'rejected');

    $this->actingAs($engineer)->post(route('hub.evaluations.store', $project), [
        'period_type' => 'monthly', 'period_label' => 'October 2026', 'contractor_name' => 'Other Builders',
    ])->assertSessionHasErrors(['contractor_name' => 'This contractor has no NTP on this project. Only a contractor issued an NTP here can be evaluated.']);

    expect(ContractorEvaluation::count())->toBe(0);
});

it('refuses a contractor on the NTP that is not on the master data list', function () {
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);
    cpeNtp($project, 'Unlisted Builders');

    $this->actingAs($engineer)->post(route('hub.evaluations.store', $project), [
        'period_type' => 'monthly', 'period_label' => 'October 2026', 'contractor_name' => 'Unlisted Builders',
    ])->assertSessionHasErrors(['contractor_name' => 'This contractor is not on the Master Data contractor list. Add it there first.']);

    expect(ContractorEvaluation::count())->toBe(0);
});

it('refuses to change a draft to a contractor that cannot be evaluated', function () {
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);
    $evaluation = cpeCreate($this, $engineer, $project);

    $this->actingAs($engineer)->patch(route('hub.evaluations.update', [$project, $evaluation]), [
        'period_type' => 'monthly', 'period_label' => 'October 2026', 'contractor_name' => 'Nobody Builders',
    ])->assertSessionHasErrors('contractor_name');

    expect($evaluation->fresh()->contractor_name)->toBe('Acme Builders');
});

it('offers only contractors with an NTP on the project and a master data record', function () {
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);
    cpeNtp($project, 'Unlisted Builders');
    cpeNtp($project, 'Rejected Builders', 'rejected');
    Supplier::create(['company' => 'Rejected Builders', 'is_active' => true]);

    $this->actingAs($engineer)->get(route('projects.hub.eval-summary', $project))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('hub_data.contractors', ['Acme Builders']));
});

it('saves a category, scores it, and totals the evaluation once every category is rated', function () {
    Storage::fake('public');
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);
    $evaluation = cpeCreate($this, $engineer, $project);

    $this->actingAs($engineer)->post(route('hub.evaluations.category', [$project, $evaluation, 'schedule']), [
        'ratings'  => [...cpeRatings('schedule', 5), 'not_a_criterion' => 5],
        'comments' => 'Mobilized two days early.',
        'form'     => UploadedFile::fake()->create('form-a.pdf', 20, 'application/pdf'),
    ])->assertSessionHasNoErrors();

    $row = $evaluation->categories()->where('category', 'schedule')->first();
    expect($row->score)->toBe(20.0)
        ->and($row->ratings)->not->toHaveKey('not_a_criterion')
        ->and($row->attachments()->count())->toBe(1)
        ->and($evaluation->fresh()->total_score)->toBeNull();

    cpeRateAll($this, $engineer, $project, $evaluation, 4);

    expect($evaluation->fresh()->total_score)->toBe(80.0);
});

it('rejects a rating outside 1 to 5', function () {
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);
    $evaluation = cpeCreate($this, $engineer, $project);

    $this->actingAs($engineer)->post(route('hub.evaluations.category', [$project, $evaluation, 'schedule']), [
        'ratings' => ['ntp_compliance' => 6],
    ])->assertSessionHasErrors('ratings.ntp_compliance');
});

it('lists the evaluations on every evaluation page of the hub', function () {
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);
    cpeCreate($this, $engineer, $project);

    foreach (['eval-summary', 'eval-schedule', 'eval-coordination'] as $section) {
        $this->actingAs($engineer)->get(route("projects.hub.{$section}", $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('hub_data.evaluations.0.contractor_name', 'Acme Builders')
                ->has('hub_data.definition.categories', 8)
                ->where('hub_counts.eval-summary', 1));
    }
});

// ── Submitting and signing ───────────────────────────────────────────────

it('will not submit until every category is rated and has evidence', function () {
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);
    $evaluation = cpeCreate($this, $engineer, $project);

    $this->actingAs($engineer)->post(route('hub.evaluations.category', [$project, $evaluation, 'schedule']), [
        'ratings' => cpeRatings('schedule', 4),
    ]);

    $this->actingAs($engineer)->post(route('hub.evaluations.submit', [$project, $evaluation]))
        ->assertSessionHasErrors('submit');

    expect($evaluation->fresh()->status)->toBe(ContractorEvaluation::STATUS_DRAFT);
});

it('is reviewed by the PMD Assistant Manager and approved by the PMD Department Manager', function () {
    Storage::fake('public');
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $asst     = cpeUser(User::ROLE_PMD_ASST_MANAGER);
    $manager  = cpeUser(User::ROLE_PMD_DEPT_MANAGER);
    $project  = cpeProject($engineer);
    $evaluation = cpeCreate($this, $engineer, $project);
    cpeRateAll($this, $engineer, $project, $evaluation, 5);

    $this->actingAs($engineer)->post(route('hub.evaluations.submit', [$project, $evaluation]))->assertSessionHasNoErrors();
    $evaluation->refresh();
    expect($evaluation->status)->toBe(ContractorEvaluation::STATUS_FOR_APPROVAL)
        ->and($evaluation->currentApprovalRole())->toBe(User::ROLE_PMD_ASST_MANAGER);

    // Out of turn: the manager cannot approve before the review.
    $this->actingAs($manager)->patch(route('evaluations.approve', $evaluation))->assertForbidden();

    $this->actingAs($asst)->patch(route('evaluations.approve', $evaluation))->assertRedirect();
    expect($evaluation->fresh()->currentApprovalRole())->toBe(User::ROLE_PMD_DEPT_MANAGER);

    $this->actingAs($manager)->patch(route('evaluations.approve', $evaluation))->assertRedirect();
    $evaluation->refresh();
    expect($evaluation->status)->toBe(ContractorEvaluation::STATUS_APPROVED)
        ->and($evaluation->approved_at)->not->toBeNull()
        ->and($evaluation->total_score)->toBe(100.0);

    // Signed off, it can no longer be changed.
    $this->actingAs($engineer)->post(route('hub.evaluations.category', [$project, $evaluation, 'schedule']), [
        'ratings' => cpeRatings('schedule', 1),
    ])->assertStatus(422);
});

it('goes back to the engineer when returned, and restarts the sign-off on resubmission', function () {
    Storage::fake('public');
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $asst     = cpeUser(User::ROLE_PMD_ASST_MANAGER);
    $project  = cpeProject($engineer);
    $evaluation = cpeCreate($this, $engineer, $project);
    cpeRateAll($this, $engineer, $project, $evaluation);
    $this->actingAs($engineer)->post(route('hub.evaluations.submit', [$project, $evaluation]));

    $this->actingAs($asst)->patch(route('evaluations.return', $evaluation), [])->assertSessionHasErrors('remarks');
    $this->actingAs($asst)->patch(route('evaluations.return', $evaluation), ['remarks' => 'Attach the HSE inspection log.'])->assertRedirect();

    $evaluation->refresh();
    expect($evaluation->status)->toBe(ContractorEvaluation::STATUS_DRAFT)
        ->and($evaluation->return_remarks)->toBe('Attach the HSE inspection log.');

    $this->actingAs($engineer)->post(route('hub.evaluations.submit', [$project, $evaluation]))->assertSessionHasNoErrors();
    $evaluation->refresh();
    expect($evaluation->currentApprovalRole())->toBe(User::ROLE_PMD_ASST_MANAGER)
        ->and($evaluation->approvals()->count())->toBe(2)
        ->and($evaluation->return_remarks)->toBeNull();
});

it('deletes a draft evaluation but not one in sign-off', function () {
    Storage::fake('public');
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);

    $draft = cpeCreate($this, $engineer, $project);
    $this->actingAs($engineer)->delete(route('hub.evaluations.destroy', [$project, $draft]))->assertRedirect();
    expect(ContractorEvaluation::find($draft->id))->toBeNull();

    $submitted = cpeCreate($this, $engineer, $project, ['period_label' => 'November 2026']);
    cpeRateAll($this, $engineer, $project, $submitted);
    $this->actingAs($engineer)->post(route('hub.evaluations.submit', [$project, $submitted]));
    $this->actingAs($engineer)->delete(route('hub.evaluations.destroy', [$project, $submitted]))->assertStatus(422);
});

it('does not let someone without edit rights raise an evaluation', function () {
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $other    = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);

    $this->actingAs($other)->post(route('hub.evaluations.store', $project), [
        'period_type'     => 'monthly',
        'period_label'    => 'October 2026',
        'contractor_name' => 'Acme Builders',
    ])->assertForbidden();
});

// ── Printing forms A–H ───────────────────────────────────────────────────

it('prints the summary and forms A to H, filled in from the evaluation', function () {
    Storage::fake('public');
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);
    $evaluation = cpeCreate($this, $engineer, $project);
    cpeRateAll($this, $engineer, $project, $evaluation, 4);

    $this->actingAs($engineer)->post(route('hub.evaluations.category', [$project, $evaluation, 'hse']), [
        'ratings'            => cpeRatings('hse', 4),
        'comments'           => 'PPE lapses on the scaffold crew.',
        'corrective_actions' => 'Retrain the scaffold crew on PPE.',
    ])->assertSessionHasNoErrors();

    $html = $this->actingAs($engineer)->get(route('print.evaluation', [$project, $evaluation]))
        ->assertOk()->getContent();

    expect($html)->toContain($evaluation->control_no)
        ->toContain('PROJECT EVALUATION SUMMARY')
        ->toContain('Acme Builders')
        ->toContain('October 2026')
        ->toContain('80.00 / 100')
        ->toContain('Very Good')
        ->toContain('PPE lapses on the scaffold crew.')
        ->toContain('Retrain the scaffold crew on PPE.')
        ->toContain('hse.pdf')
        // Each form's own KPIs, from PMC's Word forms.
        ->toContain('Milestone On-Time Completion Rate')
        ->toContain('Action Resolution Rate')
        // Still a draft: marked as such, and nobody's signature stamped.
        ->toContain('class="draftmark"')
        ->not->toContain('class="stamp"');

    foreach (Scoring::categories() as $category) {
        expect($html)->toContain("{$category['letter']}. " . mb_strtoupper($category['title']));
    }
});

it('prints one form, or the summary alone', function () {
    Storage::fake('public');
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);
    $evaluation = cpeCreate($this, $engineer, $project);

    $form = $this->actingAs($engineer)->get(route('print.evaluation.form', [$project, $evaluation, 'quality']))
        ->assertOk()->getContent();
    expect($form)->toContain('B. QUALITY OF WORKMANSHIP AND TECHNICAL COMPLIANCE')
        ->not->toContain('A. PROJECT SCHEDULE AND TIMELINESS')
        ->not->toContain('PROJECT EVALUATION SUMMARY');

    $summary = $this->actingAs($engineer)->get(route('print.evaluation.summary', [$project, $evaluation]))
        ->assertOk()->getContent();
    expect($summary)->toContain('PROJECT EVALUATION SUMMARY')
        ->not->toContain('Rating Guide');

    $this->actingAs($engineer)->get(route('print.evaluation.form', [$project, $evaluation, 'nonsense']))
        ->assertNotFound();
});

it('stamps each signature the evaluation has been given', function () {
    Storage::fake('public');
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $asst     = cpeUser(User::ROLE_PMD_ASST_MANAGER);
    $manager  = cpeUser(User::ROLE_PMD_DEPT_MANAGER);
    $project  = cpeProject($engineer);
    $evaluation = cpeCreate($this, $engineer, $project);
    cpeRateAll($this, $engineer, $project, $evaluation, 5);
    $this->actingAs($engineer)->post(route('hub.evaluations.submit', [$project, $evaluation]));
    $this->actingAs($asst)->patch(route('evaluations.approve', $evaluation));

    $reviewed = $this->actingAs($engineer)->get(route('print.evaluation.summary', [$project, $evaluation]))->getContent();
    expect($reviewed)->toContain('>EVALUATED<')
        ->toContain('>REVIEWED<')
        ->toContain($asst->name)
        ->not->toContain('>APPROVED<')
        ->not->toContain('class="draftmark"');

    $this->actingAs($manager)->patch(route('evaluations.approve', $evaluation));

    $approved = $this->actingAs($engineer)->get(route('print.evaluation.summary', [$project, $evaluation]))->getContent();
    expect($approved)->toContain('>APPROVED<')
        ->toContain($manager->name)
        ->toContain('100.00 / 100')
        ->toContain('Excellent');
});

it('prints blank forms with only the project filled in', function () {
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);

    $all = $this->actingAs($engineer)->get(route('print.evaluation.blank', $project))
        ->assertOk()->getContent();
    // Titles are stored in capitals.
    expect($all)->toContain('EVALUATED PROJECT')
        ->toContain('Main Plant')
        ->toContain('PROJECT EVALUATION SUMMARY')
        ->toContain('H. COORDINATION AND RESPONSIVENESS')
        ->not->toContain('Acme Builders')
        ->not->toContain('class="draftmark"');

    $one = $this->actingAs($engineer)->get(route('print.evaluation.blank', [$project, 'hse']))
        ->assertOk()->getContent();
    expect($one)->toContain('E. HEALTH, SAFETY AND ENVIRONMENTAL COMPLIANCE')
        ->not->toContain('PROJECT EVALUATION SUMMARY');

    $this->actingAs($engineer)->get(route('print.evaluation.blank', [$project, 'nonsense']))->assertNotFound();
});

it('will not print an evaluation through another project', function () {
    Storage::fake('public');
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);
    $other    = cpeBareProject($engineer);
    $evaluation = cpeCreate($this, $engineer, $project);

    $this->actingAs($engineer)->get(route('print.evaluation', [$other, $evaluation]))->assertNotFound();
});

it('refuses an evaluation print to someone who cannot view the project', function () {
    Storage::fake('public');
    $engineer = cpeUser(User::ROLE_ENGINEER);
    $project  = cpeProject($engineer);
    $evaluation = cpeCreate($this, $engineer, $project);

    Role::firstOrCreate(['name' => User::ROLE_REQUESTOR]);
    $stranger = User::factory()->create(['department' => 'Some Other Department']);
    $stranger->assignRole(User::ROLE_REQUESTOR);

    $this->actingAs($stranger)->get(route('print.evaluation', [$project, $evaluation]))->assertForbidden();
    $this->actingAs($stranger)->get(route('print.evaluation.blank', $project))->assertForbidden();
});
