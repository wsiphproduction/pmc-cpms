{{--
    The details grid at the top of every evaluation sheet, as on PMC's forms:
    three rows of label / value pairs. The control number above it ties the
    sheets of one evaluation together; on a blank form it is a line to fill.
--}}
<div class="ctlno">
    Control No.: <span class="fill">{{ $evaluation?->control_no }}</span>
</div>
<table class="g">
    @foreach ($details as [$k1, $v1, $k2, $v2])
        <tr>
            <td class="k">{{ $k1 }}</td>
            <td class="v">{{ $v1 }}</td>
            <td class="k">{{ $k2 }}</td>
            <td class="v">{{ $v2 }}</td>
        </tr>
    @endforeach
</table>
