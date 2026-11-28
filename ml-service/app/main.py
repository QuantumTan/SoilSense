"""FastAPI inference service for SoilSense fertilizer and N-P-K-free crop classification."""

from __future__ import annotations

import hashlib
import hmac
import json
import logging
import math
import os
from contextlib import asynccontextmanager
from pathlib import Path
from typing import Any

import joblib
import numpy as np
import pandas as pd
from dotenv import load_dotenv
from fastapi import Depends, FastAPI, HTTPException, Request, Security, status
from fastapi.encoders import jsonable_encoder
from fastapi.exceptions import RequestValidationError
from fastapi.middleware.cors import CORSMiddleware
from fastapi.responses import JSONResponse
from fastapi.security import APIKeyHeader
from sklearn.compose import ColumnTransformer
from sklearn.impute import SimpleImputer
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import OneHotEncoder, StandardScaler
from starlette.exceptions import HTTPException as StarletteHTTPException

from app.schemas import (
    CropModelInfoResponse,
    CropPredictRequest,
    CropPredictResponse,
    CropTopPrediction,
    ErrorResponse,
    HealthResponse,
    ModelInfoResponse,
    PredictRequest,
    PredictResponse,
    TopPrediction,
)

logger = logging.getLogger("soilsense.ml")

SERVICE_ROOT = Path(__file__).resolve().parent.parent
load_dotenv(SERVICE_ROOT / ".env", override=False)
MODELS_DIR = (SERVICE_ROOT / "models").resolve()
DEFAULT_MODEL_PATH = MODELS_DIR / "model.joblib"
DEFAULT_METADATA_PATH = MODELS_DIR / "metadata.json"
DEFAULT_CROP_MODEL_PATH = MODELS_DIR / "crop_model.joblib"
DEFAULT_CROP_METADATA_PATH = MODELS_DIR / "crop_metadata.json"
DEFAULT_CHECKSUMS_PATH = MODELS_DIR / "checksums.sha256"
CHECKSUMS_PATH = DEFAULT_CHECKSUMS_PATH
DEFAULT_LOW_CONFIDENCE_THRESHOLD = 0.55

REQUIRED_FERTILIZER_METADATA_KEYS: tuple[str, ...] = (
    "model_version",
    "selected_model",
    "task",
    "features",
    "classes",
    "trained_at_utc",
    "sklearn_version",
    "test_metrics",
)

REQUIRED_CROP_METADATA_KEYS: tuple[str, ...] = (
    "model_version",
    "selected_model",
    "task",
    "features",
    "classes",
    "trained_at_utc",
    "sklearn_version",
    "test_evaluation",
)

CROP_TRAINING_BOUNDS: dict[str, tuple[float, float, str]] = {
    "ph": (3.5, 9.95, "pH"),
    "temperature": (8.8, 43.7, "°C"),
    "humidity": (14.2, 100.0, "%"),
    "rainfall": (20.2, 298.6, "mm"),
}

TRAINING_CROP_ALIASES: dict[str, str] = {
    "sweet corn": "Maize",
    "corn": "Maize",
    "maize": "Maize",
    "cotton": "Cotton",
    "potato": "Potato",
    "rice": "Rice",
    "sugarcane": "Sugarcane",
    "tomato": "Tomato",
    "wheat": "Wheat",
}

TRAINING_NUMERIC_BOUNDS: dict[str, tuple[float, float, str]] = {
    "Soil_pH": (4.5, 8.5, "pH"),
    "Electrical_Conductivity": (0.1, 3.0, "dS/m"),
    "Soil_Moisture": (10.0, 60.0, "%"),
    "Temperature": (10.0, 40.0, "°C"),
}

api_key_header = APIKeyHeader(name="X-API-KEY", auto_error=False)


class _FastSingleRowPredictor:
    """Pre-extracted single-row predictor avoiding per-request pandas.DataFrame overhead."""

    def __init__(
        self,
        features: list[str],
        numeric_cols: list[str],
        numeric_fill: np.ndarray,
        numeric_mean: np.ndarray,
        numeric_scale: np.ndarray,
        categorical_cols: list[str],
        categorical_fill: list[str],
        categorical_maps: list[dict[str, int]],
        total_dim: int,
        classifier: Any,
        classes: tuple[str, ...],
    ) -> None:
        self.features = features
        self.numeric_cols = numeric_cols
        self.numeric_fill = numeric_fill
        self.numeric_mean = numeric_mean
        self.numeric_scale = numeric_scale
        self.categorical_cols = categorical_cols
        self.categorical_fill = categorical_fill
        self.categorical_maps = categorical_maps
        self.total_dim = total_dim
        self.classifier = classifier
        self.classes = classes

    def predict_proba_row(self, row: dict[str, Any]) -> np.ndarray:
        x = np.zeros((1, self.total_dim), dtype=np.float64)
        for idx, col in enumerate(self.numeric_cols):
            raw_val = row.get(col)
            val = float(self.numeric_fill[idx]) if raw_val is None else float(raw_val)
            if not math.isfinite(val):
                val = float(self.numeric_fill[idx])
            x[0, idx] = (val - self.numeric_mean[idx]) / self.numeric_scale[idx]

        for idx, col in enumerate(self.categorical_cols):
            raw_cat = row.get(col)
            cat_str = self.categorical_fill[idx] if raw_cat is None else str(raw_cat)
            col_idx = self.categorical_maps[idx].get(cat_str)
            if col_idx is not None:
                x[0, col_idx] = 1.0

        return self.classifier.predict_proba(x)[0]


def _is_truthy_env(env_var: str, default: bool = False) -> bool:
    raw = os.environ.get(env_var)
    if raw is None:
        return default
    return raw.strip().lower() in {"1", "true", "yes", "on"}


def _resolve_path(env_var: str, default_path: Path) -> Path:
    raw = os.environ.get(env_var, "").strip()
    candidate = default_path if not raw else Path(raw)
    if not candidate.is_absolute():
        candidate = SERVICE_ROOT / candidate
    resolved = candidate.resolve()
    if not _is_truthy_env("ALLOW_UNSAFE_MODEL_PATHS", default=False):
        if not resolved.is_relative_to(MODELS_DIR):
            raise ValueError(
                f"{env_var} resolved path '{resolved}' is outside confined models directory '{MODELS_DIR}'. "
                "Set ALLOW_UNSAFE_MODEL_PATHS=true to permit external paths."
            )
    return resolved


def _load_checksum_manifest(checksums_path: Path) -> dict[str, str]:
    if not checksums_path.exists():
        raise FileNotFoundError(f"Model checksum manifest not found: {checksums_path}")
    manifest: dict[str, str] = {}
    for line_no, line in enumerate(checksums_path.read_text(encoding="utf-8").splitlines(), start=1):
        stripped = line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        parts = stripped.split(maxsplit=1)
        if len(parts) != 2:
            raise ValueError(f"Invalid checksum manifest entry at line {line_no} in {checksums_path}")
        digest = parts[0].lower()
        filename = parts[1].lstrip("*").strip()
        if len(digest) != 64 or any(c not in "0123456789abcdef" for c in digest):
            raise ValueError(f"Invalid SHA-256 digest at line {line_no} in {checksums_path}")
        manifest[Path(filename).name] = digest
    return manifest


def _sha256_file(path: Path) -> str:
    hasher = hashlib.sha256()
    with path.open("rb") as fh:
        while chunk := fh.read(65536):
            hasher.update(chunk)
    return hasher.hexdigest().lower()


def _verify_artifact_checksum(artifact_path: Path, checksums_path: Path) -> None:
    is_in_models_dir = artifact_path.resolve().is_relative_to(MODELS_DIR)
    allow_unsafe = _is_truthy_env("ALLOW_UNSAFE_MODEL_PATHS", default=False)
    has_explicit_manifest = bool(os.environ.get("MODEL_CHECKSUMS_PATH", "").strip())

    if not is_in_models_dir and allow_unsafe and not has_explicit_manifest:
        logger.warning(
            "Skipping SHA-256 checksum check for custom external model path %s (ALLOW_UNSAFE_MODEL_PATHS=true)",
            artifact_path,
        )
        return

    manifest = _load_checksum_manifest(checksums_path)
    expected = manifest.get(artifact_path.name)
    if expected is None:
        raise ValueError(
            f"Artifact '{artifact_path.name}' is not listed in checksum manifest {checksums_path}"
        )
    actual = _sha256_file(artifact_path)
    if not hmac.compare_digest(actual, expected):
        raise ValueError(
            f"SHA-256 checksum mismatch for {artifact_path.name}: expected {expected}, got {actual}"
        )


def _validate_loaded_artifacts(
    model: Any,
    metadata: Any,
    *,
    required_keys: tuple[str, ...],
    metrics_key: str,
    artifact_label: str,
) -> dict[str, Any]:
    if model is None or not callable(getattr(model, "predict_proba", None)):
        raise ValueError(f"{artifact_label} model does not expose a callable predict_proba method.")
    classes = getattr(model, "classes_", None)
    if classes is None or len(classes) == 0:
        raise ValueError(f"{artifact_label} model does not expose non-empty classes_.")

    if not isinstance(metadata, dict):
        raise ValueError(f"{artifact_label} metadata must be a JSON object.")
    missing = [key for key in required_keys if key not in metadata]
    if missing:
        raise ValueError(f"{artifact_label} metadata missing required keys: {missing}")

    for str_key in ("model_version", "selected_model", "task", "trained_at_utc", "sklearn_version"):
        if not isinstance(metadata[str_key], str) or not metadata[str_key].strip():
            raise ValueError(f"{artifact_label} metadata '{str_key}' must be a non-empty string.")

    features = metadata["features"]
    if not isinstance(features, list) or not features or not all(isinstance(f, str) and f for f in features):
        raise ValueError(f"{artifact_label} metadata 'features' must be a non-empty list of strings.")

    meta_classes = metadata["classes"]
    if not isinstance(meta_classes, list) or not meta_classes:
        raise ValueError(f"{artifact_label} metadata 'classes' must be a non-empty list.")

    metrics = metadata[metrics_key]
    if not isinstance(metrics, dict) or "accuracy" not in metrics:
        raise ValueError(f"{artifact_label} metadata '{metrics_key}' must contain 'accuracy'.")
    accuracy = metrics["accuracy"]
    if not isinstance(accuracy, (int, float)) or isinstance(accuracy, bool) or not math.isfinite(float(accuracy)):
        raise ValueError(f"{artifact_label} metadata '{metrics_key}.accuracy' must be a finite number.")

    return metadata


def _build_fast_predictor(pipeline: Any, features: list[str]) -> _FastSingleRowPredictor | None:
    """Compile a fast NumPy predictor for standard ColumnTransformer pipelines."""
    if not isinstance(pipeline, Pipeline) or list(pipeline.named_steps.keys()) != ["preprocessor", "classifier"]:
        return None
    preprocessor = pipeline.named_steps["preprocessor"]
    classifier = pipeline.named_steps["classifier"]
    if not isinstance(preprocessor, ColumnTransformer) or preprocessor.remainder != "drop":
        return None
    if hasattr(classifier, "feature_names_in_"):
        return None

    transformers = getattr(preprocessor, "transformers_", None)
    if not transformers:
        return None

    numeric_cols: list[str] = []
    numeric_fill: np.ndarray | None = None
    numeric_mean: np.ndarray | None = None
    numeric_scale: np.ndarray | None = None
    categorical_cols: list[str] = []
    categorical_fill: list[str] = []
    categorical_maps: list[dict[str, int]] = []
    offset = 0

    for name, trans, cols in transformers:
        if trans == "drop" or not cols:
            continue
        if (
            name == "num"
            and not numeric_cols
            and isinstance(trans, Pipeline)
            and list(trans.named_steps.keys()) == ["imputer", "scaler"]
        ):
            imputer = trans.named_steps["imputer"]
            scaler = trans.named_steps["scaler"]
            if not isinstance(imputer, SimpleImputer) or not isinstance(scaler, StandardScaler):
                return None
            if not scaler.with_mean or not scaler.with_std:
                return None
            numeric_cols = list(cols)
            numeric_fill = np.asarray(imputer.statistics_, dtype=np.float64)
            numeric_mean = np.asarray(scaler.mean_, dtype=np.float64)
            numeric_scale = np.asarray(scaler.scale_, dtype=np.float64)
            offset += len(numeric_cols)
        elif (
            name == "cat"
            and not categorical_cols
            and numeric_cols
            and isinstance(trans, Pipeline)
            and list(trans.named_steps.keys()) == ["imputer", "encoder"]
        ):
            imputer = trans.named_steps["imputer"]
            encoder = trans.named_steps["encoder"]
            if not isinstance(imputer, SimpleImputer) or not isinstance(encoder, OneHotEncoder):
                return None
            if encoder.handle_unknown != "ignore":
                return None
            categorical_cols = list(cols)
            categorical_fill = [str(v) for v in imputer.statistics_]
            for cats in encoder.categories_:
                cat_map = {str(val): offset + idx for idx, val in enumerate(cats)}
                categorical_maps.append(cat_map)
                offset += len(cats)
        else:
            return None

    if not numeric_cols or numeric_fill is None or numeric_mean is None or numeric_scale is None:
        return None

    predictor = _FastSingleRowPredictor(
        features=list(features),
        numeric_cols=numeric_cols,
        numeric_fill=numeric_fill,
        numeric_mean=numeric_mean,
        numeric_scale=numeric_scale,
        categorical_cols=categorical_cols,
        categorical_fill=categorical_fill,
        categorical_maps=categorical_maps,
        total_dim=offset,
        classifier=classifier,
        classes=tuple(str(c) for c in pipeline.classes_),
    )

    probe: dict[str, Any] = {col: float(numeric_fill[idx]) for idx, col in enumerate(numeric_cols)}
    for idx, col in enumerate(categorical_cols):
        probe[col] = categorical_fill[idx]
    expected_probs = pipeline.predict_proba(pd.DataFrame([probe], columns=features))[0]
    fast_probs = predictor.predict_proba_row(probe)
    if not np.allclose(expected_probs, fast_probs, atol=1e-12, rtol=0.0):
        logger.warning("Fast single-row predictor diverged from sklearn Pipeline; falling back to DataFrame path.")
        return None
    return predictor


def _load_model_bundle(
    *,
    label: str,
    model_env: str,
    default_model_path: Path,
    metadata_env: str,
    default_metadata_path: Path,
    required_metadata_keys: tuple[str, ...],
    metrics_key: str,
) -> tuple[Any, dict[str, Any], _FastSingleRowPredictor | None, tuple[str, ...]]:
    model_path = _resolve_path(model_env, default_model_path)
    metadata_path = _resolve_path(metadata_env, default_metadata_path)
    checksums_path = _resolve_path("MODEL_CHECKSUMS_PATH", CHECKSUMS_PATH)

    if not model_path.exists():
        raise FileNotFoundError(f"{label} model artifact not found: {model_path}")
    if not metadata_path.exists():
        raise FileNotFoundError(f"{label} metadata artifact not found: {metadata_path}")

    _verify_artifact_checksum(model_path, checksums_path)

    loaded_model = joblib.load(model_path)
    loaded_metadata = json.loads(metadata_path.read_text(encoding="utf-8"))
    validated_meta = _validate_loaded_artifacts(
        loaded_model,
        loaded_metadata,
        required_keys=required_metadata_keys,
        metrics_key=metrics_key,
        artifact_label=label,
    )
    fast_predictor = _build_fast_predictor(loaded_model, validated_meta["features"])
    classes = tuple(str(c) for c in loaded_model.classes_)
    return loaded_model, validated_meta, fast_predictor, classes


def _get_low_confidence_threshold() -> float:
    raw = os.environ.get("LOW_CONFIDENCE_THRESHOLD", str(DEFAULT_LOW_CONFIDENCE_THRESHOLD)).strip()
    if not raw:
        return DEFAULT_LOW_CONFIDENCE_THRESHOLD
    try:
        val = float(raw)
    except ValueError:
        logger.warning(
            "Invalid LOW_CONFIDENCE_THRESHOLD=%r; falling back to %.2f",
            raw,
            DEFAULT_LOW_CONFIDENCE_THRESHOLD,
        )
        return DEFAULT_LOW_CONFIDENCE_THRESHOLD
    if not math.isfinite(val):
        logger.warning(
            "Non-finite LOW_CONFIDENCE_THRESHOLD=%r; falling back to %.2f",
            raw,
            DEFAULT_LOW_CONFIDENCE_THRESHOLD,
        )
        return DEFAULT_LOW_CONFIDENCE_THRESHOLD
    return min(max(val, 0.0), 1.0)


def _get_cors_origins() -> list[str]:
    raw = os.environ.get("CORS_ALLOWED_ORIGINS", "").strip()
    if not raw:
        return []
    return [origin.strip() for origin in raw.split(",") if origin.strip() and origin.strip() != "*"]


def verify_api_key(provided_key: str | None = Security(api_key_header)) -> str:
    """Fail-closed X-API-KEY check using constant-time comparison."""
    expected_key = os.environ.get("ML_API_KEY", "").strip()
    if not expected_key:
        raise HTTPException(
            status_code=status.HTTP_503_SERVICE_UNAVAILABLE,
            detail="ML_API_KEY is not configured on the server.",
        )
    if not provided_key or not hmac.compare_digest(provided_key, expected_key):
        raise HTTPException(
            status_code=status.HTTP_401_UNAUTHORIZED,
            detail="Invalid or missing X-API-KEY header.",
        )
    return provided_key


def _normalize_crop(crop_raw: str, known_crops: set[str]) -> tuple[str, str | None, list[str]]:
    """Normalize SoilSense crop names to Kaggle training vocabulary where applicable."""
    warnings: list[str] = []
    cleaned = crop_raw.strip()
    alias = TRAINING_CROP_ALIASES.get(cleaned.lower())

    if alias is not None:
        mapped_from = cleaned if cleaned != alias else None
        return alias, mapped_from, warnings

    if cleaned not in known_crops:
        known_list = ", ".join(sorted(known_crops))
        warnings.append(
            f"Crop '{cleaned}' is outside training categories ({known_list}); "
            "prediction relies on 4-sensor soil features."
        )
    return cleaned, None, warnings


def _collect_range_warnings(
    row: dict[str, Any],
    bounds: dict[str, tuple[float, float, str]] = TRAINING_NUMERIC_BOUNDS,
    domain_label: str = "synthetic training",
) -> list[str]:
    """Flag inputs that are agronomically valid but outside the training domain."""
    warnings: list[str] = []
    for col, (low, high, unit) in bounds.items():
        val = float(row[col])
        if val < low or val > high:
            warnings.append(
                f"{col}={val:.2f} {unit} is outside {domain_label} range [{low:.2f}, {high:.2f}] {unit}."
            )
    return warnings


def _predict_probabilities(
    *,
    model: Any,
    model_ref: Any,
    fast_predictor: _FastSingleRowPredictor | None,
    feature_row: dict[str, Any],
    feature_names: list[str],
) -> tuple[np.ndarray, tuple[str, ...]]:
    if fast_predictor is not None and model_ref is model:
        return fast_predictor.predict_proba_row(feature_row), fast_predictor.classes
    input_df = pd.DataFrame([feature_row], columns=feature_names)
    probs = model.predict_proba(input_df)[0]
    classes = tuple(str(c) for c in model.classes_)
    return probs, classes


@asynccontextmanager
async def lifespan(app: FastAPI):
    """Load and verify fertilizer and crop pipelines and metadata once at startup."""
    app.state.model = None
    app.state.metadata = None
    app.state.model_fast = None
    app.state.model_ref = None
    app.state.model_loaded = False
    app.state.crop_model = None
    app.state.crop_metadata = None
    app.state.crop_model_fast = None
    app.state.crop_model_ref = None
    app.state.crop_model_loaded = False

    try:
        fert_model, fert_meta, fert_fast, _ = _load_model_bundle(
            label="Fertilizer",
            model_env="MODEL_PATH",
            default_model_path=DEFAULT_MODEL_PATH,
            metadata_env="METADATA_PATH",
            default_metadata_path=DEFAULT_METADATA_PATH,
            required_metadata_keys=REQUIRED_FERTILIZER_METADATA_KEYS,
            metrics_key="test_metrics",
        )
        app.state.model = fert_model
        app.state.metadata = fert_meta
        app.state.model_fast = fert_fast
        app.state.model_ref = fert_model
        app.state.model_loaded = True
        logger.info("Loaded fertilizer model %s", fert_meta["selected_model"])
    except Exception:
        logger.exception("Failed to load fertilizer ML artifacts at startup")

    try:
        crop_model, crop_meta, crop_fast, _ = _load_model_bundle(
            label="Crop",
            model_env="CROP_MODEL_PATH",
            default_model_path=DEFAULT_CROP_MODEL_PATH,
            metadata_env="CROP_METADATA_PATH",
            default_metadata_path=DEFAULT_CROP_METADATA_PATH,
            required_metadata_keys=REQUIRED_CROP_METADATA_KEYS,
            metrics_key="test_evaluation",
        )
        app.state.crop_model = crop_model
        app.state.crop_metadata = crop_meta
        app.state.crop_model_fast = crop_fast
        app.state.crop_model_ref = crop_model
        app.state.crop_model_loaded = True
        logger.info("Loaded crop model %s", crop_meta["selected_model"])
    except Exception:
        logger.exception("Failed to load crop ML artifacts at startup")

    yield

    app.state.model = None
    app.state.metadata = None
    app.state.model_fast = None
    app.state.model_ref = None
    app.state.model_loaded = False
    app.state.crop_model = None
    app.state.crop_metadata = None
    app.state.crop_model_fast = None
    app.state.crop_model_ref = None
    app.state.crop_model_loaded = False


def create_app() -> FastAPI:
    """Create and configure the SoilSense ML FastAPI application."""
    is_prod = os.environ.get("ENVIRONMENT", "").strip().lower() == "production"
    application = FastAPI(
        title="SoilSense Fertilizer & Crop Classification Service",
        version="2.0.0",
        description=(
            "Classifies recommended fertilizer type (WHAT fertilizer, never kg/ha dosage) "
            "from SoilSense 6-feature (4-sensor + crop/soil type, no N-P-K) inputs, and "
            "predicts Top-3 suitable crops from soil pH and seasonal climate without N-P-K."
        ),
        docs_url=None if is_prod else "/docs",
        redoc_url=None if is_prod else "/redoc",
        openapi_url=None if is_prod else "/openapi.json",
        lifespan=lifespan,
    )

    cors_origins = _get_cors_origins()
    if cors_origins:
        application.add_middleware(
            CORSMiddleware,
            allow_origins=cors_origins,
            allow_credentials=False,
            allow_methods=["GET", "POST"],
            allow_headers=["Content-Type", "X-API-KEY"],
        )

    @application.exception_handler(RequestValidationError)
    async def validation_exception_handler(
        request: Request, exc: RequestValidationError
    ) -> JSONResponse:
        status_code = getattr(status, "HTTP_422_UNPROCESSABLE_CONTENT", 422)
        payload = ErrorResponse(
            error="validation_error",
            detail=jsonable_encoder(exc.errors()),
            status_code=status_code,
        )
        return JSONResponse(
            status_code=status_code,
            content=payload.model_dump(),
        )

    @application.exception_handler(StarletteHTTPException)
    async def http_exception_handler(
        request: Request, exc: StarletteHTTPException
    ) -> JSONResponse:
        payload = ErrorResponse(
            error="http_error",
            detail=exc.detail,
            status_code=exc.status_code,
        )
        return JSONResponse(status_code=exc.status_code, content=payload.model_dump())

    @application.exception_handler(Exception)
    async def unhandled_exception_handler(request: Request, exc: Exception) -> JSONResponse:
        logger.exception("Unhandled error during %s %s", request.method, request.url.path)
        payload = ErrorResponse(
            error="internal_server_error",
            detail="An unexpected internal error occurred.",
            status_code=status.HTTP_500_INTERNAL_SERVER_ERROR,
        )
        return JSONResponse(
            status_code=status.HTTP_500_INTERNAL_SERVER_ERROR,
            content=payload.model_dump(),
        )

    @application.get("/health", response_model=HealthResponse, tags=["Health"])
    def health(request: Request) -> HealthResponse | JSONResponse:
        loaded = bool(getattr(request.app.state, "model_loaded", False))
        metadata = getattr(request.app.state, "metadata", None) or {}
        crop_loaded = bool(getattr(request.app.state, "crop_model_loaded", False))
        crop_metadata = getattr(request.app.state, "crop_metadata", None) or {}

        if not loaded:
            health_status = "unhealthy"
            http_status = status.HTTP_503_SERVICE_UNAVAILABLE
        elif not crop_loaded:
            health_status = "degraded"
            http_status = (
                status.HTTP_503_SERVICE_UNAVAILABLE
                if _is_truthy_env("HEALTH_FAIL_ON_DEGRADED", default=False)
                else status.HTTP_200_OK
            )
        else:
            health_status = "ok"
            http_status = status.HTTP_200_OK

        payload = HealthResponse(
            status=health_status,
            model_loaded=loaded,
            model_version=metadata.get("model_version") if loaded else None,
            crop_model_loaded=crop_loaded,
            crop_model_version=crop_metadata.get("model_version") if crop_loaded else None,
        )
        if http_status != status.HTTP_200_OK:
            return JSONResponse(status_code=http_status, content=payload.model_dump())
        return payload

    @application.get(
        "/model-info",
        response_model=ModelInfoResponse,
        dependencies=[Depends(verify_api_key)],
        tags=["Model"],
    )
    def model_info(request: Request) -> ModelInfoResponse:
        if not getattr(request.app.state, "model_loaded", False):
            raise HTTPException(
                status_code=status.HTTP_503_SERVICE_UNAVAILABLE,
                detail="Model artifacts are not loaded.",
            )
        meta: dict[str, Any] = request.app.state.metadata
        test_metrics = meta.get("test_metrics", {})
        ablation = meta.get("ablation_6_vs_19", {})
        return ModelInfoResponse(
            model_version=meta["model_version"],
            best_model=meta["selected_model"],
            task=meta["task"],
            features=meta["features"],
            classes=meta["classes"],
            metrics={
                "cv_6_features": ablation.get("cv_6_features", {}),
                "cv_19_features": ablation.get("cv_19_features", {}),
                "test_accuracy": test_metrics.get("accuracy"),
                "test_macro_f1": test_metrics.get("macro_f1"),
                "test_weighted_f1": test_metrics.get("weighted_f1"),
            },
            dataset_name="fertilizer_recommendation.csv",
            trained_at_utc=meta["trained_at_utc"],
            sklearn_version=meta["sklearn_version"],
            low_confidence_threshold=_get_low_confidence_threshold(),
            synthetic_dataset_notes=meta.get("synthetic_dataset_notes", {}),
        )

    @application.post(
        "/predict",
        response_model=PredictResponse,
        dependencies=[Depends(verify_api_key)],
        tags=["Inference"],
    )
    def predict(payload: PredictRequest, request: Request) -> PredictResponse:
        if not getattr(request.app.state, "model_loaded", False):
            raise HTTPException(
                status_code=status.HTTP_503_SERVICE_UNAVAILABLE,
                detail="Model artifacts are not loaded.",
            )

        model = request.app.state.model
        meta: dict[str, Any] = request.app.state.metadata
        known_crops = set(
            meta.get("known_training_categories", {}).get(
                "Crop_Type",
                ["Cotton", "Maize", "Potato", "Rice", "Sugarcane", "Tomato", "Wheat"],
            )
        )

        normalized_crop, crop_mapped_from, crop_warnings = _normalize_crop(
            payload.crop, known_crops
        )

        feature_row = {
            "Soil_pH": payload.ph,
            "Electrical_Conductivity": payload.ec,
            "Soil_Moisture": payload.moisture,
            "Temperature": payload.temperature,
            "Crop_Type": normalized_crop,
            "Soil_Type": payload.soil_type,
        }

        warnings = crop_warnings + _collect_range_warnings(feature_row)
        probs, classes = _predict_probabilities(
            model=model,
            model_ref=getattr(request.app.state, "model_ref", None),
            fast_predictor=getattr(request.app.state, "model_fast", None),
            feature_row=feature_row,
            feature_names=meta["features"],
        )
        top_indices = np.argsort(probs)[::-1][:3]
        top_predictions = [
            TopPrediction(
                fertilizer=classes[idx],
                probability=round(float(probs[idx]), 6),
            )
            for idx in top_indices
        ]

        predicted_fertilizer = top_predictions[0].fertilizer
        confidence = top_predictions[0].probability
        threshold = _get_low_confidence_threshold()
        low_confidence = confidence < threshold

        if low_confidence:
            warnings.append(
                f"Top prediction confidence ({confidence:.2f}) is below threshold ({threshold:.2f})."
            )

        return PredictResponse(
            predicted_fertilizer=predicted_fertilizer,
            confidence=confidence,
            low_confidence=low_confidence,
            top_predictions=top_predictions,
            model_version=meta["model_version"],
            crop_mapped_from=crop_mapped_from,
            warnings=warnings,
        )

    @application.get(
        "/crop-model-info",
        response_model=CropModelInfoResponse,
        dependencies=[Depends(verify_api_key)],
        tags=["Crop Model"],
    )
    def crop_model_info(request: Request) -> CropModelInfoResponse:
        if not getattr(request.app.state, "crop_model_loaded", False):
            raise HTTPException(
                status_code=status.HTTP_503_SERVICE_UNAVAILABLE,
                detail="Crop model artifacts are not loaded.",
            )
        meta: dict[str, Any] = request.app.state.crop_metadata
        test_eval = meta.get("test_evaluation", {})
        ablation = meta.get("ablation_comparison", {})
        return CropModelInfoResponse(
            model_version=meta["model_version"],
            best_model=meta["selected_model"],
            task=meta["task"],
            features=meta["features"],
            excluded_features=meta.get("excluded_features", ["N", "P", "K"]),
            classes=meta["classes"],
            metrics={
                "cv_4_features_no_npk": ablation.get("production_4_features", {}),
                "cv_7_features_with_npk": ablation.get("all_7_features_with_npk", {}),
                "test_accuracy": test_eval.get("accuracy"),
                "test_top3_accuracy": test_eval.get("top3_accuracy"),
                "test_macro_f1": test_eval.get("macro_f1"),
            },
            dataset_name="crop_recommendation.csv",
            trained_at_utc=meta["trained_at_utc"],
            sklearn_version=meta["sklearn_version"],
            low_confidence_threshold=_get_low_confidence_threshold(),
            dataset_notes=meta.get("dataset_notes", {}),
        )

    @application.post(
        "/predict-crop",
        response_model=CropPredictResponse,
        dependencies=[Depends(verify_api_key)],
        tags=["Inference"],
    )
    def predict_crop(payload: CropPredictRequest, request: Request) -> CropPredictResponse:
        if not getattr(request.app.state, "crop_model_loaded", False):
            raise HTTPException(
                status_code=status.HTTP_503_SERVICE_UNAVAILABLE,
                detail="Crop model artifacts are not loaded.",
            )

        crop_model = request.app.state.crop_model
        meta: dict[str, Any] = request.app.state.crop_metadata
        display_labels: dict[str, str] = meta.get("class_display_labels", {})

        feature_row = {
            "ph": payload.ph,
            "temperature": payload.climate_temperature,
            "humidity": payload.climate_humidity,
            "rainfall": payload.climate_rainfall,
        }
        warnings = _collect_range_warnings(
            feature_row,
            bounds=CROP_TRAINING_BOUNDS,
            domain_label="crop training",
        )

        probs, classes = _predict_probabilities(
            model=crop_model,
            model_ref=getattr(request.app.state, "crop_model_ref", None),
            fast_predictor=getattr(request.app.state, "crop_model_fast", None),
            feature_row=feature_row,
            feature_names=meta["features"],
        )
        top_indices = np.argsort(probs)[::-1][:3]
        top_predictions = [
            CropTopPrediction(
                crop=classes[idx],
                display_name=display_labels.get(classes[idx], classes[idx].title()),
                probability=round(float(probs[idx]), 6),
            )
            for idx in top_indices
        ]

        predicted_crop = top_predictions[0].crop
        predicted_crop_display = top_predictions[0].display_name
        confidence = top_predictions[0].probability
        threshold = _get_low_confidence_threshold()
        low_confidence = confidence < threshold

        if low_confidence:
            warnings.append(
                f"Top crop prediction confidence ({confidence:.2f}) is below threshold ({threshold:.2f})."
            )

        return CropPredictResponse(
            predicted_crop=predicted_crop,
            predicted_crop_display=predicted_crop_display,
            confidence=confidence,
            low_confidence=low_confidence,
            top_predictions=top_predictions,
            model_version=meta["model_version"],
            warnings=warnings,
        )

    return application


app = create_app()
