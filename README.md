# StratosCore

The Stratos ACARS API for phpVMS 7, by [Skyvex Software](https://skyvexsoftware.com). It lets pilots sign in to Stratos with their phpVMS login, see their bids, and fly them: Stratos prefiles the PIREP, streams positions, and files the finished flight.

## Requirements

phpVMS 7.0.10 or later.

## Install

1. Download `StratosCore-v1.2.0.zip`.
2. In phpVMS, go to Admin > Modules > Add New and upload the zip.
3. Check `https://your-site/api/stratos` answers with `"handler": "Stratos"`.

The module adds one table, `stratos_landing_reports`. It keeps only the landing analyser's report. Everything else Stratos sends with a finished flight, plugin data and files included, is there for other modules to read from the request in a `FlightCompleting` listener.

## Admin page

Admin > Stratos (under addons) shows the address to paste into Stratos Console, the module and phpVMS versions, the phpVMS settings that change what pilots see in Stratos, and recent Stratos activity. It also has the switch for PIREP field values: every value Stratos sends in `additional_fields` is saved on the PIREP (on by default), or, with it off, only those with a field of the same name on phpVMS's PIREP Fields page. Add your airline's Stratos ID there, or paste the address of its page in Console, to link straight to its Console pages. Both are kept in phpVMS's key-value store (`storage/app/kvp.json`), so it survives an upgrade.

## Diversions

With Allow diversions on in Stratos Console, a pilot who lands away from the booked arrival files the flight as diverted. The PIREP gets two field values, "Diversion Airport" and "Diversion Reason", and phpVMS's own diversion handling moves the aircraft, the pilot and the arrival to that airport. The module then sets the PIREP's status to Diverted.

- phpVMS's "Handle pirep diversion" setting has to be on, as it is by default. With it off, the two values are kept and nothing moves.
- phpVMS needs to know the airport. If it isn't in your airports and airport lookup is off, the PIREP files at the booked arrival with the two values on it, for staff to fix.
- "Create a repositioning flight when a pilot diverts" on Admin > Stratos, off by default, adds a flight for that pilot from the diversion airport to the booked arrival, with route code `DV`. None is added when the pilot returned to the departure airport, or when the airline already has a flight between the two for that subfleet.
- phpVMS deletes the repositioning flight overnight once the aircraft has moved, or if the diverted PIREP hasn't been accepted by then.

## Upgrading

phpVMS won't upload a module over one that's installed, so in Admin > Modules delete StratosCore, then Add New with the new zip. Deleting it leaves your database alone, landing reports included, and Add New runs any new migrations. Stratos can't reach your airline for the minute in between, so a quiet time is best. Upgrading from 0.3.6 works the same way.

## Events

The module fires five events so other modules can react to a flight, store what they need from it, or stop it. Events carry the phpVMS models they're about, and a listener reads what Stratos sent through `request()`. See [docs/events.md](docs/events.md).

## The API

Every route Stratos calls is listed in [docs/contract.md](docs/contract.md).

## Licence

MIT. See [LICENSE](LICENSE).
