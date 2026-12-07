<x-filament-panels::page>
    <div
        @if ($this->overview()->currentRunId !== null) wire:poll.5s="refreshStatus" @endif
    >
        {{ $this->content }}
    </div>
</x-filament-panels::page>
