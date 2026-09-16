<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

class PrevalidationResult
{
    private array $errors = [];

    private array $warnings = [];

    public function addError(ValidationError $error): void
    {
        $this->errors[] = $error;
    }

    public function addWarning(ValidationError $warning): void
    {
        $this->warnings[] = $warning;
    }

    public function errors(): array
    {
        return $this->errors;
    }

    public function warnings(): array
    {
        return $this->warnings;
    }

    public function totalErrors(): int
    {
        return count($this->errors);
    }

    public function totalWarnings(): int
    {
        return count($this->warnings);
    }

    public function isValid(): bool
    {
        return empty($this->errors);
    }

    public function toArray(): array
    {
        return [
            'status' => $this->isValid() ? 'valid' : 'invalid',
            'total_errors' => $this->totalErrors(),
            'total_warnings' => $this->totalWarnings(),
            'errors' => array_map(
                fn (ValidationError $error) => $error->toArray(),
                $this->errors
            ),
            'warnings' => array_map(
                fn (ValidationError $warning) => $warning->toArray(),
                $this->warnings
            ),
        ];
    }
}
