<?php


namespace Seier\Resting\Validation;


use Closure;
use Seier\Resting\Validation\Predicates\HasPredicates;

class DefaultValue
{

    use HasPredicates;

    private mixed $defaultValue;

    public function __construct(mixed $defaultValue)
    {
        $this->defaultValue = $defaultValue;
    }

    /**
     * Whether the default is produced on demand rather than being a fixed
     * value. A computed default cannot be written into a schema: calling it
     * here would freeze one moment's answer into the document.
     */
    public function isComputed(): bool
    {
        return $this->defaultValue instanceof Closure;
    }

    public function getValue(): mixed
    {
        if ($this->defaultValue instanceof Closure) {
            return ($this->defaultValue)();
        }

        return $this->defaultValue;
    }
}