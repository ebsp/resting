<?php

namespace Seier\Resting\Tests\Meta;

use Seier\Resting\Query;
use Seier\Resting\Fields\IntField;
use Seier\Resting\Fields\RawField;
use Seier\Resting\Fields\ArrayField;
use Seier\Resting\Fields\StringField;
use Seier\Resting\Validation\StringValidator;
use Seier\Resting\Fields\CarbonField;
use Seier\Resting\Fields\CarbonGranularity;
use Seier\Resting\Fields\CarbonPeriodField;
use function Seier\Resting\Validation\Predicates\whenNotNull;

/**
 * A query exercising everything the document should carry beyond a field's
 * bare type: the values it accepts, the shape it is sent in, the value it
 * takes when omitted, and whether it is really required.
 */
class EnrichedQuery extends Query
{
    public StringField $status;
    public ArrayField $kinds;
    public ArrayField $schools;
    public CarbonPeriodField $period;
    public CarbonField $on;
    public CarbonField $at;
    public IntField $limit;
    public StringField $always;
    public StringField $sometimes;
    public RawField $computed;

    public function __construct()
    {
        $this->status = new StringField()->in(['open', 'closed'])->notRequired();
        $this->kinds = new ArrayField()->ofStrings(fn (StringValidator $validator) => $validator->in(['a', 'b']))->notRequired();
        $this->schools = new ArrayField()->ofIntegers()->notRequired();
        $this->period = new CarbonPeriodField()->notRequired();
        $this->on = new CarbonField()->granularity(CarbonGranularity::Date)->notRequired();
        $this->at = new CarbonField()->notRequired();
        $this->limit = new IntField()->withDefault(50);
        $this->always = new StringField();
        $this->sometimes = new StringField();
        $this->computed = new RawField()->withDefault(fn () => 'now');

        // Required only when another field is given: true for some callers,
        // so false as a blanket statement about the endpoint.
        $this->sometimes->required(whenNotNull($this->always));
    }
}
