<?php

namespace Seier\Resting\Tests\Support;

use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Seier\Resting\Annotations\Doc;
use Seier\Resting\Annotations\Lists;
use Seier\Resting\Support\OpenAPI;
use Seier\Resting\Tests\Meta\AnnotatedRoutes;
use Seier\Resting\Tests\Meta\DocumentedResource;
use Seier\Resting\Tests\Meta\PersonResource;
use Seier\Resting\Tests\Meta\UnionResourceA;
use Seier\Resting\Tests\Meta\UnionResourceB;
use Seier\Resting\Tests\Meta\UnionResourceBase;
use Seier\Resting\Tests\TestCase;

class AnnotationsTest extends TestCase
{
    public function testDocAttributeAcceptsString()
    {
        $doc = new Doc('a single paragraph');

        $this->assertSame(['a single paragraph'], $doc->paragraphs);
    }

    public function testDocAttributeAcceptsArrayOfStrings()
    {
        $doc = new Doc(['first', 'second', 'third']);

        $this->assertSame(['first', 'second', 'third'], $doc->paragraphs);
    }

    public function testDocAttributeRejectsNonStringValues()
    {
        $this->expectException(\InvalidArgumentException::class);

        new Doc([123]);
    }

    public function testListsAttributeStoresResourceClass()
    {
        $lists = new Lists(PersonResource::class);

        $this->assertSame(PersonResource::class, $lists->resource);
    }

    public function testListsAttributeRejectsNonResourceClass()
    {
        $this->expectException(\InvalidArgumentException::class);

        new Lists(\stdClass::class);
    }

    public function testDocOnResourceClassBecomesSchemaDescription()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['POST'], 'documented', fn (DocumentedResource $r) => null));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $component = $schema['components']['schemas'][OpenAPI::resourceRefName(DocumentedResource::class)];

        $this->assertArrayHasKey('description', $component);
        $this->assertSame(DocumentedResource::CLASS_DOC, $component['description']);
    }

    public function testDocOnResourceFieldBecomesPropertyDescription()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['POST'], 'documented', fn (DocumentedResource $r) => null));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $properties = $schema['components']['schemas'][OpenAPI::resourceRefName(DocumentedResource::class)]['properties'];

        $this->assertArrayHasKey('description', $properties['name']);
        $this->assertStringContainsString(DocumentedResource::NAME_FIELD_DOC, $properties['name']['description']);
    }

    public function testDocOnFieldSupportsMultipleParagraphs()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['POST'], 'documented', fn (DocumentedResource $r) => null));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $properties = $schema['components']['schemas'][OpenAPI::resourceRefName(DocumentedResource::class)]['properties'];

        $this->assertArrayHasKey('description', $properties['age']);
        $this->assertStringContainsString(DocumentedResource::AGE_FIELD_DOC_FIRST, $properties['age']['description']);
        $this->assertStringContainsString(DocumentedResource::AGE_FIELD_DOC_SECOND, $properties['age']['description']);
        $this->assertStringContainsString("\n\n", $properties['age']['description']);
    }

    public function testStackedDocOnFieldConcatenatesAllParagraphs()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['POST'], 'documented', fn (DocumentedResource $r) => null));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $properties = $schema['components']['schemas'][OpenAPI::resourceRefName(DocumentedResource::class)]['properties'];

        $this->assertArrayHasKey('description', $properties['stackedDocs']);
        $description = $properties['stackedDocs']['description'];

        $this->assertStringContainsString(DocumentedResource::STACKED_FIELD_DOC_FIRST, $description);
        $this->assertStringContainsString(DocumentedResource::STACKED_FIELD_DOC_SECOND, $description);
        $this->assertLessThan(
            strpos($description, DocumentedResource::STACKED_FIELD_DOC_SECOND),
            strpos($description, DocumentedResource::STACKED_FIELD_DOC_FIRST),
            'Stacked Doc attributes should preserve declaration order.'
        );
    }

    /**
     * The generated prose describes the validator, which is a fallback for
     * fields nobody has described. Repeating it under a written sentence
     * puts "The value must be a string" beneath a line that already said
     * what the field is, in every parameter of every operation.
     */
    public function testAWrittenDocReplacesTheGeneratedValidatorDescription()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['POST'], 'documented', fn (DocumentedResource $r) => null));

        $schema = new OpenAPI($routeCollection)->toArray();
        $properties = $schema['components']['schemas'][OpenAPI::resourceRefName(DocumentedResource::class)]['properties'];

        $this->assertSame(DocumentedResource::NAME_FIELD_DOC, $properties['name']['description']);
    }

    public function testUndocumentedFieldHasNoDocDescription()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['POST'], 'documented', fn (DocumentedResource $r) => null));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $properties = $schema['components']['schemas'][OpenAPI::resourceRefName(DocumentedResource::class)]['properties'];

        if (isset($properties['undescribed']['description'])) {
            $this->assertStringNotContainsString(DocumentedResource::NAME_FIELD_DOC, $properties['undescribed']['description']);
            $this->assertStringNotContainsString(DocumentedResource::AGE_FIELD_DOC_FIRST, $properties['undescribed']['description']);
        }
    }

    /**
     * One paragraph is a summary and nothing more. Repeating it as the
     * description would make every reader read the same sentence twice
     * before reaching anything they did not already have.
     */
    public function testASingleDocParagraphBecomesTheSummaryAndLeavesNoDescription()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['GET'], 'described', AnnotatedRoutes::describedEndpoint(...)));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $this->assertSame(
            AnnotatedRoutes::DESCRIBED_ENDPOINT_DOC,
            $schema['paths']['/described']['get']['summary']
        );
        $this->assertArrayNotHasKey('description', $schema['paths']['/described']['get']);
    }

    public function testDocOnEndpointSupportsMultipleParagraphs()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['GET'], 'multi', AnnotatedRoutes::multiParagraphEndpoint(...)));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $this->assertSame(
            AnnotatedRoutes::MULTI_PARAGRAPH_DOC_FIRST,
            $schema['paths']['/multi']['get']['summary']
        );
        $this->assertSame(
            AnnotatedRoutes::MULTI_PARAGRAPH_DOC_SECOND,
            $schema['paths']['/multi']['get']['description']
        );
    }

    /**
     * The handle a client keys off: generated SDKs turn it into a method
     * name, and a tool-calling model is shown it as the name of the thing
     * it may call. Worth writing rather than deriving.
     */
    public function testOperationIdAttributeNamesTheOperation()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['GET'], 'described', AnnotatedRoutes::namedEndpoint(...)));

        $schema = new OpenAPI($routeCollection)->toArray();

        $this->assertSame(
            AnnotatedRoutes::OPERATION_ID,
            $schema['paths']['/described']['get']['operationId']
        );
    }

    /**
     * Laravel's route name is its handle for generating URLs, and means
     * something else. Letting it name operations put two conventions in one
     * namespace and leaked names never meant for the document.
     */
    public function testARouteNameDoesNotNameTheOperation()
    {
        $routeCollection = new RouteCollection();
        $route = new Route(['GET'], 'described', AnnotatedRoutes::describedEndpoint(...));
        $route->name('some-pdf-report');
        $routeCollection->add($route);

        $schema = new OpenAPI($routeCollection)->toArray();

        $this->assertSame('getDescribed', $schema['paths']['/described']['get']['operationId']);
    }

    /**
     * A client keying off operationId cannot key off a missing one, so an
     * operation nobody named still gets a name.
     */
    public function testAnUnnamedOperationIsNamedAfterItsMethodAndPath()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['GET'], 'v1/customers/{id}/orders', AnnotatedRoutes::describedEndpoint(...)));

        $schema = new OpenAPI($routeCollection)->toArray();

        $this->assertSame(
            'getV1CustomersByIdOrders',
            $schema['paths']['/v1/customers/{id}/orders']['get']['operationId']
        );
    }

    /**
     * One action can serve two paths — the same list, once for everyone and
     * once scoped to a customer — and they are two operations. They cannot
     * share a name, so the exception is written beside the general case.
     */
    public function testAPathQualifiedOperationIdWinsForThatPath()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['GET'], 'v1/orders', AnnotatedRoutes::sharedEndpoint(...)));
        $routeCollection->add(new Route(['GET'], 'v1/customers/orders', AnnotatedRoutes::sharedEndpoint(...)));

        $schema = new OpenAPI($routeCollection)->toArray();

        $this->assertSame(
            AnnotatedRoutes::SHARED_OPERATION_ID,
            $schema['paths']['/v1/orders']['get']['operationId']
        );
        $this->assertSame(
            AnnotatedRoutes::SHARED_OPERATION_ID_QUALIFIED,
            $schema['paths']['/v1/customers/orders']['get']['operationId']
        );
    }

    /**
     * operationId must be unique across a document. The version segment is
     * kept for that reason: two versions of one resource are two operations.
     */
    public function testDerivedOperationIdsAreUniqueAcrossSimilarPaths()
    {
        $routeCollection = new RouteCollection();
        foreach ([
            ['GET', 'v1/users'],
            ['GET', 'v2/users'],
            ['POST', 'v2/users'],
            ['GET', 'v2/users/{id}'],
            ['GET', 'v2/user-orders'],
        ] as [$method, $uri]) {
            $routeCollection->add(new Route([$method], $uri, AnnotatedRoutes::describedEndpoint(...)));
        }

        $schema = new OpenAPI($routeCollection)->toArray();

        $ids = [];
        foreach ($schema['paths'] as $operations) {
            foreach ($operations as $operation) {
                $ids[] = $operation['operationId'];
            }
        }

        $this->assertSame($ids, array_unique($ids));
        $this->assertContains('getV1Users', $ids);
        $this->assertContains('getV2UsersById', $ids);
        $this->assertContains('getV2UserOrders', $ids);
    }

    public function testDocOnRequestBodyParameterBecomesRequestBodyDescription()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['POST'], 'create', AnnotatedRoutes::annotatedRequestBody(...)));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $this->assertSame(
            AnnotatedRoutes::REQUEST_BODY_PARAM_DOC,
            $schema['paths']['/create']['post']['requestBody']['description']
        );
    }

    public function testDocOnScalarUriParameterBecomesPathParameter()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['GET'], 'users/{id}', AnnotatedRoutes::pathParamEndpoint(...)));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $parameters = $schema['paths']['/users/{id}']['get']['parameters'] ?? [];

        $matched = null;
        foreach ($parameters as $parameter) {
            if (($parameter['name'] ?? null) === 'id' && ($parameter['in'] ?? null) === 'path') {
                $matched = $parameter;
                break;
            }
        }

        $this->assertNotNull($matched, 'Expected a path parameter named "id"');
        $this->assertTrue($matched['required']);
        $this->assertSame(AnnotatedRoutes::PATH_PARAM_DOC, $matched['description']);
        $this->assertSame('integer', $matched['schema']['type']);
    }

    public function testListsAttributeRegistersResourcesInSchema()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['GET'], 'lists-persons', AnnotatedRoutes::listsPersons(...)));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $this->assertArrayHasKey(
            OpenAPI::resourceRefName(PersonResource::class),
            $schema['components']['schemas']
        );
    }

    public function testListsAttributeSupportsUnionInheritance()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['POST'], 'lists-union', AnnotatedRoutes::listsUnionBase(...)));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $this->assertArrayNotHasKey(
            OpenAPI::resourceRefName(UnionResourceBase::class),
            $schema['components']['schemas']
        );
        $this->assertArrayHasKey(
            OpenAPI::resourceRefName(UnionResourceA::class),
            $schema['components']['schemas']
        );
        $this->assertArrayHasKey(
            OpenAPI::resourceRefName(UnionResourceB::class),
            $schema['components']['schemas']
        );
    }

    public function testEndpointWithoutDocHasNoDescription()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['GET'], 'no-doc', fn () => null));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $this->assertArrayNotHasKey('description', $schema['paths']['/no-doc']['get']);
    }

    public function testStackedDocOnEndpointConcatenatesAllParagraphs()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['GET'], 'stacked', AnnotatedRoutes::stackedDocEndpoint(...)));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $description = $schema['paths']['/stacked']['get']['description'];

        $this->assertSame(
            AnnotatedRoutes::STACKED_ENDPOINT_DOC_FIRST,
            $schema['paths']['/stacked']['get']['summary']
        );

        $this->assertSame(
            implode("\n\n", [
                AnnotatedRoutes::STACKED_ENDPOINT_DOC_SECOND,
                AnnotatedRoutes::STACKED_ENDPOINT_DOC_THIRD,
            ]),
            $description
        );
    }

    public function testStackedDocOnParameterConcatenatesAllParagraphs()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add(new Route(['GET'], 'stacked/{id}', AnnotatedRoutes::stackedDocParam(...)));

        $openAPI = new OpenAPI($routeCollection);
        $schema = $openAPI->toArray();

        $parameters = $schema['paths']['/stacked/{id}']['get']['parameters'] ?? [];

        $matched = null;
        foreach ($parameters as $parameter) {
            if (($parameter['name'] ?? null) === 'id' && ($parameter['in'] ?? null) === 'path') {
                $matched = $parameter;
                break;
            }
        }

        $this->assertNotNull($matched);
        $this->assertSame(
            AnnotatedRoutes::STACKED_PARAM_DOC_FIRST . "\n\n" . AnnotatedRoutes::STACKED_PARAM_DOC_SECOND,
            $matched['description']
        );
    }

    public function testDocHelperReadsRepeatedAttributesInDeclarationOrder()
    {
        $reflection = new \ReflectionMethod(AnnotatedRoutes::class, 'stackedDocEndpoint');

        $paragraphs = Doc::paragraphsFor($reflection);

        $this->assertSame(
            [
                AnnotatedRoutes::STACKED_ENDPOINT_DOC_FIRST,
                AnnotatedRoutes::STACKED_ENDPOINT_DOC_SECOND,
                AnnotatedRoutes::STACKED_ENDPOINT_DOC_THIRD,
            ],
            $paragraphs
        );
    }
}
