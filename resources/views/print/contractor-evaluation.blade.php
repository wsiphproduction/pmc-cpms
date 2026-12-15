{{--
    Contractor Performance Evaluation — PMC's forms A–H and a summary sheet.

    `sheets` lists what to print, in order: 'summary' and/or category keys.
    Each category prints as PMC's Word form does, on two sheets: the details,
    rating guide, criteria table, scoring method and KPIs; then the comments,
    corrective actions and the Evaluated / Reviewed / Approved block.

    With an `evaluation` the form is filled in from the record, and each
    signature the system holds is stamped: submitting the evaluation is the
    engineer's "Evaluated by", then the chain's review and approval. Without
    one it is the blank form for scoring on paper; only the project's own
    details are filled in.
--}}
@php
    use App\Models\ContractorEvaluation;
    use App\Models\User;
    use App\Support\ContractorEvaluationScoring as Scoring;

    $categories      = Scoring::categories();
    $ratingGuide     = config('contractor_evaluation.ratings');
    $classifications = config('contractor_evaluation.classifications');
    $periodTypes     = config('contractor_evaluation.period_types');

    $rows = $evaluation?->categories->keyBy('category') ?? collect();

    $num = fn ($n, int $digits = 2) => $n === null ? '' : number_format((float) $n, $digits);
    // Weights print as the forms have them: 3.0, 2.5, 0.75.
    $weight = fn ($w) => number_format((float) $w, fmod((float) $w * 10, 1) == 0 ? 1 : 2);

    // ── Details shared by every sheet ─────────────────────────────────────
    $isDraft     = $evaluation && $evaluation->status === ContractorEvaluation::STATUS_DRAFT;
    $submitted   = $evaluation && ! $isDraft && $evaluation->submitted_at;
    $manager     = $project->project_manager_name ?: $project->manager?->name;
    $projectLine = trim($project->title . ($project->project_no ? " ({$project->project_no})" : ''));

    $period = '';
    if ($evaluation) {
        $period = ($periodTypes[$evaluation->period_type] ?? ucfirst((string) $evaluation->period_type)) . ' — ' . $evaluation->period_label;
        if ($evaluation->period_start && $evaluation->period_end) {
            $period .= ' (' . $evaluation->period_start->format('M j, Y') . ' – ' . $evaluation->period_end->format('M j, Y') . ')';
        }
    }

    $details = [
        ['Project Title:',            $projectLine,                                     'Contractor:',         $evaluation?->contractor_name],
        ['Project Location:',         $project->site,                                   'Evaluation Period:',  $period],
        ['Project Manager/End-User:', collect([$manager, $project->dept_owner])->filter()->join(' / '),
                                                                                         'Date of Evaluation:', $submitted ? $evaluation->submitted_at->format('F j, Y') : ''],
    ];

    // ── Signatures ────────────────────────────────────────────────────────
    // Evaluated by: the engineer, signed by submitting. Reviewed and approved
    // by: the chain's two steps. A signature the system has not recorded
    // prints unstamped with its office's name, for a wet signature; on a
    // blank form the block is left empty.
    $timeline = $evaluation ? collect($evaluation->approvalTimeline())->keyBy('role') : collect();

    $chainSigner = function (string $head, string $role, string $word) use ($evaluation, $timeline) {
        $step   = $timeline->get($role);
        $signed = $step && $step['status'] === 'approved';

        return [
            'head'     => $head,
            'name'     => $signed ? $step['actor'] : ($evaluation ? (string) User::holderOf($role) : ''),
            'position' => $evaluation ? User::roleLabel($role) . ($signed && $step['on_behalf_of'] ? ' (OIC)' : '') : '',
            'date'     => $signed ? $step['acted_at'] : '',
            'stamp'    => $signed ? $word : null,
        ];
    };

    $signers = [
        [
            'head'     => 'Evaluated by:',
            'name'     => $evaluation?->creator?->name ?? '',
            'position' => $evaluation ? 'Project Engineer' : '',
            'date'     => $submitted ? $evaluation->submitted_at->format('M d, Y h:i A') : '',
            'stamp'    => $submitted ? 'EVALUATED' : null,
        ],
        $chainSigner('Reviewed by:', User::ROLE_PMD_ASST_MANAGER, 'REVIEWED'),
        $chainSigner('Approved by:', User::ROLE_PMD_DEPT_MANAGER, 'APPROVED'),
    ];
    $anyStamp = collect($signers)->contains(fn ($s) => $s['stamp'] !== null);

    // ── Classification bands, with the score range each covers ────────────
    $bands = [];
    $ceiling = null;
    foreach ($classifications as $band) {
        $range = $ceiling === null
            ? "{$band['min']}–100"
            : ($band['min'] <= 0 ? "Below {$ceiling}" : $band['min'] . '–' . number_format($ceiling - 0.01, 2));
        $bands[] = [...$band, 'range' => $range];
        $ceiling = $band['min'];
    }
    $total = $evaluation?->total_score;
    $class = Scoring::classify($total);

    $title = $evaluation ? "{$evaluation->control_no} — Contractor Performance Evaluation" : "Contractor Performance Evaluation Forms — {$project->project_no}";
@endphp

@extends('print.layout', ['title' => $title])

@section('form')
    {{-- PMC's evaluation forms keep their own look rather than the PMD
         banner: Arial body at the Word forms' 8–10pt, a grey details grid,
         green rating guide and blue criteria headings. --}}
    <style>
        body { font-family: Arial, Helvetica, sans-serif; font-size: 11px; }
        @media screen {
            body { max-width: 794px; margin: 34px auto; }
            .sheet { padding-bottom: 28px; margin-bottom: 28px; border-bottom: 2px dashed #cbd5e1; }
            .sheet:last-of-type { border-bottom: none; }
        }
        .sheet { break-after: page; position: relative; }
        .sheet:last-of-type { break-after: auto; }

        .cpe-hdr { margin-bottom: 14px; }
        .cpe-hdr .brand { display: flex; align-items: center; border: 1px solid #000; padding: 4px 8px; }
        .cpe-hdr .crest { height: 56px; width: 64px; flex: none; background: center / contain no-repeat; }
        .cpe-hdr .crest.pmc { background-image: url('{{ \App\Support\PdfRenderer::embeddedImage(public_path('logow.png')) }}'); }
        .cpe-hdr .crest.mmprc { background-image: url('{{ \App\Support\PdfRenderer::embeddedImage(public_path('logo@2xb.png')) }}'); }
        .cpe-hdr .brand .mid { flex: 1; text-align: center; line-height: 1.15; }
        .cpe-hdr .c1 { font-family: 'Times New Roman', Times, serif; font-weight: 700; font-size: 19px; }
        .cpe-hdr .c2 { font-family: 'Times New Roman', Times, serif; font-weight: 700; font-size: 15.5px; }
        .cpe-hdr .c3 { font-family: 'Century Gothic', 'Segoe UI', Arial, sans-serif; font-size: 14px; }
        .cpe-hdr .title { border: 1px solid #000; border-top: none; text-align: center; font-family: 'Century Gothic', 'Segoe UI', Arial, sans-serif; font-weight: 700; font-size: 17px; padding: 1px 6px; }
        .cpe-hdr .ctrl { display: grid; grid-template-columns: 1.35fr 1fr 1.1fr 1fr; }
        .cpe-hdr .ctrl div { border: 1px solid #000; border-top: none; border-left: none; text-align: center; font-family: 'Century Gothic', 'Segoe UI', Arial, sans-serif; font-size: 11.5px; padding: 1px 4px; }
        .cpe-hdr .ctrl div:first-child { border-left: 1px solid #000; }
        .cpe-hdr .ctrl div.left { text-align: left; }

        h2.cat { text-align: center; font-size: 14.5px; font-weight: 700; margin: 0 0 6px; }
        .ctlno { text-align: right; font-size: 10.5px; margin-bottom: 4px; }
        .ctlno .fill { min-width: 120px; text-align: center; }
        h4 { font-size: 13px; margin: 10px 0 3px; }
        p.cpe { margin: 8px 0 0; line-height: 1.4; }

        table.g { border-collapse: collapse; width: 100%; }
        table.g td, table.g th { border: 1px solid #000; padding: 2px 5px; font-size: 10.5px; vertical-align: middle; text-align: left; }
        table.g th, table.g td.k { font-weight: 700; }
        table.g td.k { background: #e7e6e6; width: 17%; }
        table.g td.v { width: 33%; }
        table.g .grey { background: #e7e6e6; font-weight: 700; }
        table.g .green { background: #d9ead3; font-weight: 700; }
        table.g .blue { background: #bdd7ee; font-weight: 700; }
        table.g .c { text-align: center; }
        table.g .r { text-align: right; }
        table.g td.small { font-size: 9px; }
        table.g tr.hit td { background: #fff2cc; font-weight: 700; }
        table.crit td { vertical-align: middle; }
        table.crit td.basis { font-size: 10px; line-height: 1.2; }
        table.crit td.mark { text-align: center; font-weight: 700; font-size: 12px; }

        ul.kpi { margin: 4px 0 0; padding-left: 22px; line-height: 1.35; }
        ul.kpi li { margin-bottom: 1px; }

        /* Comment boxes: ruled lines to write on, with any recorded text
           sitting on them. */
        .ruled {
            min-height: calc(var(--lines) * 24px); line-height: 24px; white-space: pre-wrap; word-wrap: break-word;
            background-image: repeating-linear-gradient(to bottom, transparent 0, transparent 23px, #000 23px, #000 24px);
            font-size: 11px; padding: 0 2px;
        }
        ul.files { margin: 4px 0 0; padding-left: 22px; font-size: 10.5px; line-height: 1.4; }

        /* Evaluated / Reviewed / Approved — the forms' three-column block. */
        table.sigs { border-collapse: collapse; width: 100%; margin-top: 18px; table-layout: fixed; page-break-inside: avoid; }
        table.sigs th { border: 1px solid #000; background: #e7e6e6; text-align: left; font-size: 10.5px; padding: 1px 6px; }
        table.sigs td { border: 1px solid #000; padding: 14px 8px 6px; vertical-align: top; position: relative; font-size: 10.5px; }
        table.sigs.stamped td { padding-top: 54px; }
        .fld { margin-bottom: 4px; }
        .fld .val { border-bottom: 1px solid #000; min-height: 16px; padding: 1px 2px 0; font-weight: 700; }
        .fld .val.plain { font-weight: 400; }
        .stamp {
            position: absolute; top: 8px; left: 50%;
            transform: translateX(-50%) rotate(-6deg);
            border: 2px solid #15803d; border-radius: 5px; background: #fff;
            padding: 2px 12px 3px; text-align: center; white-space: nowrap; color: #15803d;
            -webkit-print-color-adjust: exact; print-color-adjust: exact;
        }
        .stamp .word { font-size: 11.5px; font-weight: 900; letter-spacing: 2.5px; line-height: 1.15; }
        .stamp .when { font-size: 9px; font-weight: 700; border-top: 1px solid #86efac; color: #166534; margin-top: 1px; padding-top: 1px; }
        .footnote { font-size: 9px; font-style: italic; text-align: center; margin-top: 2px; line-height: 1.3; }

        .score-box { display: grid; grid-template-columns: 1fr 1fr 2fr; border: 1px solid #000; margin-top: 10px; }
        .score-box > div { padding: 5px 8px; border-left: 1px solid #000; }
        .score-box > div:first-child { border-left: none; }
        .score-box .lbl { font-size: 9.5px; font-weight: 700; text-transform: uppercase; color: #333; }
        .score-box .big { font-size: 20px; font-weight: 800; min-height: 24px; }
        .score-box .mid { font-size: 13px; font-weight: 700; min-height: 24px; padding-top: 4px; }

        /* A draft is not an evaluation yet: say so across every page. */
        .draftmark {
            position: fixed; top: 45%; left: 0; right: 0; text-align: center; z-index: -1; pointer-events: none;
            font-size: 120px; font-weight: 900; letter-spacing: 16px; color: rgba(0, 0, 0, .06);
            transform: rotate(-30deg);
        }
    </style>

    @if ($isDraft)
        <div class="draftmark">DRAFT</div>
    @endif

    @foreach ($sheets as $sheet)
        @if ($sheet === 'summary')
            {{-- ── Summary ─────────────────────────────────────────────── --}}
            <div class="sheet">
                @include('print.partials.cpe-header', ['page' => 1, 'pages' => 1])
                <h2 class="cat">PROJECT EVALUATION SUMMARY</h2>
                @include('print.partials.cpe-details')

                <h4>Category Scores</h4>
                <table class="g">
                    <tr>
                        <th class="blue" style="width:7%;">Form</th>
                        <th class="blue">Evaluation Category</th>
                        <th class="blue c" style="width:11%;">Weight</th>
                        <th class="blue c" style="width:15%;">Category Score</th>
                        <th class="blue c" style="width:15%;">% of Weight</th>
                    </tr>
                    @foreach ($categories as $key => $cat)
                        @php $score = $rows->get($key)?->score; @endphp
                        <tr>
                            <td class="c"><strong>{{ $cat['letter'] }}</strong></td>
                            <td>{{ $cat['title'] }}</td>
                            <td class="c">{{ $cat['weight'] }}%</td>
                            <td class="c"><strong>{{ $num($score) }}</strong></td>
                            <td class="c">{{ $score === null ? '' : $num($score / $cat['weight'] * 100, 1) . '%' }}</td>
                        </tr>
                    @endforeach
                    <tr>
                        <td class="grey"></td>
                        <td class="grey">PROJECT SCORE</td>
                        <td class="grey c">100%</td>
                        <td class="grey c">{{ $num($total) }}</td>
                        <td class="grey c"></td>
                    </tr>
                </table>

                <div class="score-box">
                    <div><div class="lbl">Project Score</div><div class="big">{{ $total === null ? '' : $num($total) . ' / 100' }}</div></div>
                    <div><div class="lbl">Classification</div><div class="mid">{{ $class['label'] ?? '' }}</div></div>
                    <div><div class="lbl">Recommended Action</div><div class="mid" style="font-weight:400;font-size:11px;">{{ $class['action'] ?? '' }}</div></div>
                </div>

                <h4>Scoring Method</h4>
                <p class="cpe" style="margin-top:2px;">Category Score = Sum of (Assigned Rating ÷ 5) × Criterion Weight, for every criterion of forms A–H.<br>
                    Project Score = Sum of the eight category scores. Maximum score: 100.00 points.</p>

                <h4>Overall Contractor Performance Classification</h4>
                <table class="g">
                    <tr>
                        <th class="green c" style="width:16%;">Overall Score</th>
                        <th class="green" style="width:20%;">Classification</th>
                        <th class="green">Recommended Action</th>
                    </tr>
                    @foreach ($bands as $band)
                        <tr @class(['hit' => $class && $class['label'] === $band['label']])>
                            <td class="c">{{ $band['range'] }}</td>
                            <td>{{ $band['label'] }}</td>
                            <td>{{ $band['action'] }}</td>
                        </tr>
                    @endforeach
                </table>

                @include('print.partials.cpe-signatures')
            </div>
        @else
            {{-- ── One category, forms A–H ─────────────────────────────── --}}
            @php
                $cat = $categories[$sheet];
                $row = $rows->get($sheet);
                $ratings = $row?->ratings ?? [];
                $evidence = $row ? $row->attachments->where('type', \App\Models\ContractorEvaluationCategory::FILE_EVIDENCE) : collect();
            @endphp
            <div class="sheet">
                @include('print.partials.cpe-header', ['page' => 1, 'pages' => 2])
                <h2 class="cat">{{ $cat['letter'] }}. {{ mb_strtoupper($cat['title']) }} – {{ $cat['weight'] }}%</h2>
                @include('print.partials.cpe-details')

                <p class="cpe"><strong>Purpose:</strong> {{ $cat['purpose'] }}</p>

                <h4>Rating Guide</h4>
                <table class="g" style="table-layout:fixed;">
                    <tr>
                        @foreach ($ratingGuide as $value => $guide)
                            <td class="green">{{ $value }} – {{ $guide['label'] }}</td>
                        @endforeach
                    </tr>
                    <tr>
                        @foreach ($ratingGuide as $guide)
                            <td class="small">{{ $guide['description'] }}</td>
                        @endforeach
                    </tr>
                </table>

                <h4>Evaluation Criteria and Scoring</h4>
                <table class="g crit">
                    <tr>
                        <th class="blue" style="width:21%;">Evaluation Criteria</th>
                        <th class="blue">Measurement / Basis</th>
                        <th class="blue c" style="width:7%;">Weight</th>
                        <th class="blue c" style="width:8%;">Rating<br>(1–5)</th>
                        <th class="blue" style="width:15%;">Weighted Score / Evidence</th>
                    </tr>
                    @foreach ($cat['criteria'] as $i => $criterion)
                        @php $rating = $ratings[$criterion['key']] ?? null; @endphp
                        <tr>
                            <td><strong>{{ $i + 1 }}. {{ $criterion['label'] }}</strong></td>
                            <td class="basis">{{ $criterion['basis'] }}</td>
                            <td class="c">{{ $weight($criterion['weight']) }}</td>
                            <td class="mark">{{ $rating }}</td>
                            <td class="mark">{{ $rating ? $num($rating / 5 * $criterion['weight']) : '' }}</td>
                        </tr>
                    @endforeach
                    <tr>
                        <td class="grey">TOTAL WEIGHT</td>
                        <td class="grey"></td>
                        <td class="grey c">{{ $weight($cat['weight']) }}</td>
                        <td class="grey"></td>
                        <td class="grey c" style="font-size:12px;">{{ $num($row?->score) }}</td>
                    </tr>
                </table>

                <h4>Scoring Method</h4>
                <p class="cpe" style="margin-top:2px;">Weighted Score = (Assigned Rating ÷ 5) × Criterion Weight</p>
                <p class="cpe" style="margin-top:4px;">Total Category Score = Sum of all weighted scores. Maximum score: {{ number_format($cat['weight'], 2) }} points.</p>

                @if (! empty($cat['kpis']))
                    <h4>Suggested Key Performance Indicators (KPIs)</h4>
                    <ul class="kpi">
                        @foreach ($cat['kpis'] as $kpi)
                            <li>{{ $kpi }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>

            <div class="sheet">
                @include('print.partials.cpe-header', ['page' => 2, 'pages' => 2])

                <h4>Evaluation Comments / Observations</h4>
                <div class="ruled" style="--lines: 3;">{{ $row?->comments }}</div>

                <h4 style="margin-top:14px;">Required Corrective Actions (if any)</h4>
                <div class="ruled" style="--lines: 2;">{{ $row?->corrective_actions }}</div>

                @if ($evaluation)
                    <h4 style="margin-top:14px;">Supporting Evidence</h4>
                    @if ($evidence->isNotEmpty())
                        <ul class="files">
                            @foreach ($evidence as $file)
                                <li>{{ $file->filename }}</li>
                            @endforeach
                        </ul>
                    @else
                        <p class="cpe" style="margin-top:2px;font-style:italic;">None attached.</p>
                    @endif
                @endif

                @include('print.partials.cpe-signatures')
                <div class="footnote">Note: {{ $cat['note'] }}</div>
            </div>
        @endif
    @endforeach
@endsection
