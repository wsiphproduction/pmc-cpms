{{--
    The banner of PMC's Contractor Performance Evaluation forms (A–H), as the
    Word forms print it: the PMC and MMPRC crests either side of the corporate
    block, the form title beneath, then the document control in a row of four.
    It repeats on every sheet, with that sheet's "Page n of m".

    `page` and `pages` count within one form, so a form printed inside the
    full set still reads "Page 1 of 2" as it does when printed alone.

    The crests are drawn by the page's stylesheet (.crest.pmc / .crest.mmprc),
    which inlines each image once; inlined here they would repeat on every
    one of the full set's seventeen sheets.
--}}
@php
    $control = config('contractor_evaluation.form');
@endphp
<div class="cpe-hdr">
    <div class="brand">
        <div class="crest pmc" role="img" aria-label="PMC"></div>
        <div class="mid">
            <div class="c1">PHILSAGA MINING CORPORATION</div>
            <div class="c2">MINDANAO MINERAL PROCESSING and REFINING CORPORATION</div>
            <div class="c3">{{ $control['system'] ?? '' }}</div>
        </div>
        <div class="crest mmprc" role="img" aria-label="MMPRC"></div>
    </div>
    <div class="title">CONTRACTOR PERFORMANCE EVALUATION FORM</div>
    <div class="ctrl">
        <div class="left">Doc No.: {{ $control['doc_no'] ?? '' }}</div>
        <div>Revision No.: {{ $control['revision'] ?? '' }}</div>
        <div>Effective: {{ $control['effective'] ?? '' }}</div>
        <div>Sheet No.: Page {{ $page }} of {{ $pages }}</div>
    </div>
</div>
