<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

use Servicio\Prevalidacion\Validators\ValidatorInterface;

class PrevalidationEngine
{
    /**
     * @var ValidatorInterface[]
     */
    private array $validators = [];

    public function addValidator(ValidatorInterface $validator): self
    {
        $this->validators[] = $validator;

        return $this;
    }

    public function validate(
        array $data,
        array $definition
    ): PrevalidationResult {

        $result = new PrevalidationResult();

        foreach ($this->validators as $validator) {
            $validator->validate(
                $data,
                $definition,
                $result
            );
        }

        return $result;
    }
}
