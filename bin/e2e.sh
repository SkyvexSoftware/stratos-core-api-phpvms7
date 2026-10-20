#!/usr/bin/env bash
# Development check, not shipped. Flies the pilot's first booking through the API:
# verify, bookings, start, three updates, complete, then complete again (expects 409).
#
# Usage: bin/e2e.sh <pilot api key> [base url]
# The pilot needs a bid (PUT /api/user/bids with X-API-KEY) and an aircraft for it.
set -euo pipefail

KEY=${1:?usage: bin/e2e.sh <pilot api key> [base url]}
BASE=${2:-https://phpvms7.test/api/stratos}

call() { # method path [json] -> prints "status body"
  curl -sk -X "$1" "$BASE$2" -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' \
    -H 'Accept: application/json' ${3:+-d "$3"} -w ' %{http_code}'
}

step() { echo "== $1"; }

step "verify"; call GET /pilot/verify; echo
step "bookings"; BOOKINGS=$(call GET /flights/bookings); echo "$BOOKINGS"
BID=$(echo "$BOOKINGS" | php -r '$j = json_decode(preg_replace("/ \d{3}$/", "", stream_get_contents(STDIN)), true); echo $j[0]["bid_id"] ?? "";')
[ -n "$BID" ] || { echo "no booking to fly"; exit 1; }

step "aircraft"; AIRCRAFT=$(call GET "/flights/bookings/$BID/aircraft"); echo "$AIRCRAFT"
AIRCRAFT_ID=$(echo "$AIRCRAFT" | php -r '$j = json_decode(preg_replace("/ \d{3}$/", "", stream_get_contents(STDIN)), true); echo $j["aircraft"][0]["id"] ?? "";')
if [ -n "$AIRCRAFT_ID" ]; then
  step "change-aircraft"; call POST /flights/change-aircraft "{\"bid_id\":$BID,\"aircraft_id\":$AIRCRAFT_ID}"; echo
fi

step "start"; START=$(call POST /flights/start "{\"bid_id\":$BID,\"aircraft_icao\":\"B738\"}"); echo "$START"
TRACKING=$(echo "$START" | php -r '$j = json_decode(preg_replace("/ \d{3}$/", "", stream_get_contents(STDIN)), true); echo $j["tracking_id"] ?? "";')
[ -n "$TRACKING" ] || { echo "no tracking id"; exit 1; }
echo "tracking_id=$TRACKING"

LAT=-27.38; LON=153.12
for PHASE in TAXI CRUISE LANDED; do
  step "update $PHASE"
  call POST /flights/update "{\"uuid\":\"$TRACKING\",\"bid_id\":$BID,\"phase\":\"$PHASE\",\"latitude\":$LAT,\"longitude\":$LON,\"heading\":180,\"altitude\":30000,\"ground_speed\":450}"; echo
  LAT=$(php -r "echo $LAT - 3;"); LON=$(php -r "echo $LON - 0.5;")
done

COMPLETE="{\"tracking_id\":\"$TRACKING\",\"bid_id\":$BID,\"status\":\"completed\",\"flight_time\":1.4,\"landing_rate\":-180,\"fuel_used\":5200,\"simulator_version\":\"MSFS 2024\",\"comments\":[{\"timestamp\":\"2026-10-20T01:00:00Z\",\"event\":\"Smooth flight\"}],\"history\":[{\"time\":\"2026-10-20T00:00:00Z\",\"latitude\":-27.38,\"longitude\":153.12,\"alt\":0,\"gs\":0},{\"time\":\"2026-10-20T01:00:00Z\",\"latitude\":-33.94,\"longitude\":151.17,\"alt\":0,\"gs\":0}],\"flight_log\":[{\"timestamp\":\"2026-10-20T00:00:00Z\",\"event\":\"Pushback\"}],\"landing_report\":{\"compositeScore\":88,\"grade\":\"A\",\"touchdown\":{\"gForce\":1.12,\"latitude\":-33.94,\"longitude\":151.17}}}"
step "complete"; call POST /flights/complete "$COMPLETE"; echo
step "complete again (expect 409)"; call POST /flights/complete "$COMPLETE"; echo
step "logbook stats"; curl -sk -o /dev/null -w '%{http_code}\n' "$BASE/logbook/stats" -H "Authorization: Bearer $KEY" -H 'Accept: application/json'
echo "pirep: $TRACKING"
