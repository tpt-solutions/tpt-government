<?php
/**
 * A submission that broke the service's field rules. errors() maps each field name to its problem,
 * so a form can show the message next to the field.
 */

namespace Core\Declarative;

class ValidationException extends \InvalidArgumentException
{
    /** @var array<string, string> */
    private array $errors;

    /**
     * @param array<string, string> $errors field name => problem
     */
    public function __construct(array $errors)
    {
        $this->errors = $errors;
        parent::__construct('submission is not valid: ' . implode('; ', $errors));
    }

    /**
     * @return array<string, string>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
