<?php

namespace Seier\Resting\Fields;

use Closure;
use Countable;
use ArrayAccess;
use ArrayIterator;
use ReflectionClass;
use IteratorAggregate;
use Seier\Resting\Resource;
use Seier\Resting\UnionResource;
use Seier\Resting\Support\OpenAPI;
use Illuminate\Support\Collection;
use Illuminate\Contracts\Support\Arrayable;
use Seier\Resting\Validation\ArrayValidator;
use Seier\Resting\Resource as RestingResource;
use Seier\Resting\Exceptions\ValidationException;
use Seier\Resting\Exceptions\ValidationExceptionHandler;
use Seier\Resting\Exceptions\RestingDefinitionException;
use Seier\Resting\Validation\Errors\NotArrayValidationError;
use Seier\Resting\Validation\Errors\NullableValidationError;
use Seier\Resting\Validation\Secondary\Arrays\ArrayValidation;
use Seier\Resting\Validation\Secondary\SupportsSecondaryValidation;

class ResourceArrayField extends Field implements ArrayAccess, Countable, IteratorAggregate
{

    use ArrayValidation;

    protected Closure $resourceFactory;
    protected RestingResource $resource;
    protected ReflectionClass $reflectionClass;
    protected ArrayValidator $validator;
    protected mixed $rawValue = null;
    protected bool $rawValueFilled = false;

    public function __construct(string|Closure $resourceFactory)
    {
        parent::__construct();

        $this->setResourcePrototypeFactory($resourceFactory);
        $this->validator = new ArrayValidator();
    }

    public function setResourcePrototypeFactory(string|Closure $resourceFactory): static
    {
        if (is_string($resourceFactory)) {
            $this->reflectionClass = new ReflectionClass($resourceFactory);

            if (!$this->reflectionClass->isSubclassOf(RestingResource::class)) {
                $className = $this->reflectionClass->getName();
                throw new RestingDefinitionException(
                    message: "ResourceArrayField cannot accept class ($className), that is not a subclass of resource.",
                );
            }

            $constructor = $this->reflectionClass->getConstructor();
            if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
                $className = $this->reflectionClass->getName();
                throw new RestingDefinitionException(
                    message: "ResourceArrayField cannot create instance of class ($className), that has required constructor parameters.",
                );
            }

            $this->resourceFactory = fn () => new ($this->reflectionClass->getName());
            $this->resource = ($this->resourceFactory)();

        } else {
            $this->resourceFactory = $resourceFactory;
            $this->resource = $resourceFactory();
            $this->reflectionClass = new ReflectionClass($this->resource);
        }

        return $this;
    }

    public function getValidator(): ArrayValidator
    {
        return $this->validator;
    }

    public function get(): ?array
    {
        if ($this->rawValueFilled) {
            return $this->rawValue;
        }

        if ($this->value === null) {
            return null;
        }

        if ($this->resource instanceof UnionResource) {
            return array_map(function (UnionResource $resource) {
                return $resource->get();
            }, $this->value);
        }

        return $this->value;
    }

    public function count(): int
    {
        return $this->isNull() ? 0 : count($this->value);
    }

    public function push(RestingResource $value): self
    {
        if ($this->value === null) {
            $this->value = [];
        }

        $this->value[] = $value;

        return $this;
    }

    private function isAssociativeArray(array $array): bool
    {
        if (empty($array)) {
            return false;
        }

        foreach ($array as $key => $value) {
            if (is_string($key)) {
                return true;
            }
        }

        return false;
    }

    public function clear()
    {
        $this->rawValue = null;
        $this->rawValueFilled = false;

        if ($this->value) {
            $this->value = [];
        }
    }

    public function set($value): static
    {
        if ($value === null) {
            return parent::set($value);
        }

        if ($value instanceof Collection) {
            $value = $value->values()->all();
        }

        if (!is_array($value) || $this->isAssociativeArray($value)) {
            throw new ValidationException([new NotArrayValidationError($value)]);
        } else {
            $value = array_values($value);
        }

        $resources = [];
        $errors = [];

        foreach ($value as $index => $element) {

            if ($element === null) {
                if ($this->allowsNullElements()) {
                    $resources[] = null;
                } else {
                    $errors[] = (new NullableValidationError)->prependPath($index);
                }

                continue;
            }

            if ($element instanceof Resource && $this->reflectionClass->isInstance($element)) {
                $resources[] = $element;
                continue;
            }

            if ($element instanceof Arrayable) {
                $element = $element->toArray();
            }

            $resources[] = $resource = ($this->resourceFactory)();
            if (!is_array($element)) {
                $errors[] = new NotArrayValidationError($element);
                continue;
            }

            $exceptionHandler = new ValidationExceptionHandler();
            $exceptionHandler->suppress($index, fn () => $resource->set($element));
            $exceptionHandler->moveErrors($errors);
        }

        $errors = array_merge($errors, $this->validator->validate($resources));

        if (count($errors) > 0) {
            throw new ValidationException($errors);
        }

        $this->value = $resources;
        $this->isFilled = true;

        return $this;
    }

    public function hasRawValue(): bool
    {
        return $this->rawValueFilled;
    }

    public function setRaw(array $raw): static
    {
        $this->rawValue = $raw;
        $this->rawValueFilled = true;

        return $this;
    }

    public function setManyRaw(iterable $items, Closure $mapper): static
    {
        $resource = ($this->resourceFactory)();

        return $this->setRaw($resource->mapMany($items, $mapper));
    }

    public function resource(): RestingResource
    {
        return $this->resource;
    }

    public function allowNullElements(bool $state = true): static
    {
        $this->validator->allowNullElements(state: $state);

        return $this;
    }

    public function allowsNullElements(): bool
    {
        return $this->validator->allowsNullElements();
    }

    public function type(): array
    {
        $allowsNullElements = $this->allowsNullElements();

        if ($this->resource instanceof UnionResource) {
            $oneOf = OpenAPI::resourceRefs($this->resource->getDependantResources());

            if ($oneOf === []) {
                return ['type' => 'array', 'items' => []];
            }

            $items = count($oneOf) === 1
                ? $oneOf[0]
                : ['oneOf' => $oneOf];

            if ($allowsNullElements && !isset($items['$ref'])) {
                $items['nullable'] = true;
            }

            return [
                'type' => 'array',
                'items' => $items,
            ];
        }

        $ref = ['$ref' => OpenAPI::componentPath(
            OpenAPI::resourceRefName(get_class($this->resource))
        )];

        $items = $allowsNullElements
            ? ['nullable' => true, 'allOf' => [$ref]]
            : $ref;

        return [
            'type' => 'array',
            'items' => $items,
        ];
    }

    public function nestedRefs(): array
    {
        return [
            'schema' => get_class($this->resource),
        ];
    }

    public function offsetExists($offset): bool
    {
        return array_key_exists($offset, $this->value);
    }

    public function offsetGet($offset): mixed
    {
        return $this->value[$offset];
    }

    public function offsetSet($offset, $value): void
    {
        $this->value[$offset] = $value;
    }

    public function offsetUnset($offset): void
    {
        unset($this->value[$offset]);
    }

    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->get() ?? []);
    }

    public function getResourceFactory(): Closure
    {
        return $this->resourceFactory;
    }

    protected function getSupportsSecondaryValidation(): SupportsSecondaryValidation
    {
        return $this->validator;
    }
}
