<?php

namespace Tests\Feature;

use App\Models\CropProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FrontendRoutesTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        Config::set('fertilizer.ml_service.url', 'http://ml.soilsense.test');
        Config::set('fertilizer.ml_service.api_key', 'test-ml-key');
        Config::set('fertilizer.rain_guard.open_meteo_url', 'https://api.open-meteo.test/v1/forecast');
        Config::set('crop_ml.ml_service.url', 'http://ml.soilsense.test');
        Config::set('crop_ml.ml_service.api_key', 'test-ml-key');
        Config::set('crop_ml.climate.open_meteo_archive_url', 'https://archive-api.open-meteo.test/v1/archive');

        Http::fake([
            'http://ml.soilsense.test/predict' => Http::response([
                'predicted_fertilizer' => 'NPK',
                'confidence' => 0.85,
                'low_confidence' => false,
                'top_predictions' => [
                    ['fertilizer' => 'NPK', 'probability' => 0.85],
                    ['fertilizer' => 'Compost', 'probability' => 0.10],
                    ['fertilizer' => 'Urea', 'probability' => 0.05],
                ],
                'model_version' => 'rf-4sensor-v1.0',
            ], 200),
            'http://ml.soilsense.test/predict-crop' => Http::response([
                'predicted_crop' => 'rice',
                'predicted_crop_display' => 'Rice',
                'confidence' => 0.88,
                'low_confidence' => false,
                'top_predictions' => [
                    ['crop' => 'rice', 'display_name' => 'Rice', 'probability' => 0.88],
                    ['crop' => 'banana', 'display_name' => 'Banana', 'probability' => 0.08],
                    ['crop' => 'coconut', 'display_name' => 'Coconut', 'probability' => 0.04],
                ],
                'model_version' => '1.0.0',
            ], 200),
            'https://api.open-meteo.test/*' => Http::response([
                'hourly' => [
                    'time' => [now()->startOfHour()->format('Y-m-d\TH:i')],
                    'precipitation' => [0.0],
                    'precipitation_probability' => [10],
                ],
            ], 200),
            'https://archive-api.open-meteo.test/*' => Http::response([
                'daily' => [
                    'temperature_2m_mean' => [27.0],
                    'relative_humidity_2m_mean' => [82.0],
                    'precipitation_sum' => [120.0],
                ],
            ], 200),
        ]);
    }

    private function seededOperator(): User
    {
        return User::where('email', 'juan@example.edu.ph')->firstOrFail();
    }

    public function test_public_landing_and_auth_pages_render_successfully_with_security_headers(): void
    {
        $landing = $this->get('/');
        $landing->assertStatus(200)
            ->assertSee('SoilSense')
            ->assertSee('Know Your Soil')
            ->assertSee('/images/hero-soil.jpg', false)
            ->assertSee('/images/hero-crops.jpg', false)
            ->assertSee('id="publicNavDrawer"', false)
            ->assertSee((string) CropProfile::count())
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Content-Security-Policy');

        $this->get('/login')
            ->assertStatus(200)
            ->assertSee('Sign in to your account');

        $this->get('/register')
            ->assertStatus(200)
            ->assertSee('Create your SoilSense account');
    }

    public function test_guest_requests_to_protected_web_routes_redirect_to_login(): void
    {
        $protectedGets = [
            '/dashboard',
            '/analysis',
            '/crops',
            '/crops/tomato',
            '/report',
            '/report/SS-2025-016',
            '/history',
            '/reports',
            '/device',
            '/settings',
            '/settings/export/samples',
            '/settings/export/crops',
            '/locations/search?q=laguna',
            '/locations/reverse?lat=14.17&lon=121.24',
        ];

        foreach ($protectedGets as $uri) {
            $this->get($uri)->assertRedirect('/login');
        }

        $protectedPosts = [
            '/analysis',
            '/crops/location',
            '/report/SS-2025-016/fertilizer',
            '/report/SS-2025-016/crop',
            '/device/simulate',
            '/settings/profile',
            '/settings/security',
            '/settings/preferences',
        ];

        foreach ($protectedPosts as $uri) {
            $this->post($uri)->assertRedirect('/login');
        }
    }

    public function test_web_register_logout_login_and_rate_limit_work_end_to_end(): void
    {
        $registerResp = $this->post('/register', [
            'name' => 'Elena Mendoza',
            'email' => 'elena.mendoza@example.edu.ph',
            'role' => 'Agronomist',
            'region' => 'CALABARZON',
            'organization' => 'BPI Research',
            'password' => 'StrongPass2026!',
            'password_confirmation' => 'StrongPass2026!',
        ]);

        $registerResp->assertRedirect('/dashboard');
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['email' => 'elena.mendoza@example.edu.ph']);

        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect('/login');

        // Login succeeds with valid credentials
        $this->post('/login', [
            'email' => 'elena.mendoza@example.edu.ph',
            'password' => 'StrongPass2026!',
        ])->assertRedirect('/dashboard');
        $this->assertAuthenticated();

        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();

        // Throttle 5,1 enforces 429 on 6th login attempt from same client (after valid login #1 above, 4 more allowed, 5th failed -> 429)
        for ($i = 0; $i < 4; $i++) {
            $this->post('/login', [
                'email' => 'elena.mendoza@example.edu.ph',
                'password' => 'WrongPassword!',
            ])->assertSessionHasErrors('email');
        }

        $this->post('/login', [
            'email' => 'elena.mendoza@example.edu.ph',
            'password' => 'WrongPassword!',
        ])->assertStatus(429);
    }

    public function test_authenticated_operator_routes_render_cleanly_without_leaked_tokens(): void
    {
        $user = $this->actingAs($this->seededOperator());

        $user->get('/dashboard')
            ->assertStatus(200)
            ->assertSee('Soil Overview')
            ->assertSee('ESP32-01')
            ->assertSee('id="dashboardPhChart"', false)
            ->assertSee('id="globalToastContainer"', false);

        $user->get('/analysis')
            ->assertStatus(200)
            ->assertSee('Soil Analysis')
            ->assertSee('Live IoT test')
            ->assertSee('Step 3 of 3')
            ->assertSee('id="manualMoistureUnit"', false)
            ->assertSee('role="tablist"', false);

        $user->get('/crops')
            ->assertStatus(200)
            ->assertSee('Crop Recommendations')
            ->assertSee('Tomato')
            ->assertSee('id="cropCompareModal"', false)
            ->assertSee('id="scoringMethodology"', false)
            ->assertDontSee('alert(');

        $user->get('/crops/tomato')
            ->assertStatus(200)
            ->assertSee('Tomato')
            ->assertSee('Solanum lycopersicum');

        $user->get('/report')
            ->assertStatus(200)
            ->assertSee('Soil assessment report')
            ->assertSee('SS-2025-018');

        $user->get('/report/SS-2025-016')
            ->assertStatus(200)
            ->assertSee('Print / Save PDF')
            ->assertDontSee('alert(');

        $user->get('/report/SS-DOES-NOT-EXIST')
            ->assertStatus(404);

        $user->get('/history')
            ->assertStatus(200)
            ->assertSee('Sample History')
            ->assertSee('id="sampleCompareModal"', false)
            ->assertDontSee('alert(');

        $user->get('/reports?days=30')
            ->assertStatus(200)
            ->assertSee('Reports & Exports')
            ->assertSee('Export CSV')
            ->assertDontSee('alert(');

        $deviceResp = $user->get('/device');
        $deviceResp->assertStatus(200)
            ->assertSee('Device Monitoring')
            ->assertSee('ESP32-01')
            ->assertDontSee('demo-esp32-token')
            ->assertDontSee('Authorization')
            ->assertDontSee('Bearer demo-');

        $user->get('/settings')
            ->assertStatus(200)
            ->assertSee('Settings')
            ->assertSee('User profile');
    }
}
