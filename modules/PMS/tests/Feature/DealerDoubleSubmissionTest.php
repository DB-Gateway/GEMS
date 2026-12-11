<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DealerDoubleSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private User $dealer;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        config(['webpush.public_key' => null, 'webpush.private_key' => null]);
        $branch = Dealer::create([
            'source_no' => 10,
            'name' => 'Gateway Pasig',
            'city' => 'Pasig',
            'area' => 'Metro Manila',
            'brand' => 'Gateway',
        ]);
        $this->dealer = User::factory()->create([
            'role' => 'dealer',
            'dealer_id' => $branch->id,
            'name' => 'Pasig Dealer Rep',
        ]);
        $this->manager = User::factory()->create([
            'role' => 'pm_manager',
            'name' => 'PM Manager',
        ]);
    }

    public function test_dealer_create_page_contains_submission_token_and_submit_lock(): void
    {
        $response = $this->actingAs($this->dealer)->get(route('requests.create'));

        $response->assertOk()
            ->assertSee('name="submission_token"', false)
            ->assertSee('data-submit-lock="true"', false)
            ->assertSee('id="submit-request-btn"', false);
    }

    public function test_concurrent_or_double_submission_with_same_token_creates_single_request(): void
    {
        $token = (string) Str::uuid();
        $payload = [
            'name' => $this->dealer->name,
            'designation' => 'Branch Manager',
            'request_type' => 'Airconditioning',
            'priority' => 'urgent',
            'description' => 'The main showroom AC is blowing warm air.',
            'submission_token' => $token,
        ];

        // First submit
        $response1 = $this->actingAs($this->dealer)->post(route('requests.store'), $payload);
        $response1->assertSessionHasNoErrors();
        $response1->assertRedirect();

        $this->assertDatabaseCount('property_requests', 1);
        $createdRequest = PropertyRequest::first();
        $response1->assertRedirect(route('requests.show', $createdRequest));

        // Immediate second submit with same token (simulating double click or browser resend)
        $response2 = $this->actingAs($this->dealer)->post(route('requests.store'), $payload);
        $response2->assertSessionHasNoErrors();
        $response2->assertRedirect(route('requests.show', $createdRequest));

        // Database must still have only 1 request
        $this->assertDatabaseCount('property_requests', 1);
    }

    public function test_rapid_duplicate_submission_without_token_creates_single_request(): void
    {
        $payload = [
            'name' => $this->dealer->name,
            'designation' => 'Service Advisor',
            'request_type' => 'Plumbing Works',
            'priority' => 'regular',
            'description' => 'Restroom sink faucet is leaking continuously.',
        ];

        // First click
        $response1 = $this->actingAs($this->dealer)->post(route('requests.store'), $payload);
        $response1->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseCount('property_requests', 1);
        $firstRequest = PropertyRequest::first();
        $response1->assertRedirect(route('requests.show', $firstRequest));

        // Rapid second click with identical payload
        $response2 = $this->actingAs($this->dealer)->post(route('requests.store'), $payload);
        $response2->assertSessionHasNoErrors()->assertRedirect(route('requests.show', $firstRequest));

        // Database must still contain only 1 record
        $this->assertDatabaseCount('property_requests', 1);
    }

    public function test_subsequent_request_with_different_description_is_created_normally(): void
    {
        $payload1 = [
            'name' => $this->dealer->name,
            'designation' => 'Dealer Staff',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'First issue: lights flickering in customer lounge.',
            'submission_token' => (string) Str::uuid(),
        ];

        $payload2 = [
            'name' => $this->dealer->name,
            'designation' => 'Dealer Staff',
            'request_type' => 'Painting',
            'priority' => 'regular',
            'description' => 'Second distinct issue: wall scratches need repainting.',
            'submission_token' => (string) Str::uuid(),
        ];

        $this->actingAs($this->dealer)->post(route('requests.store'), $payload1)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->actingAs($this->dealer)->post(route('requests.store'), $payload2)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseCount('property_requests', 2);
    }

    public function test_notifications_and_audit_logs_are_only_created_once_on_double_submit(): void
    {
        $token = (string) Str::uuid();
        $payload = [
            'name' => $this->dealer->name,
            'designation' => 'Operations Manager',
            'request_type' => 'General Repairs',
            'priority' => 'urgent',
            'description' => 'Front entrance automatic sliding door is stuck closed.',
            'submission_token' => $token,
        ];

        // Simulate double submit
        $this->actingAs($this->dealer)->post(route('requests.store'), $payload)->assertRedirect();
        $this->actingAs($this->dealer)->post(route('requests.store'), $payload)->assertRedirect();

        $this->assertDatabaseCount('property_requests', 1);

        // PM Manager should have exactly 1 notification
        $this->assertSame(1, $this->manager->notifications()->count());

        // Audit log should have exactly 1 'request_submitted' record
        $this->assertSame(1, AuditLog::where('action', 'request_submitted')->count());
    }
}
