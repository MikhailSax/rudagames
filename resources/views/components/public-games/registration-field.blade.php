@props(['name', 'label', 'value' => '', 'required' => true, 'fieldId' => null, 'useOld' => true, 'error' => null])

@php
    $fieldId ??= 'registration-'.$name;
    $oldValue = $useOld ? old($name, $value) : $value;
    $fieldError = $useOld ? ($error ?? $errors->first($name)) : null;
@endphp

<div>
    <label for="{{ $fieldId }}" class="mb-1.5 block text-sm font-semibold text-slate-800">{{ $label }}</label>
    <input id="{{ $fieldId }}" name="{{ $name }}" value="{{ is_scalar($oldValue) ? $oldValue : '' }}" @if ($required) required @endif
        @if ($fieldError) aria-invalid="true" aria-describedby="{{ $fieldId }}-error" @endif
        {{ $attributes->class('min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 text-base text-slate-950 focus-visible:outline-2 focus-visible:outline-violet-700 aria-invalid:border-red-600') }}>
    @if ($fieldError)
        <p id="{{ $fieldId }}-error" class="mt-1 text-sm text-red-700" role="alert">{{ $fieldError }}</p>
    @endif
</div>
