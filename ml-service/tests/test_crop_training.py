"""Tests for SoilSense N-P-K-free crop training pipeline and dataset cleaning."""

from __future__ import annotations

import json
import sys
from pathlib import Path

import numpy as np
import pandas as pd
import pytest

ML_SERVICE_DIR = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ML_SERVICE_DIR))

from training.train_crop import (
    ABLATION_FEATURES_7,
    EXCLUDED_NPK_FEATURES_3,
    PRODUCTION_FEATURES_4,
    clean_dataset,
    resolve_crop_data_path,
    train_and_export,
)


def test_clean_dataset_drops_whitespace_labels_corrupted_strings_and_bad_bounds() -> None:
    raw_df = pd.DataFrame(
        [
            # Valid rows
            {"N": 90, "P": 42, "K": 43, "ph": 6.4, "temperature": 23.8, "humidity": 82.0, "rainfall": 235.0, "label": " Rice "},
            {"N": 90, "P": 42, "K": 43, "ph": 6.4, "temperature": 23.8, "humidity": 82.0, "rainfall": 235.0, "label": "rice"},  # duplicate after strip/lower
            {"N": 20, "P": 40, "K": 20, "ph": 6.7, "temperature": 28.5, "humidity": 85.0, "rainfall": 48.0, "label": "Mungbean"},
            # Whitespace-only and null labels -> must be dropped, never kept as '' or 'nan'
            {"N": 30, "P": 30, "K": 30, "ph": 6.5, "temperature": 26.0, "humidity": 75.0, "rainfall": 100.0, "label": "   "},
            {"N": 30, "P": 30, "K": 30, "ph": 6.5, "temperature": 26.0, "humidity": 75.0, "rainfall": 100.0, "label": None},
            # Non-numeric corrupted feature string -> must be dropped, not median-imputed
            {"N": 30, "P": 30, "K": 30, "ph": "invalid-ph", "temperature": 26.0, "humidity": 75.0, "rainfall": 100.0, "label": "maize"},
            {"N": 30, "P": 30, "K": 30, "ph": 6.2, "temperature": 26.0, "humidity": 75.0, "rainfall": "corrupt", "label": "maize"},
            # Out of agronomic bounds -> dropped
            {"N": 30, "P": 30, "K": 30, "ph": 14.5, "temperature": 26.0, "humidity": 75.0, "rainfall": 100.0, "label": "cotton"},
            {"N": 30, "P": 30, "K": 30, "ph": 6.5, "temperature": 26.0, "humidity": 105.0, "rainfall": 100.0, "label": "cotton"},
            # Genuine missing numeric cell (empty string) -> kept as NaN for pipeline median imputer
            {"N": 40, "P": 40, "K": 40, "ph": "", "temperature": 25.0, "humidity": 70.0, "rainfall": 110.0, "label": "banana"},
        ]
    )

    cleaned, summary = clean_dataset(raw_df)

    assert cleaned["label"].tolist() == ["rice", "mungbean", "banana"]
    assert "" not in cleaned["label"].tolist()
    assert "nan" not in cleaned["label"].tolist()
    assert summary["rows_raw"] == 10
    assert summary["null_target_rows_dropped"] == 2
    assert summary["out_of_range_rows_dropped"] == 4
    assert summary["exact_duplicates_dropped"] == 1
    assert summary["rows_cleaned"] == 3
    assert summary["out_of_range_by_column"]["ph"] == 2
    assert summary["out_of_range_by_column"]["rainfall"] == 1
    assert summary["out_of_range_by_column"]["humidity"] == 1
    assert summary["feature_null_counts_after_cleaning"]["ph"] == 1


def test_resolve_crop_data_path_handles_case_variants(tmp_path: Path) -> None:
    data_dir = tmp_path / "data"
    data_dir.mkdir(parents=True)
    upper_csv = data_dir / "Crop_recommendation.csv"
    upper_csv.write_text("ph,temperature,humidity,rainfall,label\n", encoding="utf-8")

    # Default discovery finds Crop_recommendation.csv when service_root has it
    assert resolve_crop_data_path(None, service_root=tmp_path) == upper_csv

    # Passing lowercase path resolves cleanly to existing sibling
    lower_req = data_dir / "crop_recommendation.csv"
    resolved = resolve_crop_data_path(lower_req, service_root=tmp_path)
    assert resolved.exists()

    # Arbitrary missing path stays unresolved so FileNotFoundError fires cleanly
    missing = tmp_path / "missing_dataset.csv"
    assert resolve_crop_data_path(missing, service_root=tmp_path) == missing
    with pytest.raises(FileNotFoundError):
        train_and_export(missing, tmp_path / "m.joblib", tmp_path / "m.json")


def test_train_and_export_parameterizes_ablation_and_excludes_npk(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    import training.train_crop as train_crop_mod

    rng = np.random.default_rng(42)
    profiles = {
        "rice": (6.4, 24.0, 84.0, 235.0, 80, 45, 40),
        "chickpea": (7.3, 19.0, 17.0, 78.0, 40, 68, 80),
        "mungbean": (6.7, 28.5, 85.0, 48.0, 21, 47, 20),
        "grapes": (6.0, 23.0, 81.0, 70.0, 23, 132, 200),
    }
    rows = []
    for crop, (ph, temp, hum, rain, n, p, k) in profiles.items():
        for _ in range(15):
            rows.append(
                {
                    "N": float(n + rng.normal(0, 2.0)),
                    "P": float(p + rng.normal(0, 2.0)),
                    "K": float(k + rng.normal(0, 2.0)),
                    "ph": float(np.clip(ph + rng.normal(0, 0.15), 3.5, 9.5)),
                    "temperature": float(temp + rng.normal(0, 0.8)),
                    "humidity": float(np.clip(hum + rng.normal(0, 1.5), 10.0, 99.0)),
                    "rainfall": float(max(10.0, rain + rng.normal(0, 5.0))),
                    "label": crop,
                }
            )

    csv_path = tmp_path / "Crop_recommendation.csv"
    pd.DataFrame(rows).to_csv(csv_path, index=False)

    # Restrict candidates to RandomForestClassifier so selected_name != GradientBoostingClassifier
    # and the test explicitly verifies 7-feature ablation is parameterized by selected_name.
    orig_builder = train_crop_mod.build_candidate_estimators

    def fast_rf_only(random_state: int) -> dict:
        cands = orig_builder(random_state)
        rf = cands["RandomForestClassifier"]
        rf["estimator"].set_params(n_estimators=20)
        return {"RandomForestClassifier": rf}

    monkeypatch.setattr(train_crop_mod, "build_candidate_estimators", fast_rf_only)

    model_out = tmp_path / "crop_model.joblib"
    meta_out = tmp_path / "crop_metadata.json"
    report_out = tmp_path / "CROP_REPORT.md"

    metadata = train_and_export(
        data_path=csv_path,
        model_path=model_out,
        metadata_path=meta_out,
        report_path=report_out,
        random_state=42,
        model_version="1.0.1-test",
    )

    assert model_out.exists()
    assert meta_out.exists()
    assert report_out.exists()

    saved_meta = json.loads(meta_out.read_text(encoding="utf-8"))
    assert saved_meta["features"] == PRODUCTION_FEATURES_4
    assert saved_meta["excluded_features"] == EXCLUDED_NPK_FEATURES_3
    assert set(ABLATION_FEATURES_7) - set(PRODUCTION_FEATURES_4) == set(EXCLUDED_NPK_FEATURES_3)

    # 7-feature ablation must use the exact same selected model family (not hardcoded GradientBoosting)
    ablation = metadata["ablation_comparison"]
    assert metadata["selected_model"] == "RandomForestClassifier"
    assert ablation["production_4_features"]["model"] == "RandomForestClassifier"
    assert ablation["all_7_features_with_npk"]["model"] == "RandomForestClassifier"
