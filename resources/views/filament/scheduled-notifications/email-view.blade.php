{{-- One stored e-mail: $email --}}
<div style="font-size:14px;">
    <div style="font-size:13px;margin-bottom:8px;">
        <div><strong>To:</strong> {{ $email->to_address }}</div>
        @if ($email->cc_address) <div><strong>CC:</strong> {{ $email->cc_address }}</div> @endif
        @if ($email->bcc_address) <div><strong>BCC:</strong> {{ $email->bcc_address }}</div> @endif
        <div><strong>Status:</strong> {{ $email->status }}{{ $email->sent_at ? ' ('.$email->sent_at.')' : '' }}</div>
        @if ($email->error_message) <div style="color:#dc2626;">{{ $email->error_message }}</div> @endif
    </div>
    <iframe sandbox srcdoc="{{ $email->body }}" style="width:100%;height:480px;border:1px solid rgba(128,128,128,.3);border-radius:6px;background:#fff;"></iframe>
</div>
