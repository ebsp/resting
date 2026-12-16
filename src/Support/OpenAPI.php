<?php

namespace Seier\Resting\Support;

use Closure;
use stdClass;
use BackedEnum;
use ArrayObject;
use ReflectionType;
use ReflectionClass;
use ReflectionMethod;
use ReflectionFunction;
use ReflectionParameter;
use ReflectionFunctionAbstract;
use Seier\Resting\Query;
use ReflectionNamedType;
use ReflectionUnionType;
use Seier\Resting\Params;
use Illuminate\Support\Arr;
use Seier\Resting\Resource;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Seier\Resting\Fields\Field;
use Seier\Resting\UnionResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\RouteCollection;
use Seier\Resting\Fields\ResourceField;
use Seier\Resting\Annotations\Doc;
use Seier\Resting\Annotations\Lists;
use Seier\Resting\Annotations\OperationId;
use Illuminate\Contracts\Support\Arrayable;
use Seier\Resting\Fields\ResourceArrayField;
use Seier\Resting\Fields\CarbonField;
use Seier\Resting\Fields\CarbonGranularity;
use Seier\Resting\Fields\CarbonPeriodField;
use Seier\Resting\Validation\DefaultValue;
use Seier\Resting\Validation\ArrayValidator;
use Seier\Resting\Validation\PrimaryValidator;
use Seier\Resting\Validation\Secondary\In\InValidator;
use Illuminate\Contracts\Support\Responsable;

class OpenAPI implements Arrayable, Responsable
{

    public const VALIDATION_ERRORS_SCHEMA = 'RestingValidationErrors';
    public const VALIDATION_ERROR_SCHEMA = 'RestingValidationError';

    public array $document = [];
    protected RouteCollection $routes;
    protected array $resources = [];
    protected array $parameters = [];
    protected bool $describesValidationErrors = false;

    public function __construct(RouteCollection $collection)
    {
        $this->routes = $collection;

        $this->process();
    }

    protected function process(): void
    {
        $this->processInfo();

        $this->processPaths();
        $this->processSecuritySchemes();
        $this->processResources();
        $this->processParameters();
        $this->processValidationErrors();

        $this->document = $this->normalizeRefSiblings($this->document);
        $this->document = $this->normalizeEmptySchemas($this->document);
        $this->pruneUnusedComponents();
    }

    protected function emptySchema(): stdClass
    {
        return new stdClass();
    }

    protected function isEmptySchema(mixed $schema): bool
    {
        return $schema === []
            || ($schema instanceof stdClass && (array)$schema === []);
    }

    protected function normalizeTypeReturn(array $type): array|stdClass
    {
        return $type === []
            ? $this->emptySchema()
            : $type;
    }

    protected function normalizeRefSiblings(mixed $node): mixed
    {
        if (is_array($node)) {
            if (isset($node['$ref'])) {
                return ['$ref' => $node['$ref']];
            }

            $normalized = [];
            foreach ($node as $key => $value) {
                $normalized[$key] = $this->normalizeRefSiblings($value);
            }
            return $normalized;
        }

        return $node;
    }

    protected function normalizeEmptySchemas(mixed $node, array $path = []): mixed
    {
        $isSchemaPosition = self::isSchemaPosition($path);

        if (is_array($node) && $node === [] && $isSchemaPosition) {
            return $this->emptySchema();
        }

        if (is_array($node)) {
            $normalized = [];
            foreach ($node as $key => $value) {
                $normalized[$key] = $this->normalizeEmptySchemas($value, [...$path, $key]);
            }
            return $normalized;
        }

        return $node;
    }

    private static function isSchemaPosition(array $path): bool
    {
        $last = end($path);
        if ($last === 'schema' || $last === 'items') {
            return true;
        }

        if (count($path) >= 2 && $path[count($path) - 2] === 'properties') {
            return true;
        }

        if (count($path) >= 2 && ($path[count($path) - 2] === 'oneOf' || $path[count($path) - 2] === 'allOf' || $path[count($path) - 2] === 'anyOf')) {
            return true;
        }

        if (count($path) >= 2 && $path[count($path) - 2] === 'schemas' && count($path) >= 3 && $path[count($path) - 3] === 'components') {
            return true;
        }

        return false;
    }

    protected function processInfo(): void
    {
        $this->document['openapi'] = '3.0.0';

        $this->document['info'] = [
            'version' => (string)config('resting.version'),
            'title' => config('resting.api_name'),
        ];

        foreach (['description', 'termsOfService', 'contact', 'license'] as $key) {
            if ($value = config("resting.documentation.info.$key")) {
                $this->document['info'][$key] = $value;
            }
        }

        if ($servers = config('resting.documentation.servers')) {
            $this->document['servers'] = $servers;
        }

        if ($security = config('resting.documentation.security')) {
            $this->document['security'] = $security;
        }
    }

    protected function processSecuritySchemes(): void
    {
        if ($securitySchemes = config('resting.documentation.security_schemes')) {
            $this->document['components']['securitySchemes'] = $securitySchemes;
        }
    }

    protected function processParameters(): void
    {
        foreach ($this->parameters as $query => $where) {
            /** @var Resource $query */
            $query = new $query;

            $fields = $query->fields()->filter(function ($field) {
                return $field instanceof Field;
            });

            $queryReflection = new ReflectionClass($query);

            $fields->each(function (Field $abstract, $key) use ($query, $queryReflection, $where) {
                $parameter = [
                    'in' => $where,
                    'name' => $key,
                    'required' => $abstract->isRequired(),
                ];

                $description = $this->describeField($abstract, $queryReflection, $key);
                if ($description !== null) {
                    $parameter['description'] = $description;
                }

                $parameter['required'] = $this->isUnconditionallyRequired($abstract);
                $parameter['schema'] = $this->enrichSchema(
                    $this->normalizeTypeReturn($abstract->type()),
                    $abstract,
                );

                // Arrays in a query string are sent comma-separated, not as
                // repeated keys. Left unsaid, a generated client sends
                // ?schools=1&schools=2 and the API sees one value.
                if ($where === 'query'
                    && is_array($parameter['schema'])
                    && ($parameter['schema']['type'] ?? null) === 'array'
                ) {
                    $parameter['style'] = 'form';
                    $parameter['explode'] = false;
                }

                $this->document['components']['parameters'][static::parametersRefName(get_class($query), $key)] = $parameter;
            });
        }
    }

    protected function processResources(): void
    {
        foreach ($this->resources as $resource => $_) {
            $resource = new $resource;
            $this->describeResource($resource);
        }
    }

    protected function describeResource(Resource $resource): void
    {
        $fields = $resource->fields()->filter(function ($attr) {
            $field = $attr instanceof Field;

            if ($attr instanceof ResourceField) {
                $class = get_class($attr->getResourcePrototype());
                if ($class !== UnionResource::class && (new ReflectionClass($class))->getParentClass()->getName() !== UnionResource::class) {
                    $this->describeResource($attr->getResourcePrototype());
                }
            } elseif ($attr instanceof ResourceArrayField) {
                $class = get_class($attr->resource());
                if ($class !== UnionResource::class && (new ReflectionClass($class))->getParentClass()->getName() !== UnionResource::class) {
                    $this->describeResource($attr->resource());
                }
            }

            return $field;
        });

        $requiredFields = $fields->filter(function (Field $field) {
            return $this->isUnconditionallyRequired($field);
        });

        $unionDiscriminatorKey = $resource instanceof UnionResource
            ? $resource->getDiscriminatorKey()
            : null;

        $resourceReflection = new ReflectionClass($resource);

        $schema = [
            'type' => 'object',
            'required' => $requiredFields->map(function (Field $field, $key) {
                return $key;
            })->values()->toArray(),
            'properties' => $fields->map(function (Field $field, string $fieldName) use ($resource, $unionDiscriminatorKey, $resourceReflection) {

                $fieldType = $this->normalizeTypeReturn($field->type());

                if ($resource instanceof UnionResource && $fieldName === $unionDiscriminatorKey) {
                    $resourceMap = $resource->getResourceMap();
                    $foundDiscriminatorValue = null;
                    foreach ($resourceMap as $resourceMapKey => $resourceMapValue) {
                        if ($resourceMapValue instanceof $resource) {
                            $foundDiscriminatorValue = $resourceMapKey;
                        }
                    }

                    $base = is_array($fieldType) ? $fieldType : [];
                    if ($foundDiscriminatorValue !== null) {
                        return array_merge($base, ['enum' => [$foundDiscriminatorValue]]);
                    }
                    return $base === [] ? $this->emptySchema() : $base;
                }

                foreach ($field->nestedRefs() as $type => $refs) {

                    if ('schema' === $type) {
                        foreach ((array)$refs as $ref) {
                            $this->addResource($ref);
                        }
                    } elseif ('parameters' === $type) {
                        foreach ((array)$refs as $ref) {
                            $this->addParameter($ref);
                        }
                    }
                }

                $merge = [];

                $description = $this->describeField($field, $resourceReflection, $fieldName);

                if ($description !== null) {
                    $merge['description'] = $description;
                }

                if (!is_array($fieldType)) {
                    return $merge === [] ? $this->emptySchema() : $merge;
                }

                if (isset($fieldType['$ref']) && $merge !== []) {
                    return ['allOf' => [$fieldType]] + $merge;
                }

                return $merge + $this->enrichSchema($fieldType, $field);

            })->toArray(),
        ];

        if ($classDoc = Doc::descriptionFor($resourceReflection)) {
            $schema['description'] = $classDoc;
        }

        $this->document['components']['schemas'][static::resourceRefName(get_class($resource))] = $schema;
    }

    /**
     * Adds to a field's schema what the type alone does not carry: the values
     * it accepts, the format it is read in, and the value it takes when
     * omitted. Each of these is the difference between a caller guessing and
     * a caller knowing.
     *
     * A $ref is left alone: the referenced schema is described where it is
     * defined, and merging into the reference would silently fork it.
     */
    protected function enrichSchema(array|stdClass $schema, Field $field): array|stdClass
    {
        if (!is_array($schema) || isset($schema['$ref']) || isset($schema['allOf'])) {
            return $schema;
        }

        // A period is a pair of dates, and the API reads them as YYYY-MM-DD.
        if ($field instanceof CarbonPeriodField && isset($schema['items']) && is_array($schema['items'])) {
            $schema['items']['format'] = 'date';
        }

        if ($field instanceof CarbonField && $field->getGranularity() === CarbonGranularity::Date) {
            $schema['format'] = 'date';
        }

        if (($default = $this->staticDefault($field)) !== null) {
            $schema['default'] = $default;
        }

        $validator = $field->getValidator();

        if ($validator instanceof ArrayValidator && isset($schema['items']) && is_array($schema['items'])) {
            if ($options = $this->inOptions($validator->getElementValidator())) {
                $schema['items']['enum'] = $options;
            }
        } elseif (!isset($schema['enum']) && $options = $this->inOptions($validator)) {
            $schema['enum'] = $options;
        }

        return $schema;
    }

    /**
     * Whether the field is required of every caller.
     *
     * A field required only under a predicate — "unless repetitions is given"
     * — is not required, and saying it is turns a document into one that
     * rejects valid requests before they are sent.
     */
    protected function isUnconditionallyRequired(Field $field): bool
    {
        return $field->isRequired() && !$field->getRequiredValidator()->hasPredicates();
    }

    /**
     * The value the field takes when omitted, if that value is fixed.
     *
     * Conditional and computed defaults are left out: the first is not the
     * default for everyone, and the second would freeze whatever the closure
     * happened to return while the document was being generated.
     */
    protected function staticDefault(Field $field): string|int|float|bool|array|null
    {
        $default = collect([
            ...$field->getRequiredValidator()->getDefaultValues(),
            ...$field->getNullableValidator()->getDefaultValues(),
        ])->first(fn (DefaultValue $candidate) => !$candidate->hasPredicates());

        if (!$default || $default->isComputed()) {
            return null;
        }

        $value = $default->getValue();
        $value = $value instanceof BackedEnum ? $value->value : $value;

        if (is_scalar($value)) {
            return $value;
        }

        return is_array($value) && collect($value)->every(fn (mixed $item) => is_scalar($item))
            ? $value
            : null;
    }

    /**
     * The closed list of values a validator accepts, if it has one.
     *
     * @return array<int, mixed>|null
     */
    protected function inOptions(?PrimaryValidator $validator): ?array
    {
        $in = collect($validator?->getSecondaryValidators() ?? [])
            ->first(fn (mixed $secondary) => $secondary instanceof InValidator);

        return $in?->getOptions();
    }

    protected function describeField(Field $field, ReflectionClass $resourceReflection, string $fieldName): ?string
    {
        $description = null;

        if ($validator = $field->getValidator()) {
            $description = $validator->description();
            if ($secondary = $validator->getSecondaryValidators()) {
                $description .= "<br/>The value must also conform to the following:";
                foreach ($secondary as $val) {
                    $description .= "<br/>&nbsp;&nbsp;- " . $val->description();
                }
            }
        }

        // A written description wins outright. The generated prose is a
        // fallback for fields nobody has described: appending it to a real
        // description adds "The value must be an array" under a sentence
        // that already said so, in every parameter, forever.
        $docDescription = $this->describePropertyDoc($resourceReflection, $fieldName);

        return $docDescription ?? $description;
    }

    protected function describePropertyDoc(ReflectionClass $resourceReflection, string $fieldName): ?string
    {
        $current = $resourceReflection;
        while ($current) {
            if ($current->hasProperty($fieldName)) {
                $property = $current->getProperty($fieldName);
                $description = Doc::descriptionFor($property);
                if ($description !== null) {
                    return $description;
                }
            }
            $current = $current->getParentClass() ?: null;
        }

        return null;
    }

    protected function processPaths(): void
    {
        $paths = [];

        foreach ($this->routes->getRoutes() as $route) {
            $method = Arr::first(array_filter($route->methods(), function ($method) {
                return !in_array($method, ['OPTIONS', 'HEAD']);
            }));

            $route->bind(new Request);

            $paths['/' . $route->uri()][strtolower($method)] = $this->describeEndpoint($route, $method);
        }

        $this->document['paths'] = $paths;
    }

    /**
     * A name for an operation nobody named, built from what makes it unique:
     * its method and its path.
     *
     * Every segment is kept, including the version, so two versions of the
     * same resource cannot collide. A path parameter becomes "by" and its
     * name, which is how the id reads aloud: getV1UsersByIdOrders.
     */
    protected static function deriveOperationId(Route $route, string $method): string
    {
        $words = [strtolower($method)];

        foreach (explode('/', trim($route->uri(), '/')) as $segment) {
            if ($segment === '') {
                continue;
            }

            if (preg_match('/^\{(.+?)\??\}$/', $segment, $matches)) {
                $words[] = 'by';
                $segment = $matches[1];
            }

            foreach (preg_split('/[^a-zA-Z0-9]+/', $segment, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $words[] = $word;
            }
        }

        return array_shift($words) . implode('', array_map(ucfirst(...), $words));
    }

    protected function describeEndpoint(Route $route, $method): array
    {
        $actionReflection = $this->getRouteActionReflection($route);
        $endpointDescription = $actionReflection ? Doc::descriptionFor($actionReflection) : null;

        $endpoint = [];

        if ($tag = $this->describeTag($actionReflection)) {
            $endpoint['tags'] = [$tag];
        }

        $paragraphs = $actionReflection ? Doc::paragraphsFor($actionReflection) : [];
        $summary = array_shift($paragraphs);

        // Every operation is named. A written #[OperationId] says what it is
        // called; otherwise one is derived, because a client keying off
        // operationId cannot key off a missing one. The route's own name is
        // deliberately not used: that is Laravel's handle for generating
        // URLs, and it means something else.
        $endpoint['operationId'] = OperationId::forRoute($actionReflection, $route->uri())
            ?? static::deriveOperationId($route, $method);

        if ($summary !== null && $summary !== '') {
            $endpoint['summary'] = $summary;
        }

        // Whatever the summary already said is not repeated here. Emitting the
        // first paragraph twice makes every reader, human or machine, read the
        // same sentence twice before reaching anything new. With nothing left
        // to say the key is left out rather than set empty: an empty
        // description is not a description.
        if ($paragraphs) {
            $endpoint['description'] = implode("\n\n", $paragraphs);
        }
        $endpoint['responses'] = [
            '200' => [
                'description' => ($endpointDescription !== null && $endpointDescription !== '') ? $endpointDescription : 'OK',
                'content' => [
                    'application/json' => $this->describeResponse($route),
                ],
            ],
        ];

        $resourceClass = Arr::first($route->signatureParameters(), function (ReflectionParameter $parameter) {

            if (!$type = $parameter->getType()) {
                return false;
            }

            if ($type->isBuiltin() || !class_exists($type->getName())) {
                return false;
            }

            $reflectionClass = new ReflectionClass($type->getName());

            if ($reflectionClass->isInstantiable()) {
                if ($reflectionClass->isSubclassOf(Resource::class) && !$reflectionClass->isSubclassOf(Query::class) && !$reflectionClass->isSubclassOf(Params::class)) {
                    return true;
                }
            }

            return false;
        });

        if ($resourceClass && !in_array($method, ['GET', 'HEAD'], true)) {
            /** @var ReflectionParameter $resourceClass */
            $this->addResource($resourceClass->getType()->getName());
            $resourceName = $resourceClass->getType()->getName();

            if ($this->isUnionSubclass($resourceName)) {
                $schema = $this->unionResourceSchema($resourceName);
            } else {
                $schema = $ref = [
                    '$ref' => static::componentPath(
                        static::resourceRefName($resourceClass->getType()->getName())
                    ),
                ];
            }

            if ($resourceClass->isVariadic()) {
                if ($this->isUnionSubclass($resourceName)) {
                    $schema = [
                        'type' => 'array',
                        'items' => $this->unionResourceSchema($resourceName),
                    ];
                } else {
                    $schema = [
                        'type' => 'object',
                        'properties' => [
                            'data' => [
                                'type' => 'array',
                                'items' => $ref,
                            ]
                        ]
                    ];
                }
            }

            $endpoint['requestBody'] = [
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => $schema,
                    ],
                ],
            ];

            $resourceParameterDoc = Doc::descriptionFor($resourceClass);
            if ($resourceParameterDoc !== null) {
                $endpoint['requestBody']['description'] = $resourceParameterDoc;
            }
        }

        $queryClass = Arr::first($route->signatureParameters(), function (ReflectionParameter $parameter) {

            if (!$type = $parameter->getType()) {
                return false;
            }

            if ($type->isBuiltin() || !class_exists($type->getName())) {
                return false;
            }

            $reflectionClass = new ReflectionClass($type->getName());

            if ($reflectionClass->isInstantiable()) {
                if ($reflectionClass->isSubclassOf(Query::class)) {
                    return true;
                }
            }

            return false;
        });

        if ($queryClass) {
            /** @var ReflectionParameter $queryClass */
            $this->addParameter($queryClass = $queryClass->getType()->getName());
            /** @var Query $query */
            $query = new $queryClass;

            $fields = $query->fields()->filter(function ($field) {
                return $field instanceof Field;
            })->map(function (Field $fieldAbstract, $key) use ($query) {
                return [
                    '$ref' => static::componentPath(
                        static::parametersRefName(get_class($query), $key), 'parameters'
                    ),
                ];
            })->values();

            $endpoint['parameters'] = $fields->toArray();
        }

        $paramClass = Arr::first($route->signatureParameters(), function (ReflectionParameter $parameter) {

            if (!$type = $parameter->getType()) {
                return false;
            }

            if ($type->isBuiltin() || !class_exists($type->getName())) {
                return false;
            }

            $reflectionClass = new ReflectionClass($type->getName());

            if ($reflectionClass->isInstantiable()) {
                if ($reflectionClass->isSubclassOf(Params::class)) {
                    return true;
                }
            }

            return false;
        });

        $coveredPathNames = [];

        if ($paramClass) {
            /** @var ReflectionParameter $queryClass */
            $this->addParameter($paramClass = $paramClass->getType()->getName(), 'path');
            /** @var Params $query */
            $query = new $paramClass;

            $paramFields = $query->fields()->filter(function ($field) {
                return $field instanceof Field;
            });

            foreach ($paramFields->keys() as $name) {
                $coveredPathNames[$name] = true;
            }

            $fields = $paramFields->map(function (Field $fieldAbstract, $key) use ($query) {
                return [
                    '$ref' => static::componentPath(
                        static::parametersRefName(get_class($query), $key), 'parameters'
                    )
                ];
            })->values();

            $endpoint['parameters'] = array_merge($endpoint['parameters'] ?? [], $fields->toArray());
        }

        $scalarParameters = [];
        foreach ($route->signatureParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && $type->isBuiltin()) {
                $scalarParameters[$parameter->getName()] = $parameter;
            }
        }

        foreach ($route->parameterNames() as $placeholder) {
            if (isset($coveredPathNames[$placeholder])) {
                continue;
            }

            $paramEntry = [
                'in' => 'path',
                'name' => $placeholder,
                'required' => true,
                'schema' => ['type' => 'string'],
            ];

            if (isset($scalarParameters[$placeholder])) {
                $scalar = $scalarParameters[$placeholder];
                $paramEntry['schema'] = $this->scalarSchemaForName($scalar->getType()->getName());

                $description = Doc::descriptionFor($scalar);
                if ($description !== null) {
                    $paramEntry['description'] = $description;
                }
            }

            $endpoint['parameters'][] = $paramEntry;
        }

        if (isset($endpoint['requestBody']) || ($endpoint['parameters'] ?? []) !== []) {
            $this->describesValidationErrors = true;

            $endpoint['responses']['422'] = [
                'description' => 'One or more errors prevented the request from being fulfilled.',
                'content' => [
                    'application/json' => [
                        'schema' => ['$ref' => static::componentPath(static::VALIDATION_ERRORS_SCHEMA)],
                    ],
                ],
            ];
        }

        return $endpoint;
    }

    protected function describeTag(?ReflectionFunctionAbstract $actionReflection): ?string
    {
        if (!$actionReflection instanceof ReflectionMethod) {
            return null;
        }

        $shortName = $actionReflection->getDeclaringClass()->getShortName();
        $trimmed = preg_replace('/Controller$/', '', $shortName);

        return $trimmed === '' ? $shortName : $trimmed;
    }

    protected function processValidationErrors(): void
    {
        if (!$this->describesValidationErrors) {
            return;
        }

        $errorList = [
            'type' => 'array',
            'items' => ['$ref' => static::componentPath(static::VALIDATION_ERROR_SCHEMA)],
        ];

        $this->document['components']['schemas'][static::VALIDATION_ERROR_SCHEMA] = [
            'type' => 'object',
            'required' => ['path', 'message'],
            'properties' => [
                'path' => ['type' => 'string'],
                'message' => ['type' => 'string'],
            ],
        ];

        $this->document['components']['schemas'][static::VALIDATION_ERRORS_SCHEMA] = [
            'type' => 'object',
            'required' => ['message', 'errors'],
            'properties' => [
                'message' => ['type' => 'string'],
                'errors' => [
                    'type' => 'object',
                    'required' => ['body', 'query', 'param'],
                    'properties' => [
                        'body' => $errorList,
                        'query' => $errorList,
                        'param' => $errorList,
                    ],
                ],
            ],
        ];
    }

    protected function scalarSchemaForName(string $name): array
    {
        return match ($name) {
            'string' => ['type' => 'string'],
            'int' => ['type' => 'integer', 'format' => 'int64'],
            'float' => ['type' => 'number', 'format' => 'double'],
            'bool' => ['type' => 'boolean'],
            default => ['type' => 'string'],
        };
    }

    protected function describeResponse(Route $route): array
    {
        $resourceClassesSeen = new ArrayObject();
        $responseType = $this->emptySchema();
        $returnType = null;
        $listedResources = [];

        $actionReflection = $this->getRouteActionReflection($route);
        if ($actionReflection) {
            $returnType = $actionReflection->getReturnType();
            $listedResources = Lists::resourcesFor($actionReflection);

            foreach ($listedResources as $type) {
                $resourceClassesSeen[] = $type;
            }
        }

        if ($returnType instanceof ReflectionType) {
            $reflected = $this->createTypeFromReflectionType($returnType, $resourceClassesSeen);
            if (is_array($reflected) && $reflected === []) {
                $reflected = $this->emptySchema();
            }
            $responseType = $reflected;
        }

        if ($listedResources !== [] && !$this->typeReferencesResource($returnType)) {
            $responseType = $this->listedResourcesSchema($listedResources);
        }

        foreach ($resourceClassesSeen as $resourceClass) {
            if ($this->isUnionSubclass($resourceClass)) {
                foreach ($this->getDependantResources($resourceClass) as $dependantResource) {
                    $this->addResource($dependantResource);
                }
            } else {
                $this->addResource($resourceClass);

            }
        }

        return ['schema' => $responseType];
    }

    /**
     * @param class-string<Resource>[] $resourceClasses
     */
    protected function listedResourcesSchema(array $resourceClasses): array|stdClass
    {
        $members = [];

        foreach ($resourceClasses as $resourceClass) {
            $schemas = $this->isUnionSubclass($resourceClass)
                ? $this->createOneOfArray($resourceClass)
                : [['$ref' => static::componentPath(static::resourceRefName($resourceClass))]];

            foreach ($schemas as $schema) {
                $members[$schema['$ref']] = $schema;
            }
        }

        $members = array_values($members);

        if ($members === []) {
            return $this->emptySchema();
        }

        return [
            'type' => 'array',
            'items' => count($members) === 1
                ? $members[0]
                : ['oneOf' => $members],
        ];
    }

    protected function typeReferencesResource(?ReflectionType $type): bool
    {
        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $inner) {
                if ($this->typeReferencesResource($inner)) {
                    return true;
                }
            }

            return false;
        }

        return $type instanceof ReflectionNamedType
            && !$type->isBuiltin()
            && class_exists($type->getName())
            && (new ReflectionClass($type->getName()))->isSubclassOf(Resource::class);
    }

    protected function getRouteActionReflection(Route $route): ?ReflectionFunctionAbstract
    {
        if ($type = $route->action['controller'] ?? null) {
            if (is_string($type) && str_contains($type, '@')) {
                [$class, $method] = explode('@', $type);
                $reflectionClass = new ReflectionClass($class);
                return $reflectionClass->getMethod($method);
            }
        }

        $uses = $route->action['uses'] ?? null;
        if ($uses instanceof Closure) {
            return new ReflectionFunction($uses);
        }

        if (is_string($uses) && str_contains($uses, '@')) {
            [$class, $method] = explode('@', $uses);
            $reflectionClass = new ReflectionClass($class);
            return $reflectionClass->getMethod($method);
        }

        return null;
    }

    protected function createTypeFromReflectionType(ReflectionType $type, ArrayObject $resourceClassesSeen): array|stdClass
    {
        if ($type instanceof ReflectionUnionType) {
            $members = [];
            foreach ($type->getTypes() as $inner) {
                if ($inner instanceof ReflectionNamedType && $inner->getName() === 'null') {
                    continue;
                }

                $memberSchema = $this->createTypeFromReflectionType($inner, $resourceClassesSeen);

                if ($this->isEmptySchema($memberSchema)) {
                    continue;
                }

                $members[] = $memberSchema;
            }

            if ($members === []) {
                return $this->emptySchema();
            }

            if (count($members) === 1 && !$type->allowsNull()) {
                return $members[0];
            }

            return [
                'nullable' => $type->allowsNull(),
                'oneOf' => $members,
            ];
        }

        if ($type instanceof ReflectionNamedType) {
            if (in_array($type->getName(), ['void', 'never', 'null'], true)) {
                return $this->emptySchema();
            }

            if ($type->isBuiltin()) {
                return [
                    'nullable' => $type->allowsNull(),
                    'description' => '',
                    ...(match ($type->getName()) {
                        'string' => ['type' => 'string'],
                        'float' => [
                            'type' => 'number',
                            'format' => 'double',
                        ],
                        'bool' => ['type' => 'boolean'],
                        'array' => ['type' => 'array', 'items' => $this->emptySchema()],
                        'object' => ['type' => 'object'],
                        'int' => [
                            'type' => 'integer',
                            'format' => 'int64'
                        ],
                        default => [],
                    })
                ];
            } else if (class_exists($className = $type->getName()) && (new ReflectionClass($className))->isSubclassOf(Resource::class)) {
                $resourceClassesSeen[] = $className;

                if ($this->isUnionSubclass($className)) {
                    return $this->unionResourceSchema($className);
                }

                return [
                    '$ref' => static::componentPath(static::resourceRefName($className)),
                ];
            }
        }

        return $this->emptySchema();
    }

    protected function isUnionSubclass($className): bool
    {
        $parent = (new ReflectionClass($className))->getParentClass();

        return $parent !== false && $parent->getName() === UnionResource::class;
    }

    protected function createOneOfArray($className): array
    {
        return static::resourceRefs($this->getDependantResources($className));
    }

    protected function unionResourceSchema(string $className): array|stdClass
    {
        $oneOf = $this->createOneOfArray($className);

        if ($oneOf === []) {
            return $this->emptySchema();
        }

        return count($oneOf) === 1
            ? $oneOf[0]
            : ['oneOf' => $oneOf];
    }

    protected function getDependantResources($className)
    {
        return (new $className)->getDependantResources();
    }

    protected function addResource($resourceName): void
    {
        if ($resourceName !== UnionResource::class) {
            $resource = new $resourceName;
            if ((new ReflectionClass($resourceName))->getParentClass()->getName() === UnionResource::class) {
                foreach ($resource->getDependantResources() as $unionType) {
                    $this->addResource($unionType);
                }
            } else {
                $this->resources[$resourceName] = [];
            }

            foreach ($resource->fields() as $field) {
                if ($field instanceof ResourceField && ($field->getResourcePrototype() instanceof UnionResource)) {
                    foreach ($field->getResourcePrototype()->getDependantResources() as $dependantResource) {
                        $this->addResource($dependantResource);
                    }
                }
                if ($field instanceof ResourceArrayField && $field->resource() instanceof UnionResource) {
                    foreach ($field->resource()->getDependantResources() as $dependantResource) {
                        $this->addResource($dependantResource);
                    }
                }
            }
        }
    }

    public function addParameter($queryClass, $where = 'query'): void
    {
        $this->parameters[$queryClass] = $where;
    }

    protected function pruneUnusedComponents(): void
    {
        if (!isset($this->document['components']['parameters'])) {
            return;
        }

        $referenced = $this->collectReferencedComponents($this->document);

        foreach (array_keys($this->document['components']['parameters']) as $name) {
            $key = "#/components/parameters/{$name}";
            if (!isset($referenced[$key])) {
                unset($this->document['components']['parameters'][$name]);
            }
        }

        if ($this->document['components']['parameters'] === []) {
            unset($this->document['components']['parameters']);
        }

        if ($this->document['components'] === []) {
            unset($this->document['components']);
        }
    }

    protected function collectReferencedComponents(mixed $node, array &$refs = []): array
    {
        if (is_array($node)) {
            foreach ($node as $key => $value) {
                if ($key === '$ref' && is_string($value)) {
                    $refs[$value] = true;
                } else {
                    $this->collectReferencedComponents($value, $refs);
                }
            }
        }

        return $refs;
    }

    public static function componentPath($component, $type = 'schemas'): string
    {
        return "#/components/$type/$component";
    }

    /**
     * @param class-string<Resource>[] $resourceClasses
     */
    public static function resourceRefs(array $resourceClasses): array
    {
        $refs = [];

        foreach ($resourceClasses as $resourceClass) {
            $path = static::componentPath(static::resourceRefName($resourceClass));
            $refs[$path] = ['$ref' => $path];
        }

        return array_values($refs);
    }

    public static function resourceRefName($resourceClass): array|string
    {
        return str_replace(['App\\Api\\Resources\\', '\\'], ['', '_'], $resourceClass);
    }

    /**
     * The key a query property is filed under in components/parameters.
     * Public for the same reason resourceRefName is: callers that read the
     * generated document need to find things in it without guessing.
     */
    public static function parametersRefName($queryClass, $propertyName): string
    {
        return str_replace(['App\\Api\\Resources\\', '\\'], ['', '_'], $queryClass) . '_' . $propertyName;
    }

    public function toArray(): array
    {
        return $this->document;
    }

    public function toResponse($request): JsonResponse
    {
        return new JsonResponse(
            $this->toArray()
        );
    }
}
