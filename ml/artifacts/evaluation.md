# Synthetic model evaluation

SYNTHETIC DEMONSTRATION ONLY — these results are not evidence about real students.

- Model: logreg-synthetic-v1-09edec30ca66
- Records: 100000 unique fictional students; splits: {'train': 70000, 'validation': 15000, 'test': 15000}
- Target: at least one newly due assignment missed in the following 7 days.
- Seed: 20260908; data SHA-256: 7484fedc0964a59e7ba1724f7f431165eddd6afb6c26badcd51a876b3460adf1
- F1-selected validation threshold: 0.4; high tier (demo rule): 0.75
- Held-out accuracy: 0.7167
- Precision: 0.6910; recall: 0.8404
- F1: 0.7584; ROC AUC: 0.8136
- Average precision: 0.8366; Brier: 0.1762
- Confusion matrix (actual rows 0/1, predicted columns 0/1): [[4080, 2983], [1267, 6670]]

The downloadable CSV contains every row. The web demo and PHP/Python parity check use
1000 deterministic rows spread across the full dataset to keep requests small.
See evaluation.json for exact split membership, metrics and the prevalence baseline.
The future label is sampled independently of the old PHP scoring rules, from a
synthetic behaviour simulator. Both datasets still share the simulator's assumptions.
The fitted coefficients learn those assumptions, not evidence from a school.
All imputing/scaling/fitting uses training rows only; no future outcome is a feature.
The validation set selects the operating threshold; the test set stays held out.
No real-world calibration, fairness, intervention effects or external validity is claimed.
