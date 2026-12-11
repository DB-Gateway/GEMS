<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\RequestAttachment;
use App\Models\User;
use Database\Seeders\DealerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DealerBranchIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Dealer $hondaMakati;
    private Dealer $hyundaiMakati;
    private User $hondaUser;
    private User $hyundaiUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DealerSeeder::class);

        $this->hondaMakati = Dealer::where('name', 'like', '%Honda%Makati%')->first() ?? Dealer::create([
            'source_no' => 881,
            'name' => 'Honda Cars Makati',
            'city' => 'Makati',
            'area' => 'Metro Manila',
            'brand' => 'Honda',
        ]);

        $this->hyundaiMakati = Dealer::where('name', 'like', '%Hyundai%Makati%')->first() ?? Dealer::create([
            'source_no' => 882,
            'name' => 'Hyundai Makati',
            'city' => 'Makati',
            'area' => 'Metro Manila',
            'brand' => 'Hyundai',
        ]);

        $this->hondaUser = User::factory()->create([
            'role' => 'dealer',
            'dealer_id' => $this->hondaMakati->id,
            'name' => 'Honda Makati Staff',
            'username' => 'honda_makati_staff',
        ]);

        $this->hyundaiUser = User::factory()->create([
            'role' => 'dealer',
            'dealer_id' => $this->hyundaiMakati->id,
            'name' => 'Hyundai Makati Staff',
            'username' => 'hyundai_makati_staff',
        ]);
    }

    public function test_dealer_cannot_see_other_dealer_requests_even_in_same_makati_city_and_area(): void
    {
        // Hyundai Makati creates a request
        $hyundaiRequest = PropertyRequest::create([
            'reference_no' => 'REQ-HYUNDAI-MAKATI-01',
            'dealer_id' => $this->hyundaiMakati->id,
            'dealer_name' => 'Hyundai Makati',
            'submitted_by' => $this->hyundaiUser->id,
            'submitter_name' => $this->hyundaiUser->name,
            'designation' => 'Dealer',
            'branch' => 'Makati',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Hyundai Makati electrical issue',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // 1. Hyundai user sees their request in requests.index
        $hyundaiIndex = $this->actingAs($this->hyundaiUser)->get(route('requests.index'));
        $hyundaiIndex->assertOk();
        $hyundaiIndex->assertSee('REQ-HYUNDAI-MAKATI-01');
        $hyundaiIndex->assertViewHas('counts', fn ($counts) => $counts['total'] === 1);

        // 2. Hyundai user sees their request on the dashboard
        $hyundaiDashboard = $this->actingAs($this->hyundaiUser)->get(route('dashboard'));
        $hyundaiDashboard->assertOk();
        $hyundaiDashboard->assertSee('REQ-HYUNDAI-MAKATI-01');
        $hyundaiDashboard->assertViewHas('counts', fn ($counts) => $counts['total'] === 1);

        // 3. Hyundai user can view their request show page
        $this->actingAs($this->hyundaiUser)
            ->get(route('requests.show', $hyundaiRequest))
            ->assertOk();

        // 4. Honda user (same city: Makati, same area: Metro Manila) CANNOT see Hyundai's request in requests.index
        $hondaIndex = $this->actingAs($this->hondaUser)->get(route('requests.index'));
        $hondaIndex->assertOk();
        $hondaIndex->assertDontSee('REQ-HYUNDAI-MAKATI-01');
        $hondaIndex->assertViewHas('counts', fn ($counts) => $counts['total'] === 0);

        // 5. Honda user CANNOT see Hyundai's request on the dashboard
        $hondaDashboard = $this->actingAs($this->hondaUser)->get(route('dashboard'));
        $hondaDashboard->assertOk();
        $hondaDashboard->assertDontSee('REQ-HYUNDAI-MAKATI-01');
        $hondaDashboard->assertViewHas('counts', fn ($counts) => $counts['total'] === 0);

        // 6. Honda user CANNOT view Hyundai's request show page (403 Forbidden)
        $this->actingAs($this->hondaUser)
            ->get(route('requests.show', $hyundaiRequest))
            ->assertForbidden();
    }

    public function test_each_dealer_only_sees_their_own_requests_when_both_have_requests_in_makati(): void
    {
        // Hyundai request
        $hyundaiRequest = PropertyRequest::create([
            'reference_no' => 'REQ-HYUNDAI-MAKATI-02',
            'dealer_id' => $this->hyundaiMakati->id,
            'dealer_name' => 'Hyundai Makati',
            'submitted_by' => $this->hyundaiUser->id,
            'submitter_name' => $this->hyundaiUser->name,
            'designation' => 'Dealer',
            'branch' => 'Makati',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Hyundai repair',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // Honda request
        $hondaRequest = PropertyRequest::create([
            'reference_no' => 'REQ-HONDA-MAKATI-02',
            'dealer_id' => $this->hondaMakati->id,
            'dealer_name' => 'Honda Cars Makati',
            'submitted_by' => $this->hondaUser->id,
            'submitter_name' => $this->hondaUser->name,
            'designation' => 'Dealer',
            'branch' => 'Makati',
            'area' => 'Metro Manila',
            'request_type' => 'Plumbing Works',
            'priority' => 'urgent',
            'description' => 'Honda plumbing',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        // Honda user only sees Honda request
        $hondaResp = $this->actingAs($this->hondaUser)->get(route('requests.index'));
        $hondaResp->assertOk();
        $hondaResp->assertSee('REQ-HONDA-MAKATI-02');
        $hondaResp->assertDontSee('REQ-HYUNDAI-MAKATI-02');
        $hondaResp->assertViewHas('counts', fn ($counts) => $counts['total'] === 1);

        $hondaDash = $this->actingAs($this->hondaUser)->get(route('dashboard'));
        $hondaDash->assertOk();
        $hondaDash->assertSee('REQ-HONDA-MAKATI-02');
        $hondaDash->assertDontSee('REQ-HYUNDAI-MAKATI-02');
        $hondaDash->assertViewHas('counts', fn ($counts) => $counts['total'] === 1);

        // Hyundai user only sees Hyundai request
        $hyundaiResp = $this->actingAs($this->hyundaiUser)->get(route('requests.index'));
        $hyundaiResp->assertOk();
        $hyundaiResp->assertSee('REQ-HYUNDAI-MAKATI-02');
        $hyundaiResp->assertDontSee('REQ-HONDA-MAKATI-02');
        $hyundaiResp->assertViewHas('counts', fn ($counts) => $counts['total'] === 1);

        $hyundaiDash = $this->actingAs($this->hyundaiUser)->get(route('dashboard'));
        $hyundaiDash->assertOk();
        $hyundaiDash->assertSee('REQ-HYUNDAI-MAKATI-02');
        $hyundaiDash->assertDontSee('REQ-HONDA-MAKATI-02');
        $hyundaiDash->assertViewHas('counts', fn ($counts) => $counts['total'] === 1);
    }

    public function test_dealer_cannot_access_other_dealer_attachment(): void
    {
        Storage::fake('local');
        $filePath = 'request-attachments/hyundai_confidential.pdf';
        Storage::put($filePath, 'secret contents');

        $hyundaiRequest = PropertyRequest::create([
            'reference_no' => 'REQ-HYUNDAI-ATTACH-01',
            'dealer_id' => $this->hyundaiMakati->id,
            'dealer_name' => 'Hyundai Makati',
            'submitted_by' => $this->hyundaiUser->id,
            'submitter_name' => $this->hyundaiUser->name,
            'designation' => 'Dealer',
            'branch' => 'Makati',
            'area' => 'Metro Manila',
            'request_type' => 'Electrical Works',
            'priority' => 'regular',
            'description' => 'Hyundai attachment test',
            'request_date' => today(),
            'due_date' => today()->addDays(4),
            'status' => 'pending',
            'assignment_type' => 'pending_review',
            'assignment_phase' => 'unassigned',
        ]);

        $attachment = RequestAttachment::create([
            'property_request_id' => $hyundaiRequest->id,
            'category' => 'request',
            'path' => $filePath,
            'original_name' => 'hyundai_confidential.pdf',
            'mime_type' => 'application/pdf',
            'size' => 100,
            'uploaded_by_id' => $this->hyundaiUser->id,
            'uploaded_by_name' => $this->hyundaiUser->name,
            'uploaded_by_role' => 'dealer',
        ]);

        // Hyundai user can access attachment
        $this->actingAs($this->hyundaiUser)
            ->get(route('attachments.show', $attachment))
            ->assertOk();

        // Honda user in Makati gets 403 Forbidden
        $this->actingAs($this->hondaUser)
            ->get(route('attachments.show', $attachment))
            ->assertForbidden();
    }
}
