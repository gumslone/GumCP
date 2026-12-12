#!/usr/bin/env python3
"""Dashboard widget: current weather from Open-Meteo (free, no API key).

Shows how a script can fetch any JSON API and reshape it for a widget.
Change LAT / LON to your location. For a JSON URL that needs no reshaping,
use a "JSON from a URL" widget with a value path instead of a script.
"""
import json
import urllib.request

LAT, LON = 52.52, 13.41   # Berlin — change to yours

url = ("https://api.open-meteo.com/v1/forecast"
       f"?latitude={LAT}&longitude={LON}"
       "&current=temperature_2m,relative_humidity_2m,wind_speed_10m")
try:
    with urllib.request.urlopen(url, timeout=8) as r:
        cur = json.load(r)["current"]
except Exception as e:
    print(json.dumps({"value": "—", "status": "error",
                      "items": [{"label": "Error", "value": str(e)[:80]}]}))
    raise SystemExit(0)

print(json.dumps({
    "value": f"{cur['temperature_2m']:.1f}", "unit": "°C",
    "items": [
        {"label": "Humidity", "value": f"{cur['relative_humidity_2m']} %"},
        {"label": "Wind", "value": f"{cur['wind_speed_10m']} km/h"},
    ],
}))
