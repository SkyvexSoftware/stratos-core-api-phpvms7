# StratosCore

The Stratos ACARS API for phpVMS 7, by [Skyvex Software](https://skyvexsoftware.com). It lets pilots sign in to Stratos with their phpVMS login, see their bids, and fly them: Stratos prefiles the PIREP, streams positions, and files the finished flight.

## Requirements

phpVMS 7.0.10 or later.

## Install

1. Download `StratosCore-v1.0.0.zip`.
2. In phpVMS, go to Admin > Modules > Add New and upload the zip.
3. Check `https://your-site/api/stratos` answers with `"handler": "Stratos"`.

The module adds one table, `stratos_landing_reports`. It keeps only the landing analyser's report. Everything else Stratos sends with a finished flight, plugin data and files included, is there for other modules to read from the request in a `FlightCompleting` listener.

## Upgrading from 0.3.6

Do this when no pilot is mid-flight. In Admin > Modules, delete StratosCore, then Add New with the 1.0.0 zip. Your database is untouched.

## Events

The module fires five events so other modules can react to a flight, store what they need from it, or stop it. Events carry the phpVMS models they're about, and a listener reads what Stratos sent through `request()`. See [docs/events.md](docs/events.md).

## The API

Every route Stratos calls is listed in [docs/contract.md](docs/contract.md).

## Licence

MIT. See [LICENSE](LICENSE).
