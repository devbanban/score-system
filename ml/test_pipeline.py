"""Verify the saved dataset, time boundary, fitted preprocessing and split hygiene."""
import csv
import hashlib
import json
import unittest
from collections import Counter
from datetime import datetime, timedelta

import numpy as np
from sklearn.impute import SimpleImputer
from sklearn.preprocessing import StandardScaler

from train_demo import FEATURES, PARITY_SAMPLE_ROWS, ROOT, TARGET, generate, vector


class PipelineTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        artifacts = ROOT / 'ml' / 'artifacts'
        cls.report = json.loads((artifacts / 'evaluation.json').read_text())
        cls.model = json.loads((ROOT / 'includes' / 'models' / 'risk_synthetic_v1.json').read_text())
        cls.cases = json.loads((artifacts / 'parity_cases.json').read_text())
        cls.csv_path = artifacts / 'synthetic_students.csv'
        cls.n = cls.model['dataset']['rows']

    def rows(self):
        with self.csv_path.open(newline='', encoding='utf-8') as stream:
            yield from csv.DictReader(stream)

    def test_exact_dataset_and_split(self):
        self.assertEqual(self.n, 100000)
        self.assertEqual(len(self.cases), PARITY_SAMPLE_ROWS)
        parity_ids = [c['row']['synthetic_id'] for c in self.cases]
        expected_indexes = np.linspace(1, self.n, PARITY_SAMPLE_ROWS, dtype=int)
        self.assertEqual(parity_ids, [f'SYN-{i:04d}' for i in expected_indexes])
        self.assertEqual(len(set(parity_ids)), PARITY_SAMPLE_ROWS)

        split_sets = {k: set(v) for k, v in self.report['split_ids'].items()}
        expected_splits = {'train': 70000, 'validation': 15000, 'test': 15000}
        self.assertEqual({k: len(v) for k, v in split_sets.items()}, expected_splits)
        self.assertFalse(split_sets['train'] & split_sets['test'])
        self.assertFalse(split_sets['train'] & split_sets['validation'])
        self.assertFalse(split_sets['test'] & split_sets['validation'])

        seen_ids = set()
        split_counts = Counter()
        for row in self.rows():
            synthetic_id = row['synthetic_id']
            self.assertNotIn(synthetic_id, seen_ids)
            seen_ids.add(synthetic_id)
            split_counts[row['split']] += 1
            self.assertIn(synthetic_id, split_sets[row['split']])
        self.assertEqual(len(seen_ids), self.n)
        self.assertEqual(dict(split_counts), expected_splits)
        self.assertEqual(set.union(*split_sets.values()), seen_ids)
        self.assertEqual(hashlib.sha256(self.csv_path.read_bytes()).hexdigest(), self.model['dataset']['sha256'])

    def test_labels_are_future_only(self):
        self.assertEqual(self.model['feature_names'], FEATURES)
        self.assertNotIn(TARGET, FEATURES)
        self.assertNotIn('future_missed_count', FEATURES)
        count = 0
        for row in self.rows():
            cutoff = datetime.fromisoformat(row['cutoff_at'])
            observed = datetime.fromisoformat(row['label_observed_at'])
            self.assertEqual(observed - cutoff, timedelta(days=7))
            future_missed = int(row['future_missed_count'])
            due_soon = int(row['due_soon_count'])
            self.assertEqual(int(row[TARGET]), int(future_missed > 0))
            self.assertLessEqual(future_missed, due_soon)
            self.assertEqual(row['data_source'], 'synthetic')
            self.assertEqual(sum(int(row[k]) for k in [
                'missing_count', 'late_count', 'submitted_count',
                'overdue_unrecorded_count', 'due_soon_count']), int(row['total_assignments']))
            self.assertLessEqual(float(row['score_sum']), float(row['max_sum']))
            self.assertGreaterEqual(float(row['score_sum']), 0)
            count += 1
        self.assertEqual(count, self.n)

    def test_reproducible_generation(self):
        repeated = generate(1000, self.model['dataset']['seed'])
        first_rows = []
        for index, row in enumerate(self.rows()):
            if index == 1000:
                break
            first_rows.append(row)
        self.assertEqual(len(first_rows), 1000)
        for expected, saved in zip(repeated, first_rows):
            for key, value in expected.items():
                if isinstance(value, int):
                    self.assertEqual(int(saved[key]), value)
                elif isinstance(value, float):
                    self.assertEqual(float(saved[key]), value)
                else:
                    self.assertEqual(saved[key], value)

    def test_preprocessing_is_train_only(self):
        x_train = np.array([vector(row) for row in self.rows() if row['split'] == 'train'])
        self.assertEqual(len(x_train), 70000)
        imp = SimpleImputer(strategy='median').fit(x_train)
        scaled = StandardScaler().fit(imp.transform(x_train))
        np.testing.assert_allclose(imp.statistics_, self.model['imputer'], rtol=1e-12)
        np.testing.assert_allclose(scaled.mean_, self.model['mean'], rtol=1e-12)
        np.testing.assert_allclose(scaled.scale_, self.model['scale'], rtol=1e-12)
        self.assertEqual(self.report['model_version'], self.model['model_version'])
        self.assertEqual(self.report['test']['n'], 15000)
        self.assertEqual(sum(map(sum, self.report['test']['confusion_matrix'])), 15000)


if __name__ == '__main__':
    unittest.main()
