<?php

use App\Models\Category;
use App\Models\CostCode;
use App\Models\Department;
use App\Models\MasterClass;
use App\Models\MasterStatus;
use App\Models\Priority;
use App\Models\Project;
use App\Models\ProjectNtp;
use App\Models\ServiceType;
use App\Models\Site;
use App\Models\Structure;
use App\Models\User;
use App\Models\WorkForce;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

function makeApproverUser(): User
{
    Role::firstOrCreate(['name' => 'approver']);

    $user = User::factory()->create();
    $user->assignRole('approver');

    return $user;
}

function seedProjectMasterData(): void
{
    Site::create(['name' => 'Main Plant']);
    Structure::create(['name' => 'Asset A']);
    Department::create(['name' => 'Engineering']);
    MasterClass::create(['name' => 'Major']);
    Priority::create(['name' => 'P1 - Urgent']);
    MasterStatus::create(['name' => 'For Planning']);
    WorkForce::create(['name' => 'In-house Team']);
    CostCode::create(['name' => 'CC-001']);
    Category::create(['name' => 'Renovation']);
    ServiceType::create(['name' => 'Design-Build']);
}

function projectPayload(User $manager, array $overrides = []): array
{
    return array_merge([
        'project_type' => 'minor',
        'title' => 'Cooling Tower Upgrade',
        'project_manager' => (string) $manager->id,
        'site' => 'Main Plant',
        'asset_id' => 'Asset A',
        'cls' => 'Major',
        'priority' => 'P1 - Urgent',
        'status' => 'PLANNING',
        'work_force' => 'In-house Team',
        'wr_no' => '1234',
        'wr_date' => '2026-05-04',
        'dept_owner' => 'Engineering',
        'cost_code' => 'CC-001',
        'category' => 'Renovation',
        'service_type' => 'Design-Build',
        'deadline' => '2026-06-04',
        'owner_email' => 'owner@example.com',
        'structure_type' => 'Asset A',
        'jip' => true,
        'need_civil' => true,
        'need_electrical' => false,
        'need_mechanical' => true,
        'notes' => 'Initial project notes.',
    ], $overrides);
}

it('renders project create with master data options', function () {
    $user = makeApproverUser();
    seedProjectMasterData();

    $this->actingAs($user)
        ->get(route('projects.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('project-management/create')
            ->where('sites.0.label', 'Main Plant')
            ->where('classes.0.label', 'Major')
            ->where('costCodes.0.label', 'CC-001')
        );
});

it('prefills the site from the request job location, including an "Other" one', function (string $jobLocation) {
    $user = makeApproverUser();
    seedProjectMasterData();

    $request = \App\Models\ProjectRequest::factory()->create([
        'status'       => 'approved',
        'job_location' => $jobLocation,
    ]);

    $this->actingAs($user)
        ->get(route('projects.create', ['request_id' => $request->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('project-management/create')
            ->where('project.site', $jobLocation)
        );
})->with(['Main Plant', 'Other - Masabong quarry']);

it('stores and shows a project', function () {
    $user = makeApproverUser();
    $manager = User::factory()->create(['name' => 'PM Engineer']);
    seedProjectMasterData();

    $this->actingAs($user)
        ->post(route('projects.store'), projectPayload($manager))
        ->assertRedirect();

    $project = Project::firstOrFail();

    expect($project->project_no)->toStartWith('PRJ-' . now()->format('Y') . '-');
    expect($project->project_manager_name)->toBe('PM Engineer');

    $this->actingAs($user)
        ->get(route('projects.show', $project))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('project-management/show')
            // Stored in capitals, however it was typed.
            ->where('project.title', 'COOLING TOWER UPGRADE')
            ->where('project.status_key', 'PLANNING')
        );
});

it('numbers a new project after the highest top-level number, ignoring sub-project numbers', function () {
    $user = makeApproverUser();
    $manager = User::factory()->create();
    seedProjectMasterData();
    $year = now()->format('Y');

    // The last project has a sub-project, whose number sorts above it and ends
    // in "7-01" — the case that once handed out PRJ-YYYY-0008 a second time.
    foreach (["PRJ-{$year}-0008", "PRJ-{$year}-0017", "PRJ-{$year}-0017-01"] as $projectNo) {
        Project::create([
            'project_no'   => $projectNo,
            'title'        => 'Existing',
            'site'         => 'Main Plant',
            'asset_id'     => 'Asset A',
            'class_name'   => 'Major',
            'priority'     => 'P1 - Urgent',
            'status_key'   => 'PLANNING',
            'work_force'   => 'In-house Team',
            'wr_no'        => 'WR-1',
            'wr_date'      => '2026-05-04',
            'dept_owner'   => 'Engineering',
            'cost_code'    => 'CC-001',
            'category'     => 'Renovation',
            'service_type' => 'Design-Build',
            'deadline'     => '2026-06-04',
            'created_by'   => $user->id,
        ]);
    }

    $this->actingAs($user)
        ->post(route('projects.store'), projectPayload($manager))
        ->assertRedirect();

    expect(Project::latest('id')->value('project_no'))->toBe("PRJ-{$year}-0018");
});

it('updates project status and writes a log', function () {
    $user = $manager = makeApproverUser();
    seedProjectMasterData();

    $this->actingAs($user)->post(route('projects.store'), projectPayload($manager));
    $project = Project::firstOrFail();

    $this->actingAs($user)
        ->patch(route('projects.update-status', $project), [
            'status_key' => 'ONGOING',
            'remarks' => 'Work started.',
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('projects', [
        'id' => $project->id,
        'status_key' => 'ONGOING',
    ]);

    $this->assertDatabaseHas('project_status_logs', [
        'project_id' => $project->id,
        'status_key' => 'ONGOING',
        'remarks' => 'Work started.',
    ]);
});

it('lets an approver edit only the projects they are in charge of', function () {
    $creator = makeApproverUser();
    $otherApprover = makeApproverUser();
    $manager = makeApproverUser();
    seedProjectMasterData();

    $this->actingAs($creator)->post(route('projects.store'), projectPayload($manager));
    $project = Project::firstOrFail();

    $this->actingAs($manager)
        ->get(route('projects.edit', $project))
        ->assertOk();

    // Registering it for another engineer does not make it theirs to edit.
    $this->actingAs($creator)
        ->get(route('projects.edit', $project))
        ->assertForbidden();

    $this->actingAs($otherApprover)
        ->get(route('projects.edit', $project))
        ->assertForbidden();

    $this->actingAs($otherApprover)
        ->patch(route('projects.update-status', $project), ['status_key' => 'ONGOING'])
        ->assertForbidden();
});

it('lets an admin edit any project regardless of creator', function () {
    Role::firstOrCreate(['name' => 'admin']);
    $creator = makeApproverUser();
    $admin   = User::factory()->create();
    $admin->assignRole('admin');
    $manager = User::factory()->create();
    seedProjectMasterData();

    $this->actingAs($creator)->post(route('projects.store'), projectPayload($manager));
    $project = Project::firstOrFail();

    $this->actingAs($admin)
        ->get(route('projects.edit', $project))
        ->assertOk();
});

it('lists sub-projects under their parent rather than as rows of their own', function () {
    $user = makeApproverUser();

    $parent = Project::create([
        'project_no'   => 'PRJ-2026-0001',
        'title'        => 'Warehouse Rehab',
        'site'         => 'Main Plant',
        'asset_id'     => 'Asset A',
        'class_name'   => 'Major',
        'priority'     => 'P1 - Urgent',
        'status_key'   => 'PLANNING',
        'work_force'   => 'In-house Team',
        'wr_no'        => 'WR-1',
        'wr_date'      => '2026-05-04',
        'dept_owner'   => 'Engineering',
        'cost_code'    => 'CC-001',
        'category'     => 'Renovation',
        'service_type' => 'Design-Build',
        'deadline'     => '2026-06-04',
        'created_by'   => $user->id,
    ]);

    $child = Project::create([
        'parent_id'    => $parent->id,
        'project_no'   => 'PRJ-2026-0001-A',
        'title'        => 'Warehouse Rehab — Roofing',
        'site'         => 'Main Plant',
        'asset_id'     => 'Asset A',
        'class_name'   => 'Major',
        'priority'     => 'P1 - Urgent',
        'status_key'   => 'ONGOING',
        'work_force'   => 'In-house Team',
        'wr_no'        => 'WR-1',
        'wr_date'      => '2026-05-04',
        'dept_owner'   => 'Engineering',
        'cost_code'    => 'CC-001',
        'category'     => 'Renovation',
        'service_type' => 'Design-Build',
        'deadline'     => '2026-06-04',
        'created_by'   => $user->id,
    ]);

    $this->actingAs($user)
        ->get(route('projects.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            // One row — the parent — carrying its child for the toggle to reveal.
            ->has('projects.data', 1)
            ->where('projects.data.0.project_no', 'PRJ-2026-0001')
            ->has('projects.data.0.sub_projects', 1)
            ->where('projects.data.0.sub_projects.0.id', $child->id)
            ->where('projects.data.0.sub_projects.0.project_no', 'PRJ-2026-0001-A')
            // No source NTP, so the list falls back to the project number.
            ->where('projects.data.0.sub_projects.0.ntp_no', null));
});

it('filters the project index by the engineer in charge', function () {
    $mine  = makeApproverUser();
    $other = makeApproverUser();

    foreach ([[$mine, 'PRJ-2026-0001'], [$other, 'PRJ-2026-0002']] as [$engineer, $projectNo]) {
        Project::create([
            'project_no'   => $projectNo,
            'title'        => 'Warehouse Rehab',
            'site'         => 'Main Plant',
            'asset_id'     => 'Asset A',
            'class_name'   => 'Major',
            'priority'     => 'P1 - Urgent',
            'status_key'   => 'PLANNING',
            'work_force'   => 'In-house Team',
            'wr_no'        => 'WR-1',
            'wr_date'      => '2026-05-04',
            'dept_owner'   => 'Engineering',
            'cost_code'    => 'CC-001',
            'category'     => 'Renovation',
            'service_type' => 'Design-Build',
            'deadline'     => '2026-06-04',
            'created_by'   => $engineer->id,
        ]);
    }

    // An engineer's own list is theirs alone, so the filter is for those who see every project.
    Role::firstOrCreate(['name' => 'assistant_manager']);
    $assistant = User::factory()->create();
    $assistant->assignRole('assistant_manager');

    $this->actingAs($assistant)
        ->get(route('projects.index', ['engineer' => $other->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('projects.data', 1)
            ->where('projects.data.0.project_no', 'PRJ-2026-0002')
            ->where('filters.engineer', (string) $other->id)
            ->where('onlyMine', false)
            ->has('engineers', 2));
});

it('moves a reassigned project from its previous engineer to the new one', function () {
    $previous = makeApproverUser();
    $previous->update(['name' => 'Engr. Previous Holder']);
    $next = makeApproverUser();
    $next->update(['name' => 'Engr. Next Holder']);

    $project = Project::create([
        'project_no'           => 'PRJ-2026-0001',
        'title'                => 'Warehouse Rehab',
        'project_manager_id'   => $previous->id,
        'project_manager_name' => $previous->name,
        'site'                 => 'Main Plant',
        'asset_id'             => 'Asset A',
        'class_name'           => 'Major',
        'priority'             => 'P1 - Urgent',
        'status_key'           => 'PLANNING',
        'work_force'           => 'In-house Team',
        'wr_no'                => 'WR-1',
        'wr_date'              => '2026-05-04',
        'dept_owner'           => 'Engineering',
        'cost_code'            => 'CC-001',
        'category'             => 'Renovation',
        'service_type'         => 'Design-Build',
        'deadline'             => '2026-06-04',
        'created_by'           => $previous->id,
    ]);

    Role::firstOrCreate(['name' => 'admin']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    // Reassigned the way an admin does it: the Project Manager field on the edit form.
    seedProjectMasterData();
    $this->actingAs($admin)
        ->put(route('projects.update', $project), projectPayload($next, ['title' => 'Warehouse Rehab']))
        ->assertSessionHasNoErrors();
    $project->refresh();
    expect($project->project_manager_id)->toBe($next->id)
        ->and($project->created_by)->toBe($previous->id); // still on record as the encoder

    $listed = fn (User $as, array $query = []) => collect(
        $this->actingAs($as)->get(route('projects.index', $query))->viewData('page')['props']['projects']['data']
    )->pluck('project_no')->all();

    // The Engineer In-Charge filter and the search box both follow the new engineer.
    expect($listed($admin, ['engineer' => $next->id]))->toBe(['PRJ-2026-0001'])
        ->and($listed($admin, ['engineer' => $previous->id]))->toBe([])
        ->and($listed($admin, ['search' => 'Next Holder']))->toBe(['PRJ-2026-0001'])
        ->and($listed($admin, ['search' => 'Previous Holder']))->toBe([]);

    $this->actingAs($admin)->get(route('projects.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('engineers', 1)
            ->where('engineers.0.value', (string) $next->id));

    // So do each engineer's own list and the accomplishment report…
    expect($listed($next))->toBe(['PRJ-2026-0001'])
        ->and($listed($previous))->toBe([]);

    $this->actingAs($next)->get(route('reports.index'))
        ->assertInertia(fn (Assert $page) => $page->where('summary.projects', 1));
    $this->actingAs($previous)->get(route('reports.index'))
        ->assertInertia(fn (Assert $page) => $page->where('summary.projects', 0));

    // …and the right to work on it. The previous engineer can still open it.
    $this->actingAs($next)->get(route('projects.edit', $project))->assertOk();
    $this->actingAs($previous)->get(route('projects.edit', $project))->assertForbidden();
    $this->actingAs($previous)->get(route('projects.show', $project))->assertOk();

    foreach (['update', 'delete', 'manageEmsReports', 'manageBillingStatus'] as $ability) {
        expect($next->can($ability, $project))->toBeTrue()
            ->and($previous->can($ability, $project))->toBeFalse();
    }
});

it('lists only the projects an engineer is in charge of', function () {
    $mine  = makeApproverUser();
    $other = makeApproverUser();

    foreach ([
        ['PRJ-2026-0001', $mine->id, null],       // registered by them, no manager named
        ['PRJ-2026-0002', $other->id, $mine->id], // named as its project manager
        ['PRJ-2026-0003', $other->id, null],      // someone else's
        ['PRJ-2026-0004', $mine->id, $other->id], // registered by them, since handed over
    ] as [$projectNo, $createdBy, $managerId]) {
        Project::create([
            'project_no'   => $projectNo,
            'title'        => 'Warehouse Rehab',
            'site'         => 'Main Plant',
            'asset_id'     => 'Asset A',
            'class_name'   => 'Major',
            'priority'     => 'P1 - Urgent',
            'status_key'   => 'PLANNING',
            'work_force'   => 'In-house Team',
            'wr_no'        => 'WR-1',
            'wr_date'      => '2026-05-04',
            'dept_owner'   => 'Engineering',
            'cost_code'    => 'CC-001',
            'category'     => 'Renovation',
            'service_type' => 'Design-Build',
            'deadline'     => '2026-06-04',
            'created_by'   => $createdBy,
            'project_manager_id' => $managerId,
        ]);
    }

    $this->actingAs($mine)
        ->get(route('projects.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('onlyMine', true)
            ->has('projects.data', 2)
            ->where('projects.total', 2));

    $listed = collect($this->actingAs($mine)->get(route('projects.index'))->viewData('page')['props']['projects']['data'])
        ->pluck('project_no')->sort()->values()->all();
    expect($listed)->toBe(['PRJ-2026-0001', 'PRJ-2026-0002']);
});

it('badges a project in the list by its project type, not its class', function () {
    $user = makeApproverUser();

    // The hidden Class field is usually blank; the type toggle is what counts.
    foreach ([['PRJ-2026-0001', 'major', ''], ['PRJ-2026-0002', 'minor', 'Major']] as [$projectNo, $type, $class]) {
        Project::create([
            'project_no'   => $projectNo,
            'title'        => 'Warehouse Rehab',
            'project_type' => $type,
            'site'         => 'Main Plant',
            'asset_id'     => 'Asset A',
            'class_name'   => $class,
            'priority'     => 'P1 - Urgent',
            'status_key'   => 'PLANNING',
            'work_force'   => 'In-house Team',
            'wr_no'        => 'WR-1',
            'wr_date'      => '2026-05-04',
            'dept_owner'   => 'Engineering',
            'cost_code'    => 'CC-001',
            'category'     => 'Renovation',
            'service_type' => 'Design-Build',
            'deadline'     => '2026-06-04',
            'created_by'   => $user->id,
        ]);
    }

    $rows = collect($this->actingAs($user)
        ->get(route('projects.index'))
        ->assertOk()
        ->inertiaPage()['props']['projects']['data'])->keyBy('project_no');

    expect($rows['PRJ-2026-0001']['type'])->toBe('Major')
        ->and($rows['PRJ-2026-0002']['type'])->toBe('Minor');
});

it('leaves the cost code list off the project index, which never filters by it', function () {
    $user = makeApproverUser();
    seedProjectMasterData();

    $this->actingAs($user)
        ->get(route('projects.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('project-management/index')
            ->where('sites.0.label', 'Main Plant')
            ->missing('costCodes'));
});

it('labels a sub-project by the NTP it was created from', function () {
    $user = makeApproverUser();

    $parent = Project::create([
        'project_no'   => 'PRJ-2026-0002',
        'title'        => 'Warehouse Rehab',
        'site'         => 'Main Plant',
        'asset_id'     => 'Asset A',
        'class_name'   => 'Major',
        'priority'     => 'P1 - Urgent',
        'status_key'   => 'PLANNING',
        'work_force'   => 'In-house Team',
        'wr_no'        => 'WR-1',
        'wr_date'      => '2026-05-04',
        'dept_owner'   => 'Engineering',
        'cost_code'    => 'CC-001',
        'category'     => 'Renovation',
        'service_type' => 'Design-Build',
        'deadline'     => '2026-06-04',
        'created_by'   => $user->id,
    ]);

    $ntp = ProjectNtp::create([
        'project_id'      => $parent->id,
        'ntp_no'          => 'NTP-2026-0007',
        'contractor_name' => 'ABC Builders',
        'baseline_start'  => '2026-01-01',
        'baseline_end'    => '2026-06-01',
        'approved_cost'   => 250000,
        'status'          => 'issued',
    ]);

    $child = Project::create([
        'parent_id'     => $parent->id,
        'source_ntp_id' => $ntp->id,
        'project_no'    => 'PRJ-2026-0002-01',
        'title'         => 'Warehouse Rehab (NTP-2026-0007)',
        'site'          => 'Main Plant',
        'asset_id'      => 'Asset A',
        'class_name'    => 'Major',
        'priority'      => 'P1 - Urgent',
        'status_key'    => 'ONGOING',
        'work_force'    => 'In-house Team',
        'wr_no'         => 'WR-1',
        'wr_date'       => '2026-05-04',
        'dept_owner'    => 'Engineering',
        'cost_code'     => 'CC-001',
        'category'      => 'Renovation',
        'service_type'  => 'Design-Build',
        'deadline'      => '2026-06-04',
        'created_by'    => $user->id,
    ]);

    $this->actingAs($user)
        ->get(route('projects.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('projects.data', 1)
            ->where('projects.data.0.sub_projects.0.id', $child->id)
            // The list shows the NTP number; the project number stays available
            // for the row tooltip.
            ->where('projects.data.0.sub_projects.0.ntp_no', 'NTP-2026-0007')
            ->where('projects.data.0.sub_projects.0.project_no', 'PRJ-2026-0002-01'));
});

it('reports no sub-projects for a project without children', function () {
    $user = makeApproverUser();
    seedProjectMasterData();

    $this->actingAs($user)->post(route('projects.store'), projectPayload($user))->assertRedirect();

    $this->actingAs($user)
        ->get(route('projects.index'))
        ->assertInertia(fn (Assert $page) => $page->has('projects.data.0.sub_projects', 0));
});

it('records actual start and end dates from the edit form while the project is ongoing', function () {
    $user = $manager = makeApproverUser();
    seedProjectMasterData();

    $this->actingAs($user)->post(route('projects.store'), projectPayload($manager));
    $project = Project::firstOrFail();

    // Blank dates on an edit leave no empty completion record behind.
    $this->actingAs($user)
        ->put(route('projects.update', $project), projectPayload($manager, [
            'status' => 'ONGOING', 'actual_start' => '', 'actual_end' => '',
        ]))
        ->assertRedirect();
    expect($project->fresh()->completion)->toBeNull();

    $this->actingAs($user)
        ->put(route('projects.update', $project), projectPayload($manager, [
            'status' => 'ONGOING', 'actual_start' => '2026-10-07', 'actual_end' => '2026-11-14',
        ]))
        ->assertRedirect();

    $completion = $project->fresh()->completion;
    expect($completion->con_actual_start->format('Y-m-d'))->toBe('2026-10-07')
        ->and($completion->con_actual_end->format('Y-m-d'))->toBe('2026-11-14');

    // They show on the overview, pre-fill the edit form, and do not count as
    // a filled-in completion certificate.
    $this->actingAs($user)
        ->get(route('projects.show', $project))
        ->assertInertia(fn (Assert $page) => $page
            ->where('project.schedule.actual_start', 'Oct 07, 2026')
            ->where('project.schedule.actual_end', 'Nov 14, 2026')
            ->where('project.completion.certificate_saved', false));

    $this->actingAs($user)
        ->get(route('projects.edit', $project))
        ->assertInertia(fn (Assert $page) => $page
            ->where('project.actual_start', '2026-10-07')
            ->where('project.actual_end', '2026-11-14'));
});

it('rejects an actual end date before the actual start date', function () {
    $user = $manager = makeApproverUser();
    seedProjectMasterData();

    $this->actingAs($user)->post(route('projects.store'), projectPayload($manager));
    $project = Project::firstOrFail();

    $this->actingAs($user)
        ->put(route('projects.update', $project), projectPayload($manager, [
            'actual_start' => '2026-11-14', 'actual_end' => '2026-10-07',
        ]))
        ->assertSessionHasErrors(['actual_end']);
});

it('keeps the certificate details when the edit form changes the actual dates', function () {
    $user = $manager = makeApproverUser();
    seedProjectMasterData();

    $this->actingAs($user)->post(route('projects.store'), projectPayload($manager));
    $project = Project::firstOrFail();
    $project->completion()->create(['reference_no' => 'REF-1', 'con_actual_start' => '2026-10-01']);

    $this->actingAs($user)
        ->put(route('projects.update', $project), projectPayload($manager, [
            'actual_start' => '2026-10-07', 'actual_end' => '',
        ]))
        ->assertRedirect();

    $completion = $project->fresh()->completion;
    expect($completion->reference_no)->toBe('REF-1')
        ->and($completion->con_actual_start->format('Y-m-d'))->toBe('2026-10-07')
        ->and($completion->con_actual_end)->toBeNull();
});

it('counts projects in calendar days unless set to working days', function () {
    $user = $manager = makeApproverUser();
    seedProjectMasterData();

    $this->actingAs($user)->post(route('projects.store'), projectPayload($manager))->assertRedirect();
    $project = Project::firstOrFail();
    expect($project->duration_basis)->toBe('calendar');

    $this->actingAs($user)
        ->put(route('projects.update', $project), projectPayload($manager, ['duration_basis' => 'working']))
        ->assertRedirect();
    expect($project->fresh()->duration_basis)->toBe('working');

    $this->actingAs($user)
        ->get(route('projects.edit', $project))
        ->assertInertia(fn (Assert $page) => $page->where('project.duration_basis', 'working'));

    $this->actingAs($user)
        ->get(route('projects.show', $project))
        ->assertInertia(fn (Assert $page) => $page->where('project.duration_basis', 'working'));

    $this->actingAs($user)
        ->put(route('projects.update', $project), projectPayload($manager, ['duration_basis' => 'fortnights']))
        ->assertSessionHasErrors(['duration_basis']);
});

it('skips Sundays when counting working days', function () {
    $d = fn (string $ymd) => \Illuminate\Support\Carbon::parse($ymd);

    // 2026-11-09 is a Monday.
    expect(Project::countDays($d('2026-11-09'), $d('2026-11-16'), false))->toBe(7)
        ->and(Project::countDays($d('2026-11-09'), $d('2026-11-16'), true))->toBe(6)   // one Sunday skipped
        ->and(Project::countDays($d('2026-11-14'), $d('2026-11-16'), true))->toBe(1)   // Sat → Mon
        ->and(Project::countDays($d('2026-11-14'), $d('2026-11-15'), true))->toBe(0)   // Sat → Sun
        ->and(Project::countDays($d('2026-11-16'), $d('2026-11-09'), true))->toBe(-6)  // signed, backwards
        ->and(Project::countDays($d('2026-11-09'), $d('2026-11-09'), true))->toBe(0)
        // 29 days, 4 Sundays after Nov 1, and Bonifacio Day (Mon, Nov 30) on the Holidays list.
        ->and(Project::countDays($d('2026-11-01'), $d('2026-11-30'), true))->toBe(24);
});

it('counts days remaining on the project basis', function () {
    \Illuminate\Support\Carbon::setTestNow('2026-11-09 10:00:00'); // Monday

    $project = new Project(['deadline' => '2026-11-23', 'duration_basis' => 'calendar']);
    expect($project->daysUntilDeadline())->toBe(14);

    $project->duration_basis = 'working';
    expect($project->daysUntilDeadline())->toBe(12)
        ->and($project->durationLabel(12))->toBe('12 working days')
        ->and($project->durationLabel(1))->toBe('1 working day');

    \Illuminate\Support\Carbon::setTestNow();
});
