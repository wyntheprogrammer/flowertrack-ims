"""Learn how spoilage varies with days since receipt, independently of ARIMA."""

from collections import defaultdict
from datetime import date


def pooled_rate(rows):
    """Weight by stems exposed, including stock with zero observed losses."""
    return sum(loss for stock, loss in rows) / sum(stock for stock, loss in rows)


def learn_age_profile(history):
    """Reserve later deliveries for checking the pattern seen in earlier ones."""
    receipts = sorted({day for row in history for day in row.get("receipts", {})})
    if len(receipts) < 5:
        return {}

    # Require at least three earlier deliveries and two later checks per age.
    split = min(len(receipts) - 2, len(receipts) * 2 // 3)
    cutoff = receipts[split]
    earlier = defaultdict(list)
    later = defaultdict(list)
    for row in history:
        observed = row["observation_date"]
        for received, counts in row.get("receipts", {}).items():
            if received > observed:
                continue
            age = (date.fromisoformat(observed) - date.fromisoformat(received)).days
            if observed < cutoff:
                earlier[age].append(counts)
            elif received >= cutoff:
                later[age].append(counts)

    ages = [age for age in earlier if len(earlier[age]) >= 3 and len(later[age]) >= 2]
    if len(ages) < 2:
        return {}
    baseline = pooled_rate([row for age in ages for row in earlier[age]])
    if baseline <= 0 or baseline >= 1:
        return {}

    factors = {}
    pooled_error = 0.0
    age_error = 0.0
    for age in ages:
        samples = earlier[age]
        # Add one average-sized delivery at the pooled rate to soften extremes.
        estimate = (pooled_rate(samples) * len(samples) + baseline) / (len(samples) + 1)
        factors[f"day_{age}"] = estimate / baseline
        for stock, loss in later[age]:
            actual = loss / stock
            pooled_error += stock * (actual - baseline) ** 2
            age_error += stock * (actual - estimate) ** 2

    # Keep the whole pattern only if it improves on unseen deliveries.
    return factors if age_error < pooled_error else {}


def batch_forecasts(result, payload, batches):
    """Apply supported age factors to the next seven days, leaving flower rates intact."""
    profile = payload.get("age_profile")
    if not profile or result.get("method") != "Flower ARIMA":
        return {}
    start = date.fromisoformat(payload["as_of_date"])
    rates = result["daily_rate_forecasts"][:7]
    adjusted = {}
    for batch_id, received in batches.items():
        age = (start - date.fromisoformat(received)).days
        factors = [profile.get(f"day_{age + day}") for day in range(7)]
        # Never extrapolate beyond the observed ages or invent a shelf life.
        if age >= 1 and len(rates) == 7 and any(factors):
            adjusted[str(batch_id)] = [
                min(1.0, rate * factor) if factor is not None else rate
                for rate, factor in zip(rates, factors)
            ]
    return adjusted
