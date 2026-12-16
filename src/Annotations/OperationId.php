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
 * the thing it may call. Left to a generator it reads like getV1UsersById;
 * written here it reads like listUsers, and a reader knows what it does.
 *
 * It goes on the action rather than on the route because everything else that
 * describes an endpoint already does. An operation with no #[OperationId] is
 * still given one, derived from its method and path, so every operation in the
 * document can be named.
 */
#[Attribute(
    Attribute::TARGET_METHOD
    | Attribute::TARGET_FUNCTION
    | Attribute::IS_REPEATABLE
)]
class OperationId
{
    public readonly string $id;

    /**
     * @param string $id        The name this operation goes by.
     * @param string|null $path The route this name is for, where one action
     *                          serves several. An action registered at both
     *                          /orders and /customers/orders is two
     *                          operations and needs two names, and they
     *                          cannot both be the unqualified one: an
     *                          operationId has to be unique in a document.
     */
    public function __construct(string $id, public readonly ?string $path = null)
    {
        if (trim($id) === '') {
            throw new InvalidArgumentException('#[OperationId] cannot be empty.');
        }

        $this->id = trim($id);
    }

    /**
     * The name written for this route, if one was.
     *
     * A name qualified with this route's path wins over an unqualified one,
     * so the general case can be stated once and the exception beside it.
     */
    public static function forRoute(?ReflectionFunctionAbstract $reflector, string $uri): ?string
    {
        $fallback = null;
        $uri = trim($uri, '/');

        foreach ($reflector?->getAttributes(self::class) ?? [] as $attribute) {
            /** @var OperationId $instance */
            $instance = $attribute->newInstance();

            if ($instance->path === null) {
                $fallback ??= $instance->id;
            } elseif (trim($instance->path, '/') === $uri) {
                return $instance->id;
            }
        }

        return $fallback;
    }
}
