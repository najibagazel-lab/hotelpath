{{-- One contract (season) of a hotel for one TO: who entered it and the agent note. --}}
@php($seasonType = strtolower($season->contract_type ?? 'period'))
<span class="task-entry season-{{ $seasonType }} {{ $done ? 'done' : '' }}" title="{{ $season->name }}">
    <b>{{ ucfirst($seasonType) }}</b>
    @if($done)
        ✓ {{ $task->completer?->name ?? 'Entered' }}@if($task->completed_at) · {{ $task->completed_at->format('d/m/y H:i') }}@endif
    @else
        Pending
    @endif
</span>
@if($noteTask)
    <p class="task-entry-note">&#128221; <b>{{ $noteTask->noteAuthor?->name }}</b>@if($noteTask->agent_note_at) · {{ $noteTask->agent_note_at->format('d/m/y') }}@endif ({{ ucfirst($seasonType) }}): {{ $noteTask->agent_note }}</p>
@endif
