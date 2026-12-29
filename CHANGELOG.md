# Changelog

## 1.2.0 - 2026-12-29

### Added

- Flights Stratos files as diverted go through phpVMS's own diversion handling, which moves the aircraft, the pilot and the PIREP's arrival to the airport they landed at. The PIREP gets "Diversion Airport" and "Diversion Reason" field values and the status Diverted.
- A Diversions card on Admin > Stratos, with an option to create a repositioning flight from the diversion airport to the booked arrival. It's off by default.
- "Handle PIREP diversion" is in the admin page's list of phpVMS settings that change Stratos.

## 1.1.0 - 2026-12-13

### Added

- `POST /api/stratos/flights/positions`, for Skyvex Software's batched position updates (Pro). One request carries many flights' points, each written exactly as `/flights/update` writes it, with the flight path time taken from when the point was recorded. Every flight gets its own result, so one bad flight never fails the others.
- A Webhook secret field on Admin > Stratos. Paste in the secret from Console (Settings > Connection > Batched position updates); only a hash is stored, and it can be removed again.

### Changed

- Position updates are written by one shared service, so `/flights/update` and the batch endpoint behave identically. `/flights/update` itself is unchanged.

## 1.0.1 - 2026-12-02

### Fixed

- A flight started without a SimBrief OFP gets its passengers and cargo from phpVMS's load factors again, as 0.3.6 did, so its PIREP has fares. The flight's own load factor wins over the Flights settings, the separate cargo load factor applies when it's turned on, and the passengers' bags come out of the cargo space. An OFP's load is still used when there is one.
- A flight started on 1.0.0 without a load gets one when it's filed.

## 1.0.0 - 2026-10-20

A rewrite of the module on phpVMS's own services.

### Added

- Landing reports are kept in `stratos_landing_reports`. Other modules read the rest of the flight report, plugin data and files included, through `request()` in a `FlightCompleting` listener.
- Five events (`FlightStarting`, `FlightUpdating`, `FlightCompleting`, `LandingReportStored`, `FlightCancelling`) for other modules. They carry the phpVMS models they're about, and listeners read what Stratos sent through `request()`.
- Starting a flight picks up the pilot's unused SimBrief OFP for the load and route.
- Filing a flight links a SimBrief OFP generated after the flight started, so its aircraft is released straight away.
- Flight updates set the PIREP's block off time at pushback and block on time at deboarding, so a pause at the gate no longer counts as departure.
- Completing a flight writes the block off and block on times Stratos recorded, and position reports keep the AGL altitude, indicated airspeed and vertical speed when the airline streams them.

- An admin page at Admin > Stratos: the Stratos endpoint URL to copy, the module and phpVMS versions, the phpVMS settings that change what pilots see in Stratos, recent Stratos activity, and links to the airline's pages in Stratos Console once its Stratos ID is saved.

### Changed

- Flight phases map only to the phpVMS status with the same meaning. Descent, go-around, rejected takeoff and taxi in have no phpVMS status, so they leave it as it was, and deboarding is ARRIVED (phpVMS retired ON_BLOCK).
- `rank_level` counts the ranks that need fewer hours than the pilot's, so the first rank is 0, as the Stratos API reference defines it.
- Every field Stratos sends in `additional_fields` is stored as a PIREP field value, under the matching phpVMS PIREP field's name or else its own key. The admin page can limit it to the fields defined in phpVMS. Fields sent at the top level are ignored.
- Needs phpVMS 7.0.10 or later.
- Sign-in uses phpVMS's own API key middleware, so a bad key gets phpVMS's 401.
- Starting, cancelling and unbooking a flight each run in one transaction, like filing does, so a failure part way leaves nothing half done. Two starts for the same booking now get the same PIREP.
- Upgrading from 0.3.6 is delete, then Add New (see the README).
