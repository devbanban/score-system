"""Reproducible SYNTHETIC-ONLY demonstration. Never reads the school database.

One row = one fictional student at one cutoff; the target is a newly due task
missed in the following seven days. Future outcomes and hidden traits are never
model inputs. This demonstrates a pipeline, not real-world educational validity.
"""
from __future__ import annotations

import argparse
import csv
import hashlib
import io
import json
import platform
import warnings
from datetime import datetime, timedelta, timezone
from pathlib import Path

import numpy as np
import sklearn
from sklearn.exceptions import ConvergenceWarning
from sklearn.impute import SimpleImputer
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import (accuracy_score, average_precision_score, brier_score_loss,
                            confusion_matrix, f1_score, precision_score, recall_score,
                            roc_auc_score)
from sklearn.model_selection import train_test_split
from sklearn.pipeline import make_pipeline
from sklearn.preprocessing import StandardScaler

ROOT = Path(__file__).resolve().parents[1]
FEATURES = ['missing_rate', 'late_rate', 'overdue_missing_rate', 'due_soon_count',
            'average_percent', 'score_missing', 'graded_fraction']
TARGET = 'missed_new_deadline_next_7d'
SCHEMA = 'scorecheck-risk-features-v2'
PARITY_SAMPLE_ROWS = 1000


def sigmoid(z):
    return 1.0 / (1.0 + np.exp(-z))


def generate(n: int, seed: int) -> list[dict]:
    rng = np.random.default_rng(seed)
    rows = []
    for i in range(n):
        # Hidden behaviour drives separate historical and future simulations.
        # These traits are not exported and are NOT fitted/baseline coefficients.
        engagement = rng.beta(2.0, 2.0)
        ability = rng.beta(3.0, 2.0)
        friction = rng.normal(0, 0.6)
        history_n = int(rng.integers(6, 31))
        due_soon = int(rng.integers(1, 6))
        p_missing = float(sigmoid(1.8 - 5.5 * engagement + friction))
        p_late_given_sent = float(sigmoid(0.7 - 3 * engagement + 0.5 * friction))
        pending = missing = late = submitted = graded = 0
        score_sum = 0.0
        for _ in range(history_n):
            # Unrecorded teacher data is explicitly unknown, not student failure.
            if rng.random() < 0.08:
                pending += 1
            elif rng.random() < p_missing:
                missing += 1
            else:
                if rng.random() < p_late_given_sent:
                    late += 1
                else:
                    submitted += 1
                if rng.random() < 0.85:
                    graded += 1
                    score_sum += float(np.clip(30 + 45 * ability + 20 * engagement
                                               + rng.normal(0, 12), 0, 100))
        if rng.random() < 0.10:
            graded, score_sum = 0, 0.0  # Some valid records have no grades yet.
        # Future shock is unknown at cutoff. Draw outcomes separately, with noise.
        future_shock = rng.normal(0, 0.8)
        p_future_missing = float(sigmoid(1.4 - 5.5 * engagement + friction
                                         + future_shock + 0.12 * (due_soon - 1)))
        future_missed = int(rng.binomial(due_soon, p_future_missing))
        cutoff = datetime(2026, 1, 1, 12, tzinfo=timezone.utc) + timedelta(days=i % 180)
        rows.append({
            'synthetic_id': f'SYN-{i + 1:04d}', 'data_source': 'synthetic',
            'cutoff_at': cutoff.isoformat(),
            'label_observed_at': (cutoff + timedelta(days=7)).isoformat(),
            'total_assignments': history_n + due_soon,
            'missing_count': missing, 'late_count': late,
            'submitted_count': submitted,
            'overdue_missing_count': missing,
            'overdue_unrecorded_count': pending,
            'due_soon_count': due_soon, 'graded_count': graded,
            'score_sum': round(score_sum, 2), 'max_sum': graded * 100,
            'future_missed_count': future_missed, TARGET: int(future_missed > 0),
        })
    return rows


def vector(row: dict) -> list[float]:
    total = float(row['total_assignments'])
    # Match PHP rounding; fixed imputation indicator is an input, not a label.
    avg = float(np.floor(float(row['score_sum']) * 100 / float(row['max_sum']) * 10 + 0.5) / 10) \
        if float(row['max_sum']) > 0 else np.nan
    return [float(row['missing_count']) / total, float(row['late_count']) / total,
            float(row['overdue_missing_count']) / total, float(row['due_soon_count']),
            avg, float(np.isnan(avg)), float(row['graded_count']) / total]


def metrics(y, probability, threshold) -> dict:
    pred = np.asarray(probability) >= threshold
    return {
        'n': len(y), 'positive_count': int(np.sum(y)), 'threshold': threshold,
        'accuracy': float(accuracy_score(y, pred)),
        'precision': float(precision_score(y, pred, zero_division=0)),
        'recall': float(recall_score(y, pred, zero_division=0)),
        'f1': float(f1_score(y, pred, zero_division=0)),
        'roc_auc': float(roc_auc_score(y, probability)),
        'average_precision': float(average_precision_score(y, probability)),
        'brier_score': float(brier_score_loss(y, probability)),
        'confusion_matrix': confusion_matrix(y, pred, labels=[0, 1]).tolist(),
    }


def json_write(path: Path, data):
    path.parent.mkdir(parents=True, exist_ok=True)
    temp = path.with_suffix(path.suffix + '.tmp')
    temp.write_text(json.dumps(data, ensure_ascii=False, indent=2, allow_nan=False) + '\n', encoding='utf-8')
    temp.replace(path)


def train(n: int, seed: int, out: Path, model_path: Path):
    rows = generate(n, seed)
    x = np.array([vector(r) for r in rows])
    y = np.array([r[TARGET] for r in rows])
    indices = np.arange(n)
    train_idx, rest = train_test_split(indices, test_size=0.30, stratify=y, random_state=seed)
    val_idx, test_idx = train_test_split(rest, test_size=0.50, stratify=y[rest], random_state=seed + 1)
    # Fit imputer/scaler/model ONLY on training rows. Validation chooses a threshold.
    pipeline = make_pipeline(SimpleImputer(strategy='median'), StandardScaler(),
                             LogisticRegression(C=1.0, solver='lbfgs', max_iter=2000, random_state=seed))
    with warnings.catch_warnings():
        warnings.simplefilter('error', ConvergenceWarning)
        pipeline.fit(x[train_idx], y[train_idx])
    val_p = pipeline.predict_proba(x[val_idx])[:, 1]
    candidates = [round(t, 2) for t in np.arange(0.15, 0.81, 0.01)]
    threshold = max(candidates, key=lambda t: (f1_score(y[val_idx], val_p >= t), t))
    high_threshold = round(min(0.95, max(0.75, threshold + 0.15)), 2)
    # This is the only evaluation on the held-out test set. Never refit on it.
    test_p = pipeline.predict_proba(x[test_idx])[:, 1]
    test_metrics = metrics(y[test_idx], test_p, threshold)
    dummy_p = np.full(len(test_idx), np.mean(y[train_idx]))

    split_ids = {'train': train_idx, 'validation': val_idx, 'test': test_idx}
    assert len(set(train_idx) | set(val_idx) | set(test_idx)) == n
    for split, ids in split_ids.items():
        for idx in ids:
            rows[int(idx)]['split'] = split
    out.mkdir(parents=True, exist_ok=True)
    csv_buffer = io.StringIO(newline='')
    writer = csv.DictWriter(csv_buffer, fieldnames=list(rows[0]), lineterminator='\n')
    writer.writeheader()
    writer.writerows(rows)
    csv_bytes = csv_buffer.getvalue().encode('utf-8')
    (out / 'synthetic_students.csv').write_bytes(csv_bytes)
    dataset_hash = hashlib.sha256(csv_bytes).hexdigest()
    imputer, scaler, classifier = pipeline.steps[0][1], pipeline.steps[1][1], pipeline.steps[2][1]
    model = {
        'schema_version': 1, 'feature_schema': SCHEMA,
        'model_kind': 'logistic_regression', 'data_source': 'synthetic',
        'usage': 'demonstration_only', 'target': TARGET, 'horizon_days': 7,
        'trained_at': datetime.now(timezone.utc).isoformat(),
        'feature_names': FEATURES, 'imputer': imputer.statistics_.tolist(),
        'mean': scaler.mean_.tolist(), 'scale': scaler.scale_.tolist(),
        'coefficients': classifier.coef_[0].tolist(), 'intercept': float(classifier.intercept_[0]),
        'thresholds': {'medium': threshold, 'high': high_threshold},
        'dataset': {'rows': n, 'sha256': dataset_hash, 'seed': seed,
                    'splits': {k: len(v) for k, v in split_ids.items()}},
        'validation': metrics(y[val_idx], val_p, threshold), 'test': test_metrics,
        'training_ranges': {name: [float(np.nanmin(x[train_idx, i])), float(np.nanmax(x[train_idx, i]))]
                            for i, name in enumerate(FEATURES)},
        'runtime': {'python': platform.python_version(), 'numpy': np.__version__, 'sklearn': sklearn.__version__},
    }
    identity = {k: model[k] for k in ['feature_schema', 'dataset', 'coefficients', 'intercept',
                                     'imputer', 'mean', 'scale', 'thresholds']}
    digest = hashlib.sha256(json.dumps(identity, sort_keys=True).encode()).hexdigest()[:12]
    model['model_version'] = f'logreg-synthetic-v1-{digest}'
    json_write(model_path, model)
    report = {
        'model_version': model['model_version'], 'data_source': 'synthetic',
        'limitation': 'Synthetic demonstration only; not evidence of accuracy or benefit for real students.',
        'target': TARGET, 'feature_names': FEATURES, 'dataset': model['dataset'],
        'split_ids': {k: [rows[int(i)]['synthetic_id'] for i in v] for k, v in split_ids.items()},
        'threshold_selection': 'Maximum F1 on validation only; tie -> larger threshold. High tier is a demo display rule.',
        'validation': model['validation'], 'test': test_metrics,
        'dummy_train_prevalence_baseline': metrics(y[test_idx], dummy_p, 0.5),
        'confusion_matrix_layout': 'rows actual [0,1], columns predicted [0,1]',
        'runtime': model['runtime'],
    }
    json_write(out / 'evaluation.json', report)
    # Keep serving/parity fixtures bounded. Training and metrics still use every row.
    all_p = pipeline.predict_proba(x)[:, 1]
    sample_count = min(PARITY_SAMPLE_ROWS, n)
    sample_idx = np.linspace(0, n - 1, sample_count, dtype=int)
    assert len(np.unique(sample_idx)) == sample_count
    # Expected probabilities come from scikit-learn, not a reimplementation.
    json_write(out / 'parity_cases.json', [
        {'row': rows[int(i)], 'probability': float(all_p[int(i)])}
        for i in sample_idx
    ])
    json_write(out / 'demo_cases.json', [
        {'row': rows[int(i)], 'actual': int(y[int(i)]), 'probability': float(all_p[int(i)])}
        for i in sample_idx
    ])
    summary = f'''# Synthetic model evaluation

SYNTHETIC DEMONSTRATION ONLY — these results are not evidence about real students.

- Model: {model['model_version']}
- Records: {n} unique fictional students; splits: {model['dataset']['splits']}
- Target: at least one newly due assignment missed in the following 7 days.
- Seed: {seed}; data SHA-256: {dataset_hash}
- F1-selected validation threshold: {threshold}; high tier (demo rule): {high_threshold}
- Held-out accuracy: {test_metrics['accuracy']:.4f}
- Precision: {test_metrics['precision']:.4f}; recall: {test_metrics['recall']:.4f}
- F1: {test_metrics['f1']:.4f}; ROC AUC: {test_metrics['roc_auc']:.4f}
- Average precision: {test_metrics['average_precision']:.4f}; Brier: {test_metrics['brier_score']:.4f}
- Confusion matrix (actual rows 0/1, predicted columns 0/1): {test_metrics['confusion_matrix']}

The downloadable CSV contains every row. The web demo and PHP/Python parity check use
{sample_count} deterministic rows spread across the full dataset to keep requests small.
See evaluation.json for exact split membership, metrics and the prevalence baseline.
The future label is sampled independently of the old PHP scoring rules, from a
synthetic behaviour simulator. Both datasets still share the simulator's assumptions.
The fitted coefficients learn those assumptions, not evidence from a school.
All imputing/scaling/fitting uses training rows only; no future outcome is a feature.
The validation set selects the operating threshold; the test set stays held out.
No real-world calibration, fairness, intervention effects or external validity is claimed.
'''
    (out / 'evaluation.md').write_text(summary, encoding='utf-8')
    print(json.dumps({'model': model['model_version'], 'records': n, 'splits': model['dataset']['splits'],
                      'test': test_metrics}, indent=2))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--rows', type=int, default=100000)
    parser.add_argument('--seed', type=int, default=20260908)
    parser.add_argument('--output-dir', type=Path, default=ROOT / 'ml' / 'artifacts')
    parser.add_argument('--model-path', type=Path, default=ROOT / 'includes' / 'models' / 'risk_synthetic_v1.json')
    args = parser.parse_args()
    if args.rows < 1000:
        parser.error('Use at least 1000 synthetic rows for this demonstration.')
    train(args.rows, args.seed, args.output_dir, args.model_path)
