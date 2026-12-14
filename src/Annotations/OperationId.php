<?php

namespace Seier\Resting\Annotations;

use Attribute;
use InvalidArgumentException;
use ReflectionFunctionAbstract;

/**
 * The name this operation is known by in the generated document.
 *
 * OpenAPI's operationId is the handle a client keys off: generated SDKs turn
 * it into a method name, and a tool-calling model is shown it as the name of
 * the thing it may call. Left to a generator it reads like getV2TeachersById;
 * written here it reads like listTeachers, and a reader knows what it does.
 *
 * It goes on the action rather than on the route because everything else that
 * describes an endpoint already does. An operation with no #[OperationId] is
 * still given one, derived from its method and path, so every operation in the
 * document can be named.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION)]
class OperationId
{
    public readonly string $id;

    public function __construct(string $id)
    {
        if (trim($id) === '') {
            throw new InvalidArgumentException('#[OperationId] cannot be empty.');
        }

        $this->id = trim($id);
    }

    public static function forAction(?ReflectionFunctionAbstract $reflector): ?string
    {
        $attribute = $reflector?->getAttributes(self::class)[0] ?? null;

        return $attribute?->newInstance()->id;
    }
}
