<?php

namespace Tests\Feature;

use App\Models\Dealer;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ActiveBusinessUnitSeeder;
use Database\Seeders\DealerAccountSeeder;
use Database\Seeders\DealerSeeder;
use Database\Seeders\PMManagerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Shuchkin\SimpleXLSX;
use Tests\TestCase;

class DirectoryAccountsTest extends TestCase
{
    use RefreshDatabase;

    public function test_directory_accounts_match_the_workbook_without_sample_requests(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseCount('dealers', 121);
        $this->assertSame(121, User::where('role', 'dealer')->count());
        $this->assertDatabaseCount('property_requests', 0);

        foreach (SimpleXLSX::parseFile(base_path('Directory_Luzon Dealers.xlsx'))->rows() as $row) {
            if (!is_numeric($row[0])) {
                continue;
            }
            $dealer = Dealer::where('source_no', $row[0])->firstOrFail();
            foreach (['name', 'address', 'point_person_1', 'contact_1', 'point_person_2', 'contact_2'] as $i => $field) {
                $this->assertSame(trim((string) $row[$i + 1]), (string) $dealer->$field);
            }
            $user = $dealer->users()->sole();
            $this->assertMatchesRegularExpression('/^[a-z0-9]+$/', $user->username);
            $this->assertTrue(Hash::check(User::defaultPasswordForRole('dealer'), $user->password));
        }
    }

    public function test_legacy_logins_are_renamed_in_place_and_repeated_seeding_does_not_duplicate_accounts(): void
    {
        $this->seed(DealerSeeder::class);
        $dealer = Dealer::where('source_no', 1)->firstOrFail();
        $legacy = User::factory()->create(['dealer_id' => $dealer->id, 'role' => 'dealer', 'username' => 'dealer_legacy']);
        $manager = User::factory()->create(['role' => 'pm_manager', 'username' => 'pmmanager_legacy']);
        $other = User::factory()->create(['role' => 'pm_manager', 'username' => 'personal_manager']);
        $original = $other->fresh()->getAttributes();

        $this->seed([DealerAccountSeeder::class, PMManagerSeeder::class]);
        $this->seed([DealerAccountSeeder::class, PMManagerSeeder::class]);

        $this->assertDatabaseCount('users', 124);
        $this->assertSame('mitsubishipasig', $legacy->fresh()->username);
        $this->assertSame('propertymanagement', $manager->fresh()->username);
        $this->assertTrue(Hash::check(User::defaultPasswordForRole('pm_manager'), $manager->fresh()->password));
        $this->assertSame($original, $other->fresh()->getAttributes());
        $this->assertDatabaseMissing('users', ['username' => 'dealer_legacy']);
        $this->assertDatabaseMissing('users', ['username' => 'pmmanager_legacy']);
        $this->post(route('login.attempt'), ['username' => $legacy->fresh()->username, 'password' => User::defaultPasswordForRole('dealer')])->assertRedirect();
        $this->assertAuthenticatedAs($legacy);
    }

    public function test_active_business_units_keep_source_descriptions_and_blank_contacts(): void
    {
        $this->seed(ActiveBusinessUnitSeeder::class);

        $branches = [
            106 => ['MG Butuan', 'Mindanao', 'Butuan', 'MG'],
            107 => ['GEELY Mandaue', 'Visayas', 'Mandaue', 'Geely'],
            108 => ['GEELY Pampanga', 'North Luzon', 'Pampanga', 'Geely'],
            109 => ['OJ Butuan', 'Mindanao', 'Butuan', 'Omoda Jaecoo'],
            110 => ['OJ Makati', 'Metro Manila', 'Makati', 'Omoda Jaecoo'],
            111 => ['OJ Talisay Cebu', 'Visayas', 'Talisay Cebu', 'Omoda Jaecoo'],
            112 => ['Vinfast Bacolod', 'Visayas', 'Bacolod', 'VinFast'],
            113 => ['Vinfast V. Rama', 'Visayas', 'V.Rama', 'VinFast'],
            114 => ['Kia Matina', 'Mindanao', 'Matina', 'Kia'],
            115 => ['Lynk & Co Makati', 'Metro Manila', 'Makati', 'Lynk & Co'],
            116 => ['Lynk & Co Cebu', 'Visayas', 'Cebu', 'Lynk & Co'],
            117 => ['Lynk & Co Davao', 'Mindanao', 'Davao', 'Lynk & Co'],
            118 => ['ICAUR Makati', 'Metro Manila', 'Makati', 'ICAUR'],
            119 => ['ICAUR Cebu', 'Visayas', 'Cebu', 'ICAUR'],
            120 => ['ICAUR Davao', 'Mindanao', 'Davao', 'ICAUR'],
            121 => ['Xpeng Cebu', 'Visayas', 'Cebu', 'XPENG'],
        ];

        foreach ($branches as $sourceNo => [$name, $area, $city, $brand]) {
            $dealer = Dealer::where('source_no', $sourceNo)->firstOrFail();
            $this->assertSame($name, $dealer->name);
            $this->assertSame($area, $dealer->area);
            $this->assertSame($city, $dealer->city);
            $this->assertSame($brand, $dealer->brand);
            $this->assertSame('', $dealer->address);
            $this->assertSame('', $dealer->point_person_1);
            $this->assertSame('', $dealer->contact_1);
            $this->assertSame('', $dealer->point_person_2);
            $this->assertSame('', $dealer->contact_2);

            $user = User::where('dealer_id', $dealer->id)->sole();
            $this->assertSame($sourceNo === 110 ? 'ojmakati110' : Str::slug($name, ''), $user->username);
            $this->assertSame($name, $user->name);
            $this->assertSame('Dealer Representative', $user->designation);
            $this->assertTrue($user->must_change_password);
            $this->assertTrue(Hash::check(User::defaultPasswordForRole('dealer'), $user->password));
        }

        $this->seed(ActiveBusinessUnitSeeder::class);
        $this->assertDatabaseCount('dealers', 16);
        $this->assertSame(16, User::where('role', 'dealer')->count());
    }
}
