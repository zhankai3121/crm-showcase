@component('mail::message')
# {{ $heading }}

@foreach ($lines as $line)
{{ $line }}

@endforeach

@component('mail::subcopy')
此為系統自動發送的通知信,請勿直接回覆。
@endcomponent
@endcomponent
