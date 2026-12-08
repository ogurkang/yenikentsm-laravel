<?php

namespace App\Support;

use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class BusinessDate
{
    public const STORAGE_RULE = 'date_format:Y-m-d';

    public static function normalize(string $date): ?string
    {
        if (! preg_match('~^([0-9]{2})([./])([0-9]{2})\2([0-9]{4})$~D', $date, $parts)
            || ! checkdate((int) $parts[3], (int) $parts[1], (int) $parts[4])
            || (int) $parts[4] < 1000) {
            return null;
        }

        return $parts[4].'-'.$parts[3].'-'.$parts[1];
    }

    public static function validate(Request $request, array $rules, array $messages = [], string $bag = 'default'): array
    {
        try {
            return self::validator($request->all(), $rules, $messages)->validate();
        } catch (ValidationException $exception) {
            throw $exception->errorBag($bag);
        }
    }

    public static function validator(array $input, array $rules, array $messages = [], array $attributes = []): ValidatorContract
    {
        foreach ($rules as $field => $fieldRules) {
            if (! is_array($fieldRules) || ! in_array(self::STORAGE_RULE, $fieldRules, true)) {
                continue;
            }

            $date = $input[$field] ?? null;
            if (is_string($date) && $date !== '') {
                $input[$field] = self::normalize($date) ?? 'invalid';
            }
            $messages[$field.'.date_format'] = 'Tarihi GG/AA/YYYY veya GG.AA.YYYY biçiminde ve geçerli bir gün olarak girin.';
        }

        return Validator::make($input, $rules, $messages, $attributes);
    }
}
