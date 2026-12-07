{{-- E-mail preview: $drafts (list<EmailDraft>), $error, $rowCount, $truncated, $windowStart, $timezone --}}
@php $shown = array_slice($drafts, 0, 5); @endphp
<div style="font-size:14px;">
    @if ($error)
        <div style="color:#dc2626;border:1px solid #fca5a5;border-radius:6px;padding:10px;white-space:pre-wrap;">{{ $error }}</div>
    @elseif ($drafts === [])
        <p>The query returned no rows{{ $windowStart ? ' for :last_run_at = '.$windowStart->setTimezone($timezone)->format('Y-m-d H:i:s') : '' }}, so no e-mail would be sent.</p>
    @else
        <p style="margin-bottom:10px;">
            {{ $rowCount }} row(s){{ $truncated ? ' (preview limit reached)' : '' }} make <strong>{{ count($drafts) }}</strong> e-mail(s).
            @if (count($drafts) > count($shown))
                Showing the first {{ count($shown) }}.
            @endif
        </p>
        @foreach ($shown as $index => $draft)
            @php $problem = $draft->addressError(); @endphp
            <details @if ($index === 0) open @endif style="border:1px solid rgba(128,128,128,.3);border-radius:8px;margin-bottom:10px;">
                <summary style="cursor:pointer;padding:8px 12px;">
                    <strong>{{ $draft->subject }}</strong>
                    <span style="opacity:.7;"> &middot; to {{ $draft->to }} &middot; {{ count($draft->rows) }} row(s)</span>
                </summary>
                <div style="padding:0 12px 12px;">
                    <div style="font-size:13px;margin-bottom:6px;">
                        <div><strong>To:</strong> {{ $draft->to }}</div>
                        @if ($draft->cc) <div><strong>CC:</strong> {{ $draft->cc }}</div> @endif
                        @if ($draft->bcc) <div><strong>BCC:</strong> {{ $draft->bcc }}</div> @endif
                        @if ($problem) <div style="color:#dc2626;">{{ $problem }} This e-mail would not be sent.</div> @endif
                    </div>
                    {{-- Sandboxed: the body is shown as the recipient would see it, without running scripts. --}}
                    <iframe sandbox srcdoc="{{ $draft->body }}" style="width:100%;height:420px;border:1px solid rgba(128,128,128,.3);border-radius:6px;background:#fff;"></iframe>
                </div>
            </details>
        @endforeach
    @endif
</div>
