@use('App\Models\GameRegistration')
@props(['value' => null, 'fieldId' => 'registration-comment', 'useOld' => true])

@php
    $oldValue = $useOld ? old('comment', $value) : $value;
    $fieldError = $useOld ? $errors->first('comment') : null;
@endphp

<div>
    <label for="{{ $fieldId }}" class="mb-1.5 block text-sm font-semibold text-slate-800">
        Комментарий для организатора
    </label>
    <textarea id="{{ $fieldId }}" name="comment" rows="3" maxlength="{{ GameRegistration::MAX_COMMENT_LENGTH }}"
        aria-describedby="{{ $fieldId }}-hint{{ $fieldError ? ' '.$fieldId.'-error' : '' }}"
        @if ($fieldError) aria-invalid="true" @endif
        class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-base text-slate-950 focus-visible:outline-2 focus-visible:outline-violet-700 aria-invalid:border-red-600">{{ is_string($oldValue) ? $oldValue : '' }}</textarea>
    <p id="{{ $fieldId }}-hint" class="text-sm text-slate-600">
        Необязательно, до {{ GameRegistration::MAX_COMMENT_LENGTH }} символов.
        @if ($value !== null)
            Чтобы удалить комментарий, очистите поле и сохраните.
        @endif
    </p>
    @if ($fieldError)
        <p id="{{ $fieldId }}-error" class="mt-1 text-sm text-red-700" role="alert">{{ $fieldError }}</p>
    @endif
</div>
