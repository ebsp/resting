# OpenAPI Generation

Resting can generate an OpenAPI 3.0 document directly from your Laravel route collection. The fields, validators, and route metadata you've already declared are the source of truth — there are no separate annotations to maintain.

## Generating a document

Pass the application's route collection into `Seier\Resting\Support\OpenAPI` and either render it or return it from a route:

```php
use Illuminate\Support\Facades\Route;
use Seier\Resting\Support\OpenAPI;

Route::get('/openapi.json', function () {
    return new OpenAPI(Route::getRoutes());
});
```

`OpenAPI` implements `Arrayable` and Laravel's `Responsable`, so:

- `(new OpenAPI($routes))->toArray()` returns the document as a plain array.
- Returning the instance from a route emits a JSON response automatically.

The constructor walks the routes immediately, so `toArray()` is cheap once instantiated.

## What ends up in the document

### Top-level

```php
[
    'openapi' => '3.0.0',
    'info' => [
        'version' => (string) config('resting.version'),
        'title'   => config('resting.api_name'),
    ],
    'servers' => config('resting.documentation.servers'),
    'security' => config('resting.documentation.security'),
    'paths' => [ /* one entry per route */ ],
    'components' => [
        'securitySchemes' => config('resting.documentation.security_schemes'),
        'schemas'    => [ /* every reachable Resource */ ],
        'parameters' => [ /* every Query/Params field */ ],
    ],
]
```

The `info`, `servers`, `security` and `securitySchemes` blocks come from the published `config/resting.php`. Resting has no concept of authentication, so it emits the security blocks verbatim from configuration rather than inferring them — leave them empty and they are omitted.

### Paths

For each route, the generator emits a path keyed by the URI and HTTP method:

| Source | Becomes |
| --- | --- |
| `#[Doc($text)]` on the action | The operation `summary` (first paragraph) and `description` (all paragraphs). |
| The declaring controller's class name | The operation's single `tag`, with a trailing `Controller` stripped. |
| Resource type-hint on any non-`GET` method | A `requestBody` with a `$ref` to the resource schema. |
| `Query`-typed parameter | `parameters[]` entries with `in: query`. |
| `Params`-typed parameter | `parameters[]` entries with `in: path`. |
| Controller return type | The 200 response schema (recursively traced through resources). |
| `#[Lists($resourceClass)]` | An array response schema, used whenever the return type isn't itself a Resource. |
| Any request input at all | A `422` response referencing the validation-error schema the middleware emits. |

`requestBody` is emitted for every method except `GET`/`HEAD`, because `RestingMiddleware` marshals a body resource regardless of verb — a `DELETE` that type-hints a Resource really does take a body.

#### Variadic / list payloads

Type-hinting `Resource ...$items` on a `POST`/`PATCH`/`PUT` produces a request body of `{ data: [Resource, …] }` for non-union resources, or a top-level `oneOf` array for unions.

### Components / schemas

The generator emits a schema for every Resource it encounters:

- Field types come from each `Field::type()` and become the property's `type`/`format`.
- Required fields are listed in `required[]`.
- Validator descriptions (e.g. `"must be at most 120 characters"`) are concatenated into the property's `description`.
- Nested `ResourceField` / `ResourceArrayField` references emit `$ref`s and pull the referenced resource into the components.

Schema names are derived from the resource's PHP class name. The `App\Api\Resources\` prefix is stripped, and namespace separators become underscores. So `App\Api\Resources\Users\UserResource` becomes `Users_UserResource`.

### Validation errors

Any operation that accepts a request body, query parameter, or path parameter can be rejected by `RestingMiddleware` before the controller runs. Those operations get a `422` response referencing two generated component schemas, `RestingValidationErrors` and `RestingValidationError`, which mirror the middleware's envelope exactly:

```json
{
    "message": "One or more errors prevented the request from being fulfilled.",
    "errors": {
        "body":  [ { "path": "email", "message": "Field is required." } ],
        "query": [],
        "param": []
    }
}
```

### Polymorphic schemas

A `UnionResource` is rendered as a `oneOf` of its sub-resources' schemas. The discriminator field on each sub-schema gets an `enum` containing only that sub-resource's discriminator value, so clients can distinguish them statically.

```yaml
EventBase:
  oneOf:
    - $ref: '#/components/schemas/UserCreatedEvent'
    - $ref: '#/components/schemas/UserDeletedEvent'
UserCreatedEvent:
  type: object
  properties:
    type:
      type: string
      enum: ['user.created']
    email:
      type: string
```

## Decorating controllers

The generator depends on a few hints to build a useful spec. They are PHP attributes on the controller method, not route macros.

### `#[Doc(...)]` — endpoint description

```php
use Seier\Resting\Annotations\Doc;

#[Doc('Create a user. Returns the persisted record.')]
public function store(UserResource $body): UserResource { /* … */ }
```

### `#[Lists(...)]` — list responses

When the controller doesn't have a Resource return type, mark its response shape:

```php
use Seier\Resting\Annotations\Lists;

#[Lists(UserResource::class)]
public function index() { /* … */ }
```

This produces the response schema, not just a component registration:

```yaml
responses:
  '200':
    content:
      application/json:
        schema:
          type: array
          items:
            $ref: '#/components/schemas/UserResource'
```

It applies whenever the return type isn't a Resource — so `: array`, `: Collection` and a missing return type all work, and you do not have to add return types to hundreds of controllers to get a described response.

Repeat the attribute to describe a heterogeneous list:

```php
#[Lists(ArticleResource::class)]
#[Lists(AnnouncementResource::class)]
public function feed() { /* … */ }
```

which emits `items: { oneOf: [ArticleResource, AnnouncementResource] }`. Naming a `UnionResource` base expands to its sub-resources.

A Resource return type takes precedence over `#[Lists]` for the response schema; the listed resources are still registered as components.

### Return-type tracing

If the controller method has a return type that's a Resource subclass, that's enough — the generator uses it directly:

```php
public function show(int $id): UserResource
{
    return (new UserResource())->set(User::findOrFail($id)->toArray());
}
```

Union return types (`UserResource|GuestResource`) are emitted as a `oneOf` schema.

## Configuration

The OpenAPI generator reads from `config/resting.php`:

```php
return [
    'api_name' => 'Acme API',
    'version'  => '2024-05-01',
    'documentation' => [
        'info' => [
            'description' => 'Everything the Acme platform exposes over HTTP.',
            'license' => ['name' => 'Proprietary'],
        ],
        'servers' => [
            ['url' => 'https://api.acme.example', 'description' => 'Production'],
            ['url' => env('APP_URL', 'http://localhost'), 'description' => 'Local'],
        ],
        'security_schemes' => [
            'jwt' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT'],
        ],
        'security' => [
            ['jwt' => []],
        ],
    ],
];
```

See [Configuration](./configuration) for the full file.

## Static helpers

The `OpenAPI` class exposes a few utility methods you may need when wiring up custom integrations:

| Method | Purpose |
| --- | --- |
| `OpenAPI::resourceRefName(string $className)` | The component-schema name for a resource class. |
| `OpenAPI::componentPath(string $component, string $type = 'schemas')` | Builds a `#/components/{type}/{component}` reference. |
| `OpenAPI::resourceRefs(array $resourceClasses)` | Deduplicated `$ref` entries for a list of resource classes, as used for `oneOf` members. |

## Caveats

- Only `string`-backed enums are supported by `EnumField`; integer-backed enums won't render.
- The generator inspects controller signatures via reflection, which requires resources/query/params classes to have **no required constructor parameters**.
- `#[Doc]` and `#[Lists]` live on the controller method, so they survive `php artisan route:cache`. A route whose action is a closure still gets a response schema from its return type, but gets no `tag`.
- No `operationId` is emitted. Most tooling derives one from the method and path; if you need stable client method names, add them in a post-processing step where you control the naming policy.

## What's next

- [Routes & Macros](./routes) — how `->rest()`, `#[Doc]`, and `#[Lists]` work.
- [Polymorphic resources](./polymorphism) — how unions are described in the spec.
- [Configuration](./configuration) — the `config/resting.php` reference.
