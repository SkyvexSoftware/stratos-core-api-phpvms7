@extends('admin.app')

@section('title', 'Stratos')
@section('content')
  @include('flash::message')

  <div class="card border-blue-bottom">
    <div class="content">
      <h6><i class="pe-7s-plane"></i>&nbsp;Connection</h6>
      <p>Pilots fly with Stratos through this address. Paste it into <strong>Stratos endpoint URL</strong> on your airline's
        Connection settings in Stratos Console, then click Verify.</p>
      <div class="input-group" style="max-width: 640px">
        <input type="text" id="stratos-endpoint" class="form-control" value="{{ $endpoint }}" readonly>
        <span class="input-group-btn">
          <button type="button" class="btn btn-primary" id="stratos-copy">Copy</button>
        </span>
      </div>
      <p style="padding-top: 10px">Stratos Core {{ $moduleVersion }} on phpVMS {{ $phpvmsVersion }}</p>
    </div>
  </div>

  <div class="card border-blue-bottom">
    <div class="content">
      <h6>Your airline in Stratos Console</h6>
      @if ($consoleLinks)
        <p>
          @foreach ($consoleLinks as $label => $href)
            <a href="{{ $href }}" target="_blank" rel="noopener" class="btn btn-default btn-sm">{{ $label }}</a>
          @endforeach
        </p>
      @else
        <p><a href="{{ $consoleUrl }}" target="_blank" rel="noopener" class="btn btn-default btn-sm">Open Stratos Console</a></p>
        <p>Add your airline's Stratos ID to link straight to its pages.</p>
      @endif

      <form method="post" action="{{ route('admin.stratos.update') }}" style="max-width: 640px">
        @csrf
        <label for="stratos-airline-id">Stratos airline ID</label>
        <div class="input-group">
          <input type="text" name="airline_id" id="stratos-airline-id" class="form-control"
                 value="{{ old('airline_id', $airlineId) }}"
                 placeholder="Paste your airline's Console address or its ID">
          <span class="input-group-btn">
            <button type="submit" class="btn btn-primary">Save</button>
          </span>
        </div>
        <p class="help-block">Open your airline in Stratos Console and paste the address from your browser. Leave it
          empty and save to remove it.</p>
      </form>
    </div>
  </div>

  <div class="card border-blue-bottom">
    <div class="content">
      <h6>Webhook secret</h6>
      <p>With batched position updates turned on in Skyvex Software Console, flight positions reach this site in one
        request every few seconds instead of one per pilot. Generate a secret in Console under Settings &gt;
        Connection &gt; Batched position updates, then paste it here. It's stored as a hash, so it can't be shown again.</p>
      <p>
        <strong>{{ $hasBatchSecret ? 'A secret is set.' : 'No secret is set.' }}</strong>
        Batched updates are refused until one is.
      </p>
      <form method="post" action="{{ route('admin.stratos.secret') }}">
        @csrf
        <div class="input-group">
          <input type="password" name="batch_secret" id="stratos-batch-secret" class="form-control"
                 autocomplete="off" placeholder="Paste the webhook secret">
          <span class="input-group-btn">
            <button type="submit" class="btn btn-primary">Save</button>
          </span>
        </div>
        <p class="help-block">Leave it empty and save to remove the secret.</p>
      </form>
    </div>
  </div>

  <div class="card border-blue-bottom">
    <div class="content">
      <h6>PIREP field values</h6>
      <p>Stratos can send extra values with each flight, such as the runway used or the landing speed. You choose
        which ones in Stratos Console, under Flight Tracking &gt; Additional fields. They're saved on the PIREP and show
        on its page.</p>
      <form method="post" action="{{ route('admin.stratos.fields') }}">
        @csrf
        <div class="checkbox">
          <label>
            <input type="checkbox" name="store_all_fields" value="1" @checked($storeAllFields)>
            Save every value Stratos sends
          </label>
        </div>
        <p class="help-block">Turn this off to choose here instead: a value is then saved only when you've added a
          field with the same name on the <a href="{{ route('admin.pirepfields.index') }}">PIREP Fields</a> page.</p>
        <button type="submit" class="btn btn-primary btn-sm">Save</button>
      </form>
    </div>
  </div>

  <div class="card border-blue-bottom">
    <div class="content">
      <h6>Diversions</h6>
      <p>With <strong>Allow diversions</strong> on in Stratos Console, a pilot who lands away from the booked arrival files
        the flight as diverted. phpVMS then moves the aircraft, the pilot and the PIREP's arrival to that airport, if it's
        one of your airports or airport lookup is on.</p>
      @unless ($handlesDiversions)
        <p><strong>Handle pirep diversion is off in phpVMS.</strong> Diverted flights are filed at the booked arrival,
          nothing moves and no repositioning flight is created. Turn it on in
          <a href="{{ url('/admin/settings') }}">Settings</a>, under PIREPs.</p>
      @endunless
      <form method="post" action="{{ route('admin.stratos.diversions') }}">
        @csrf
        <div class="checkbox">
          <label>
            <input type="checkbox" name="create_repositioning_flights" value="1" @checked($repositioningFlights)>
            Create a repositioning flight when a pilot diverts
          </label>
        </div>
        <p class="help-block">It's a flight for that pilot from where they landed to the booked arrival, with the route
          code DV. phpVMS deletes it overnight once the aircraft has moved. If you approve PIREPs by hand, accept a
          diverted one the same day, because phpVMS also deletes the flight while its PIREP isn't accepted.</p>
        <button type="submit" class="btn btn-primary btn-sm">Save</button>
      </form>
    </div>
  </div>

  <div class="card border-blue-bottom">
    <div class="content">
      <h6>phpVMS settings that change Stratos</h6>
      <table class="table table-hover">
        <tbody>
        @foreach ($settings as $setting)
          <tr>
            <td style="width: 30%"><strong>{{ $setting['name'] }}</strong></td>
            <td style="width: 10%">{{ $setting['on'] ? 'On' : 'Off' }}</td>
            <td>When on: {{ $setting['about'] }}</td>
          </tr>
        @endforeach
        </tbody>
      </table>
      <p><a href="{{ url('/admin/settings') }}">Change these in Settings</a></p>
    </div>
  </div>

  <div class="card border-blue-bottom">
    <div class="content">
      <h6>Activity</h6>
      <table class="table">
        <tbody>
        <tr>
          <td style="width: 30%">Flights filed with Stratos, last 30 days</td>
          <td>{{ $filed }}</td>
        </tr>
        <tr>
          <td>Flights in progress now</td>
          <td>{{ $inProgress }}</td>
        </tr>
        <tr>
          <td>Landing reports stored</td>
          <td>{{ $landingReports }}</td>
        </tr>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card border-blue-bottom">
    <div class="content">
      <h6>Help</h6>
      <p>
        <a href="https://docs.skyvexsoftware.com/guide/stratos-api/core" target="_blank" rel="noopener">Setup guide</a>
        &nbsp;&middot;&nbsp;
        <a href="https://github.com/SkyvexSoftware/stratos-core-api-phpvms7/issues" target="_blank" rel="noopener">Report a problem</a>
      </p>
    </div>
  </div>
@endsection

@section('scripts')
  <script>
    document.getElementById('stratos-copy').addEventListener('click', function () {
      var field = document.getElementById('stratos-endpoint');
      var button = this;
      navigator.clipboard.writeText(field.value).then(function () {
        button.textContent = 'Copied';
        setTimeout(function () { button.textContent = 'Copy'; }, 2000);
      });
    });
  </script>
@endsection
