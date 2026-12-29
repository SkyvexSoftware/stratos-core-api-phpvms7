# API contract

Every route is under `/api/stratos` on the phpVMS site. Bodies are JSON. Errors are `{"message": "..."}`, with a `state` (the PIREP state number) on a 409.

Authentication is the pilot's phpVMS API key, sent as `Authorization: Bearer <key>` (phpVMS's `X-API-KEY` header works too). A missing or wrong key gets phpVMS's own 401. `GET /` and `POST /pilot/login` need no key.

Every response carries CORS headers, and `OPTIONS` requests are answered without running the action.

## Handshake

### GET /

```json
{ "handler": "Stratos", "api_version": "1.0.0", "module": "StratosCore", "phpvms": "7.0.10" }
```

## Pilot

### POST /pilot/login

Body: `username` (email or pilot ident) and `password`. Returns the pilot (see verify) plus:

- `token`: the pilot's API key.
- `expiry`: a unix timestamp one year ahead.

Errors: 422 when a field is missing, 401 for a wrong password or an account that is not active, 429 after 5 failed attempts a minute (with `Retry-After`).

### GET /pilot/verify

```json
{
  "db_id": 1, "pilot_id": "QVA0001", "first_name": "Jane", "last_name": "Pilot",
  "email": "jane@example.com", "rank": "Captain", "rank_level": 4,
  "rank_image": "", "avatar": "", "profile_url": "https://..."
}
```

### GET /pilot/statistics

`hours_flown`, `flights_flown`, `average_landing_rate`, `pireps_filed`, `total_pay`, `location` and `rank_image`. `flight_streak`, `ff_level` and `ff_status` are always null.

## Reference data

### GET /data/aircraft

Active aircraft: `id`, `code`, `name`, `registration`, `minimum_rank`. `service_ceiling`, `maximum_passengers` and `maximum_cargo` are always null, because phpVMS does not hold them.

### GET /data/airports

`code` (ICAO), `name`, `latitude`, `longitude`.

### GET /data/announcements

phpVMS news, newest first: `id`, `title`, `body`, `publish_date`. `subtitle`, `link` and `image` are null.

### GET /data/news

The same posts in the older shape: `title`, `body`, `posted_at`, `posted_by`.

## Bookings

A booking is one of the pilot's phpVMS bids. If the pilot has an unused SimBrief OFP for the flight, its route, level and distance replace the schedule's.

### GET /flights/bookings

A list of bookings: `bid_id`, `code`, `number`, `departure_airport`, `arrival_airport`, `route` (list of fixes), `flight_level`, `distance` (nmi), `flight_time` (decimal hours), `aircraft` and `aircraft_id`, `aircraft_changeable`, `departure_time`, `arrival_time`, `days_of_week`, `notes`, `logo_light`, `logo_dark`.

### GET /flights/bookings/{bid}/aircraft

```json
{ "changeable": true, "aircraft": [{ "id": 1, "name": "...", "registration": "...", "icao": "B738", "subfleet": "..." }] }
```

404 when the bid is not the pilot's.

### POST /flights/change-aircraft

Body: `bid_id`, `aircraft_id`. Returns the updated booking. 404 for an unknown bid, 422 when the airline reserved the aircraft at booking or the pilot may not fly the one chosen.

### POST /flights/unbook

Body: `bid_id`. Returns `{"bid_id": 1}`. 404 for an unknown bid.

## Flights

A flight is a PIREP. Its id is the `tracking_id`.

### POST /flights/start

Body: `bid_id`, plus optional simulator fields (`aircraft_icao` is used to pick an aircraft when the booking has none). Returns `{"tracking_id": "..."}`.

The PIREP is prefiled with `source` ACARS, `source_name` "Stratos ACARS" and a PIREP field value `Filed by` = "Stratos ACARS", the same as earlier versions wrote, so reports and modules that look for Stratos flights keep finding them. The load (passenger and cargo fares) comes from the pilot's unused SimBrief OFP for the flight, or, without one, from phpVMS's load factors: the flight's own, else the Flights settings, with the passengers' bags taken out of the cargo space as phpVMS's SimBrief form does. If the booking already has a flight in progress, that one is returned. Errors: 404 unknown bid, 422 when no aircraft can be chosen or a module blocked the start.

### POST /flights/update

Body: `uuid` (the tracking id), `phase`, `latitude`, `longitude`, `heading`, `altitude`, `ground_speed`, and `altitude_agl`, `indicated_airspeed` and `vertical_speed` when the airline streams them. Returns 204.

The phase sets the PIREP status to the phpVMS status with the same meaning: BOARDING to BOARDING, PUSH_BACK to PUSHBACK_TOW, TAXI to TAXI, TAKE_OFF to TAKEOFF, CLIMB to INIT_CLIM, CRUISE to ENROUTE, APPROACH to APPROACH, FINAL to ON_FINAL, LANDED to LANDED, DEBOARDING to ARRIVED and PAUSED to PAUSED. phpVMS has no status for DESCENT, GO_AROUND, REJECTED_TAKE_OFF or TAXI_TO_GATE, so those, and any phase that isn't known, leave the status alone. The position is added to the flight path. The first PUSH_BACK or TAXI sets the block off time (TAKE_OFF, CLIMB or CRUISE for a flight tracked from mid-air, never PAUSED), and the first DEBOARDING sets the block on time. Each is set once, and the times sent on complete replace them.

Errors: 404 when the PIREP is not the pilot's, 409 (with `state`) when it is no longer in progress.

### POST /flights/positions

Skyvex Software's batched position updates, for airlines that turn them on in Console (Pro). Instead of every pilot's Stratos posting to `/flights/update`, Skyvex Software posts one request every 15, 30 or 60 seconds carrying every flight's points. It is authenticated with `Authorization: Bearer <webhook secret>`, not a pilot's API key. The secret is the one generated in Console under Settings > Connection > Batched position updates and pasted into Admin > Stratos, where only a hash of it is kept (`stratos.batch_secret` in phpVMS's key-value store). 401 for a missing or wrong secret, or when none is set.

Body:

```json
{
  "sent_at": "2026-12-13T10:00:15Z",
  "flights": [
    {
      "uuid": "PIREP id",
      "pilot_id": 123,
      "positions": [
        { "recorded_at": "2026-12-13T09:59:47Z", "uuid": "PIREP id", "phase": "CRUISE", "latitude": -33.94, "longitude": 151.17, "heading": 182, "altitude": 36000, "ground_speed": 451 }
      ]
    }
  ]
}
```

Each position is the body Stratos would have posted to `/flights/update`, plus `recorded_at`. `pilot_id` is the pilot's phpVMS user id, and may be null, which skips the ownership check. Positions are written oldest first through the same code as `/flights/update`, so the phase sets the status and block times, the position goes on the flight path with `recorded_at` as its time, and the module and phpVMS events fire for each one (a `FlightUpdating` listener finds the position in `request()`, merged over the batch body). The PIREP is touched once after its last position.

Returns 200 with one result per flight, so one bad flight never fails the others:

```json
{ "results": [
  { "uuid": "...", "status": "ok" },
  { "uuid": "...", "status": "not_found" },
  { "uuid": "...", "status": "not_in_progress", "state": 1 },
  { "uuid": "...", "status": "error", "message": "..." }
] }
```

`not_found` means no PIREP with that id belongs to `pilot_id`. `not_in_progress` means it is neither in progress nor paused, and carries its `state`. An empty `flights` array is Console's Test connection call and returns `{"results": []}`.

### POST /flights/complete

Body: JSON with `tracking_id`, `status`, `flight_time` (hours), `landing_rate` (fpm), `fuel_used`, `block_fuel`, `zfw`, `simulator_version`, `comments`, `history`, `flight_log`, `landing_report`, `network`, `plugin_data`, optional `block_off_time` and `block_on_time` (ISO 8601, the real time Stratos recorded at blocks off and blocks on), and the airline's submission fields under `additional_fields`. Returns 204.

Plugin files arrive as multipart: the same JSON in a `payload` field, and one file part per attachment.

The module keeps only the landing report, in `stratos_landing_reports`, and only when one was sent. The PIREP is filed through phpVMS (so auto-accept, awards and bid removal run as usual). Each entry in `additional_fields` is saved as a PIREP field value: one that matches a phpVMS PIREP field (by name, then slug) takes that field's name, and any other keeps its key. With the admin page's "Save every value Stratos sends" off, only the matching ones are saved. Submission fields sent at the top level are ignored. `simulator_version` is always saved as a PIREP field. The flight log and comments become ACARS log lines.

A flight with `status` `diverted` also carries:

```json
"diversion": {
  "planned_arrival": "YMML", "actual_arrival": "YSSY",
  "latitude": -33.9461, "longitude": 151.1772,
  "reason": "weather", "reason_label": "Weather", "reason_text": null
}
```

`actual_arrival` is saved as the PIREP field value "Diversion Airport" and the reason (`reason_text`, else `reason_label`, else `reason`) as "Diversion Reason", whatever the admin page's switch says. phpVMS's own diversion handling then moves the arrival, aircraft and pilot, and the module sets the status to DIVERTED. With "Create a repositioning flight when a pilot diverts" on, it also creates the flight from there to the booked arrival. A diversion that's missing or can't be read, or an airport phpVMS doesn't have, never stops the filing: the PIREP files at the booked arrival.

Plugin data, files and anything else in the body are there for a `FlightCompleting` listener to read from the request (see [events.md](events.md)), so a VA module can keep what it needs.

Errors: 404 and 409 as for update, 413 when a multipart upload was too large to arrive, 422 for an unreadable report or a blocked filing, 500 when it could not be filed (Stratos may try again).

### POST /flights/cancel

No body needed. Cancels the pilot's most recently updated flight in progress (or `tracking_id` if sent). Returns 204. 404 when there is none.

422 when a listener blocked the cancel.

409 when `tracking_id` names a flight that is already finished.
