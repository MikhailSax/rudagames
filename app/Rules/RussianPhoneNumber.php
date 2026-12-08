<?php

namespace App\Rules;

use App\Support\RussianPhone;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class RussianPhoneNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/^\+?[0-9 ()-]+$/D', $value) || RussianPhone::digits($value) === null) {
            $fail('Введите телефон в формате +7 900 123-45-67.');
        }
    }
}
