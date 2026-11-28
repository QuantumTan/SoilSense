# SoilSense — Development & Hardening Checklist

## Status Legend
- [ ] Not Started
- [/] In Progress
- [x] Completed

---

## Pre-flight & Environment Setup
- [x] PHP >= 8.2, Composer >= 2.0, Node.js >= 20.19, Python 3.12 verified
- [x] SQLite WAL + `IMMEDIATE` transaction mode + 10s `busy_timeout` configured (`config/database.php`)
- [x] File-backed session and cache drivers configured in `.env.example`
- [x] Production `.env.production.example`, `Dockerfile`, `docker-compose.yml`, and `.github/workflows/ci.yml` created
- [x] `public/storage` symlink configured (`php artisan storage:link`)
- [x] Composer security audit (`composer audit --no-dev`) updated to 0 advisories

---

## Phase 1: Database Architecture, Seeders & Hardening Migrations
- [x] Core schema migrations (`iot_devices`, `soil_samples`, `sensor_readings`, `crop_profiles`, `crop_requirements`, `soil_assessments`, `assessment_crop_evaluations`, `personal_access_tokens`, `fertilizer_recommendations`, `crop_recommendations`)
- [x] Drop unused N-P-K columns migration (`2026_11_21_000004_drop_npk_columns_from_sensor_readings_table.php`)
- [x] Hardening migration (`2026_11_28_000001_harden_soilsense_schema_and_indexes.php`): `iot_devices.user_id`, unique token hash index, composite lookup indexes, unique `(soil_assessment_id, crop_profile_id)` & `crop_profile_id`, `fallback_reason`, nullable defaults
- [x] 40-crop catalog (`CropSeeder`) with self-hosted local images (`/images/crops/*.jpg`)
- [x] Credential-safe `UserSeeder` & `DeviceSeeder` (env-driven or generated random tokens, HMAC-SHA256 hashed)

---

## Phase 2: Domain Services Engine & ML Microservice
- [x] `SoilAssessmentService` & `CropSuitabilityService` (4-sensor scoring, calibrated moisture gating, single-upsert crop evaluations)
- [x] `FertilizerPredictionService` & `FertilizerDosageCalculator` (40-crop FAO/DA-BAR targets, split schedules, 4-sensor fallback)
- [x] `RainGuardService` (72h Open-Meteo forecast windowing, coordinate-safe cache)
- [x] `CropPredictionService`, `CropRecommendationService` & `SeasonalClimateService` (30-day archive climate + FAO guardrails)
- [x] `PostFertilizerCropSimulator` (short-term pH/EC chemistry response & unlocked crop outlook)
- [x] `GeocodingService` (Open-Meteo Geocoding + Nominatim reverse geocoding)
- [x] FastAPI `ml-service/` (`/health`, `/predict`, `/model-info`, `/predict-crop`, `/crop-model-info`)

---

## Phase 3: Authentication, IoT REST API & Mobile Sanctum API
- [x] Web session auth (`/login`, `/register`, `/logout`) with per-user ownership isolation
- [x] Mobile Sanctum auth (`/api/v1/mobile/auth/{login,register,me,logout}`) & protected `/api/v1/mobile/*` endpoints
- [x] `AuthenticateDevice` middleware using HMAC-SHA256 (`IotDevice::hashToken`) and device-sample ownership enforcement
- [x] CORS allowlist (`config/cors.php`) and security response headers (`SecurityHeadersMiddleware`)

---

## Phase 4: Frontend UI, Assets & JS Tests
- [x] Blade views (`landing`, `dashboard`, `analysis`, `crops`, `crop-detail`, `report`, `history`, `reports`, `device`, `settings`, `auth/login`, `auth/register`)
- [x] Self-hosted crop & hero imagery (`public/images/crops/`)
- [x] Chart.js 4-sensor trend visualizations (`#sensorTrendChart`) & interactive Farm Locator (`farm-locator.js`)
- [x] XSS-safe DOM builders, server-proxied device simulator (`/device/simulate`), and Vitest unit tests (`npm test`)

---

## Phase 5: ESP32 Firmware (`firmware/SoilSense_ESP32.ino`)
- [x] 4-sensor acquisition (`pH`, `Moisture`, `Temperature`, `EC` in `mS/cm`) with fault/rail detection
- [x] WiFi auto-reconnect, hardware watchdog, HTTP timeouts/retries, and TLS Root CA option
- [x] `firmware/HARDWARE_SETUP_GUIDE.md` updated (excluding tracked CSV bloat)

---

## Phase 6: Final Verification & CI
- [x] PHPUnit network isolation (`phpunit.xml` + `Http::preventStrayRequests()`)
- [/] Full verification run (`composer audit --no-dev`, `php artisan migrate --force`, `npm run build`, `npm test`, `php artisan test`, `pytest -v`)
