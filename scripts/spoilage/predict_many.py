"""Forecast each requested flower once in a shared Python process."""

import json
import sys

from batch_age import batch_forecasts
from predict import predict


def predict_many(items):
    """Keep successful forecasts when another flower fails."""
    results = {}
    for item in items:
        key = str(item["key"])
        if key in results:
            raise ValueError("Duplicate flower key.")
        try:
            results[key] = predict(item["payload"])
            if item.get("batches"):
                results[key]["batch_rates"] = batch_forecasts(results[key], item["payload"], item["batches"])
        except Exception as error:
            results[key] = {"status": "Error", "message": str(error)}
    return {"status": "ok", "results": results}


if __name__ == "__main__":
    try:
        request = json.load(sys.stdin)
        response = predict_many(request["items"])
        print(json.dumps(response, allow_nan=False))
    except Exception as error:
        print(json.dumps({"status": "Error", "message": str(error)}))
        sys.exit(1)
