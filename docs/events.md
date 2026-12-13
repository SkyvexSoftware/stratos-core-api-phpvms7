# Events

## StratosCore events

All live in `Modules\StratosCore\Events`. Stratos waits for them, so keep listeners quick.

| Event | Properties | Fires |
|---|---|---|
| `FlightStarting` | `User $user`, `Bid $bid` | Before a PIREP is prefiled from a booking. A flight already in progress is picked up without it. |
| `FlightUpdating` | `Pirep $pirep` | Before each position update is applied, including each position in a batch from `/flights/positions`. In a batch, `request()` holds that position's fields merged over the batch body. |
| `FlightCompleting` | `Pirep $pirep` | Before a completed flight is filed. |
| `LandingReportStored` | `Pirep $pirep`, `LandingReport $report` | After the flight is filed and its landing report is saved. Only when Stratos sent a landing report. A listener that fails is logged and does not undo the filing. |
| `FlightCancelling` | `Pirep $pirep` | Before a flight is cancelled. |

Events carry only the models. A listener reads what Stratos sent through Laravel's `request()` helper, for example `request()->input('aircraft_icao')` in `FlightStarting`. It can't change what the module does with it.

The module keeps only the landing report. Plugin data, the flight track (`history`), the network, submission fields that match no PIREP field and the attached files are yours to store from a `FlightCompleting` listener. Stratos sends the flight report as JSON, so `request()->input('plugin_data')` reads it, or, when plugins attached files, as multipart with the same JSON in the `payload` field: read it with `json_decode(request()->input('payload'), true)` and the files with `request()->allFiles()`. In `plugin_data`, `{"$file": "acme_0"}` refers to `request()->file('acme_0')`, an `Illuminate\Http\UploadedFile`. Store it before the request ends, for example with `$file->storeAs(...)`.

A queued listener runs after the request is gone, so it can't read `request()`. Read what you need in a synchronous listener. For work after the flight is filed, listen to phpVMS's `PirepFiled` instead.

To stop a start, a filing or a cancel, throw `Modules\StratosCore\Exceptions\FlightBlocked` with a message. Stratos shows the message to the pilot.

## phpVMS events

The module goes through phpVMS's services, so phpVMS's own events fire as usual. These are the ones worth listening to:

- `App\Events\PirepPrefiled`: when the flight starts.
- `App\Events\PirepStatusChange`: when a phase update changes the PIREP status.
- `App\Events\AcarsUpdate`: for each position update.
- `App\Events\PirepFiled`: when the flight is filed.
- `App\Events\PirepAccepted`: when it is accepted.
- `App\Events\PirepCancelled`: when it is cancelled.

## Listening from another module

In your module's `EventServiceProvider`:

```php
use Modules\StratosCore\Events\LandingReportStored;
use Modules\StratosCore\Events\FlightStarting;

protected $listen = [
    FlightStarting::class => [CheckPilotCurrency::class],
    LandingReportStored::class => [PostLandingToDiscord::class],
];
```

A listener that blocks a start:

```php
use Modules\StratosCore\Events\FlightStarting;
use Modules\StratosCore\Exceptions\FlightBlocked;

class CheckPilotCurrency
{
    public function handle(FlightStarting $event): void
    {
        if ($event->user->flights === 0) {
            throw new FlightBlocked('Fly a check ride with an instructor first.');
        }
    }
}
```
