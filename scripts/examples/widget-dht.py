#!/usr/bin/env python3
"""Dashboard widget: DHT22 temperature and humidity.

Add it from the dashboard: Add widget -> Script -> widget-dht.py.
Wiring and the one-time library install are the same as sensor-dht.py.
A widget script prints one JSON object; see widget-system.sh for the fields.
"""
import json
import time

try:
    import board
    import adafruit_dht
except ImportError:
    print(json.dumps({"value": "—", "status": "error", "items": [
        {"label": "Missing library", "value": "pip3 install adafruit-circuitpython-dht"}]}))
    raise SystemExit(0)

dht = adafruit_dht.DHT22(board.D4)   # adafruit_dht.DHT11 for a DHT11
reading = None
for _ in range(4):                    # DHT reads often fail once or twice
    try:
        t, h = dht.temperature, dht.humidity
        if t is not None and h is not None:
            reading = (t, h)
            break
    except RuntimeError:
        pass
    time.sleep(2)
dht.exit()

if reading is None:
    print(json.dumps({"value": "—", "status": "error",
                      "items": [{"label": "Sensor", "value": "no reading"}]}))
else:
    t, h = reading
    print(json.dumps({
        "value": f"{t:.1f}", "unit": "°C",
        "status": "warn" if t > 30 or t < 5 else "ok",
        "items": [{"label": "Humidity", "value": f"{h:.0f} %"}],
    }))
