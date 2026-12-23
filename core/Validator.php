<?php

declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Серверная валидация входных данных.
 *
 * Пример:
 *   $data = Validator::validate($request->all(), [
 *       'name'  => 'required|string|min:2|max:100',
 *       'email' => 'required|email',
 *   ]);
 *
 * Правила: required, sometimes, nullable, string, integer, numeric, boolean, array,
 * email, date, time, color, timezone, in:a,b, min:N, max:N, weekdays, after_or_equal:field.
 * Строки очищаются от HTML-тегов и пробелов по краям (защита от хранимого XSS).
 * При ошибке выбрасывается HttpException 422 со списком ошибок по полям.
 */
final class Validator
{
    private const FIELD_NAMES = [
        'first_name' => 'Имя', 'last_name' => 'Фамилия', 'email' => 'Email', 'password' => 'Пароль',
        'name' => 'Название', 'description' => 'Описание', 'color' => 'Цвет', 'icon' => 'Иконка',
        'start_date' => 'Дата начала', 'end_date' => 'Дата окончания', 'target_value' => 'Целевое значение',
        'unit' => 'Единица измерения', 'reminder_time' => 'Время напоминания', 'times_per_week' => 'Раз в неделю',
        'weekdays' => 'Дни недели', 'date' => 'Дата', 'value' => 'Значение', 'timezone' => 'Часовой пояс',
        'current_password' => 'Текущий пароль', 'new_password' => 'Новый пароль', 'title' => 'Заголовок',
    ];

    public static function validate(array $input, array $rules): array
    {
        $errors = [];
        $clean = [];

        foreach ($rules as $field => $ruleString) {
            $ruleList = explode('|', $ruleString);
            $present = array_key_exists($field, $input);
            $value = $input[$field] ?? null;

            if (in_array('sometimes', $ruleList, true) && !$present) {
                continue;
            }

            if (is_string($value)) {
                $value = trim($value);
            }

            $isEmpty = $value === null || $value === '' || $value === [];

            if ($isEmpty) {
                if (in_array('required', $ruleList, true)) {
                    $errors[$field][] = self::label($field) . ': обязательное поле';
                } elseif ($present || in_array('nullable', $ruleList, true)) {
                    $clean[$field] = in_array('array', $ruleList, true) ? [] : null;
                }
                continue;
            }

            foreach ($ruleList as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $error = self::check($name, $arg, $value, $input);
                if ($error !== null) {
                    $errors[$field][] = self::label($field) . ': ' . $error;
                    break;
                }
                $value = self::cast($name, $value);
            }

            $clean[$field] = $value;
        }

        if ($errors !== []) {
            throw HttpException::unprocessable('Проверьте правильность заполнения полей', $errors);
        }

        return $clean;
    }

    private static function check(string $rule, ?string $arg, mixed &$value, array $input): ?string
    {
        switch ($rule) {
            case 'required':
            case 'sometimes':
            case 'nullable':
                return null;

            case 'string':
                if (!is_string($value) && !is_numeric($value)) {
                    return 'должно быть строкой';
                }
                // Удаляем HTML-теги и управляющие символы
                $value = trim(strip_tags((string) $value));
                $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
                return null;

            case 'integer':
                return filter_var($value, FILTER_VALIDATE_INT) === false ? 'должно быть целым числом' : null;

            case 'numeric':
                return !is_numeric($value) ? 'должно быть числом' : null;

            case 'boolean':
                return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null && $value !== false
                    ? 'должно быть логическим значением' : null;

            case 'array':
                return !is_array($value) ? 'должно быть списком' : null;

            case 'email':
                return filter_var($value, FILTER_VALIDATE_EMAIL) === false ? 'некорректный адрес' : null;

            case 'date':
                $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
                return $d === false || $d->format('Y-m-d') !== $value ? 'ожидается дата в формате ГГГГ-ММ-ДД' : null;

            case 'time':
                return !preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', (string) $value) ? 'ожидается время ЧЧ:ММ' : null;

            case 'color':
                return !preg_match('/^#[0-9a-fA-F]{6}$/', (string) $value) ? 'ожидается цвет в формате #RRGGBB' : null;

            case 'icon':
                return !preg_match('/^[a-z0-9-]{2,40}$/', (string) $value) ? 'некорректное имя иконки' : null;

            case 'timezone':
                return !in_array($value, DateTimeZone::listIdentifiers(), true) ? 'неизвестный часовой пояс' : null;

            case 'in':
                return !in_array((string) $value, explode(',', (string) $arg), true) ? 'недопустимое значение' : null;

            case 'min':
                // Числа уже приведены правилами integer/numeric, указанными раньше min/max
                if (is_int($value) || is_float($value)) {
                    return (float) $value < (float) $arg ? "не меньше {$arg}" : null;
                }
                if (is_array($value)) {
                    return count($value) < (int) $arg ? "выберите хотя бы {$arg}" : null;
                }
                return mb_strlen((string) $value) < (int) $arg ? "минимум {$arg} символа(ов)" : null;

            case 'max':
                if (is_int($value) || is_float($value)) {
                    return (float) $value > (float) $arg ? "не больше {$arg}" : null;
                }
                if (is_array($value)) {
                    return count($value) > (int) $arg ? "не более {$arg} элементов" : null;
                }
                return mb_strlen((string) $value) > (int) $arg ? "максимум {$arg} символов" : null;

            case 'weekdays':
                if (!is_array($value)) {
                    return 'должно быть списком';
                }
                foreach ($value as $day) {
                    if (filter_var($day, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 7]]) === false) {
                        return 'дни недели задаются числами от 1 до 7';
                    }
                }
                $value = array_values(array_unique(array_map('intval', $value)));
                sort($value);
                return null;

            case 'after_or_equal':
                $other = $input[$arg] ?? null;
                return is_string($other) && $other !== '' && (string) $value < $other
                    ? 'не может быть раньше даты начала' : null;

            case 'password':
                if (mb_strlen((string) $value) < 8) {
                    return 'минимум 8 символов';
                }
                if (!preg_match('/[A-Za-zА-Яа-я]/u', (string) $value) || !preg_match('/\d/', (string) $value)) {
                    return 'должен содержать буквы и цифры';
                }
                return mb_strlen((string) $value) > 72 ? 'максимум 72 символа' : null;
        }

        throw new \LogicException("Неизвестное правило валидации: {$rule}");
    }

    /** Приводим значение к нужному типу после успешной проверки. */
    private static function cast(string $rule, mixed $value): mixed
    {
        return match ($rule) {
            'integer' => (int) $value,
            'numeric' => (float) $value,
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'email'   => mb_strtolower((string) $value),
            'time'    => substr((string) $value, 0, 5),
            'color'   => strtolower((string) $value),
            default   => $value,
        };
    }

    private static function label(string $field): string
    {
        return self::FIELD_NAMES[$field] ?? $field;
    }
}
