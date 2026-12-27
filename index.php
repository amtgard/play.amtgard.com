<?php
// The place in the address, such as play.amtgard.com/Austin (see the host nginx rewrite).
$near = isset($_GET['near']) && is_string($_GET['near']) ? trim($_GET['near']) : '';
?>
<html>

<head>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Play Amtgard!</title>
  <link rel="shortcut icon" href="https://ork.amtgard.com/favicon.ico">

  <!-- CSS  -->
  <link href="https://fonts.googleapis.com/icon?family=Material+Icons" rel="stylesheet">
  <!-- Compiled and minified CSS -->
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/materialize/1.0.0/css/materialize.min.css">

  <!-- Compiled and minified JavaScript -->
  <script src="https://cdnjs.cloudflare.com/ajax/libs/materialize/1.0.0/js/materialize.min.js"></script>
  <script src="https://code.jquery.com/jquery-3.3.1.min.js"
    integrity="sha256-FgpCb/KJQlLNfOu91ta32o/NMZxltwRo8QtmkMRdAu8=" crossorigin="anonymous"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/moment.js/2.9.0/moment.js"></script>
  <script>
    // Search counts for the ORK's "Park Search Activity" report (see README).
    // Typed text is never sent. A rounded location (0.1 degree, roughly 10 km)
    // is sent only when a search finds no parks, to show where parks are missing.
    var lastSearchText = null;
    var shownSearch = null;
    var shownParkDays = [];

    // sendBeacon still goes through if the visitor leaves the page straight away.
    function count(step, details) {
      if (!navigator.sendBeacon) return;
      var body = new URLSearchParams($.extend({ call: 'PlayStats/Record0', step: step }, details));
      navigator.sendBeacon('/ork-proxy.php', body);
    }

    // Returns null for searches that should not be counted: blank text, or the
    // same text again (typing then clicking Find fires both blur and click).
    function beginSearch(method, text) {
      if (method !== 'geolocation') {
        text = $.trim(text).toLowerCase();
        if (text === '' || text === lastSearchText) return null;
        lastSearchText = text;
      }
      count('started', { method: method });
      return { method: method, clicked: false };
    }

    function endSearch(search, outcome, details) {
      if (search) count(outcome, $.extend({ method: search.method }, details));
    }

    function trackParkClick(clickType, e) {
      count('park_click', { click: clickType, park: e.ParkId });
      if (shownSearch && !shownSearch.clicked) {
        shownSearch.clicked = true;
        count('clicked', { method: shownSearch.method });
      }
    }

    // The ORK sends names and addresses as typed; escape them before use in HTML.
    function escapeHtml(text) {
      return String(text === null || text === undefined ? '' : text)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    // Park, kingdom and directions links open a new tab so the results stay put.
    function newTabLink(url, text) {
      return '<a href="' + escapeHtml(url) + '" target="_blank" rel="noopener">' + escapeHtml(text) +
        '<i class="material-icons new-tab-icon" aria-hidden="true">open_in_new</i>' +
        '<span class="sr-only"> (opens in new tab)</span></a>';
    }

    function directionsUrl(e) {
      return 'http://maps.google.com/maps?z=14&t=m&q=loc:' + e.Latitude + ',' + e.Longitude;
    }

    function playAmtgard(call, latitude, longitude, start, end, distance, limit, process) {
      return $.getJSON("/ork-proxy.php?request=",
        {
          call: call,
          latitude: latitude,
          longitude: longitude,
          start: start,
          end: end,
          distance: distance,
          limit: limit,
          request: {}
        },
        function (data) {
          process(data);
        });
    }

    function playAmtgardEvents(latitude, longitude, start, end, distance, limit) {
      playAmtgard("Event/PlayAmtgard0", latitude, longitude, start, end, distance, limit, function (data) {
        $('#event-days tbody').html('');
        $.each(data.ParkDays, function (i, e) {
          var Location = '';
          if (e.UnitName) Location = e.UnitName;
          else if (e.ParkName) Location = '<a href="https://ork.amtgard.com/orkui/index.php?Route=Kingdom/index/' + e.KingdomId + '">' + e.KingdomName + '</a>: <a href="https://ork.amtgard.com/orkui/index.php?Route=Park/index/' + e.ParkId + '">' + e.ParkName + '</a>';
          else if (e.KingdomName) Location = '<a href="https://ork.amtgard.com/orkui/index.php?Route=Kingdom/index/' + e.KingdomId + '">' + e.KingdomName + '</a>';
          $('#event-days tbody').append(
            '<tr href="http://maps.google.com/maps?z=14&t=m&q=loc:' + e.Latitude + ',' + e.Longitude + '">' +
            '<td class="long-col">' + Location + '</td>' +
            '<td><a href="https://ork.amtgard.com/orkui/index.php?Route=Event/index/' + e.EventId + '">' + e.EventName + '</a></td>' +
            '<td>' + moment(e.Start, 'YYYY-MM-DD HH:mm:ss').format('dddd, MMM Do h:mm A') + '</td>' +
            '<td class="long-col"><a href="http://maps.google.com/maps?z=14&t=m&q=loc:' + e.Latitude + ',' + e.Longitude + '">' + e.Address + '</a></td>' +
            '</tr>'
          );
        });
      });
    }

    var NEARBY_MILES = 20;
    var nearbyRequest = 0;

    // The box above the results: the closest park within 20 miles, if there is
    // one. It looks ten weeks ahead, so it includes parks that meet once a month.
    // Resolves to whether a park was shown.
    function showNearbyPark(latitude, longitude, start) {
      var request = ++nearbyRequest;
      var end = moment(start, 'YYYY-MM-DD').add(10, 'weeks').format('YYYY-MM-DD');
      return playAmtgard("Park/PlayAmtgard0", latitude, longitude, start, end, NEARBY_MILES, 50, $.noop).then(function (data) {
        return request === nearbyRequest && renderNearbyPark(data.ParkDays || []);
      }, function () {
        if (request === nearbyRequest) renderNearbyPark([]);
        return $.Deferred().resolve(false);
      });
    }

    function renderNearbyPark(parkDays) {
      // Park days arrive soonest first, so a tie keeps the next meeting.
      var nearest = null;
      $.each(parkDays, function (i, e) {
        if (!e.Online && e.Distance !== null && (!nearest || e.Distance < nearest.Distance)) nearest = e;
      });

      var box = $('#nearby-park').empty().prop('hidden', !nearest);
      if (!nearest) return false;

      var miles = nearest.Distance;
      var distance = miles < 1 ? 'Less than a mile away'
        : 'About ' + Math.round(miles) + (Math.round(miles) === 1 ? ' mile' : ' miles') + ' (' + Math.round(miles * 1.609344) + ' km) away';
      var meeting = moment(nearest.NextDay + ' ' + nearest.Time, 'YYYY-MM-DD HH:mm:ss');
      var purpose = nearest.Purpose === 'other' ? 'Meeting' : nearest.Purpose.charAt(0).toUpperCase() + nearest.Purpose.slice(1).replace(/-/g, ' ');

      if (nearest.HeraldryUrl) {
        // Only the path is used: ORK builds the address from the host the proxy called.
        $('<img class="nearby-heraldry" alt="">')
          .on('error', function () { $(this).remove(); })
          .attr('src', 'https://ork.amtgard.com' + nearest.HeraldryUrl.replace(/^https?:\/\/[^\/]+/, ''))
          .appendTo(box);
      }
      var info = $('<div class="nearby-info">').appendTo(box);
      $('<h2>').text("There's an Amtgard park near you!").appendTo(info);
      $('<p class="nearby-name">').text(nearest.ParkName).appendTo(info);
      $('<p>').text($.grep([nearest.KingdomName, distance], Boolean).join(' · ')).appendTo(info);
      $('<p>').append($('<b>').text('Next meeting: '), document.createTextNode(meeting.format('dddd, MMMM Do, h:mm A') + ' (' + purpose + ')')).appendTo(info);
      if (nearest.Address) $('<p>').append($('<b>').text('Where: '), document.createTextNode(nearest.Address)).appendTo(info);

      var buttons = $('<div class="nearby-buttons">').appendTo(info);
      $(newTabLink('https://ork.amtgard.com/orkui/index.php?Route=Park/index/' + nearest.ParkId, 'Visit park page'))
        .addClass('btn red').on('click', function () { trackParkClick('park_page', nearest); }).appendTo(buttons);
      $(newTabLink(directionsUrl(nearest), 'Get directions'))
        .addClass('btn white red-text').on('click', function () { trackParkClick('directions', nearest); }).appendTo(buttons);
      return true;
    }

    function fetchWeather(lat, lng, dateTimeStr, callback) {
      $.ajax({
        url: "https://api.weather.gov/points/" + lat + "," + lng,
        headers: { "User-Agent": "(play.amtgard.com, webmaster@amtgard.com)" },
        dataType: 'json',
        success: function (data) {
          if (!data || !data.properties || !data.properties.forecastHourly) {
            callback(null);
            return;
          }
          $.ajax({
            url: data.properties.forecastHourly,
            headers: { "User-Agent": "(play.amtgard.com, webmaster@amtgard.com)" },
            dataType: 'json',
            success: function (forecast) {
              if (!forecast || !forecast.properties || !forecast.properties.periods) {
                callback(null);
                return;
              }
              var periods = forecast.properties.periods;
              var target = dateTimeStr;
              var found = null;
              for (var i = 0; i < periods.length; i++) {
                var p = periods[i];
                var start = p.startTime.substring(0, 19).replace('T', ' ');
                var end = p.endTime.substring(0, 19).replace('T', ' ');
                if (target >= start && target < end) {
                  found = p;
                  break;
                }
              }
              if (found) {
                var temp = found.temperature;
                var precip = 0;
                if (found.probabilityOfPrecipitation && found.probabilityOfPrecipitation.value != null) {
                  precip = found.probabilityOfPrecipitation.value;
                }
                var shortForecast = found.shortForecast ? found.shortForecast : '';
                callback(temp + "°F, " + precip + "% \u26C6 " + shortForecast);
              } else {
                callback(null);
              }
            },
            error: function () { callback(null); }
          });
        },
        error: function () { callback(null); }
      });
    }

    function playAmtgardParks(latitude, longitude, start, end, distance, limit, search) {
      var nearby = showNearbyPark(latitude, longitude, start);
      playAmtgard("Park/PlayAmtgard0", latitude, longitude, start, end, distance, limit, function (data) {
        shownParkDays = data.ParkDays || [];
        shownSearch = search || shownSearch;
        if (shownParkDays.length > 0) {
          endSearch(search, 'success');
        } else if (data.Status && typeof data.Status === 'object') {
          // An empty search comes back with a nested Status; service errors use false.
          // The box may still have a park that meets later than the coming week.
          nearby.then(function (shown) {
            if (shown) endSearch(search, 'success');
            else endSearch(search, 'no_results', { latitude: latitude.toFixed(1), longitude: longitude.toFixed(1) });
          });
        } else {
          endSearch(search, 'error');
        }

        $('#park-days tbody').html('');

        // Initialize map if Google Maps API is loaded
        if (typeof google !== 'undefined' && typeof google.maps !== 'undefined') {
          console.log("Google Maps API loaded, initializing map...");
          initMap(latitude, longitude);
          clearMarkers();
          var bounds = new google.maps.LatLngBounds();

          if (!window.infoWindow) {
            window.infoWindow = new google.maps.InfoWindow();

            // Close InfoWindow on map click
            google.maps.event.addListener(map, "click", function () {
              window.infoWindow.close();
            });

            // Close InfoWindow on Esc key
            document.addEventListener('keydown', function (event) {
              if (event.key === "Escape") {
                window.infoWindow.close();
              }
            });
          }
        } else {
          console.error("Google Maps API NOT loaded.");
        }

        var uniqueParks = {};

        $.each(data.ParkDays, function (i, e) {
          // Track unique parks for map pins
          var currentDateTime = moment(e.NextDay + ' ' + e.Time, 'YYYY-MM-DD HH:mm:ss');
          if (!uniqueParks[e.ParkId] || currentDateTime.isBefore(uniqueParks[e.ParkId].time)) {
            uniqueParks[e.ParkId] = { entry: e, time: currentDateTime };
          }

          $('#park-days tbody').append(
            '<tr>' +
            '<td class="long-col">' + newTabLink('https://ork.amtgard.com/orkui/index.php?Route=Kingdom/index/' + e.KingdomId, e.KingdomName) + '</td>' +
            '<td>' + newTabLink('https://ork.amtgard.com/orkui/index.php?Route=Park/index/' + e.ParkId, e.ParkName) + '</td>' +
            '<td class="long-col">' + escapeHtml(e.Purpose) + '</td>' +
            '<td>' + moment(e.NextDay + ' ' + e.Time, 'YYYY-MM-DD HH:mm:ss').format('dddd, MMM Do h:mm A') + '</td>' +
            '<td class="long-col">' + escapeHtml(e.Address) + '</td>' +
            '<td>' + newTabLink(directionsUrl(e), 'Directions') + '</td>' +
            '</tr>'
          );
        });

        // Add markers for unique parks
        if (typeof google !== 'undefined' && typeof google.maps !== 'undefined') {
          $.each(uniqueParks, function (id, val) {
            var e = val.entry;
            var marker = new google.maps.Marker({
              position: { lat: e.Latitude, lng: e.Longitude },
              map: map,
              title: e.ParkName
            });

            var meetingTimeStr = moment(e.NextDay + ' ' + e.Time, 'YYYY-MM-DD HH:mm:ss').format('dddd, MMM Do h:mm A');

            marker.addListener("click", function () {
              trackParkClick('map_pin', e);
              var contentDiv = document.createElement('div');
              contentDiv.innerHTML = '<div>' +
                '<p><b>Next Meeting:</b> ' + meetingTimeStr + '</p>' +
                '<p id="weather-display"><i>Loading forecast...</i></p>' +
                '<p>' + newTabLink(directionsUrl(e), 'Get Directions') + '</p>' +
                '</div>';

              contentDiv.querySelector('a').addEventListener('click', function () {
                trackParkClick('directions', e);
              });

              window.infoWindow.setOptions({ headerContent: e.ParkName });
              window.infoWindow.setContent(contentDiv);
              window.infoWindow.open(map, marker);

              fetchWeather(e.Latitude, e.Longitude, e.NextDay + ' ' + e.Time, function (result) {
                var pWeather = contentDiv.querySelector('#weather-display');
                if (pWeather) {
                  if (result) {
                    pWeather.innerHTML = result;
                  } else {
                    pWeather.style.display = 'none';
                  }
                }
              });
            });

            markers.push(marker);
            bounds.extend(marker.getPosition());
          });
        }

        // Fit bounds if markers exist
        if (typeof google !== 'undefined' && typeof google.maps !== 'undefined' && markers.length > 0) {
          map.fitBounds(bounds);
        }
      }).fail(function () {
        endSearch(search, 'error');
      });
    }

    function geocode(address, search, process) {
      $.getJSON("/ork-proxy.php?request=&city=&state=&postal_code=",
        {
          call: "Map/Geocode0",
          address: address
        },
        function (data) {
          var result = data.Result;
          if (!result || !result.Location || !result.Location.location) {
            // A successful lookup that matched nothing still has a Geocode reply;
            // rate limiting and service errors do not.
            endSearch(search, result && result.Geocode ? 'place_not_found' : 'error');
            return;
          }
          process(data);
        }).fail(function () {
          endSearch(search, 'error');
        });
    }

    // Header taglines: each is fully shown for four seconds, then the next fades
    // in. They hold while pointed at, and stay put for reduced-motion settings.
    var TAGLINE_SHOWN = 4000;
    var TAGLINE_FADE = 900;

    function rotateTaglines() {
      var lines = $('#taglines p');
      var still = window.matchMedia('(prefers-reduced-motion: reduce)');
      var current = 0;

      function next() {
        if (!still.matches && !$('#taglines:hover').length) {
          lines.removeClass('leaving');
          lines.eq(current).removeClass('current').addClass('leaving');
          current = (current + 1) % lines.length;
          lines.eq(current).addClass('current');
        }
        setTimeout(next, TAGLINE_FADE + TAGLINE_SHOWN);
      }

      setTimeout(next, TAGLINE_SHOWN);
    }

    $(document).ready(function () {
      rotateTaglines();

      function runSearch() {
        if ($.trim($('#look-near').val()) === '') return;
        $('#location-message').text('');
        var search = beginSearch('typed', $('#look-near').val());
        geocode($('#look-near').val(), search, function (geocode) {
          //playAmtgardEvents(geocode.Result.Location.location.lat, geocode.Result.Location.location.lng, '<?= date("Y-m-d") ?>', '<?= date("Y-m-d", strtotime("+6 month")) ?>', 500, 12);
          playAmtgardParks(geocode.Result.Location.location.lat, geocode.Result.Location.location.lng, '<?= date("Y-m-d") ?>', '<?= date("Y-m-d", strtotime("+1 week")) ?>', 100, 12, search);
        });
      }

      var locationSearch = null;
      var locationRequest = 0;

      // Asked for when the page opens, and again by the location button.
      function useMyLocation(fromButton) {
        if (!navigator.geolocation) return;
        var request = ++locationRequest;
        var typed = $('#look-near').val();
        // Pressing the button while the browser is still asking is the same search.
        var search = locationSearch = locationSearch || beginSearch('geolocation');
        navigator.geolocation.getCurrentPosition(function (position) {
          if (request !== locationRequest) return;
          locationSearch = null;
          $('#use-location').prop('hidden', true);
          $('#location-message').text('');
          if (fromButton && $('#look-near').val() === typed) {
            $('#look-near').val('').trigger('blur');
            lastSearchText = null;
          }
          //playAmtgardEvents(position.coords.latitude, position.coords.longitude, '<?= date("Y-m-d") ?>', '<?= date("Y-m-d", strtotime("+6 month")) ?>', 500, 12);
          playAmtgardParks(position.coords.latitude, position.coords.longitude, '<?= date("Y-m-d") ?>', '<?= date("Y-m-d", strtotime("+1 week")) ?>', 100, 12, search);
        }, function (error) {
          if (request !== locationRequest) return;
          locationSearch = null;
          $('#use-location').prop('hidden', false);
          endSearch(search, error.code === 1 ? 'location_denied' : 'location_unavailable');
          // Once blocked, browsers do not ask again, so say what to do instead.
          if (fromButton) {
            $('#location-message').text(error.code === 1
              ? 'Location is blocked for this page. Allow it in your browser settings, or type a place instead.'
              : "We couldn't find your location. Please type a place instead.");
          }
        }, { timeout: 15000 });
      }

      // The location button is offered until location is approved, including to
      // people who ignore the browser's question.
      if (navigator.geolocation) {
        if (navigator.permissions && navigator.permissions.query) {
          navigator.permissions.query({ name: 'geolocation' }).then(function (permission) {
            if (permission.state !== 'granted') $('#use-location').prop('hidden', false);
          }, function () {
            $('#use-location').prop('hidden', false);
          });
        } else {
          $('#use-location').prop('hidden', false);
        }
      }

      $('#use-location').on('mousedown', function (e) {
        // Keeps the text box from losing focus, which would search for its text too.
        e.preventDefault();
      }).on('click', function () {
        useMyLocation(true);
      });

      $('#play-amtgard').on('click', function (e) {
        runSearch();
      });

      $('#look-near').on('blur', function () {
        runSearch();
      });

      $('#look-near').on('keypress', function (e) {
        if (e.which == 13) {
          $(this).blur();
        }
      });

      $('#park-days').on('click', 'tbody a', function () {
        var parkDay = shownParkDays[$(this).closest('tr').index()];
        if (!parkDay) return;
        var href = $(this).attr('href');
        var clickType = 'directions';
        if (href.indexOf('Route=Park/') !== -1) clickType = 'park_page';
        else if (href.indexOf('Route=Kingdom/') !== -1) clickType = 'kingdom_page';
        trackParkClick(clickType, parkDay);
      });

      <?php if ($near !== ''): ?>
        var search = beginSearch('link', $('#look-near').val());
        geocode($('#look-near').val(), search, function (geocode) {
          //playAmtgardEvents(geocode.Result.Location.location.lat, geocode.Result.Location.location.lng, '<?= date("Y-m-d") ?>', '<?= date("Y-m-d", strtotime("+6 month")) ?>', 500, 12);
          playAmtgardParks(geocode.Result.Location.location.lat, geocode.Result.Location.location.lng, '<?= date("Y-m-d") ?>', '<?= date("Y-m-d", strtotime("+1 week")) ?>', 100, 12, search);
        });
      <?php else: ?>
        useMyLocation(false);
      <?php endif; ?>
    });

  </script>
  <script>
    var map;
    var markers = [];

    function initMap(lat, lng) {
      if (!map) {
        map = new google.maps.Map(document.getElementById('map'), {
          center: { lat: lat, lng: lng },
          zoom: 8,
          gestureHandling: 'greedy'
        });
      } else {
        map.setCenter({ lat: lat, lng: lng });
      }
    }

    function clearMarkers() {
      for (var i = 0; i < markers.length; i++) {
        markers[i].setMap(null);
      }
      markers = [];
    }
  </script>
  <script
    src="//maps.googleapis.com/maps/api/js?key=AIzaSyBmD6akS8ZoDDvyNJ2_3dfhXcESpUqRD5g&loading=async&callback=initMapAsync&v=weekly&libraries=marker"
    async defer></script>
  <script>
    function initMapAsync() {
      // Placeholder callback if needed, though we init manually on search
    }
  </script>
  <style>
    @media only screen and (max-width: 768px) {
      .long-col {
        display: none;
      }
    }

    .site-header {
      padding: 16px 0;
      color: #f7e6d4;
      background: radial-gradient(circle at 22% 60%, #5a1708 0, #241010 32%, #171012 70%);
    }

    .site-header .container {
      display: grid;
      grid-template-columns: auto 1fr minmax(0, 430px);
      gap: 20px;
      align-items: center;
      padding: 0 .75rem;
    }

    .site-header img {
      display: block;
      width: auto;
      height: 98px;
    }

    .site-header h1 {
      margin: 0;
      font-size: 2.1em;
      font-weight: 800;
      line-height: 1.1;
      letter-spacing: -.02em;
      color: #ffb52e;
    }

    /* Every line shares one grid cell, so the header never changes height. */
    #taglines {
      display: grid;
      margin-top: 4px;
    }

    #taglines p {
      grid-area: 1 / 1;
      margin: 0;
      line-height: 1.35;
      text-wrap: balance;
      visibility: hidden;
      opacity: 0;
      transform: translateY(10px);
      transition: opacity .6s ease, transform .6s ease, visibility 0s .6s;
    }

    #taglines p.current {
      visibility: visible;
      opacity: 1;
      transform: none;
      transition-delay: .3s, .3s, 0s;
    }

    #taglines p.leaving {
      transform: translateY(-6px);
    }

    .park-search {
      display: flex;
      gap: 8px;
    }

    .park-search input.browser-default,
    .park-search button {
      box-sizing: border-box;
      height: 46px;
      border: 0;
      border-radius: 6px;
      font: inherit;
    }

    .park-search input.browser-default {
      flex: 1;
      min-width: 0;
      padding: 0 14px;
      font-size: 16px;
      color: #222;
      background: #fff;
    }

    .park-search input.browser-default::placeholder {
      color: #6d625f;
    }

    .park-search button {
      padding: 0 20px;
      font-weight: 700;
      white-space: nowrap;
      color: #2a0f06;
      background: #ffb52e;
      cursor: pointer;
    }

    .park-search #use-location {
      flex: none;
      width: 46px;
      padding: 0;
      color: #b3190d;
      background: #fff;
    }

    .park-search #use-location[hidden] {
      display: none;
    }

    #use-location i {
      display: block;
      line-height: 46px;
    }

    .park-search :focus-visible {
      outline: 3px solid #fff;
      outline-offset: 2px;
    }

    .flex-container .section {
      padding-top: 18px;
    }

    @media only screen and (max-width: 1200px) {
      .site-header .container {
        grid-template-columns: auto 1fr;
        gap: 12px 14px;
      }

      .site-header img {
        height: 72px;
      }

      .park-search {
        grid-column: 1 / -1;
      }
    }

    @media only screen and (max-width: 600px) {
      .site-header h1 {
        font-size: 1.75em;
      }

      .park-search button {
        padding: 0 14px;
      }

      .wide-only {
        display: none;
      }
    }

    #location-message:not(:empty) {
      margin-bottom: 14px;
    }

    .new-tab-icon {
      font-size: 1em;
      margin-left: 3px;
      vertical-align: middle;
    }

    .sr-only {
      position: absolute;
      width: 1px;
      height: 1px;
      overflow: hidden;
      clip: rect(0, 0, 0, 0);
      white-space: nowrap;
    }

    h1,
    h2,
    h3,
    h4 {
      color: rgb(244, 67, 54);
      font-weight: bold;
    }

    h1 {
      font-size: 2em;
    }

    h2 {
      font-size: 1.8em;
    }

    h3 {
      font-size: 1.5em;
    }

    h4 {
      font-size: 1.2em;
    }

    #nearby-park {
      display: flex;
      align-items: center;
      gap: 24px;
      padding: 20px 24px;
      margin-bottom: 12px;
      border: 1px solid #e0e0e0;
      border-left: 6px solid rgb(244, 67, 54);
      border-radius: 4px;
    }

    #nearby-park[hidden] {
      display: none;
    }

    .nearby-heraldry {
      flex: none;
      width: 130px;
      height: 150px;
      object-fit: contain;
    }

    .nearby-info {
      min-width: 0;
    }

    #nearby-park h2 {
      margin: 0 0 8px;
    }

    #nearby-park p {
      margin: 0 0 4px;
    }

    #nearby-park .nearby-name {
      font-size: 1.3em;
      font-weight: bold;
    }

    .nearby-buttons {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
      margin-top: 14px;
    }

    @media only screen and (max-width: 600px) {
      #nearby-park {
        flex-direction: column;
        align-items: flex-start;
        gap: 14px;
      }

      .nearby-heraldry {
        width: 96px;
        height: 110px;
      }
    }

    #map {
      height: 400px;
      width: 100%;
      margin-bottom: 20px;
    }

    @media only screen and (max-width: 600px) {
      #map {
        position: relative;
        left: 50%;
        right: 50%;
        margin-left: -50vw;
        margin-right: -50vw;
        width: 100vw;
        border-radius: 0;
      }
    }
  </style>

  <!-- Global site tag (gtag.js) - Google Analytics -->
  <script async src="https://www.googletagmanager.com/gtag/js?id=G-VW9QBGS259"></script>
  <script>
    window.dataLayer = window.dataLayer || [];
    function gtag() { dataLayer.push(arguments); }
    gtag('js', new Date());

    gtag('config', 'G-VW9QBGS259');
  </script>
</head>

<body>
  <header class="site-header">
    <div class="container">
      <?php // Embedded: the host nginx sends every other path to index.php as ?near=. ?>
      <img src="data:image/webp;base64,<?= base64_encode(file_get_contents(__DIR__ . '/phoenix.webp')) ?>" width="94" height="98" alt="">
      <div>
        <h1>Play Amtgard!</h1>
        <!-- One line shows at a time; screen readers get only the first. -->
        <div id="taglines">
          <p class="current">Every legend starts at a local park.</p>
          <p aria-hidden="true">Foam swords, real friends.</p>
          <p aria-hidden="true">Medieval fantasy battles in a park near you.</p>
          <p aria-hidden="true">Pick up a foam sword. Your nearest park is waiting.</p>
          <p aria-hidden="true">Tell me where you are and I’ll find you a park.</p>
        </div>
      </div>
      <div class="park-search">
        <label class="sr-only" for="look-near">Look near</label>
        <input class="browser-default" placeholder="City or postal code" name="look-near" id="look-near" type="text"
          value="<?= htmlspecialchars($near, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
        <button type="button" id="use-location" title="Use my location" aria-label="Use my location" hidden><i
            class="material-icons" aria-hidden="true">my_location</i></button>
        <button type="submit" name="action" id="play-amtgard">Find<span class="wide-only"> a park</span></button>
      </div>
    </div>
  </header>
  <div class="flex-container">
    <div class="container">
      <div class="section">

        <div class="row">
          <div class="col s12" id="location-message" role="status"></div>
          <div class="col s12 m12 l12">
            <div id="nearby-park" aria-live="polite" hidden></div>
            <h2>Parks</h2>
            <div id="map"></div>
            Within 100 miles and the next week.
            <table id='park-days'>
              <thead>
                <tr>
                  <td class="long-col">Kingdom</td>
                  <td>Park</td>
                  <td class="long-col">Purpose</td>
                  <td>When</td>
                  <td class='long-col'>Address</td>
                  <td>Directions</td>
                </tr>
              </thead>
              <tbody>
              </tbody>
            </table>
            <!--
            <h2>Events</h2>
            Within 500 miles and the next 6 months.
            <table id='event-days'>
              <thead>
                <tr>
                  <td class="long-col">Location</td>
                  <td>Event</td>
                  <td>When</td>
                  <td class='long-col'>Address</td>
                </tr>
              </thead>
              <tbody>
              </tbody>
            </table>
          -->
          </div>
        </div>
      </div>
    </div>
  </div>

</body>

</html>