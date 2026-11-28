<?php

namespace Tests\Feature;

use App\Models\IotDevice;
use App\Models\SoilSample;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SettingsModuleTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;
    protected User $user;
    protected string $password;

    protected function setUp(): void
    {
        parent::setUp();

        $this->password = (string) env('SEED_DEMO_PASSWORD', 'phpunit-operator-pass-123');
        $this->user = User::where('email', 'juan@example.edu.ph')->firstOrFail();
    }

    public function test_guest_requests_to_settings_and_exports_redirect_to_login(): void
    {
        $this->get('/settings')->assertRedirect('/login');
        $this->post('/settings/profile', [])->assertRedirect('/login');
        $this->post('/settings/security', [])->assertRedirect('/login');
        $this->post('/settings/preferences', [])->assertRedirect('/login');
        $this->get('/settings/export/samples')->assertRedirect('/login');
        $this->get('/settings/export/crops')->assertRedirect('/login');
    }

    public function test_settings_page_renders_with_authenticated_user_profile(): void
    {
        $response = $this->actingAs($this->user)->get('/settings');

        $response->assertStatus(200);
        $response->assertSee('User profile');
        $response->assertSee('Juan Dela Cruz');
        $response->assertSee('Agricultural Researcher');
        $response->assertSee('University Research Farm');
    }

    public function test_user_can_update_profile_successfully(): void
    {
        $response = $this->actingAs($this->user)->post('/settings/profile', [
            'name' => 'Dr. Maria Santos',
            'role' => 'Agronomist',
            'organization' => 'National Agricultural Institute',
            'region' => 'Central Luzon',
            'email' => 'maria.santos@agri.gov.ph',
            'phone' => '+63 918 765 4321',
            'avatar_url' => 'https://example.test/avatar.jpg',
        ]);

        $response->assertRedirect('/settings?tab=profile');
        $response->assertSessionHas('success', 'User profile preferences updated successfully.');

        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'name' => 'Dr. Maria Santos',
            'role' => 'Agronomist',
            'organization' => 'National Agricultural Institute',
            'region' => 'Central Luzon',
            'email' => 'maria.santos@agri.gov.ph',
            'phone' => '+63 918 765 4321',
        ]);

        $this->user->refresh();
        $this->assertEquals('DS', $this->user->initials);
    }

    public function test_avatar_upload_stores_local_path_allows_resave_and_cleans_up_replaced_file(): void
    {
        Storage::fake('public');

        $firstUpload = UploadedFile::fake()->image('avatar1.jpg', 200, 200);
        $resp1 = $this->actingAs($this->user)->post('/settings/profile', [
            'name' => $this->user->name,
            'role' => $this->user->role,
            'region' => $this->user->region,
            'email' => $this->user->email,
            'avatar' => $firstUpload,
        ]);

        $resp1->assertRedirect('/settings?tab=profile');
        $this->user->refresh();

        $firstUrl = (string) $this->user->avatar_url;
        $this->assertStringStartsWith('/storage/avatars/', $firstUrl);
        $firstRelative = ltrim(substr($firstUrl, strlen('/storage/')), '/');
        Storage::disk('public')->assertExists($firstRelative);

        // Re-saving profile without a new file keeps the local /storage/avatars/... path valid
        $resave = $this->actingAs($this->user)->post('/settings/profile', [
            'name' => 'Juan Dela Cruz Updated',
            'role' => $this->user->role,
            'region' => $this->user->region,
            'email' => $this->user->email,
            'avatar_url' => $firstUrl,
        ]);
        $resave->assertRedirect('/settings?tab=profile')
            ->assertSessionHasNoErrors();
        Storage::disk('public')->assertExists($firstRelative);

        // Uploading a replacement avatar deletes the previous local file
        $secondUpload = UploadedFile::fake()->image('avatar2.png', 200, 200);
        $resp2 = $this->actingAs($this->user)->post('/settings/profile', [
            'name' => $this->user->name,
            'role' => $this->user->role,
            'region' => $this->user->region,
            'email' => $this->user->email,
            'avatar' => $secondUpload,
        ]);
        $resp2->assertRedirect('/settings?tab=profile');
        $this->user->refresh();

        $secondUrl = (string) $this->user->avatar_url;
        $secondRelative = ltrim(substr($secondUrl, strlen('/storage/')), '/');
        $this->assertNotSame($firstRelative, $secondRelative);
        Storage::disk('public')->assertMissing($firstRelative);
        Storage::disk('public')->assertExists($secondRelative);
    }

    public function test_profile_update_validation_rejects_empty_required_fields_and_invalid_avatar_path(): void
    {
        $response = $this->actingAs($this->user)->post('/settings/profile', [
            'name' => '',
            'role' => '',
            'region' => '',
            'email' => 'invalid-email',
            'avatar_url' => '/storage/avatars/../../etc/passwd',
        ]);

        $response->assertSessionHasErrors(['name', 'role', 'region', 'email', 'avatar_url']);
    }

    public function test_user_can_update_password_with_valid_current_password(): void
    {
        $response = $this->actingAs($this->user)->post('/settings/security', [
            'current_password' => $this->password,
            'new_password' => 'newSecretPass2026',
            'new_password_confirmation' => 'newSecretPass2026',
        ]);

        $response->assertRedirect('/settings?tab=profile');
        $response->assertSessionHas('success', 'Account password updated successfully.');

        $this->user->refresh();
        $this->assertTrue(Hash::check('newSecretPass2026', $this->user->password));
    }

    public function test_password_update_rejects_incorrect_current_password(): void
    {
        $response = $this->actingAs($this->user)->post('/settings/security', [
            'current_password' => 'wrongPassword',
            'new_password' => 'newSecretPass2026',
            'new_password_confirmation' => 'newSecretPass2026',
        ]);

        $response->assertSessionHasErrors(['current_password']);
    }

    public function test_user_can_update_measurement_and_metadata_preferences(): void
    {
        $response = $this->actingAs($this->user)->post('/settings/preferences', [
            'tab' => 'units',
            'temp_unit' => 'F',
            'moisture_unit' => 'raw index',
            'ec_unit' => 'uS/cm',
            'ph_precision' => '2',
        ]);

        $response->assertRedirect('/settings?tab=units');
        $response->assertSessionHas('success', 'Configuration preferences saved successfully.');

        $this->user->refresh();
        $this->assertEquals('F', $this->user->getPreference('temp_unit'));
        $this->assertEquals('raw index', $this->user->getPreference('moisture_unit'));
        $this->assertEquals('uS/cm', $this->user->getPreference('ec_unit'));
        $this->assertEquals('2', $this->user->getPreference('ph_precision'));
    }

    public function test_export_samples_csv_streams_valid_content_neutralizes_formulas_and_isolates_users(): void
    {
        SoilSample::create([
            'user_id' => $this->user->id,
            'sample_code' => 'SS-TEST-001',
            'name' => '=CMD()',
            'location' => '+1+1',
            'collected_at' => now(),
            'testing_method' => 'Sensor Probe + DA Lab',
            'source_type' => 'live',
            'assessment_status' => 'preliminary',
            'operator_name' => '@evil',
            'notes' => '-SUM(A1)',
        ]);

        $otherUser = User::factory()->create(['name' => 'Isolated Operator']);
        SoilSample::create([
            'user_id' => $otherUser->id,
            'sample_code' => 'SS-OTHER-999',
            'name' => 'Private User B Sample',
            'location' => 'Secret Plot',
            'collected_at' => now(),
            'testing_method' => 'manual_entry',
            'source_type' => 'manual',
            'assessment_status' => 'preliminary',
        ]);

        $response = $this->actingAs($this->user)->get('/settings/export/samples');
        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $content = $response->streamedContent();

        $this->assertStringContainsString('Sample Code', $content);
        $this->assertStringContainsString('SS-TEST-001', $content);
        // Formula injection cells neutralized with leading apostrophe
        $this->assertStringContainsString("'=CMD()", $content);
        $this->assertStringContainsString("'+1+1", $content);
        $this->assertStringContainsString("'@evil", $content);
        $this->assertStringContainsString("'-SUM(A1)", $content);
        // User B sample never leaks into User A's export
        $this->assertStringNotContainsString('SS-OTHER-999', $content);
        $this->assertStringNotContainsString('Private User B Sample', $content);

        // User B export does not see User A's samples
        $otherContent = $this->actingAs($otherUser)->get('/settings/export/samples')->streamedContent();
        $this->assertStringContainsString('SS-OTHER-999', $otherContent);
        $this->assertStringNotContainsString('SS-TEST-001', $otherContent);
    }

    public function test_export_crops_csv_streams_valid_content(): void
    {
        $response = $this->actingAs($this->user)->get('/settings/export/crops');

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $content = $response->streamedContent();

        $this->assertStringContainsString('Crop Name', $content);
        $this->assertStringContainsString('Scientific Name', $content);
        $this->assertStringContainsString('Tomato', $content);
        $this->assertStringContainsString('Solanum lycopersicum', $content);
    }
}
