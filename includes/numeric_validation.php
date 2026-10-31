<?php

/** Validate before casting: reject arrays, nonfinite values, exponents and truncation. */
function validatedDecimal(mixed $value, string $label, float $min, float $max, int $scale = 2): float {
    if ((!is_string($value) && !is_int($value) && !is_float($value))
        || !preg_match('/^\d+(?:\.\d{1,' . $scale . '})?$/D', (string)$value)) {
        throw new InvalidArgumentException("$label must be a number with at most $scale decimal places.");
    }
    $number = (float)$value;
    if (!is_finite($number) || $number < $min || $number > $max) {
        throw new InvalidArgumentException("$label must be between $min and $max.");
    }
    return $number;
}

function validatedInteger(mixed $value, string $label, int $min, int $max): int {
    if ((!is_string($value) && !is_int($value)) || !preg_match('/^\d+$/D', (string)$value)
        || (float)$value < $min || (float)$value > $max) {
        throw new InvalidArgumentException("$label must be a whole number between $min and $max.");
    }
    return (int)$value;
}

function validateWorkerNumericFields(array $input): array {
    return [
        // DECIMAL(10,2) storage limit; verified workers retain unrestricted pricing within it.
        'hourly_rate' => validatedDecimal($input['hourly_rate'] ?? null, 'Hourly rate', 0, 99999999.99),
        'experience_years' => validatedInteger($input['experience_years'] ?? null, 'Experience', 0, 50),
        'service_radius_km' => validatedInteger($input['service_radius_km'] ?? null, 'Service radius', 1, 50),
    ];
}
