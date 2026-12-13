<?php

namespace Seier\Resting\Tests\Meta;

use Seier\Resting\Annotations\Doc;
use Seier\Resting\Annotations\Lists;

class PeopleController
{
    public const SUMMARY = 'Lists every person.';
    public const DETAIL = 'Results are ordered by name.';

    #[Doc([self::SUMMARY, self::DETAIL])]
    #[Lists(PersonResource::class)]
    public function index()
    {
        return [];
    }

    public function destroy(PersonResource $person): void
    {
    }
}
