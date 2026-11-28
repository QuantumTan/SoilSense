# SoilSense Fertilizer & Crop Classification Service

FastAPI microservice and scikit-learn training pipelines for SoilSense — providing **fertilizer type classification** (`Urea`, `DAP`, `MOP`, `Compost`, `Zinc Sulphate`, `NPK`, or `SSP`) and **N-P-K-free crop recommendation** (Top-3 crops across 22 classes) using SoilSense 4-sensor telemetry and seasonal climate inputs.

> **Important Scope Note:** Neither model accepts Nitrogen (`N`), Phosphorus (`P`), or Potassium (`K`) inputs because SoilSense ESP32 hardware does not measure soil N-P-K. Fertilizer predictions return **fertilizer class and probability rankings only** (never dosage in `kg/ha` or `g/m²`).

## Architecture

- **Fertilizer model (`models/model.joblib`):** Single `sklearn.pipeline.Pipeline` (`ColumnTransformer` + `GradientBoostingClassifier`) trained on **6 SoilSense-available features** — 4 hardware sensors (`Soil_pH`, `Electrical_Conductivity`, `Soil_Moisture`, `Temperature`) plus 2 categorical inputs (`Crop_Type`, `Soil_Type`). Maps `Sweet Corn` / `Corn` -> `Maize` and handles unseen crops (e.g., `Pechay`, `Eggplant`, `Okra`) cleanly via `OneHotEncoder(handle_unknown="ignore")` with an advisory warning.
- **Crop model (`models/crop_model.joblib`):** Single `sklearn.pipeline.Pipeline` (`ColumnTransformer` + `RandomForestClassifier_balanced`) trained on **4 N-P-K-free features** (`ph`, `temperature`, `humidity`, `rainfall`) to rank Top-3 crop classes. Downstream Laravel `CropRecommendationService` pairs Top-3 ML predictions with FAO EcoCrop EC, pH, moisture, and temperature guardrails.
- **Single-row inference fast path:** Startup extracts a pre-compiled NumPy predictor (`_FastSingleRowPredictor`) from verified `ColumnTransformer` pipelines to eliminate per-request `pandas.DataFrame` overhead while guaranteeing numerically identical probabilities (falling back automatically to `DataFrame` inference for non-standard pipelines).
- **Security & Artifact Integrity:**
  - `X-API-KEY` header verified via constant-time `hmac.compare_digest` on `/model-info`, `/predict`, `/crop-model-info`, and `/predict-crop` (fails closed with HTTP `503` if `ML_API_KEY` is unset, HTTP `401` if missing or invalid).
  - Model and metadata paths (`MODEL_PATH`, `METADATA_PATH`, `CROP_MODEL_PATH`, `CROP_METADATA_PATH`, `MODEL_CHECKSUMS_PATH`) are confined to `ml-service/models/` unless `ALLOW_UNSAFE_MODEL_PATHS=true`.
  - `.joblib` artifacts are verified against `models/checksums.sha256` via SHA-256 before `joblib.load()` deserialization (fails closed on mismatch).
  - CORS is disabled unless `CORS_ALLOWED_ORIGINS` is explicitly configured (wildcard `*` is stripped).
  - Setting `ENVIRONMENT=production` disables `/docs`, `/redoc`, and `/openapi.json`.

## Setup (Local Virtual Environment)

Runtime only:

```powershell
cd ml-service
uv venv --seed --python 3.12 .venv
.\.venv\Scripts\python.exe -m pip install -r requirements.txt
```

Development and testing (adds `pytest` and `httpx` via `-r requirements.txt`):

```powershell
.\.venv\Scripts\python.exe -m pip install -r requirements-dev.txt
```

## Training & Evaluation

### Fertilizer Classifier (`training/train.py`)

Place `fertilizer_recommendation.csv` in `ml-service/data/` and run:

```powershell
cd ml-service
.\.venv\Scripts\python.exe training/train.py --data data/fertilizer_recommendation.csv --output-dir models --random-state 42
```

Outputs `models/model.joblib`, `models/metadata.json`, and `REPORT.md`. Custom 6-feature field CSVs (without N-P-K columns) are also supported.

### Crop Classifier (`training/train_crop.py`)

Place `Crop_recommendation.csv` (or `crop_recommendation.csv`) in `ml-service/data/` and run:

```powershell
cd ml-service
.\.venv\Scripts\python.exe training/train_crop.py --random-state 42
```

Outputs `models/crop_model.joblib`, `models/crop_metadata.json`, and `CROP_REPORT.md` (with 5-fold CV comparison and 4-feature vs. 7-feature ablation using the selected model family).

### Updating Model Checksums

Whenever `model.joblib` or `crop_model.joblib` is intentionally retrained, regenerate `models/checksums.sha256` so startup integrity verification succeeds:

```bash
cd ml-service/models
sha256sum model.joblib crop_model.joblib > checksums.sha256
```

## Running the API Locally

```powershell
cd ml-service
$env:ML_API_KEY="your-strong-secret-key"
.\.venv\Scripts\uvicorn.exe app.main:app --host 0.0.0.0 --port 8001
```

## Docker Build & Run

`.dockerignore` excludes `.venv/`, `.env`, `.env.*`, `.pytest_cache/`, `__pycache__/`, `tests/`, `data/`, and `*.pyc` from the image context. The container runs multi-worker Uvicorn (`WEB_CONCURRENCY`, default `2`) and verifies both HTTP status `< 400` and JSON `status != "unhealthy"` in `HEALTHCHECK`.

```bash
cd ml-service
docker build -t soilsense-ml-service .
docker run --rm -p 8001:8001 \
  -e ENVIRONMENT="production" \
  -e ML_API_KEY="your-strong-secret-key" \
  -e LOW_CONFIDENCE_THRESHOLD="0.55" \
  -e WEB_CONCURRENCY="2" \
  soilsense-ml-service
```

## Environment Variables

| Variable | Default | Description |
|---|---|---|
| `ML_API_KEY` | *(required)* | Shared secret for `X-API-KEY` auth on model/prediction endpoints (fails closed with `503` if unset) |
| `MODEL_PATH` | `models/model.joblib` | Path to serialized fertilizer scikit-learn `Pipeline` (confined to `models/`) |
| `METADATA_PATH` | `models/metadata.json` | Path to fertilizer model metadata JSON (confined to `models/`) |
| `CROP_MODEL_PATH` | `models/crop_model.joblib` | Path to serialized crop scikit-learn `Pipeline` (confined to `models/`) |
| `CROP_METADATA_PATH` | `models/crop_metadata.json` | Path to crop model metadata JSON (confined to `models/`) |
| `MODEL_CHECKSUMS_PATH` | `models/checksums.sha256` | SHA-256 manifest verified before deserializing `.joblib` artifacts |
| `ALLOW_UNSAFE_MODEL_PATHS` | `false` | Set `true` only to allow loading artifacts outside `ml-service/models/` |
| `LOW_CONFIDENCE_THRESHOLD` | `0.55` | Predictions below this probability set `low_confidence: true` (`NaN`/`Inf` fall back to `0.55`) |
| `CORS_ALLOWED_ORIGINS` | `""` | Comma-separated browser origins (empty = CORS disabled; `*` stripped) |
| `ENVIRONMENT` | `""` | Set `production` to disable `/docs`, `/redoc`, and `/openapi.json` |
| `HEALTH_FAIL_ON_DEGRADED` | `false` | Set `true` so `GET /health` returns HTTP `503` even when only the crop model is missing |
| `WEB_CONCURRENCY` | `2` | Number of Uvicorn worker processes launched by `Dockerfile` |

## API Contract

- `GET /health` *(unauthenticated)*:
  - HTTP `200` `{"status": "ok", "model_loaded": true, "model_version": "2.0.0", "crop_model_loaded": true, "crop_model_version": "1.0.0"}` when both models are loaded.
  - HTTP `200` (or `503` when `HEALTH_FAIL_ON_DEGRADED=true`) with `status: "degraded"` when the fertilizer model is loaded but the crop model is unavailable.
  - HTTP `503` with `status: "unhealthy"` when the required fertilizer model (or both models) fails to load.
- `GET /model-info` *(`X-API-KEY`)* -> Fertilizer model version, selected estimator, 6 production features, 7 classes, 6-vs-19 feature metrics, and synthetic dataset caveats.
- `POST /predict` *(`X-API-KEY`)*:
  - Request JSON: `{"ph": 4.8, "ec": 1.2, "moisture": 35.0, "temperature": 26.5, "crop": "Sweet Corn", "soil_type": "Loamy"}`
  - Validation bounds: `ph` `[0, 14]`, `ec` `[0, 30]`, `moisture` `[0, 100]`, `temperature` `[-10, 60]`, `crop` non-empty string (`1..100` chars), `soil_type` optional (`Clay`, `Loamy`, `Sandy`, `Silt`; defaults to `"Loamy"`).
  - Response JSON: `{"predicted_fertilizer": "Compost", "confidence": 0.318..., "low_confidence": true, "top_predictions": [...], "model_version": "2.0.0", "crop_mapped_from": "Sweet Corn", "warnings": [...]}`
- `GET /crop-model-info` *(`X-API-KEY`)* -> Crop model version, selected estimator, 4 non-NPK features, excluded `["N", "P", "K"]`, 22 crop classes, 4-vs-7 feature ablation metrics, and dataset notes.
- `POST /predict-crop` *(`X-API-KEY`)*:
  - Request JSON: `{"ph": 6.4, "climate_temperature": 23.8, "climate_humidity": 82.0, "climate_rainfall": 235.0}`
  - Validation bounds: `ph` `[0, 14]`, `climate_temperature` `[-10, 60]`, `climate_humidity` `[0, 100]`, `climate_rainfall` `[0, 5000]`.
  - Response JSON: `{"predicted_crop": "rice", "predicted_crop_display": "Rice", "confidence": 0.9..., "low_confidence": false, "top_predictions": [...], "model_version": "1.0.0", "warnings": [...]}`

## Dataset Caveats (Honest Accuracy Disclosure)

- **Fertilizer dataset (`fertilizer_recommendation.csv`):** 100% synthetic with independent uniform features: 86.42% of rows follow a 6-rule deterministic cascade where Nitrogen, Phosphorus, and Potassium alone drive **68.38%** of rows. Excluding unavailable N, P, K and 10 other columns drops the theoretical Bayes ceiling from **~88.52%** (19 features) to **~32.05%** (6 features; production model achieves **0.3162** CV accuracy / **0.3235** test accuracy). Top-class probabilities stay around `0.30-0.34`, so `low_confidence: true` flags predictions honestly at the default `0.55` threshold. See `REPORT.md`.
- **Crop dataset (`Crop_recommendation.csv`):** 2,200 rows across 22 balanced crops. Excluding `N`, `P`, and `K` keeps CV accuracy high on this Kaggle benchmark (**~95.63%** Top-1 / **99.94%** Top-3 vs **~98.92%** with N-P-K) because Kaggle per-crop climate/pH ranges have narrow synthetic-like separation; treat accuracy as an upper-bound benchmark and rely on Laravel EcoCrop guardrails for real field EC and moisture validation. See `CROP_REPORT.md`.

## Running Tests

```powershell
cd ml-service
.\.venv\Scripts\pytest.exe -v tests
```
