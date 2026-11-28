"""FastAPI endpoint tests for SoilSense 4-sensor fertilizer classification service."""

from __future__ import annotations

import logging
import sys
from collections.abc import Iterator
from pathlib import Path

import joblib
import numpy as np
import pandas as pd
import pytest
from fastapi.testclient import TestClient

ML_SERVICE_DIR = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ML_SERVICE_DIR))

import app.main as app_main
from app.main import DEFAULT_MODEL_PATH, create_app
from app.schemas import PredictRequest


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


def test_predict_request_schema_has_no_npk_fields() -> None:
    assert set(PredictRequest.model_fields.keys()) == {
        "ph",
        "ec",
        "moisture",
        "temperature",
        "crop",
        "soil_type",
    }
    for forbidden in ("n", "p", "k", "nitrogen", "phosphorus", "potassium"):
        assert forbidden not in PredictRequest.model_fields


def test_health_endpoint_unauthenticated(api_client: TestClient) -> None:
    resp = api_client.get("/health")
    assert resp.status_code == 200
    body = resp.json()
    assert body["status"] == "ok"
    assert body["model_loaded"] is True
    assert body["model_version"] == "2.0.0"


def test_auth_missing_and_invalid_key_returns_401(api_client: TestClient) -> None:
    payload = {
        "ph": 6.4,
        "ec": 1.2,
        "moisture": 35.0,
        "temperature": 26.5,
        "crop": "Tomato",
    }

    assert api_client.get("/model-info").status_code == 401
    assert api_client.get("/model-info", headers={"X-API-KEY": "wrong"}).status_code == 401
    assert api_client.post("/predict", json=payload).status_code == 401
    assert (
        api_client.post("/predict", json=payload, headers={"X-API-KEY": "wrong"}).status_code
        == 401
    )


def test_auth_fails_closed_with_503_when_api_key_unset(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    monkeypatch.delenv("ML_API_KEY", raising=False)
    application = create_app()
    with TestClient(application) as client:
        resp = client.get("/model-info", headers={"X-API-KEY": "anything"})
        assert resp.status_code == 503
        assert resp.json()["error"] == "http_error"

        pred_resp = client.post(
            "/predict",
            json={
                "ph": 6.4,
                "ec": 1.2,
                "moisture": 35.0,
                "temperature": 26.5,
                "crop": "Tomato",
            },
            headers={"X-API-KEY": "anything"},
        )
        assert pred_resp.status_code == 503


def test_model_info_payload(api_client: TestClient) -> None:
    resp = api_client.get("/model-info", headers={"X-API-KEY": "test-secret-key-123"})
    assert resp.status_code == 200
    body = resp.json()
    assert body["model_version"] == "2.0.0"
    assert body["best_model"] == "GradientBoostingClassifier"
    assert body["task"] == "fertilizer_classification_only"
    assert body["features"] == [
        "Soil_pH",
        "Electrical_Conductivity",
        "Soil_Moisture",
        "Temperature",
        "Crop_Type",
        "Soil_Type",
    ]
    assert len(body["classes"]) == 7
    assert "cv_6_features" in body["metrics"]
    assert "cv_19_features" in body["metrics"]
    assert body["dataset_name"] == "fertilizer_recommendation.csv"
    assert body["low_confidence_threshold"] == pytest.approx(0.55)
    assert body["synthetic_dataset_notes"]["is_synthetic"] is True


@pytest.mark.parametrize(
    ("crop_input", "expected_mapped_from", "expect_crop_warning"),
    [
        ("Tomato", None, False),
        ("Sweet Corn", "Sweet Corn", False),
        ("Pechay", None, True),
    ],
)
def test_predict_valid_soilsense_crops(
    api_client: TestClient,
    crop_input: str,
    expected_mapped_from: str | None,
    expect_crop_warning: bool,
) -> None:
    resp = api_client.post(
        "/predict",
        headers={"X-API-KEY": "test-secret-key-123"},
        json={
            "ph": 4.8,
            "ec": 1.2,
            "moisture": 35.0,
            "temperature": 26.5,
            "crop": crop_input,
            "soil_type": "loamy",
        },
    )
    assert resp.status_code == 200
    body = resp.json()
    assert body["predicted_fertilizer"] == "Compost"
    assert 0.0 < body["confidence"] <= 1.0
    assert body["model_version"] == "2.0.0"
    assert body["crop_mapped_from"] == expected_mapped_from

    top3 = body["top_predictions"]
    assert len(top3) == 3
    probs = [item["probability"] for item in top3]
    assert probs == sorted(probs, reverse=True)
    assert 0.0 < sum(probs) <= 1.0001
    assert "dosage" not in body and "kg_per_ha" not in body

    has_crop_warning = any("outside training categories" in w for w in body["warnings"])
    assert has_crop_warning is expect_crop_warning


def test_predict_crop_length_aligned_to_100_chars(api_client: TestClient) -> None:
    ok_resp = api_client.post(
        "/predict",
        headers={"X-API-KEY": "test-secret-key-123"},
        json={
            "ph": 6.4,
            "ec": 1.2,
            "moisture": 35.0,
            "temperature": 26.5,
            "crop": "A" * 100,
        },
    )
    assert ok_resp.status_code == 200

    too_long_resp = api_client.post(
        "/predict",
        headers={"X-API-KEY": "test-secret-key-123"},
        json={
            "ph": 6.4,
            "ec": 1.2,
            "moisture": 35.0,
            "temperature": 26.5,
            "crop": "A" * 101,
        },
    )
    assert too_long_resp.status_code == 422
    assert too_long_resp.json()["error"] == "validation_error"


@pytest.mark.parametrize(
    "soil_type_input",
    [None, "", "sand", "silty", "loam", "CLAY"],
)
def test_predict_soil_type_normalization_variants(
    api_client: TestClient, soil_type_input: str | None
) -> None:
    payload: dict = {
        "ph": 4.8,
        "ec": 1.2,
        "moisture": 35.0,
        "temperature": 26.5,
        "crop": "Tomato",
    }
    if soil_type_input is not None:
        payload["soil_type"] = soil_type_input
    resp = api_client.post(
        "/predict",
        headers={"X-API-KEY": "test-secret-key-123"},
        json=payload,
    )
    assert resp.status_code == 200
    assert resp.json()["predicted_fertilizer"] == "Compost"


def test_predict_fast_path_matches_sklearn_pipeline(api_client: TestClient) -> None:
    pipeline = joblib.load(DEFAULT_MODEL_PATH)
    cases = [
        {"ph": 4.8, "ec": 1.2, "moisture": 35.0, "temperature": 26.5, "crop": "Tomato", "df_crop": "Tomato", "soil": "Loamy"},
        {"ph": 6.5, "ec": 1.5, "moisture": 35.0, "temperature": 25.0, "crop": "Sweet Corn", "df_crop": "Maize", "soil": "Clay"},
        {"ph": 8.2, "ec": 0.9, "moisture": 42.0, "temperature": 29.0, "crop": "Pechay", "df_crop": "Pechay", "soil": "Sandy"},
    ]
    for case in cases:
        resp = api_client.post(
            "/predict",
            headers={"X-API-KEY": "test-secret-key-123"},
            json={
                "ph": case["ph"],
                "ec": case["ec"],
                "moisture": case["moisture"],
                "temperature": case["temperature"],
                "crop": case["crop"],
                "soil_type": case["soil"],
            },
        )
        assert resp.status_code == 200
        body = resp.json()

        df = pd.DataFrame(
            [
                {
                    "Soil_pH": case["ph"],
                    "Electrical_Conductivity": case["ec"],
                    "Soil_Moisture": case["moisture"],
                    "Temperature": case["temperature"],
                    "Crop_Type": case["df_crop"],
                    "Soil_Type": case["soil"],
                }
            ]
        )
        expected_probs = pipeline.predict_proba(df)[0]
        top3_idx = np.argsort(expected_probs)[::-1][:3]
        classes = [str(c) for c in pipeline.classes_]
        expected_top = [
            (classes[i], round(float(expected_probs[i]), 6)) for i in top3_idx
        ]
        actual_top = [(p["fertilizer"], p["probability"]) for p in body["top_predictions"]]
        assert actual_top == expected_top


def test_predict_boundary_values_and_domain_warnings(api_client: TestClient) -> None:
    resp = api_client.post(
        "/predict",
        headers={"X-API-KEY": "test-secret-key-123"},
        json={
            "ph": 0.0,
            "ec": 30.0,
            "moisture": 100.0,
            "temperature": 60.0,
            "crop": "Tomato",
        },
    )
    assert resp.status_code == 200
    body = resp.json()
    assert len(body["top_predictions"]) == 3
    assert any("Electrical_Conductivity" in w for w in body["warnings"])
    assert any("Soil_pH" in w for w in body["warnings"])


@pytest.mark.parametrize(
    ("ph_value", "expected_fertilizer"),
    [
        (4.8, "Compost"),
        (6.5, "Urea"),
        (8.2, "Zinc Sulphate"),
    ],
)
def test_predict_extreme_vs_neutral_ph_and_low_confidence_flag(
    api_client: TestClient,
    ph_value: float,
    expected_fertilizer: str,
) -> None:
    resp = api_client.post(
        "/predict",
        headers={"X-API-KEY": "test-secret-key-123"},
        json={
            "ph": ph_value,
            "ec": 1.5,
            "moisture": 35.0,
            "temperature": 25.0,
            "crop": "Tomato",
            "soil_type": "Clay",
        },
    )
    assert resp.status_code == 200
    body = resp.json()
    assert body["predicted_fertilizer"] == expected_fertilizer
    assert body["confidence"] < 0.55
    assert body["low_confidence"] is True
    assert any("below threshold" in w for w in body["warnings"])


def test_predict_low_confidence_clears_when_threshold_below_confidence(
    api_client: TestClient, monkeypatch: pytest.MonkeyPatch
) -> None:
    monkeypatch.setenv("LOW_CONFIDENCE_THRESHOLD", "0.25")
    resp = api_client.post(
        "/predict",
        headers={"X-API-KEY": "test-secret-key-123"},
        json={
            "ph": 4.8,
            "ec": 1.2,
            "moisture": 35.0,
            "temperature": 26.5,
            "crop": "Tomato",
        },
    )
    assert resp.status_code == 200
    body = resp.json()
    assert body["predicted_fertilizer"] == "Compost"
    assert body["confidence"] >= 0.25
    assert body["low_confidence"] is False
    assert not any("below threshold" in w for w in body["warnings"])


@pytest.mark.parametrize("bad_threshold", ["nan", "NaN", "inf", "-inf", "not-a-number"])
def test_low_confidence_threshold_non_finite_falls_back_to_default(
    api_client: TestClient,
    monkeypatch: pytest.MonkeyPatch,
    caplog: pytest.LogCaptureFixture,
    bad_threshold: str,
) -> None:
    monkeypatch.setenv("LOW_CONFIDENCE_THRESHOLD", bad_threshold)
    with caplog.at_level(logging.WARNING, logger="soilsense.ml"):
        info_resp = api_client.get("/model-info", headers={"X-API-KEY": "test-secret-key-123"})
        pred_resp = api_client.post(
            "/predict",
            headers={"X-API-KEY": "test-secret-key-123"},
            json={
                "ph": 4.8,
                "ec": 1.2,
                "moisture": 35.0,
                "temperature": 26.5,
                "crop": "Tomato",
            },
        )
    assert info_resp.status_code == 200
    assert info_resp.json()["low_confidence_threshold"] == pytest.approx(0.55)
    assert pred_resp.status_code == 200
    assert pred_resp.json()["low_confidence"] is True
    assert any("LOW_CONFIDENCE_THRESHOLD" in rec.message for rec in caplog.records)


@pytest.mark.parametrize(
    "bad_payload",
    [
        {"ph": -0.1, "ec": 1.0, "moisture": 30, "temperature": 25, "crop": "Tomato"},
        {"ph": 14.5, "ec": 1.0, "moisture": 30, "temperature": 25, "crop": "Tomato"},
        {"ph": 6.5, "ec": -0.5, "moisture": 30, "temperature": 25, "crop": "Tomato"},
        {"ph": 6.5, "ec": 31.0, "moisture": 30, "temperature": 25, "crop": "Tomato"},
        {"ph": 6.5, "ec": 1.0, "moisture": -1, "temperature": 25, "crop": "Tomato"},
        {"ph": 6.5, "ec": 1.0, "moisture": 105, "temperature": 25, "crop": "Tomato"},
        {"ph": 6.5, "ec": 1.0, "moisture": 30, "temperature": -11, "crop": "Tomato"},
        {"ph": 6.5, "ec": 1.0, "moisture": 30, "temperature": 65, "crop": "Tomato"},
        {"ph": 6.5, "ec": 1.0, "moisture": 30, "temperature": 25, "crop": "   "},
        {"ph": 6.5, "ec": 1.0, "moisture": 30, "temperature": 25, "crop": "Tomato", "soil_type": "Gravel"},
        {"ec": 1.0, "moisture": 30, "temperature": 25, "crop": "Tomato"},
    ],
)
def test_predict_invalid_inputs_return_422(
    api_client: TestClient, bad_payload: dict
) -> None:
    resp = api_client.post(
        "/predict",
        headers={"X-API-KEY": "test-secret-key-123"},
        json=bad_payload,
    )
    assert resp.status_code == 422
    body = resp.json()
    assert body["error"] == "validation_error"
    assert body["status_code"] == 422


def test_cors_disabled_by_default_no_wildcard(api_client: TestClient) -> None:
    resp = api_client.get("/health", headers={"Origin": "https://evil.example.com"})
    assert resp.status_code == 200
    assert "access-control-allow-origin" not in resp.headers


def test_cors_strips_wildcard_and_allows_explicit_origin(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    monkeypatch.setenv("ML_API_KEY", "test-secret-key-123")
    monkeypatch.setenv("CORS_ALLOWED_ORIGINS", "*, https://app.soilsense.test")
    monkeypatch.setenv("MODEL_PATH", "models/missing.joblib")
    monkeypatch.setenv("CROP_MODEL_PATH", "models/missing_crop.joblib")

    application = create_app()
    with TestClient(application) as client:
        allowed = client.get("/health", headers={"Origin": "https://app.soilsense.test"})
        assert allowed.headers.get("access-control-allow-origin") == "https://app.soilsense.test"

        disallowed = client.get("/health", headers={"Origin": "https://evil.example.com"})
        assert "access-control-allow-origin" not in disallowed.headers

    monkeypatch.setenv("CORS_ALLOWED_ORIGINS", "*")
    wildcard_only_app = create_app()
    with TestClient(wildcard_only_app) as client:
        resp = client.get("/health", headers={"Origin": "https://app.soilsense.test"})
        assert "access-control-allow-origin" not in resp.headers


def test_openapi_disabled_in_production_and_mentions_both_models(
    api_client: TestClient, monkeypatch: pytest.MonkeyPatch
) -> None:
    openapi_resp = api_client.get("/openapi.json")
    assert openapi_resp.status_code == 200
    info = openapi_resp.json()["info"]
    assert "Fertilizer" in info["title"]
    assert "Crop" in info["title"]
    assert "N-P-K" in info["description"]

    monkeypatch.setenv("ENVIRONMENT", "production")
    monkeypatch.setenv("MODEL_PATH", "models/missing.joblib")
    monkeypatch.setenv("CROP_MODEL_PATH", "models/missing_crop.joblib")
    prod_app = create_app()
    with TestClient(prod_app) as client:
        assert client.get("/docs").status_code == 404
        assert client.get("/redoc").status_code == 404
        assert client.get("/openapi.json").status_code == 404


def test_health_returns_503_unhealthy_when_fertilizer_model_missing(
    monkeypatch: pytest.MonkeyPatch, caplog: pytest.LogCaptureFixture
) -> None:
    monkeypatch.setenv("ML_API_KEY", "test-secret-key-123")
    monkeypatch.setenv("MODEL_PATH", "models/nonexistent_model.joblib")
    monkeypatch.setenv("CROP_MODEL_PATH", "models/nonexistent_crop.joblib")

    with caplog.at_level(logging.ERROR, logger="soilsense.ml"):
        application = create_app()
        with TestClient(application) as client:
            health_resp = client.get("/health")
            assert health_resp.status_code == 503
            body = health_resp.json()
            assert body["status"] == "unhealthy"
            assert body["model_loaded"] is False
            assert body["crop_model_loaded"] is False

            assert (
                client.get("/model-info", headers={"X-API-KEY": "test-secret-key-123"}).status_code
                == 503
            )
            assert (
                client.post(
                    "/predict",
                    headers={"X-API-KEY": "test-secret-key-123"},
                    json={"ph": 6.4, "ec": 1.2, "moisture": 35.0, "temperature": 26.5, "crop": "Tomato"},
                ).status_code
                == 503
            )

    assert any("fertilizer" in rec.message.lower() for rec in caplog.records)
    assert any("crop" in rec.message.lower() for rec in caplog.records)


def test_health_degraded_when_crop_model_missing(
    monkeypatch: pytest.MonkeyPatch, caplog: pytest.LogCaptureFixture
) -> None:
    monkeypatch.setenv("ML_API_KEY", "test-secret-key-123")
    monkeypatch.setenv("CROP_MODEL_PATH", "models/nonexistent_crop.joblib")
    monkeypatch.setenv("HEALTH_FAIL_ON_DEGRADED", "false")

    with caplog.at_level(logging.ERROR, logger="soilsense.ml"):
        application = create_app()
        with TestClient(application) as client:
            resp = client.get("/health")
            assert resp.status_code == 200
            body = resp.json()
            assert body["status"] == "degraded"
            assert body["model_loaded"] is True
            assert body["crop_model_loaded"] is False

            pred_resp = client.post(
                "/predict",
                headers={"X-API-KEY": "test-secret-key-123"},
                json={"ph": 4.8, "ec": 1.2, "moisture": 35.0, "temperature": 26.5, "crop": "Tomato"},
            )
            assert pred_resp.status_code == 200

            crop_resp = client.post(
                "/predict-crop",
                headers={"X-API-KEY": "test-secret-key-123"},
                json={"ph": 6.4, "climate_temperature": 23.8, "climate_humidity": 82.0, "climate_rainfall": 235.0},
            )
            assert crop_resp.status_code == 503

            monkeypatch.setenv("HEALTH_FAIL_ON_DEGRADED", "true")
            strict_resp = client.get("/health")
            assert strict_resp.status_code == 503
            assert strict_resp.json()["status"] == "degraded"

    assert any("crop" in rec.message.lower() for rec in caplog.records)


def test_startup_rejects_corrupt_model_and_malformed_metadata_atomically(
    monkeypatch: pytest.MonkeyPatch, tmp_path: Path
) -> None:
    monkeypatch.setenv("ML_API_KEY", "test-secret-key-123")
    monkeypatch.setenv("ALLOW_UNSAFE_MODEL_PATHS", "true")
    monkeypatch.setenv("CROP_MODEL_PATH", "models/nonexistent_crop.joblib")

    corrupt_model = tmp_path / "corrupt.joblib"
    corrupt_model.write_bytes(b"not-a-pickle")
    valid_meta = tmp_path / "meta.json"
    valid_meta.write_text((ML_SERVICE_DIR / "models" / "metadata.json").read_text(encoding="utf-8"), encoding="utf-8")

    monkeypatch.setenv("MODEL_PATH", str(corrupt_model))
    monkeypatch.setenv("METADATA_PATH", str(valid_meta))
    with TestClient(create_app()) as client:
        assert client.get("/health").status_code == 503
        assert client.app.state.model is None
        assert client.app.state.model_loaded is False

    # Valid model + malformed metadata missing required keys -> rollback app.state.model
    bad_meta = tmp_path / "bad_meta.json"
    bad_meta.write_text('{"model_version": "2.0.0"}', encoding="utf-8")
    monkeypatch.setenv("MODEL_PATH", str(DEFAULT_MODEL_PATH))
    monkeypatch.setenv("METADATA_PATH", str(bad_meta))
    with TestClient(create_app()) as client:
        assert client.get("/health").status_code == 503
        assert client.app.state.model is None
        assert client.app.state.model_loaded is False

    # Model missing predict_proba / classes_ -> rejected cleanly
    invalid_obj_path = tmp_path / "not_a_classifier.joblib"
    joblib.dump({"not": "a classifier"}, invalid_obj_path)
    monkeypatch.setenv("MODEL_PATH", str(invalid_obj_path))
    monkeypatch.setenv("METADATA_PATH", str(valid_meta))
    with TestClient(create_app()) as client:
        assert client.get("/health").status_code == 503
        assert client.app.state.model is None
        assert client.app.state.model_loaded is False


def test_startup_enforces_path_confinement_and_sha256_checksum(
    monkeypatch: pytest.MonkeyPatch, tmp_path: Path
) -> None:
    monkeypatch.setenv("ML_API_KEY", "test-secret-key-123")
    monkeypatch.setenv("ALLOW_UNSAFE_MODEL_PATHS", "false")
    monkeypatch.setenv("MODEL_PATH", str(tmp_path / "external.joblib"))
    monkeypatch.setenv("CROP_MODEL_PATH", "models/nonexistent_crop.joblib")

    with TestClient(create_app()) as client:
        resp = client.get("/health")
        assert resp.status_code == 503
        assert resp.json()["status"] == "unhealthy"
        assert client.app.state.model_loaded is False

    # SHA-256 mismatch against manifest must fail closed
    monkeypatch.delenv("MODEL_PATH", raising=False)
    monkeypatch.delenv("CROP_MODEL_PATH", raising=False)
    bad_checksums = tmp_path / "checksums.sha256"
    bad_checksums.write_text(
        ("0" * 64) + "  model.joblib\n" + ("f" * 64) + "  crop_model.joblib\n",
        encoding="utf-8",
    )
    monkeypatch.setattr(app_main, "CHECKSUMS_PATH", bad_checksums)
    with TestClient(create_app()) as client:
        resp = client.get("/health")
        assert resp.status_code == 503
        body = resp.json()
        assert body["status"] == "unhealthy"
        assert body["model_loaded"] is False
        assert body["crop_model_loaded"] is False


def test_unhandled_exception_returns_500_json_envelope(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    class BrokenModel:
        classes_ = ["Urea"]

        def predict_proba(self, _df: object) -> object:
            raise RuntimeError("secret-internal-stack-token")

    monkeypatch.setenv("ML_API_KEY", "test-secret-key-123")
    monkeypatch.setenv("CROP_MODEL_PATH", "models/nonexistent_crop.joblib")
    application = create_app()
    with TestClient(application, raise_server_exceptions=False) as client:
        client.app.state.model = BrokenModel()
        resp = client.post(
            "/predict",
            headers={"X-API-KEY": "test-secret-key-123"},
            json={
                "ph": 6.4,
                "ec": 1.2,
                "moisture": 35.0,
                "temperature": 26.5,
                "crop": "Tomato",
            },
        )
    assert resp.status_code == 500
    body = resp.json()
    assert body["error"] == "internal_server_error"
    assert body["status_code"] == 500
    assert "secret-internal-stack-token" not in str(body)
