@props([
    'type' => 'success',
    'title' => null,
    'message' => null,
])

@php
    $tones = [
        'success' => ['box' => 'border-emerald-200 bg-emerald-50 text-emerald-800', 'icon' => 'bi-check-circle-fill text-emerald-500'],
        'error' => ['box' => 'border-rose-200 bg-rose-50 text-rose-800', 'icon' => 'bi-exclamation-triangle-fill text-rose-500'],
        'warning' => ['box' => 'border-amber-200 bg-amber-50 text-amber-800', 'icon' => 'bi-exclamation-triangle-fill text-amber-500'],
        'info' => ['box' => 'border-blue-200 bg-blue-50 text-blue-800', 'icon' => 'bi-info-circle-fill text-blue-500'],
    ];
    $tone = $tones[$type] ?? $tones['success'];

    $pesan = $message;

    if (blank($pesan)) {
        $langsung = session($type);
        $pesan = is_string($langsung) ? $langsung : null;
    }

    if (blank($pesan)) {
        $flash = session('message');

        if (is_array($flash) && ($flash['type'] ?? null) === $type && filled($flash['text'] ?? null)) {
            $pesan = (string) $flash['text'];
        }
    }

    $pakaiSlot = ! $slot->isEmpty();
@endphp

@if (filled($pesan) || $pakaiSlot)
    <div role="alert"
        {{ $attributes->merge(['class' => 'flex items-start gap-2.5 rounded-xl border px-4 py-3 text-xs font-semibold '.$tone['box']]) }}>
        <i class="bi {{ $tone['icon'] }} mt-0.5 shrink-0" aria-hidden="true"></i>
        <div class="min-w-0 flex-1 leading-relaxed">
            @if ($title)
                <p class="m-0 font-bold">{{ $title }}</p>
            @endif

            @if ($pakaiSlot)
                {{ $slot }}
            @else
                {{ $pesan }}
            @endif
        </div>
    </div>
@endif
