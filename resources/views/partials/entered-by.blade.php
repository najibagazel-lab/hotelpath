{{-- Under a checked box in "My tasks": who entered this contract on this TO. --}}
@if($entryTask)
    @php($isMe = (int) $entryTask->completed_by === (int) auth()->id())
    @php($who = $isMe ? 'me' : \Illuminate\Support\Str::before(trim($entryTask->completer?->name ?? ''), ' '))
    @if($who !== '')
        <small class="entered-by {{ $isMe ? 'is-me' : '' }}" title="Entered by {{ $entryTask->completer?->name }}@if($entryTask->completed_at) on {{ $entryTask->completed_at->format('d/m/Y H:i') }}@endif">by {{ $who }}</small>
    @endif
@endif
