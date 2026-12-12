#!/bin/bash
# Dashboard widget: CPU temperature as the big value, plus load, memory and
# uptime underneath. Add it from the dashboard: Add widget -> Script.
#
# A widget script prints one JSON object:
#   value / unit  -> the big number      status -> ok | warn | error (colour)
#   items         -> label/value rows underneath
temp=$(awk '{printf "%.1f", $1/1000}' /sys/class/thermal/thermal_zone0/temp)
load=$(cut -d' ' -f1 /proc/loadavg)
mem=$(free -m | awk '/^Mem:/ {printf "%d / %d MB", $3, $2}')
up=$(uptime -p | sed 's/^up //')

status=ok
awk "BEGIN{exit !($temp >= 70)}" && status=warn
awk "BEGIN{exit !($temp >= 80)}" && status=error

cat <<JSON
{"value": "$temp", "unit": "°C", "status": "$status",
 "items": [
   {"label": "Load", "value": "$load"},
   {"label": "Memory", "value": "$mem"},
   {"label": "Uptime", "value": "$up"}
 ]}
JSON
