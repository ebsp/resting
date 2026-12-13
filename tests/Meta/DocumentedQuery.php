<?php

namespace Seier\Resting\Tests\Meta;

use Seier\Resting\Query;
use Seier\Resting\Annotations\Doc;
use Seier\Resting\Fields\IntField;
use Seier\Resting\Fields\StringField;

class DocumentedQuery extends Query
{
    public const NAME_FIELD_DOC = 'Narrows the result set to people with this name.';

    #[Doc(self::NAME_FIELD_DOC)]
    public StringField $name;

    public IntField $age;

    public function __construct()
    {
        $this->name = (new StringField)->notRequired();
        $this->age = (new IntField)->notRequired();
    }
}
