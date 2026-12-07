{{-- Template syntax reference: $columns --}}
@php
    $code = 'font-family:monospace;background:rgba(128,128,128,.12);padding:1px 4px;border-radius:4px;';
    $td = 'padding:4px 8px;border-bottom:1px solid rgba(128,128,128,.2);vertical-align:top;';
@endphp
<div style="font-size:13px;line-height:1.5;">
    @if (! empty($columns))
        <p style="margin-bottom:6px;"><strong>Columns:</strong>
            @foreach ($columns as $column)
                <span style="{{ $code }}">[[ {{ $column }} ]]</span>
            @endforeach
        </p>
    @endif
    <table style="border-collapse:collapse;width:100%;">
        <tr><td style="{{ $td }}"><span style="{{ $code }}">[[ COLUMN ]]</span></td>
            <td style="{{ $td }}">A column's value. Outside a ROWS block it is the first row's value: use it for columns that are the same for the whole e-mail (or group), like the recipient's name or the PO number.</td></tr>
        <tr><td style="{{ $td }}"><span style="{{ $code }}">[[ TABLE ]]</span><br><span style="{{ $code }}">[[ TABLE COL_A, COL_B ]]</span></td>
            <td style="{{ $td }}">A ready-made table of the rows (all columns, or the ones listed). The easiest way to list several records.</td></tr>
        <tr><td style="{{ $td }}"><span style="{{ $code }}">[[ ROWS ]] ... [[ ENDROWS ]]</span></td>
            <td style="{{ $td }}">Repeats the content once per row. In a table, put <span style="{{ $code }}">[[ ROWS ]]</span> in the first cell and <span style="{{ $code }}">[[ ENDROWS ]]</span> in the last cell of a row: the whole table row is repeated.</td></tr>
        <tr><td style="{{ $td }}"><span style="{{ $code }}">[[ GROUPS ]] ... [[ ENDGROUPS ]]</span></td>
            <td style="{{ $td }}">Repeats the content once per group (see "Group rows inside the e-mail by"), e.g. once per purchase order. Inside, <span style="{{ $code }}">[[ ROWS ]]</span> and <span style="{{ $code }}">[[ TABLE ]]</span> cover that group's rows only.</td></tr>
        <tr><td style="{{ $td }}"><span style="{{ $code }}">[[ IF COLUMN ]] ... [[ ENDIF ]]</span><br><span style="{{ $code }}">[[ IF COLUMN == 'X' ]] ... [[ ENDIF ]]</span></td>
            <td style="{{ $td }}">Shows the content only when the value is not empty, or equal (<span style="{{ $code }}">==</span>) / not equal (<span style="{{ $code }}">!=</span>) to a text or number.</td></tr>
        <tr><td style="{{ $td }}"><span style="{{ $code }}">[[ _row_count ]]</span>, <span style="{{ $code }}">[[ _group_count ]]</span></td>
            <td style="{{ $td }}">Number of rows (in the e-mail, or in the current group) and of groups in the e-mail. Also <span style="{{ $code }}">[[ _row_number ]]</span> / <span style="{{ $code }}">[[ _group_number ]]</span> inside blocks, and <span style="{{ $code }}">[[ _run_date ]]</span>.</td></tr>
    </table>
    <p style="margin-top:6px;opacity:.75;">Column names are not case-sensitive. Dates come as 2026-12-31 14:05:00 and numbers with a dot; use TO_CHAR in the query for other formats.</p>
</div>
