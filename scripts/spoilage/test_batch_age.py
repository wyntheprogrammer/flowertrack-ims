import unittest
from datetime import date, timedelta

from batch_age import batch_forecasts, learn_age_profile


def deliveries(count=6, reverse=False):
    rows = []
    for index in range(count):
        received = date(2026, 1, 1) + timedelta(days=index * 15)
        for age in range(15):
            older = age >= 8
            if reverse and index >= 4:
                older = not older
            rows.append({
                "observation_date": (received + timedelta(days=age)).isoformat(),
                "receipts": {received.isoformat(): [100, 18 if older else 1]},
            })
    return rows


class BatchAgeTest(unittest.TestCase):
    def test_age_on_each_forecast_day_and_unmodified_flower_path(self):
        payload = {"as_of_date": "2026-04-02", "age_profile": learn_age_profile(deliveries())}
        result = {"method": "Flower ARIMA", "daily_rate_forecasts": [0.05] * 365}
        batches = {"new": "2026-04-01", "old": "2026-03-25", "mixed": "2026-03-28",
                   "unsupported": "2026-03-01"}
        paths = batch_forecasts(result, payload, batches)
        self.assertLess(max(paths["new"]), 0.05)
        self.assertGreater(min(paths["old"]), 0.05)
        self.assertEqual(paths["new"][:3] + paths["old"][:4], paths["mixed"])
        self.assertNotIn("unsupported", paths)
        self.assertEqual([0.05] * 365, result["daily_rate_forecasts"])
        result["method"] = "Flower historical fallback"
        self.assertEqual({}, batch_forecasts(result, payload, batches))

    def test_partial_coverage_preserves_each_unseen_days_original_rate(self):
        profile = {"day_25": 1.5, "day_27": 2.0}
        payload = {"as_of_date": "2026-12-26", "age_profile": profile}
        rates = [0.1, 0.04, 0.06, 0.02, 0.01, 0.03, 0.07]
        result = {"method": "Flower ARIMA", "daily_rate_forecasts": rates}
        paths = batch_forecasts(result, payload, {"old": "2026-12-01", "new": "2026-12-25"})
        self.assertAlmostEqual(0.15, paths["old"][0])
        self.assertEqual([0.04, 0.12, 0.02, 0.01, 0.03, 0.07], paths["old"][1:])
        self.assertNotIn("new", paths)

    def test_sparse_reversed_and_flat_patterns_fall_back(self):
        self.assertEqual({}, learn_age_profile(deliveries(4)))
        self.assertEqual({}, learn_age_profile(deliveries(reverse=True)))
        rows = deliveries()
        for row in rows:
            for counts in row["receipts"].values():
                counts[1] = 0
        self.assertEqual({}, learn_age_profile(rows))
