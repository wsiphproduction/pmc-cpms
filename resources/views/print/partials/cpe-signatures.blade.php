{{--
    Evaluated by / Reviewed by / Approved by, the three-column block of PMC's
    evaluation forms. A signature the system has recorded is stamped with who
    gave it and when; the rest keep their lines for a wet signature.
--}}
<table @class(['sigs', 'stamped' => $anyStamp])>
    <tr>
        @foreach ($signers as $signer)
            <th>{{ $signer['head'] }}</th>
        @endforeach
    </tr>
    <tr>
        @foreach ($signers as $signer)
            <td>
                @if ($signer['stamp'])
                    <div class="stamp">
                        <div class="word">{{ $signer['stamp'] }}</div>
                        @if ($signer['date'])
                            <div class="when">{{ $signer['date'] }}</div>
                        @endif
                    </div>
                @endif
                <div class="fld">Name / Signature:<div class="val">{{ $signer['name'] }}</div></div>
                <div class="fld">Position:<div class="val plain">{{ $signer['position'] }}</div></div>
                <div class="fld">Date:<div class="val plain">{{ $signer['date'] }}</div></div>
            </td>
        @endforeach
    </tr>
</table>
