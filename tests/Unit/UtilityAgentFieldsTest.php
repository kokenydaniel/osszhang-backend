<?php

namespace Tests\Unit;

use App\Support\UtilityAgentFields;
use PHPUnit\Framework\TestCase;

class UtilityAgentFieldsTest extends TestCase
{
    public function test_infers_legacy_meter_service_type_from_name_and_unit(): void
    {
        $this->assertSame('gas', UtilityAgentFields::inferMeterServiceType('Gázóra', 'm³'));
        $this->assertSame('electricity', UtilityAgentFields::inferMeterServiceType('Villanyóra', 'kWh'));
        $this->assertSame('electricity', UtilityAgentFields::inferMeterServiceType('Főóra', 'kWh'));
        $this->assertSame('water', UtilityAgentFields::inferMeterServiceType('Vízóra', 'm³'));
        $this->assertSame('solar', UtilityAgentFields::inferMeterServiceType('Napelem', 'kWh'));
        $this->assertSame('solar', UtilityAgentFields::inferMeterServiceType('Főóra', 'kWh', 'production'));
    }

    public function test_unknown_legacy_meter_stays_null_instead_of_guessing(): void
    {
        $this->assertNull(UtilityAgentFields::inferMeterServiceType('Főóra', 'm³'));
        $this->assertNull(UtilityAgentFields::inferMeterServiceType(null, null));
        $this->assertNull(UtilityAgentFields::inferMeterServiceType('', ''));
    }
}
