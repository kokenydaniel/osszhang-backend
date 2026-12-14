<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

/**
 * Phase 4 additive fields: insurance coverage figures and the
 * tax-advantaged savings tag. Missing values stay null (never invented),
 * set values round-trip through the API, invalid values are rejected.
 */
class Phase4CoverageTaxTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    public function test_insurance_coverage_fields_round_trip_and_default_to_null(): void
    {
        $household = $this->makeHousehold();
        Sanctum::actingAs($this->makeUser($household));

        $created = $this->postJson('/api/insurance-policies', [
            'name' => 'Lakásbiztosítás',
            'annualPremium' => 120000,
        ])->assertCreated();

        $this->assertNull($created->json('coverageAmount'));
        $this->assertNull($created->json('replacementValue'));
        $this->assertNull($created->json('annualIncome'));

        $id = $created->json('id');
        $updated = $this->putJson("/api/insurance-policies/{$id}", [
            'coverageAmount' => 40000000,
            'replacementValue' => 55000000,
            'annualIncome' => 9600000,
        ])->assertOk();

        $this->assertSame(40000000.0, (float) $updated->json('coverageAmount'));
        $this->assertSame(55000000.0, (float) $updated->json('replacementValue'));
        $this->assertSame(9600000.0, (float) $updated->json('annualIncome'));

        // Clearing back to "not entered yet" is allowed.
        $cleared = $this->putJson("/api/insurance-policies/{$id}", [
            'coverageAmount' => null,
        ])->assertOk();
        $this->assertNull($cleared->json('coverageAmount'));
        $this->assertSame(55000000.0, (float) $cleared->json('replacementValue'));

        $this->putJson("/api/insurance-policies/{$id}", [
            'coverageAmount' => -1,
        ])->assertUnprocessable();
    }

    public function test_savings_tax_advantage_type_round_trip_and_validation(): void
    {
        $household = $this->makeHousehold(['savings_enabled' => true]);
        Sanctum::actingAs($this->makeUser($household));

        $created = $this->postJson('/api/savings', [
            'institution' => 'Önkéntes nyugdíjpénztár',
            'type' => 'account',
            'tax_advantage_type' => 'voluntary_pension',
        ])->assertCreated();

        $this->assertSame('voluntary_pension', $created->json('taxAdvantageType'));

        $id = $created->json('id');
        $this->putJson("/api/savings/{$id}", [
            'tax_advantage_type' => 'nyesz',
        ])->assertOk()->assertJsonPath('taxAdvantageType', 'nyesz');

        $this->putJson("/api/savings/{$id}", [
            'tax_advantage_type' => null,
        ])->assertOk()->assertJsonPath('taxAdvantageType', null);

        $this->putJson("/api/savings/{$id}", [
            'tax_advantage_type' => 'not_a_kind',
        ])->assertUnprocessable();
    }
}
