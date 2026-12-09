# SoilSense — IoT Soil Assessment, Crop Suitability & Fertilizer Recommendation Platform

SoilSense is an academic IoT and agronomic decision-support platform that ingests 4-channel soil telemetry (`pH`, `Moisture % VWC`, `Temperature °C`, and `Electrical Conductivity mS/cm`) from an ESP32 node, evaluates soil suitability against 40 documented crop profiles, predicts candidate crops and fertilizer types via a FastAPI scikit-learn microservice, and integrates 72-hour rainfall screening and 30-day seasonal climate context from Open-Meteo.

---

## Tech Stack
- **Backend Framework**: Laravel 12 (PHP >= 8.2, Laravel Sanctum bearer tokens for mobile API + single-workspace web UI)
- **Database**: SQLite (default, WAL mode + `IMMEDIATE` transaction locking + 10s `busy_timeout`) with optional MySQL / MariaDB support
- **Frontend**: Blade templates, custom CSS, Vite 7, Chart.js (lazy-loaded), Vitest + jsdom
- **ML Microservice**: Python 3.12, FastAPI, scikit-learn (`ml-service/`)
- **IoT Hardware**: ESP32 (`firmware/SoilSense_ESP32.ino`) with 4 soil sensors:
  - Soil pH (`0–14`)
  - Soil Moisture (`% VWC` when gravimetrically calibrated, or `raw index`)
  - Soil Temperature (`°C`, `-10` to `60`)
  - Electrical Conductivity (`EC` in `mS/cm`, `0–30`)

---

## Core Capabilities
1. **Access Control & API Authentication**:
   - Direct single-workspace web UI (`/dashboard`, `/analysis`, `/crops`, `/report`, `/history`, `/reports`, `/device`, `/settings`) with no web login required.
   - Mobile Sanctum authentication (`/api/v1/mobile/auth/login`, `register`, `me`, `logout`) protecting all `/api/v1/mobile/*` endpoints with per-user ownership isolation.
   - Secure ESP32 device token authentication (`Authorization: Bearer <token>` or `X-Device-Token`) using HMAC-SHA256 hashes (`IotDevice::hashToken`).
2. **IoT Telemetry Ingestion (`POST /api/v1/readings`)**:
   - Strict physical bounds validation, 10-second idempotency guard, calibration metadata tracking, and demo vs. live data flagging (`is_demo`).
   - Built-in server-side web device simulator (`POST /device/simulate`) without exposing device tokens to client JavaScript.
3. **40-Crop Suitability & Farm Locator**:
   - 40 Philippine and Southeast Asian crops (`database/seeders/CropSeeder.php`) backed by FAO EcoCrop, FAO Paper 29, DA-BAR, PhilRice, PCAARRD, and CIP guidelines, with local self-hosted crop imagery in `public/images/crops/`.
   - Interactive Farm Locator (`Open-Meteo Geocoding` + `OpenStreetMap Nominatim` reverse geocoding + browser Geolocation) across `/analysis`, `/crops`, and `/report/{id}`.
4. **ML Crop & Fertilizer Decision Support (4-Sensor, No N-P-K)**:
   - **ML Soil & Climate Crop Prediction (`/predict-crop`)**: Predicts Top-3 crops from measured soil pH and 30-day Open-Meteo Archive seasonal climate, validated against SoilSense FAO/EcoCrop guardrails for EC, pH, moisture, and temperature.
   - **Fertilizer Recommendation (`/predict`)**: Classifies recommended fertilizer grade (`Urea`, `DAP`, `MOP`, `SSP`, `NPK`, `Compost`, `Zinc Sulphate`) from 6 features (`pH`, `EC`, `moisture`, `temperature`, `crop`, `soil_type`), paired with deterministic crop-baseline `kg/ha` targets for all 40 crops, split application schedules, 72-hour Open-Meteo Rain Guard (`proceed` / `delay` / `manual_check`), and deterministic 4-sensor rule fallback.
   - **Post-Fertilizer Crop Suitability Simulator**: Models short-term pH buffering and root-zone EC shifts for the initial recommended dose.
5. **Data Export & Reporting**:
   - Printable assessment reports, historical 4-sensor Chart.js trend lines (`/history`), formula-safe CSV exports (`/settings/export/samples`, `/settings/export/crops`), and profile avatar storage (`/storage/avatars/`).

---

## Getting Started

### 1. Prerequisites
- **PHP** `>= 8.2` with `pdo_sqlite`, `mbstring`, `openssl`, `curl`, `gd`, `zip` (and `pdo_mysql` if using MySQL)
- **Composer** `>= 2.0`
- **Node.js** `>= 20.19` (or `>= 22.12`) & npm
- **Python** `3.12` (for `ml-service/`)

### 2. Quick Setup (SQLite Default)
```bash
composer run setup
```
Or step-by-step:
```bash
cp .env.example .env
composer install
php artisan key:generate
# Ensure database/database.sqlite exists (SQLite is the default)
php -r "file_exists('database/database.sqlite') || touch('database/database.sqlite');"
php artisan storage:link
php artisan migrate --force
php artisan db:seed
npm install
npm run build
```

> **Note on `UserSeeder` & `DeviceSeeder`:** When `SEED_DEMO_PASSWORD`, `DEMO_ESP32_01_TOKEN`, or `DEMO_ESP32_02_TOKEN` are unset in `.env`, the seeders generate strong random local credentials and print them once to the Artisan CLI output. Set those variables in `.env` if you want deterministic local credentials across re-seeds.

### 3. Optional MySQL Configuration
Update `.env` if you prefer MySQL / MariaDB over the default SQLite WAL setup:
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=soilsense
DB_USERNAME=root
DB_PASSWORD=
```

### 4. Running Locally
```bash
# Cross-platform dev runner (Laravel server, queue worker, Vite dev server)
composer run dev

# Or run Laravel directly:
php artisan serve
```
Access SoilSense at `http://127.0.0.1:8000` (note: `composer run dev:unix` additionally launches `php artisan pail`, which requires Unix `ext-pcntl`).

### 5. Running with Docker Compose
Configure `.env` with `APP_KEY` and `ML_SERVICE_API_KEY` (see `.env.production.example`), then run:
```bash
docker compose up --build
```
- Laravel web app: `http://localhost:8000` (healthcheck: `/up`)
- FastAPI ML microservice: `http://127.0.0.1:8001` (healthcheck: `/health`)

---

## Mobile & IoT REST API

### IoT Ingestion
| Method | Endpoint | Auth | Description |
| :--- | :--- | :--- | :--- |
| `POST` | `/api/v1/readings` | Device Bearer / `X-Device-Token` | Ingest 4-sensor ESP32 telemetry (`pH`, `moisture_percent`, `temperature_c`, `ec_ms_cm`) |

### Mobile Auth & Endpoints (`/api/v1/mobile/*`)
| Method | Endpoint | Auth | Description |
| :--- | :--- | :--- | :--- |
| `POST` | `/api/v1/mobile/auth/register` | Public (`throttle:10,1`) | Register mobile user and issue Sanctum Bearer token |
| `POST` | `/api/v1/mobile/auth/login` | Public (`throttle:10,1`) | Authenticate user and issue Sanctum Bearer token |
| `GET` | `/api/v1/mobile/auth/me` | `auth:sanctum` | Fetch authenticated user profile |
| `POST` | `/api/v1/mobile/auth/logout` | `auth:sanctum` | Revoke current Sanctum access token |
| `GET` | `/api/v1/mobile/dashboard` | `auth:sanctum` | User measurement cards, device status, crops, recent samples |
| `GET` | `/api/v1/mobile/telemetry/latest` | `auth:sanctum` | Latest sensor reading owned by user |
| `GET` | `/api/v1/mobile/telemetry/history` | `auth:sanctum` | Telemetry history series for mobile charts |
| `GET` | `/api/v1/mobile/crops` | `auth:sanctum` | 40-crop catalog with pH, moisture, temperature (`min_temperature`/`max_temperature`), and EC bounds |
| `GET` | `/api/v1/mobile/crops/{name}` | `auth:sanctum` | Crop detail profile and agronomic thresholds |
| `GET` | `/api/v1/mobile/samples` | `auth:sanctum` | Paginated user soil samples |
| `POST` | `/api/v1/mobile/samples` | `auth:sanctum` | Store soil sample and trigger assessment + recommendations |
| `GET` | `/api/v1/mobile/assessments/{id}` | `auth:sanctum` | User soil assessment and ranked crop evaluations |
| `GET` | `/api/v1/mobile/reports` | `auth:sanctum` | Paginated user sample assessment reports |
| `GET` | `/api/v1/mobile/reports/{id}` | `auth:sanctum` | Detailed user sample report |
| `GET` | `/api/v1/mobile/devices` | `auth:sanctum` | User IoT devices and latest telemetry |
| `GET` | `/api/v1/mobile/devices/{id}` | `auth:sanctum` | Single user device details |
| `GET` | `/api/v1/mobile/samples/{id}/fertilizer` | `auth:sanctum` | Latest fertilizer recommendation & Rain Guard advisory |
| `POST` | `/api/v1/mobile/samples/{id}/fertilizer` | `auth:sanctum` | Compute/refresh fertilizer recommendation (`crop`, `soil_type`, coordinates) |
| `GET` | `/api/v1/mobile/samples/{id}/crop-recommendation` | `auth:sanctum` | Latest ML soil + climate crop recommendation |
| `POST` | `/api/v1/mobile/samples/{id}/crop-recommendation` | `auth:sanctum` | Compute/refresh ML crop recommendation with field coordinates |

---

## ML Microservice & Architecture (`ml-service/`)

```text
+-------------------------------------------------------------------+
|  Telemetry & Inputs (4 Hardware Sensors, No N-P-K)                |
|  - ESP32 Node (POST /api/v1/readings: pH, moisture, temp, EC)     |
|  - Web UI (/analysis, /report/{id}, /crops Farm Locator)          |
|  - Flutter Mobile App (/api/v1/mobile/* via Sanctum Bearer token) |
+---------------------------------+---------------------------------+
                                  |
                                  v
+-------------------------------------------------------------------+
|  Laravel 12 Orchestration Layer                                   |
|  - SoilAssessmentService & CropSuitabilityService (40 crops)      |
|  - FertilizerRecommendationService                                |
|    ├── FertilizerPredictionService  ──► FastAPI /predict          |
|    ├── FertilizerDosageCalculator   ──► 40-crop kg/ha targets     |
|    └── RainGuardService             ──► Open-Meteo 72h Forecast   |
|  - CropRecommendationService                                      |
|    ├── SeasonalClimateService       ──► Open-Meteo Archive 30d    |
|    ├── CropPredictionService        ──► FastAPI /predict-crop     |
|    └── FAO/EcoCrop Guardrails       ──► config/crop_ml.php        |
+---------------------------------+---------------------------------+
                                  |
                                  v
+-------------------------------------------------------------------+
|  Persistence & Reporting                                          |
|  - SQLite WAL (or MySQL) + File Sessions/Cache                    |
|  - Blade Dashboard, Report Cards, 4-Sensor Chart.js & CSV Exports |
+-------------------------------------------------------------------+
```

### Running `ml-service` Locally
```bash
cd ml-service
cp .env.example .env
# Set ML_API_KEY in ml-service/.env to match Laravel's ML_SERVICE_API_KEY
uvicorn app.main:app --host 127.0.0.1 --port 8001
```
See [ml-service/README.md](ml-service/README.md) for training scripts (`training/train.py`, `training/train_crop.py`), SHA-256 artifact checksums, and synthetic-data caveats.

---

## Environment Variables Reference

### Laravel (`.env` / `.env.production.example`)
| Variable | Default | Description |
| :--- | :--- | :--- |
| `DB_CONNECTION` | `sqlite` | Database driver (`sqlite` default with WAL, or `mysql`) |
| `DB_BUSY_TIMEOUT` | `10000` | SQLite lock wait timeout in milliseconds |
| `DB_JOURNAL_MODE` | `WAL` | SQLite journal mode |
| `DB_TRANSACTION_MODE` | `IMMEDIATE` | SQLite write transaction lock mode |
| `SESSION_DRIVER` / `CACHE_STORE` | `file` | Prevents SQLite database lock contention on read routes |
| `CORS_ALLOWED_ORIGINS` | `http://localhost:8000,http://127.0.0.1:8000` | Explicit comma-separated CORS allowlist (never `*`) |
| `ML_SERVICE_URL` | `http://127.0.0.1:8001` | FastAPI ML inference service base URL |
| `ML_SERVICE_API_KEY` | *(empty)* | Shared `X-API-KEY` secret; empty engages deterministic fallback |
| `ML_LOW_CONFIDENCE_THRESHOLD` | `0.55` | Confidence threshold below which deterministic fallback engages |
| `ML_CIRCUIT_BREAKER_SECONDS` | `60` | Cooldown window after upstream ML failure |
| `OPEN_METEO_URL` | `https://api.open-meteo.com/v1/forecast` | 72h Rain Guard forecast endpoint |
| `OPEN_METEO_ARCHIVE_URL` | `https://archive-api.open-meteo.com/v1/archive` | 30-day seasonal climate archive endpoint |
| `OPEN_METEO_GEOCODING_URL` | `https://geocoding-api.open-meteo.com/v1/search` | Farm Locator place search endpoint |
| `NOMINATIM_REVERSE_URL` | `https://nominatim.openstreetmap.org/reverse` | Farm Locator reverse geocoding endpoint |
| `NOMINATIM_USER_AGENT` | `SoilSense-IoT-Research/1.0 (contact@example.edu.ph)` | Contact User-Agent sent to Nominatim |
| `SEASONAL_CLIMATE_COOLDOWN_SECONDS` | `60` | Cooldown window on Open-Meteo Archive outages |
| `RAIN_GUARD_THRESHOLD_MM` | `10.0` | 72-hour rainfall sum (mm) triggering `delay` advisory |
| `RAIN_GUARD_PROBABILITY_THRESHOLD` | `60` | Max hourly precipitation probability (%) triggering `delay` |
| `DEFAULT_FIELD_LATITUDE` / `LONGITUDE` | `14.1699` / `121.2441` | Default field coordinates (Laguna, PH) |
| `FERTILIZER_MAX_SINGLE_APP_KG_HA` | `150.0` | Maximum single application rate before splitting |

---

## Running Tests & Audits

```bash
# Security & config validation
composer validate --strict
composer audit --no-dev

# Laravel PHPUnit suite (isolated against .test URLs in phpunit.xml)
php artisan test

# Frontend Vite build + Vitest unit suite
npm run build
npm test

# FastAPI & ML artifact pytest suite
cd ml-service
pytest -v tests
```

---

## Agronomic Disclaimer
SoilSense outputs are preliminary decision-support advisories derived from 4-channel in-situ sensor measurements (`pH`, `Moisture`, `Temperature`, `EC` in `mS/cm`), literature thresholds, and regional weather data without laboratory soil N-P-K testing. Always validate crop selection, fertilizer products, application rates, and timing with an accredited soil laboratory or local agronomist.

## License
Academic and open-source project.
