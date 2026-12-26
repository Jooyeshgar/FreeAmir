{{-- One row of an action menu: a link (`href`), a POST form (`action`), a plain button, or a disabled button explaining why. --}}
@props(['href' => null, 'action' => null, 'disabledReason' => null, 'danger' => false, 'formClass' => ''])

@php
    $itemClass = 'flex min-h-10 w-full items-center rounded-lg px-3 py-2 text-start text-sm font-medium transition-colors hover:bg-base-200 ' . ($danger ? 'text-error' : '');
@endphp

<li>
    @if ($disabledReason)
        <button type="button" disabled title="{{ $disabledReason }}"
            class="flex w-full cursor-not-allowed items-center px-3 pt-2 text-start text-sm font-medium text-base-content/50">{{ $slot }}</button>
        <p class="px-3 pb-2 text-xs leading-relaxed text-base-content/70">{{ $disabledReason }}</p>
    @elseif ($href)
        <a href="{{ $href }}" {{ $attributes->class($itemClass) }}>{{ $slot }}</a>
    @elseif ($action)
        <form action="{{ $action }}" method="POST" class="{{ $formClass }}">
            @csrf
            <button type="submit" {{ $attributes->class($itemClass) }}>{{ $slot }}</button>
        </form>
    @else
        <button type="button" {{ $attributes->class($itemClass) }}>{{ $slot }}</button>
    @endif
</li>
