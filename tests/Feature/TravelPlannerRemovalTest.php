<?php

namespace Tests\Feature;

use App\Http\Resources\HouseholdResource;
use App\Models\Saving;
use App\Services\SavingService;
use App\Support\AccessControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class TravelPlannerRemovalTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    public function test_travel_planner_schema_and_routes_are_gone(): void
    {
        $this->assertFalse(Schema::hasTable('travel_plans'));
        $this->assertFalse(Schema::hasColumn('savings', 'travel_plan_id'));
        $this->assertFalse(Schema::hasColumn('households', 'travel_planner_enabled'));
        $this->assertNotContains('travel_planner', AccessControl::MODULES);
        $this->assertNotContains('travel_planner', AccessControl::PREMIUM_MODULES);

        $household = $this->makeHousehold();
        $user = $this->makeUser($household);
        Sanctum::actingAs($user);

        $this->getJson('/api/tools/travel/plans')->assertNotFound();
        $this->postJson('/api/tools/travel/plan', [])->assertNotFound();

        $payload = (new HouseholdResource($household))->resolve();
        $this->assertArrayNotHasKey('travel_planner_enabled', $payload);
    }

    public function test_savings_goals_still_work_without_travel_link(): void
    {
        $household = $this->makeHousehold(['savings_enabled' => true]);
        $user = $this->makeUser($household);

        $goal = app(SavingService::class)->create($user, [
            'institution' => 'Nyaralás cél',
            'type' => Saving::TYPE_GOAL,
            'goal_amount' => 200000,
            'current_amount' => 40000,
            'target_date' => now()->addYear()->toDateString(),
        ]);

        $this->assertArrayNotHasKey('travelPlanId', $goal);
        $this->assertArrayNotHasKey('travel_plan_id', $goal);
        $this->assertDatabaseHas('savings', [
            'id' => $goal['id'],
            'type' => Saving::TYPE_GOAL,
            'goal_amount' => 200000,
        ]);
    }
}
