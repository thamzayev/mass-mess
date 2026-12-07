{{-- Query preview: $result (QueryResult|null), $error, $windowStart, $timezone --}}
@php
    $cell = 'border:1px solid rgba(128,128,128,.3);padding:4px 8px;white-space:nowrap;text-align:left;vertical-align:top;';
@endphp
<div style="font-size:14px;">
    @if ($error)
        <div style="color:#dc2626;border:1px solid #fca5a5;border-radius:6px;padding:10px;white-space:pre-wrap;">{{ $error }}</div>
    @elseif ($result)
        <p style="margin-bottom:8px;">
            <strong>{{ count($result->columns) }}</strong> column(s);
            showing the first <strong>{{ count($result->rows) }}</strong> row(s){{ $result->truncated ? ' (there are more)' : '' }}.
            @if ($windowStart)
                <span style="opacity:.7;">:last_run_at = {{ $windowStart->setTimezone($timezone)->format('Y-m-d H:i:s') }} ({{ $timezone }})</span>
            @endif
        </p>
        @if ($result->rows === [])
            <p style="opacity:.7;">The query returned no rows{{ $windowStart ? ' for this time window' : '' }}. Columns: {{ implode(', ', $result->columns) }}</p>
        @else
            <div style="overflow:auto;max-height:60vh;">
                <table style="border-collapse:collapse;font-size:13px;">
                    <thead>
                        <tr>
                            @foreach ($result->columns as $column)
                                <th style="{{ $cell }}background:rgba(128,128,128,.12);">{{ $column }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($result->rows as $row)
                            <tr>
                                @foreach ($result->columns as $column)
                                    <td style="{{ $cell }}">{{ \Illuminate\Support\Str::limit((string) ($row[$column] ?? ''), 120) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>
