"""FastAPI endpoint tests for SoilSense N-P-K-free crop recommendation endpoints."""

from __future__ import annotations

import json
import sys
from collections.abc import Iterator
from pathlib import Path

import joblib
import numpy as np
import pandas as pd
import pytest
from fastapi.testclient import TestClient
from sklearn.compose import ColumnTransformer
from sklearn.pipeline import Pipeline

ML_SERVICE_DIR = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ML_SERVICE_DIR))

from app.main import create_app
from app.schemas import CropPredictRequest

CROP_MODEL_PATH = ML_SERVICE_DIR / "models" / "crop_model.joblib"
CROP_METADATA_PATH = ML_SERVICE_DIR / "models" / "crop_metadata.json"


@pytest.fixture(scope="module")
def api_client() -> Iterator[TestClient]:
    with pytest.MonkeyPatch.context() as mp:
        mp.setenv("ML_API_KEY", "test-secret-key-123")
        mp.setenv("LOW_CONFIDENCE_THRESHOLD", "0.55")
        mp.setenv("CORS_ALLOWED_ORIGINS", "")
        mp.setenv("ENVIRONMENT", "development")
        mp.setenv("ALLOW_UNSAFE_MODEL_PATHS", "false")
        mp.setenv("HEALTH_FAIL_ON_DEGRADED", "false")
        mp.delenv("MODEL_PATH", raising=False)
        mp.delenv("METADATA_PATH", raising=False)
        mp.delenv("CROP_MODEL_PATH", raising=False)
        mp.delenv("CROP_METADATA_PATH", raising=False)
        mp.delenv("MODEL_CHECKSUMS_PATH", raising=False)
        application = create_app()
        with TestClient(application) as client:
            yield client


def test_crop_predict_request_schema_excludes_npk() -> None:
    assert set(CropPredictRequest.model_fields.keys()) == {
        "ph",
        "climate_temperature",
        "climate_humidity",
        "climate_rainfall",
    }
    for forbidden in ("n", "p", "k", "nitrogen", "phosphorus", "potassium"):
        assert forbidden not in CropPredictRequest.model_fields


def test_crop_artifact_is_single_pipeline_without_npk() -> None:
    assert CROP_MODEL_PATH.exists()
    assert CROP_METADATA_PATH.exists()

    pipeline = joblib.load(CROP_MODEL_PATH)
    meta = json.loads(CROP_METADATA_PATH.read_text(encoding="utf-8"))

    assert isinstance(pipeline, Pipeline)
    assert isinstance(pipeline.named_steps["preprocessor"], ColumnTransformer)
    assert meta["features"] == ["ph", "temperature", "humidity", "rainfall"]
    assert meta["excluded_features"] == ["N", "P", "K"]
    assert len(pipeline.classes_) == 22

    probs = pipeline.predict_proba(
        pd.DataFrame([{"ph": 6.4, "temperature": 23.8, "humidity": 82.0, "rainfall": 235.0}])
    )[0]
    assert np.isclose(np.sum(probs), 1.0, atol=1e-6)


def test_health_reports_both_fertilizer_and_crop_models(api_client: TestClient) -> None:
    resp = api_client.get("/health")
    assert resp.status_code == 200
    body = resp.json()
    assert body["status"] == "ok"
    assert body["model_loaded"] is True
    assert body["crop_model_loaded"] is True
    assert body["crop_model_version"] == "1.0.0"


def test_crop_endpoints_require_api_key(api_client: TestClient) -> None:
    payload = {
        "ph": 6.4,
        "climate_temperature": 23.8,
        "climate_humidity": 82.0,
        "climate_rainfall": 235.0,
    }
    assert api_client.get("/crop-model-info").status_code == 401
    assert api_client.post("/predict-crop", json=payload).status_code == 401
    assert (
        api_client.post("/predict-crop", json=payload, headers={"X-API-KEY": "wrong"}).status_code
        == 401
    )


def test_crop_endpoints_fail_closed_with_503_when_api_key_unset(
    api_client: TestClient, monkeypatch: pytest.MonkeyPatch
) -> None:
    monkeypatch.delenv("ML_API_KEY", raising=False)
    info_resp = api_client.get("/crop-model-info", headers={"X-API-KEY": "anything"})
    assert info_resp.status_code == 503
    assert info_resp.json()["error"] == "http_error"

    pred_resp = api_client.post(
        "/predict-crop",
        json={
            "ph": 6.4,
            "climate_temperature": 23.8,
            "climate_humidity": 82.0,
            "climate_rainfall": 235.0,
        },
        headers={"X-API-KEY": "anything"},
    )
    assert pred_resp.status_code == 503
    assert pred_resp.json()["error"] == "http_error"


def test_crop_model_info_returns_honest_metrics(api_client: TestClient) -> None:
    resp = api_client.get("/crop-model-info", headers={"X-API-KEY": "test-secret-key-123"})
    assert resp.status_code == 200
    body = resp.json()
    assert body["features"] == ["ph", "temperature", "humidity", "rainfall"]
    assert body["excluded_features"] == ["N", "P", "K"]
    assert len(body["classes"]) == 22
    assert "cv_4_features_no_npk" in body["metrics"]
    assert "cv_7_features_with_npk" in body["metrics"]


def test_predict_crop_valid_rice_and_mungbean_profiles(api_client: TestClient) -> None:
    rice_resp = api_client.post(
        "/predict-crop",
        json={
            "ph": 6.4,
            "climate_temperature": 23.8,
            "climate_humidity": 82.0,
            "climate_rainfall": 235.0,
        },
        headers={"X-API-KEY": "test-secret-key-123"},
    )
    assert rice_resp.status_code == 200
    rice_body = rice_resp.json()
    assert rice_body["predicted_crop"] == "rice"
    assert rice_body["predicted_crop_display"] == "Rice"
    assert len(rice_body["top_predictions"]) == 3
    probs = [item["probability"] for item in rice_body["top_predictions"]]
    assert probs == sorted(probs, reverse=True)

    mung_resp = api_client.post(
        "/predict-crop",
        json={
            "ph": 6.7,
            "climate_temperature": 28.5,
            "climate_humidity": 85.0,
            "climate_rainfall": 48.0,
        },
        headers={"X-API-KEY": "test-secret-key-123"},
    )
    assert mung_resp.status_code == 200
    assert mung_resp.json()["predicted_crop"] == "mungbean"


def test_predict_crop_fast_path_matches_sklearn_pipeline(api_client: TestClient) -> None:
    pipeline = joblib.load(CROP_MODEL_PATH)
    profiles = [
        {"ph": 6.4, "climate_temperature": 23.8, "climate_humidity": 82.0, "climate_rainfall": 235.0},
        {"ph": 6.7, "climate_temperature": 28.5, "climate_humidity": 85.0, "climate_rainfall": 48.0},
        {"ph": 5.8, "climate_temperature": 19.5, "climate_humidity": 65.0, "climate_rainfall": 90.0},
    ]
    classes = [str(c) for c in pipeline.classes_]
    for prof in profiles:
        resp = api_client.post(
            "/predict-crop",
            json=prof,
            headers={"X-API-KEY": "test-secret-key-123"},
        )
        assert resp.status_code == 200
        body = resp.json()

        df = pd.DataFrame(
            [
                {
                    "ph": prof["ph"],
                    "temperature": prof["climate_temperature"],
                    "humidity": prof["climate_humidity"],
                    "rainfall": prof["climate_rainfall"],
                }
            ]
        )
        expected_probs = pipeline.predict_proba(df)[0]
        top3_idx = np.argsort(expected_probs)[::-1][:3]
        expected_top = [(classes[i], round(float(expected_probs[i]), 6)) for i in top3_idx]
        actual_top = [(item["crop"], item["probability"]) for item in body["top_predictions"]]
        assert actual_top == expected_top


@pytest.mark.parametrize(
    "bad_payload",
    [
        {"ph": -0.1, "climate_temperature": 25.0, "climate_humidity": 80.0, "climate_rainfall": 100.0},
        {"ph": 14.1, "climate_temperature": 25.0, "climate_humidity": 80.0, "climate_rainfall": 100.0},
        {"ph": 6.5, "climate_temperature": -10.1, "climate_humidity": 80.0, "climate_rainfall": 100.0},
        {"ph": 6.5, "climate_temperature": 60.1, "climate_humidity": 80.0, "climate_rainfall": 100.0},
        {"ph": 6.5, "climate_temperature": 25.0, "climate_humidity": -0.1, "climate_rainfall": 100.0},
        {"ph": 6.5, "climate_temperature": 25.0, "climate_humidity": 100.1, "climate_rainfall": 100.0},
        {"ph": 6.5, "climate_temperature": 25.0, "climate_humidity": 80.0, "climate_rainfall": -0.1},
        {"ph": 6.5, "climate_temperature": 25.0, "climate_humidity": 80.0, "climate_rainfall": 5000.1},
        {"climate_temperature": 25.0, "climate_humidity": 80.0, "climate_rainfall": 100.0},
        {"ph": 6.5, "climate_humidity": 80.0, "climate_rainfall": 100.0},
        {"ph": 6.5, "climate_temperature": 25.0, "climate_rainfall": 100.0},
        {"ph": 6.5, "climate_temperature": 25.0, "climate_humidity": 80.0},
        {"ph": "bad", "climate_temperature": 25.0, "climate_humidity": 80.0, "climate_rainfall": 100.0},
    ],
)
def test_predict_crop_invalid_boundaries_return_422(
    api_client: TestClient, bad_payload: dict
) -> None:
    resp = api_client.post(
        "/predict-crop",
        json=bad_payload,
        headers={"X-API-KEY": "test-secret-key-123"},
    )
    assert resp.status_code == 422
    body = resp.json()
    assert body["error"] == "validation_error"
    assert body["status_code"] == 422


def test_predict_crop_validation_and_domain_warnings(api_client: TestClient) -> None:
    bad_resp = api_client.post(
        "/predict-crop",
        json={
            "ph": 15.2,
            "climate_temperature": 25.0,
            "climate_humidity": 80.0,
            "climate_rainfall": 100.0,
        },
        headers={"X-API-KEY": "test-secret-key-123"},
    )
    assert bad_resp.status_code == 422
    assert bad_resp.json()["error"] == "validation_error"

    ext_resp = api_client.post(
        "/predict-crop",
        json={
            "ph": 6.5,
            "climate_temperature": 27.0,
            "climate_humidity": 82.0,
            "climate_rainfall": 520.0,
        },
        headers={"X-API-KEY": "test-secret-key-123"},
    )
    assert ext_resp.status_code == 200
    ext_body = ext_resp.json()
    assert any("rainfall" in w for w in ext_body["warnings"])


def test_predict_crop_flags_low_confidence_with_high_threshold(
    api_client: TestClient, monkeypatch: pytest.MonkeyPatch
) -> None:
    monkeypatch.setenv("LOW_CONFIDENCE_THRESHOLD", "0.99")
    resp = api_client.post(
        "/predict-crop",
        json={
            "ph": 6.4,
            "climate_temperature": 24.5,
            "climate_humidity": 76.0,
            "climate_rainfall": 105.0,
        },
        headers={"X-API-KEY": "test-secret-key-123"},
    )
    assert resp.status_code == 200
    body = resp.json()
    assert body["low_confidence"] is True
    assert any("below threshold" in w for w in body["warnings"])
