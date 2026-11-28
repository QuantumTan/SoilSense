"""Reproducible training pipeline for SoilSense N-P-K-free ML crop recommendation.

Trains a single scikit-learn Pipeline (ColumnTransformer + classifier) on the
4 non-NPK SoilSense-compatible features (``ph`` from soil sensor + ``temperature``,
``humidity``, ``rainfall`` from seasonal climate — NO Nitrogen, Phosphorus, or
Potassium) to predict ``label`` (crop class + Top-3 probabilities).

Also runs a diagnostic 7-feature (all Kaggle columns including N-P-K) vs
4-feature (non-NPK production) ablation, compares LogisticRegression,
RandomForestClassifier, and GradientBoostingClassifier via 5-fold stratified CV
and a stratified 80/20 holdout split, checks duplicates/leakage/overfitting,
and exports ``crop_model.joblib``, ``crop_metadata.json``, and ``CROP_REPORT.md``.
"""

from __future__ import annotations

import argparse
import json
import sys
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

import joblib
import numpy as np
import pandas as pd
import sklearn
from sklearn.compose import ColumnTransformer
from sklearn.ensemble import GradientBoostingClassifier, RandomForestClassifier
from sklearn.impute import SimpleImputer
from sklearn.inspection import permutation_importance
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import (
    accuracy_score,
    classification_report,
    confusion_matrix,
    f1_score,
    top_k_accuracy_score,
)
from sklearn.model_selection import StratifiedKFold, train_test_split
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import LabelEncoder, StandardScaler

try:
    from xgboost import XGBClassifier

    HAS_XGBOOST = True
except Exception:  # pragma: no cover - optional dependency fallback
    XGBClassifier = None
    HAS_XGBOOST = False

TARGET_COLUMN = "label"

PRODUCTION_FEATURES_4 = [
    "ph",
    "temperature",
    "humidity",
    "rainfall",
]

EXCLUDED_NPK_FEATURES_3 = [
    "N",
    "P",
    "K",
]

ABLATION_FEATURES_7 = EXCLUDED_NPK_FEATURES_3 + PRODUCTION_FEATURES_4

AGRONOMIC_BOUNDS: dict[str, tuple[float, float]] = {
    "N": (0.0, 1000.0),
    "P": (0.0, 1000.0),
    "K": (0.0, 1000.0),
    "ph": (0.0, 14.0),
    "temperature": (-10.0, 60.0),
    "humidity": (0.0, 100.0),
    "rainfall": (0.0, 5000.0),
}

CROP_DISPLAY_LABELS: dict[str, str] = {
    "apple": "Apple",
    "banana": "Banana",
    "blackgram": "Blackgram",
    "chickpea": "Chickpea",
    "coconut": "Coconut",
    "coffee": "Coffee",
    "cotton": "Cotton",
    "grapes": "Grapes",
    "jute": "Jute",
    "kidneybeans": "Kidney Beans",
    "lentil": "Lentil",
    "maize": "Sweet Corn (Maize)",
    "mango": "Mango",
    "mothbeans": "Moth Beans",
    "mungbean": "Mungbean",
    "muskmelon": "Muskmelon",
    "orange": "Orange",
    "papaya": "Papaya",
    "pigeonpeas": "Pigeon Peas",
    "pomegranate": "Pomegranate",
    "rice": "Rice",
    "watermelon": "Watermelon",
}

DATASET_CAVEATS = {
    "dataset_name": "Kaggle Crop Recommendation Dataset (Atharva Ingle)",
    "source_columns_total": 8,
    "rainfall_scale_note": (
        "Observed dataset rainfall spans 20.21-298.56 mm (mean 103.46 mm, median 94.87 mm), "
        "consistent with a 30-day seasonal precipitation total rather than an annual cumulative sum. "
        "Production inference aligns Open-Meteo Archive precipitation_sum to a 30-day seasonal window."
    ),
    "npk_exclusion_note": (
        "Nitrogen (N), Phosphorus (P), and Potassium (K) are completely excluded from training and "
        "inference because SoilSense ESP32 hardware does not measure soil N-P-K. Even without N-P-K, "
        "this dataset shows narrow synthetic-like per-crop (humidity, rainfall, temperature, pH) boxes "
        "(only ~3.3% CV accuracy drop from 7 to 4 features); real field trials exhibit far more climate "
        "overlap, so accuracy here should be treated as an upper-bound benchmark rather than field yield accuracy."
    ),
    "sensor_alignment_note": (
        "Kaggle's dataset does not contain Electrical Conductivity (EC) or Soil Moisture (% VWC). "
        "Laravel pairs FastAPI Top-3 crop predictions with deterministic FAO EcoCrop EC, pH, "
        "calibrated moisture, and soil temperature guardrails via CropSuitabilityService."
    ),
}


def resolve_crop_data_path(
    data_path: Path | None = None,
    service_root: Path | None = None,
) -> Path:
    """Resolve crop CSV path across Crop_recommendation.csv / crop_recommendation.csv casing."""
    root = service_root or Path(__file__).resolve().parent.parent
    if data_path is None:
        for filename in ("Crop_recommendation.csv", "crop_recommendation.csv"):
            candidate = root / "data" / filename
            if candidate.exists():
                return candidate
        return root / "data" / "Crop_recommendation.csv"

    if data_path.exists():
        return data_path

    alt_names = {
        "crop_recommendation.csv": "Crop_recommendation.csv",
        "Crop_recommendation.csv": "crop_recommendation.csv",
    }
    alt = alt_names.get(data_path.name)
    if alt is not None:
        sibling = data_path.parent / alt
        if sibling.exists():
            return sibling
    return data_path


def clean_dataset(raw_df: pd.DataFrame) -> tuple[pd.DataFrame, dict[str, Any]]:
    """Drop duplicates, handle nulls/corrupted feature strings, normalize crop labels, and validate bounds."""
    df = raw_df.copy()
    raw_rows = int(len(df))

    df.columns = [str(c).strip() for c in df.columns]
    if TARGET_COLUMN not in df.columns:
        raise ValueError(f"Expected target column '{TARGET_COLUMN}' in dataset.")

    non_null_target = df[TARGET_COLUMN].notna()
    df.loc[non_null_target, TARGET_COLUMN] = (
        df.loc[non_null_target, TARGET_COLUMN].astype(str).str.strip().str.lower()
    )
    df.loc[df[TARGET_COLUMN] == "", TARGET_COLUMN] = np.nan
    df = df.dropna(subset=[TARGET_COLUMN]).copy()
    null_target_dropped = raw_rows - int(len(df))

    out_of_range_mask = pd.Series(False, index=df.index)
    out_of_range_by_col: dict[str, int] = {}
    for col in ABLATION_FEATURES_7:
        if col not in df.columns:
            continue
        if df[col].dtype == object or pd.api.types.is_string_dtype(df[col]):
            non_null_col = df[col].notna()
            df.loc[non_null_col, col] = df.loc[non_null_col, col].astype(str).str.strip()
            df.loc[df[col] == "", col] = np.nan

        numeric_vals = pd.to_numeric(df[col], errors="coerce")
        invalid_coercion = df[col].notna() & numeric_vals.isna()
        low, high = AGRONOMIC_BOUNDS[col]
        outside_bounds = numeric_vals.notna() & ((numeric_vals < low) | (numeric_vals > high))
        col_bad = invalid_coercion | outside_bounds
        count = int(col_bad.sum())
        if count > 0:
            out_of_range_by_col[col] = count
        df[col] = numeric_vals
        out_of_range_mask |= col_bad

    out_of_range_dropped = int(out_of_range_mask.sum())
    df = df.loc[~out_of_range_mask].copy()

    before_dedup = int(len(df))
    df = df.drop_duplicates().reset_index(drop=True)
    exact_duplicates_dropped = before_dedup - int(len(df))

    summary = {
        "rows_raw": raw_rows,
        "null_target_rows_dropped": int(null_target_dropped),
        "out_of_range_rows_dropped": out_of_range_dropped,
        "out_of_range_by_column": out_of_range_by_col,
        "exact_duplicates_dropped": exact_duplicates_dropped,
        "rows_cleaned": int(len(df)),
        "feature_null_counts_after_cleaning": {
            c: int(df[c].isna().sum()) for c in ABLATION_FEATURES_7 if c in df.columns
        },
        "agronomic_bounds_checked": {k: list(v) for k, v in AGRONOMIC_BOUNDS.items()},
    }
    return df, summary


def make_preprocessor(feature_names: list[str]) -> ColumnTransformer:
    """Create median-imputed + standard-scaled numeric ColumnTransformer."""
    numeric_transformer = Pipeline(
        steps=[
            ("imputer", SimpleImputer(strategy="median")),
            ("scaler", StandardScaler()),
        ]
    )
    return ColumnTransformer(
        transformers=[("num", numeric_transformer, list(feature_names))],
        remainder="drop",
    )


def build_candidate_estimators(random_state: int) -> dict[str, dict[str, Any]]:
    """Build candidate classifiers matching existing SoilSense model benchmark family."""
    candidates: dict[str, dict[str, Any]] = {
        "LogisticRegression": {
            "estimator": LogisticRegression(
                max_iter=1500,
                random_state=random_state,
                class_weight=None,
            ),
            "class_weight": None,
            "requires_int_labels": False,
        },
        "RandomForestClassifier": {
            "estimator": RandomForestClassifier(
                n_estimators=250,
                max_depth=10,
                min_samples_leaf=3,
                random_state=random_state,
                class_weight=None,
                n_jobs=1,
            ),
            "class_weight": None,
            "requires_int_labels": False,
        },
        "RandomForestClassifier_balanced": {
            "estimator": RandomForestClassifier(
                n_estimators=250,
                max_depth=10,
                min_samples_leaf=3,
                random_state=random_state,
                class_weight="balanced",
                n_jobs=1,
            ),
            "class_weight": "balanced",
            "requires_int_labels": False,
        },
        "GradientBoostingClassifier": {
            "estimator": GradientBoostingClassifier(
                n_estimators=150,
                learning_rate=0.06,
                max_depth=3,
                min_samples_leaf=8,
                subsample=0.85,
                random_state=random_state,
            ),
            "class_weight": None,
            "requires_int_labels": False,
        },
    }

    if HAS_XGBOOST and XGBClassifier is not None:  # pragma: no cover
        candidates["XGBClassifier"] = {
            "estimator": XGBClassifier(
                n_estimators=150,
                max_depth=4,
                learning_rate=0.06,
                subsample=0.85,
                colsample_bytree=0.9,
                eval_metric="mlogloss",
                random_state=random_state,
                n_jobs=1,
            ),
            "class_weight": None,
            "requires_int_labels": True,
        }

    return candidates


def cross_validate_candidate(
    name: str,
    spec: dict[str, Any],
    X_train: pd.DataFrame,
    y_train: pd.Series,
    feature_names: list[str],
    cv: StratifiedKFold,
    random_state: int,
) -> dict[str, Any]:
    """Run 5-fold stratified CV with Pipeline fitting strictly inside each fold."""
    fold_val_acc: list[float] = []
    fold_val_top3: list[float] = []
    fold_val_f1: list[float] = []
    fold_train_acc: list[float] = []
    fold_train_f1: list[float] = []

    le = LabelEncoder()
    y_encoded = pd.Series(le.fit_transform(y_train), index=y_train.index)
    use_int = bool(spec["requires_int_labels"])
    labels_all = list(range(len(le.classes_))) if use_int else list(le.classes_)

    for train_idx, val_idx in cv.split(X_train, y_train):
        X_tr = X_train.iloc[train_idx][feature_names]
        X_va = X_train.iloc[val_idx][feature_names]
        y_tr = y_encoded.iloc[train_idx] if use_int else y_train.iloc[train_idx]
        y_va = y_encoded.iloc[val_idx] if use_int else y_train.iloc[val_idx]

        fresh_spec = build_candidate_estimators(random_state)[name]
        pipe = Pipeline(
            steps=[
                ("preprocessor", make_preprocessor(feature_names)),
                ("classifier", fresh_spec["estimator"]),
            ]
        )
        pipe.fit(X_tr, y_tr)

        pred_tr = pipe.predict(X_tr)
        pred_va = pipe.predict(X_va)
        prob_va = pipe.predict_proba(X_va)

        fold_train_acc.append(float(accuracy_score(y_tr, pred_tr)))
        fold_train_f1.append(float(f1_score(y_tr, pred_tr, average="macro", zero_division=0)))
        fold_val_acc.append(float(accuracy_score(y_va, pred_va)))
        fold_val_top3.append(float(top_k_accuracy_score(y_va, prob_va, k=3, labels=labels_all)))
        fold_val_f1.append(float(f1_score(y_va, pred_va, average="macro", zero_division=0)))

    cv_acc = float(np.mean(fold_val_acc))
    cv_top3 = float(np.mean(fold_val_top3))
    cv_f1 = float(np.mean(fold_val_f1))
    tr_acc = float(np.mean(fold_train_acc))
    tr_f1 = float(np.mean(fold_train_f1))

    return {
        "model": name,
        "class_weight": spec["class_weight"],
        "production_eligible": not use_int,
        "cv_accuracy": round(cv_acc, 4),
        "cv_accuracy_std": round(float(np.std(fold_val_acc)), 4),
        "cv_top3_accuracy": round(cv_top3, 4),
        "cv_top3_std": round(float(np.std(fold_val_top3)), 4),
        "cv_macro_f1": round(cv_f1, 4),
        "train_fold_accuracy": round(tr_acc, 4),
        "train_fold_macro_f1": round(tr_f1, 4),
        "train_cv_accuracy_gap": round(tr_acc - cv_acc, 4),
        "train_cv_macro_f1_gap": round(tr_f1 - cv_f1, 4),
    }


def extract_feature_importances(
    pipeline: Pipeline,
    X_test: pd.DataFrame,
    y_test: pd.Series,
    feature_names: list[str],
    random_state: int,
) -> dict[str, Any]:
    """Compute both native model importances (when present) and permutation importances."""
    clf = pipeline.named_steps["classifier"]
    native_scores: dict[str, float] = {}
    if hasattr(clf, "feature_importances_"):
        raw = [float(v) for v in clf.feature_importances_]
        native_scores = {
            feat: round(val, 4) for feat, val in sorted(zip(feature_names, raw), key=lambda x: x[1], reverse=True)
        }

    perm = permutation_importance(
        pipeline,
        X_test[feature_names],
        y_test,
        n_repeats=15,
        random_state=random_state,
        scoring="accuracy",
        n_jobs=1,
    )
    perm_scores = {
        feat: round(float(val), 4)
        for feat, val in sorted(zip(feature_names, perm.importances_mean), key=lambda x: x[1], reverse=True)
    }

    return {
        "native_feature_importances": native_scores,
        "permutation_importance_accuracy": perm_scores,
    }


def render_markdown_report(metadata: dict[str, Any]) -> str:
    """Render concise technical training & ablation report to ml-service/CROP_REPORT.md."""
    cleaning = metadata["cleaning_summary"]
    cv_rows = metadata["cv_comparison"]
    test_eval = metadata["test_evaluation"]
    ablation = metadata["ablation_comparison"]
    classes = metadata["classes"]
    cm = test_eval["confusion_matrix"]
    perm = metadata["feature_importances"]["permutation_importance_accuracy"]

    lines = [
        "# SoilSense ML Crop Classifier Report (N-P-K-Free Soil + Climate)",
        "",
        f"- **Generated (UTC):** {metadata['trained_at_utc']}",
        f"- **Model Version:** `{metadata['model_version']}`",
        f"- **Selected Model:** `{metadata['selected_model']}` (single `sklearn.pipeline.Pipeline`)",
        f"- **Production Features ({len(metadata['features'])} — Zero N-P-K):** `{', '.join(metadata['features'])}`",
        f"- **Excluded Unavailable Columns:** `{', '.join(metadata['excluded_features'])}`",
        f"- **Target Classes ({len(classes)}):** `{', '.join(classes)}`",
        "",
        "## 1. Dataset Provenance & N-P-K Exclusion Caveats",
        "",
        f"- **Dataset:** {metadata['dataset_notes']['dataset_name']} (`{cleaning['rows_raw']}` rows, `{len(classes)}` balanced crop classes).",
        f"- **Why N-P-K are removed:** {metadata['dataset_notes']['npk_exclusion_note']}",
        f"- **Rainfall window alignment:** {metadata['dataset_notes']['rainfall_scale_note']}",
        f"- **Soil EC / Moisture guardrail:** {metadata['dataset_notes']['sensor_alignment_note']}",
        "",
        "## 2. Cleaning & Leakage Audit",
        "",
        f"- Raw rows: **{cleaning['rows_raw']}** | Duplicates dropped: **{cleaning['exact_duplicates_dropped']}** | Out-of-range dropped: **{cleaning['out_of_range_rows_dropped']}**",
        f"- Cleaned rows: **{cleaning['rows_cleaned']}** (Stratified 80/20 split -> `{metadata['split']['train_rows']}` train / `{metadata['split']['test_rows']}` test)",
        f"- Exact 4-feature vector overlap between train and test: **{metadata['leakage_check']['exact_4feature_overlap']}**",
        "",
        "## 3. Diagnostic Ablation: 7 Kaggle Features (With N-P-K) vs. 4 SoilSense Features (No N-P-K)",
        "",
        "| Feature Set | CV Top-1 Accuracy | CV Top-3 Accuracy | CV Macro-F1 |",
        "|---|---:|---:|---:|",
        (
            f"| 4 SoilSense features (`ph, temperature, humidity, rainfall` — Production, No N-P-K) | "
            f"{ablation['production_4_features']['cv_accuracy']:.4f} ± {ablation['production_4_features']['cv_accuracy_std']:.4f} | "
            f"{ablation['production_4_features']['cv_top3_accuracy']:.4f} | "
            f"{ablation['production_4_features']['cv_macro_f1']:.4f} |"
        ),
        (
            f"| All 7 Kaggle features (Diagnostic — includes unavailable `N, P, K`) | "
            f"{ablation['all_7_features_with_npk']['cv_accuracy']:.4f} ± {ablation['all_7_features_with_npk']['cv_accuracy_std']:.4f} | "
            f"{ablation['all_7_features_with_npk']['cv_top3_accuracy']:.4f} | "
            f"{ablation['all_7_features_with_npk']['cv_macro_f1']:.4f} |"
        ),
        "",
        "## 4. 5-Fold Stratified CV Model Comparison (4 Non-NPK Features)",
        "",
        "| Model | Class Weight | CV Top-1 | CV Top-3 | CV Macro-F1 | Train Fold Acc | Train-CV Gap |",
        "|---|---|---:|---:|---:|---:|---:|",
    ]
    for r in cv_rows:
        lines.append(
            f"| `{r['model']}` | {r['class_weight'] or 'None'} | "
            f"{r['cv_accuracy']:.4f} ± {r['cv_accuracy_std']:.4f} | "
            f"{r['cv_top3_accuracy']:.4f} | {r['cv_macro_f1']:.4f} | "
            f"{r['train_fold_accuracy']:.4f} | {r['train_cv_accuracy_gap']:+.4f} |"
        )

    lines.extend(
        [
            "",
            f"**Selection Rationale:** {metadata['selection_rationale']}",
            "",
            "## 5. Held-Out 20% Test Set Evaluation",
            "",
            f"- **Test Top-1 Accuracy:** {test_eval['accuracy']:.4f}",
            f"- **Test Top-3 Accuracy:** {test_eval['top3_accuracy']:.4f}",
            f"- **Test Macro-F1:** {test_eval['macro_f1']:.4f}",
            f"- **Full-Train vs Test Accuracy Gap:** {test_eval['full_train_accuracy']:.4f} vs {test_eval['accuracy']:.4f} (gap: {test_eval['train_test_accuracy_gap']:+.4f})",
            "",
            "### Permutation Feature Importance (Test Accuracy Drop)",
            "",
            "| Feature | Mean Importance |",
            "|---|---:|",
        ]
    )
    for feat, score in perm.items():
        lines.append(f"| `{feat}` | {score:.4f} |")

    lines.extend(
        [
            "",
            "### Per-Class Test Metrics",
            "",
            "| Crop | Support | Precision | Recall | F1-Score |",
            "|---|---:|---:|---:|---:|",
        ]
    )
    per_cls = test_eval["per_class_metrics"]
    for c in classes:
        m = per_cls[c]
        lines.append(
            f"| `{c}` ({CROP_DISPLAY_LABELS.get(c, c)}) | {int(m['support'])} | {m['precision']:.4f} | {m['recall']:.4f} | {m['f1-score']:.4f} |"
        )

    lines.extend(["", "### Confusion Matrix Summary (Top Misclassifications)", ""])
    top_confusions: list[tuple[int, str, str]] = []
    for i, true_lbl in enumerate(classes):
        for j, pred_lbl in enumerate(classes):
            if i != j and cm[i][j] > 0:
                top_confusions.append((cm[i][j], true_lbl, pred_lbl))
    top_confusions.sort(reverse=True)
    for count, t_lbl, p_lbl in top_confusions[:12]:
        lines.append(f"- `{t_lbl}` -> `{p_lbl}`: {count} test sample(s)")

    return "\n".join(lines) + "\n"


def train_and_export(
    data_path: Path,
    model_path: Path,
    metadata_path: Path,
    report_path: Path | None = None,
    random_state: int = 42,
    model_version: str = "1.0.0",
) -> dict[str, Any]:
    """Run full cleaning, 5-fold CV benchmark, ablation, holdout audit, and export artifacts."""
    resolved_data_path = resolve_crop_data_path(data_path)
    if not resolved_data_path.exists():
        raise FileNotFoundError(f"Training crop dataset not found: {resolved_data_path}")
    raw_df = pd.read_csv(resolved_data_path)
    df, cleaning_summary = clean_dataset(raw_df)

    classes = sorted(df[TARGET_COLUMN].unique().tolist())
    class_balance = {c: int((df[TARGET_COLUMN] == c).sum()) for c in classes}

    X = df[ABLATION_FEATURES_7]
    y = df[TARGET_COLUMN]

    X_train, X_test, y_train, y_test = train_test_split(
        X,
        y,
        test_size=0.20,
        stratify=y,
        random_state=random_state,
    )

    train_vecs = set(map(tuple, X_train[PRODUCTION_FEATURES_4].round(6).to_numpy()))
    test_vecs = set(map(tuple, X_test[PRODUCTION_FEATURES_4].round(6).to_numpy()))
    leakage_check = {
        "exact_4feature_overlap": len(train_vecs & test_vecs),
    }

    cv = StratifiedKFold(n_splits=5, shuffle=True, random_state=random_state)
    candidates = build_candidate_estimators(random_state)

    cv_results: list[dict[str, Any]] = []
    for name, spec in candidates.items():
        res = cross_validate_candidate(
            name=name,
            spec=spec,
            X_train=X_train,
            y_train=y_train,
            feature_names=PRODUCTION_FEATURES_4,
            cv=cv,
            random_state=random_state,
        )
        cv_results.append(res)

    # Prefer balanced generalization: penalize severe overfitting (>0.12 gap) when ranking CV macro-F1 & Top-3
    eligible = [r for r in cv_results if r["production_eligible"]]
    low_overfit = [r for r in eligible if r["train_cv_accuracy_gap"] <= 0.12]
    pool = low_overfit or eligible
    best_cv = max(pool, key=lambda r: (r["cv_macro_f1"], r["cv_top3_accuracy"], r["cv_accuracy"]))
    selected_name = best_cv["model"]

    # Ablation check: same selected model family with all 7 features (including N, P, K)
    ablation_7 = cross_validate_candidate(
        name=selected_name,
        spec=candidates[selected_name],
        X_train=X_train,
        y_train=y_train,
        feature_names=ABLATION_FEATURES_7,
        cv=cv,
        random_state=random_state,
    )
    selected_4 = next(r for r in cv_results if r["model"] == selected_name)

    # Fit selected production Pipeline on full X_train using strictly 4 non-NPK features
    selected_spec = build_candidate_estimators(random_state)[selected_name]
    best_pipeline = Pipeline(
        steps=[
            ("preprocessor", make_preprocessor(PRODUCTION_FEATURES_4)),
            ("classifier", selected_spec["estimator"]),
        ]
    )
    best_pipeline.fit(X_train[PRODUCTION_FEATURES_4], y_train)

    y_pred_train = best_pipeline.predict(X_train[PRODUCTION_FEATURES_4])
    y_pred_test = best_pipeline.predict(X_test[PRODUCTION_FEATURES_4])
    y_prob_test = best_pipeline.predict_proba(X_test[PRODUCTION_FEATURES_4])

    labels_order = [str(c) for c in best_pipeline.classes_]
    test_acc = float(accuracy_score(y_test, y_pred_test))
    train_acc = float(accuracy_score(y_train, y_pred_train))
    test_top3 = float(top_k_accuracy_score(y_test, y_prob_test, k=3, labels=labels_order))
    test_macro_f1 = float(f1_score(y_test, y_pred_test, average="macro", zero_division=0))

    cls_rep = classification_report(y_test, y_pred_test, labels=labels_order, output_dict=True, zero_division=0)
    cm = confusion_matrix(y_test, y_pred_test, labels=labels_order).tolist()
    importances = extract_feature_importances(best_pipeline, X_test, y_test, PRODUCTION_FEATURES_4, random_state)

    feature_bounds = {
        col: {
            "min": round(float(df[col].min()), 3),
            "p25": round(float(df[col].quantile(0.25)), 3),
            "median": round(float(df[col].median()), 3),
            "p75": round(float(df[col].quantile(0.75)), 3),
            "max": round(float(df[col].max()), 3),
        }
        for col in PRODUCTION_FEATURES_4
    }

    metadata: dict[str, Any] = {
        "model_version": model_version,
        "trained_at_utc": datetime.now(timezone.utc).isoformat(),
        "random_state": random_state,
        "python_version": sys.version.split()[0],
        "sklearn_version": sklearn.__version__,
        "xgboost_available": HAS_XGBOOST,
        "task": "crop_classification_no_npk",
        "target": TARGET_COLUMN,
        "selected_model": selected_name,
        "selection_rationale": (
            f"Selected {selected_name} among production-eligible pipelines (cv_accuracy={best_cv['cv_accuracy']:.4f}, "
            f"cv_top3_accuracy={best_cv['cv_top3_accuracy']:.4f}, cv_macro_f1={best_cv['cv_macro_f1']:.4f}, "
            f"train_cv_accuracy_gap={best_cv['train_cv_accuracy_gap']:+.4f}). Controlled train-vs-CV gap "
            "prevents memorizing 4-feature decision boundaries when N-P-K are unavailable."
        ),
        "features": PRODUCTION_FEATURES_4,
        "numeric_features": PRODUCTION_FEATURES_4,
        "categorical_features": [],
        "excluded_features": EXCLUDED_NPK_FEATURES_3,
        "classes": labels_order,
        "class_display_labels": CROP_DISPLAY_LABELS,
        "class_balance": class_balance,
        "feature_training_bounds": feature_bounds,
        "split": {
            "strategy": "stratified_80_20_plus_5fold_stratified_cv",
            "train_rows": int(len(X_train)),
            "test_rows": int(len(X_test)),
            "cv_folds": 5,
        },
        "cleaning_summary": cleaning_summary,
        "leakage_check": leakage_check,
        "cv_comparison": cv_results,
        "ablation_comparison": {
            "production_4_features": selected_4,
            "all_7_features_with_npk": ablation_7,
        },
        "test_evaluation": {
            "accuracy": round(test_acc, 4),
            "top3_accuracy": round(test_top3, 4),
            "macro_f1": round(test_macro_f1, 4),
            "full_train_accuracy": round(train_acc, 4),
            "train_test_accuracy_gap": round(train_acc - test_acc, 4),
            "per_class_metrics": {c: cls_rep[c] for c in labels_order},
            "confusion_matrix": cm,
        },
        "feature_importances": importances,
        "dataset_notes": DATASET_CAVEATS,
    }

    model_path.parent.mkdir(parents=True, exist_ok=True)
    metadata_path.parent.mkdir(parents=True, exist_ok=True)
    joblib.dump(best_pipeline, model_path)
    metadata_path.write_text(json.dumps(metadata, indent=2), encoding="utf-8")

    if report_path is not None:
        report_path.parent.mkdir(parents=True, exist_ok=True)
        report_path.write_text(render_markdown_report(metadata), encoding="utf-8")

    return metadata


def main() -> None:
    service_root = Path(__file__).resolve().parent.parent
    parser = argparse.ArgumentParser(description="Train SoilSense N-P-K-free ML crop classifier.")
    parser.add_argument(
        "--data",
        type=Path,
        default=None,
        help="Path to raw Crop_recommendation.csv (defaults to data/Crop_recommendation.csv or data/crop_recommendation.csv)",
    )
    parser.add_argument(
        "--model-out",
        type=Path,
        default=service_root / "models" / "crop_model.joblib",
        help="Output path for trained sklearn Pipeline",
    )
    parser.add_argument(
        "--metadata-out",
        type=Path,
        default=service_root / "models" / "crop_metadata.json",
        help="Output path for model metadata JSON",
    )
    parser.add_argument(
        "--report-out",
        type=Path,
        default=service_root / "CROP_REPORT.md",
        help="Output path for Markdown training report",
    )
    parser.add_argument("--random-state", type=int, default=42)
    parser.add_argument("--model-version", type=str, default="1.0.0")
    args = parser.parse_args()

    resolved_data_path = resolve_crop_data_path(args.data, service_root)
    metadata = train_and_export(
        data_path=resolved_data_path,
        model_path=args.model_out,
        metadata_path=args.metadata_out,
        report_path=args.report_out,
        random_state=args.random_state,
        model_version=args.model_version,
    )
    test_eval = metadata["test_evaluation"]
    print(
        f"Trained {metadata['selected_model']} v{metadata['model_version']} | "
        f"Test Top-1={test_eval['accuracy']:.4f}, Top-3={test_eval['top3_accuracy']:.4f}, "
        f"Macro-F1={test_eval['macro_f1']:.4f}"
    )


if __name__ == "__main__":
    main()
