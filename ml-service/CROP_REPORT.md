# SoilSense ML Crop Classifier Report (N-P-K-Free Soil + Climate)

- **Generated (UTC):** 2026-11-27T13:26:21.422237+00:00
- **Model Version:** `1.0.0`
- **Selected Model:** `RandomForestClassifier_balanced` (single `sklearn.pipeline.Pipeline`)
- **Production Features (4 — Zero N-P-K):** `ph, temperature, humidity, rainfall`
- **Excluded Unavailable Columns:** `N, P, K`
- **Target Classes (22):** `apple, banana, blackgram, chickpea, coconut, coffee, cotton, grapes, jute, kidneybeans, lentil, maize, mango, mothbeans, mungbean, muskmelon, orange, papaya, pigeonpeas, pomegranate, rice, watermelon`

## 1. Dataset Provenance & N-P-K Exclusion Caveats

- **Dataset:** Kaggle Crop Recommendation Dataset (Atharva Ingle) (`2200` rows, `22` balanced crop classes).
- **Why N-P-K are removed:** Nitrogen (N), Phosphorus (P), and Potassium (K) are completely excluded from training and inference because SoilSense ESP32 hardware does not measure soil N-P-K. Even without N-P-K, this dataset shows narrow synthetic-like per-crop (humidity, rainfall, temperature, pH) boxes (only ~3.3% CV accuracy drop from 7 to 4 features); real field trials exhibit far more climate overlap, so accuracy here should be treated as an upper-bound benchmark rather than field yield accuracy.
- **Rainfall window alignment:** Observed dataset rainfall spans 20.21-298.56 mm (mean 103.46 mm, median 94.87 mm), consistent with a 30-day seasonal precipitation total rather than an annual cumulative sum. Production inference aligns Open-Meteo Archive precipitation_sum to a 30-day seasonal window.
- **Soil EC / Moisture guardrail:** Kaggle's dataset does not contain Electrical Conductivity (EC) or Soil Moisture (% VWC). Laravel pairs FastAPI Top-3 crop predictions with deterministic FAO EcoCrop EC, pH, calibrated moisture, and soil temperature guardrails via CropSuitabilityService.

## 2. Cleaning & Leakage Audit

- Raw rows: **2200** | Duplicates dropped: **0** | Out-of-range dropped: **0**
- Cleaned rows: **2200** (Stratified 80/20 split -> `1760` train / `440` test)
- Exact 4-feature vector overlap between train and test: **0**

## 3. Diagnostic Ablation: 7 Kaggle Features (With N-P-K) vs. 4 SoilSense Features (No N-P-K)

| Feature Set | CV Top-1 Accuracy | CV Top-3 Accuracy | CV Macro-F1 |
|---|---:|---:|---:|
| 4 SoilSense features (`ph, temperature, humidity, rainfall` — Production, No N-P-K) | 0.9563 ± 0.0089 | 0.9994 | 0.9559 |
| All 7 Kaggle features (Diagnostic — includes unavailable `N, P, K`) | 0.9892 ± 0.0028 | 0.9994 | 0.9892 |

## 4. 5-Fold Stratified CV Model Comparison (4 Non-NPK Features)

| Model | Class Weight | CV Top-1 | CV Top-3 | CV Macro-F1 | Train Fold Acc | Train-CV Gap |
|---|---|---:|---:|---:|---:|---:|
| `LogisticRegression` | None | 0.7761 ± 0.0201 | 0.9545 | 0.7663 | 0.7869 | +0.0108 |
| `RandomForestClassifier` | None | 0.9557 ± 0.0077 | 1.0000 | 0.9554 | 0.9838 | +0.0281 |
| `RandomForestClassifier_balanced` | balanced | 0.9563 ± 0.0089 | 0.9994 | 0.9559 | 0.9839 | +0.0277 |
| `GradientBoostingClassifier` | None | 0.9472 ± 0.0064 | 0.9943 | 0.9468 | 1.0000 | +0.0528 |

**Selection Rationale:** Selected RandomForestClassifier_balanced among production-eligible pipelines (cv_accuracy=0.9563, cv_top3_accuracy=0.9994, cv_macro_f1=0.9559, train_cv_accuracy_gap=+0.0277). Controlled train-vs-CV gap prevents memorizing 4-feature decision boundaries when N-P-K are unavailable.

## 5. Held-Out 20% Test Set Evaluation

- **Test Top-1 Accuracy:** 0.9568
- **Test Top-3 Accuracy:** 1.0000
- **Test Macro-F1:** 0.9565
- **Full-Train vs Test Accuracy Gap:** 0.9835 vs 0.9568 (gap: +0.0267)

### Permutation Feature Importance (Test Accuracy Drop)

| Feature | Mean Importance |
|---|---:|
| `humidity` | 0.6645 |
| `rainfall` | 0.5724 |
| `temperature` | 0.2411 |
| `ph` | 0.1583 |

### Per-Class Test Metrics

| Crop | Support | Precision | Recall | F1-Score |
|---|---:|---:|---:|---:|
| `apple` (Apple) | 20 | 0.8333 | 1.0000 | 0.9091 |
| `banana` (Banana) | 20 | 1.0000 | 0.9500 | 0.9744 |
| `blackgram` (Blackgram) | 20 | 1.0000 | 1.0000 | 1.0000 |
| `chickpea` (Chickpea) | 20 | 1.0000 | 1.0000 | 1.0000 |
| `coconut` (Coconut) | 20 | 1.0000 | 1.0000 | 1.0000 |
| `coffee` (Coffee) | 20 | 1.0000 | 1.0000 | 1.0000 |
| `cotton` (Cotton) | 20 | 0.8696 | 1.0000 | 0.9302 |
| `grapes` (Grapes) | 20 | 1.0000 | 0.9500 | 0.9744 |
| `jute` (Jute) | 20 | 0.9524 | 1.0000 | 0.9756 |
| `kidneybeans` (Kidney Beans) | 20 | 1.0000 | 1.0000 | 1.0000 |
| `lentil` (Lentil) | 20 | 0.9500 | 0.9500 | 0.9500 |
| `maize` (Sweet Corn (Maize)) | 20 | 0.9500 | 0.9500 | 0.9500 |
| `mango` (Mango) | 20 | 0.9524 | 1.0000 | 0.9756 |
| `mothbeans` (Moth Beans) | 20 | 0.9474 | 0.9000 | 0.9231 |
| `mungbean` (Mungbean) | 20 | 1.0000 | 1.0000 | 1.0000 |
| `muskmelon` (Muskmelon) | 20 | 1.0000 | 1.0000 | 1.0000 |
| `orange` (Orange) | 20 | 0.8889 | 0.8000 | 0.8421 |
| `papaya` (Papaya) | 20 | 0.8947 | 0.8500 | 0.8718 |
| `pigeonpeas` (Pigeon Peas) | 20 | 1.0000 | 0.9500 | 0.9744 |
| `pomegranate` (Pomegranate) | 20 | 0.9412 | 0.8000 | 0.8649 |
| `rice` (Rice) | 20 | 1.0000 | 0.9500 | 0.9744 |
| `watermelon` (Watermelon) | 20 | 0.9091 | 1.0000 | 0.9524 |

### Confusion Matrix Summary (Top Misclassifications)

- `pomegranate` -> `apple`: 3 test sample(s)
- `papaya` -> `watermelon`: 2 test sample(s)
- `orange` -> `papaya`: 2 test sample(s)
- `rice` -> `jute`: 1 test sample(s)
- `pomegranate` -> `orange`: 1 test sample(s)
- `pigeonpeas` -> `mango`: 1 test sample(s)
- `papaya` -> `orange`: 1 test sample(s)
- `orange` -> `pomegranate`: 1 test sample(s)
- `orange` -> `apple`: 1 test sample(s)
- `mothbeans` -> `maize`: 1 test sample(s)
- `mothbeans` -> `lentil`: 1 test sample(s)
- `maize` -> `cotton`: 1 test sample(s)
