<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

class ValidationError
{
    public function __construct(
        public string $code,
        public string $category,
        public string $severity,
        public ?string $sheet = null,
        public ?int $row = null,
        public ?string $column = null,
        public mixed $value = null,
        public string $message = '',
        public ?string $cell = null,
    ) {
    }

    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'category' => $this->category,
            'severity' => $this->severity,
            'sheet' => $this->sheet,
            'row' => $this->row,
            'cell' => $this->cell,
            'column' => $this->column,
            'value' => $this->value,
            'message' => $this->message,
        ];
    }
}
