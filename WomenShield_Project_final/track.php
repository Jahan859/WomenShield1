<?php

require __DIR__ . '/common.php';

// ========================================
// TRACKING TOKEN VALIDATION
// ========================================

$token = (string)($_GET['token'] ?? '');

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    http_response_code(404);
    exit('Tracking link unavailable.');
}

$exists = q(
    'SELECT id
     FROM sos_sessions
     WHERE token=?
     LIMIT 1',
    [$token]
)->fetchColumn();

if (!$exists) {
    http_response_code(404);
    exit('Tracking link unavailable.');
}

header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

?>

<!doctype html>
<html lang="en">

<head>

<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">

<title>Women Shield – Live SOS Tracking</title>

<link rel="stylesheet"
href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: #f5f1fb;
    color: #241b35;
    font-family: Arial, sans-serif;
}

header {
    background: #fff;
    padding: 18px 5%;
    border-bottom: 1px solid #e7def3;
    font-weight: 700;
    color: #6741a5;
    font-size: 19px;
}

main {
    max-width: 1200px;
    margin: 28px auto;
    padding: 0 16px;
}

section {
    background: #fff;
    border-radius: 18px;
    padding: 22px;
    box-shadow: 0 8px 28px #30204a12;
}

h1 {
    margin: 0 0 8px;
    font-size: 27px;
}

h2 {
    font-size: 17px;
    margin: 0 0 15px;
}

#status {
    color: #5d536c;
    margin: 8px 0 18px;
    line-height: 1.6;
}

.status-active {
    color: #16834b !important;
}

.status-stopped {
    color: #c03950 !important;
}

#map {
    height: min(65vh, 600px);
    min-height: 380px;
    border-radius: 14px;
    overflow: hidden;
    border: 1px solid #eee8f5;
}

.dashboard {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 14px;
    margin: 18px 0;
}

.info-card {
    background: #f8f5fc;
    border: 1px solid #eee7f6;
    padding: 15px;
    border-radius: 12px;
}

.info-card small {
    display: block;
    color: #786d87;
    margin-bottom: 7px;
}

.info-card strong {
    font-size: 16px;
    color: #51358a;
}

.nearby {
    margin-top: 22px;
}

.nearby-list {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 10px;
}

.place-item {
    background: #faf8fd;
    border: 1px solid #eee8f5;
    border-radius: 11px;
    padding: 12px;
}

.place-item button {
    border: 0;
    background: none;
    text-align: left;
    padding: 0;
    width: 100%;
    cursor: pointer;
    color: #39264e;
    font-size: 14px;
    font-weight: 600;
}

.place-item small {
    display: block;
    margin-top: 6px;
    color: #81758e;
    font-weight: normal;
}

.place-loading {
    color: #756985;
    font-size: 14px;
    padding: 12px 0;
}

.warning {
    font-size: 13px;
    color: #766d82;
    margin-top: 18px;
    line-height: 1.6;
}

.legend {
    display: flex;
    flex-wrap: wrap;
    gap: 15px;
    margin: 15px 0;
    font-size: 12px;
    color: #62576e;
}

.legend span {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}

.dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    display: inline-block;
}

@media(max-width:650px) {

    main {
        margin: 15px auto;
    }

    section {
        padding: 15px;
    }

    .dashboard,
    .nearby-list {
        grid-template-columns: 1fr;
    }

    #map {
        min-height: 350px;
    }

}

</style>

</head>

<body>

<header>
    ◈ Women Shield · Emergency Tracking
</header>

<main>

<section>

<h1>Live SOS Location</h1>

<p id="status" role="status">
    Connecting to the tracking session...
</p>

<div class="dashboard">

    <div class="info-card">
        <small>Tracking Status</small>
        <strong id="tracking-status">Connecting...</strong>
    </div>

    <div class="info-card">
        <small>Last GPS Update</small>
        <strong id="last-update">Waiting...</strong>
    </div>

</div>

<div id="map"></div>

<div class="legend">

    <span>
        <i class="dot" style="background:#7653bd"></i>
        Current SOS location
    </span>

    <span>
        <i class="dot" style="background:#e33e58"></i>
        Hospital / Clinic
    </span>

    <span>
        <i class="dot" style="background:#2878d0"></i>
        Police station
    </span>

    <span>
        <i class="dot" style="background:#239b75"></i>
        School / University
    </span>

    <span>
        <i class="dot" style="background:#e5a12b"></i>
        Market / Pharmacy
    </span>

</div>

<div class="nearby">

    <h2>Nearby Emergency Services & Places</h2>

    <div id="nearby-list" class="nearby-list">

        <p class="place-loading">
            Waiting for GPS location...
        </p>

    </div>

</div>

<p class="warning">

    This map displays the latest GPS location received from the user's device.

    Location updates depend on GPS availability, internet access and the
    user's browser remaining active.

    Nearby place information is retrieved from OpenStreetMap community data.
    Its availability and accuracy are not guaranteed.

    If the user is in immediate danger, contact emergency services directly.

</p>

</section>

</main>


<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>


<script>

(() => {

    'use strict';

    // ====================================
    // CONFIGURATION
    // ====================================

    const token = <?= json_encode(
        $token,
        JSON_HEX_TAG |
        JSON_HEX_APOS |
        JSON_HEX_QUOT |
        JSON_HEX_AMP
    ) ?>;

    const status = document.getElementById('status');

    const trackingStatus =
        document.getElementById('tracking-status');

    const lastUpdate =
        document.getElementById('last-update');

    const nearbyList =
        document.getElementById('nearby-list');


    // ====================================
    // MAP INITIALIZATION
    // ====================================

    const map = L.map('map').setView(
        [23.8103, 90.4125],
        7
    );

    

L.tileLayer(
    'https://{s}.basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}{r}.png',
    {
        subdomains: 'abcd',
        maxZoom: 20,
        attribution:
            '&copy; OpenStreetMap contributors ' +
            '&copy; <a href="https://carto.com/attributions">CARTO</a>'
    }
).addTo(map);




    // ====================================
    // MAP LAYERS
    // ====================================

    let marker = null;

    let trail = null;

    const placeLayer = L.layerGroup().addTo(map);

    let firstLocationReceived = false;

    let refreshing = false;


    // ====================================
    // DISTANCE CALCULATION
    // ====================================

    function distanceBetween(a, b) {

        return map.distance(
            L.latLng(a.lat, a.lng),
            L.latLng(b.lat, b.lng)
        );

    }


    function formatDistance(meters) {

        if (meters < 1000) {

            return Math.round(meters) + ' m';

        }

        return (meters / 1000).toFixed(2) + ' km';

    }


    // ====================================
    // SAFE POPUP CONTENT
    // ====================================

    function createPopup(title, details) {

        const container = document.createElement('div');

        const heading = document.createElement('strong');

        heading.textContent = title;

        const paragraph = document.createElement('p');

        paragraph.textContent = details;

        container.appendChild(heading);

        container.appendChild(paragraph);

        return container;

    }


    // ====================================
    // NEARBY PLACE CATEGORIES
    // ====================================

    function getCategory(tags) {

        const amenity = tags.amenity || '';
        const shop = tags.shop || '';
        const healthcare = tags.healthcare || '';

        if (
            amenity === 'hospital' ||
            amenity === 'clinic' ||
            amenity === 'doctors' ||
            healthcare === 'hospital' ||
            healthcare === 'clinic'
        ) {
            return {
                name: 'Hospital / Clinic',
                color: '#e33e58'
            };
        }

        if (amenity === 'police') {
            return {
                name: 'Police Station',
                color: '#2878d0'
            };
        }

        if (
            amenity === 'school' ||
            amenity === 'college' ||
            amenity === 'university'
        ) {
            return {
                name: 'School / University',
                color: '#239b75'
            };
        }

        if (
            amenity === 'pharmacy' ||
            shop === 'chemist'
        ) {
            return {
                name: 'Pharmacy',
                color: '#e5a12b'
            };
        }

        if (
            shop === 'supermarket' ||
            shop === 'mall' ||
            shop === 'convenience' ||
            amenity === 'marketplace'
        ) {
            return {
                name: 'Market / Shop',
                color: '#e5a12b'
            };
        }

        return {
            name: 'Important Place',
            color: '#777'
        };
    }


    // ====================================
    // OVERPASS NEARBY PLACE SEARCH
    // ====================================

    let lastPlaceSearch = null;
    let lastPlaceSearchTime = 0;
    let placeController = null;

    async function findNearbyPlaces(lat, lng) {

        const current = {
            lat: Number(lat),
            lng: Number(lng)
        };

        if (
            !Number.isFinite(current.lat) ||
            !Number.isFinite(current.lng) ||
            Math.abs(current.lat) > 90 ||
            Math.abs(current.lng) > 180
        ) {
            nearbyList.textContent = 'A valid GPS location is not available.';
            return;
        }

        const now = Date.now();

        // Search again after two minutes or if the user moves 500 metres.
        // Failed searches are NOT cached, so the next refresh can retry.
        if (lastPlaceSearch) {

            const moved = distanceBetween(lastPlaceSearch, current);
            const elapsed = now - lastPlaceSearchTime;

            if (moved < 500 && elapsed < 120000) {
                return;
            }
        }

        if (placeController) {
            placeController.abort();
        }

        placeController = new AbortController();
        const controller = placeController;

        nearbyList.textContent =
            'Searching nearby hospitals, police stations, pharmacies and other places...';

        const query = `
[out:json][timeout:25];
(
  node(around:3000,${current.lat},${current.lng})["amenity"~"hospital|clinic|doctors|police|school|college|university|pharmacy|marketplace"];
  way(around:3000,${current.lat},${current.lng})["amenity"~"hospital|clinic|doctors|police|school|college|university|pharmacy|marketplace"];
  relation(around:3000,${current.lat},${current.lng})["amenity"~"hospital|clinic|doctors|police|school|college|university|pharmacy|marketplace"];

  node(around:3000,${current.lat},${current.lng})["shop"~"supermarket|mall|convenience|chemist"];
  way(around:3000,${current.lat},${current.lng})["shop"~"supermarket|mall|convenience|chemist"];
  relation(around:3000,${current.lat},${current.lng})["shop"~"supermarket|mall|convenience|chemist"];

  node(around:3000,${current.lat},${current.lng})["healthcare"~"hospital|clinic"];
  way(around:3000,${current.lat},${current.lng})["healthcare"~"hospital|clinic"];
  relation(around:3000,${current.lat},${current.lng})["healthcare"~"hospital|clinic"];
);
out center tags;
`;

        const endpoints = [
            'https://overpass-api.de/api/interpreter',
            'https://overpass.kumi.systems/api/interpreter',
            'https://overpass.private.coffee/api/interpreter'
        ];

        try {

            let result = null;
            const errors = [];

            for (const endpoint of endpoints) {

                if (controller.signal.aborted) return;

                let requestController = null;
                let timeoutId = null;
                let abortRequest = null;

                try {

                    requestController = new AbortController();

                    abortRequest = () => requestController.abort();
                    controller.signal.addEventListener('abort', abortRequest, { once: true });

                    timeoutId = setTimeout(() => requestController.abort(), 20000);

                    const response = await fetch(endpoint, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                            'Accept': 'application/json'
                        },
                        body: new URLSearchParams({ data: query }),
                        signal: requestController.signal,
                        cache: 'no-store'
                    });

                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }

                    result = await response.json();

                    if (!result || !Array.isArray(result.elements)) {
                        throw new Error('Invalid response from nearby places service.');
                    }

                    break;

                } catch (endpointError) {

                    if (controller.signal.aborted) return;

                    errors.push(endpoint + ': ' + endpointError.message);

                    console.warn('Overpass server failed:', endpoint, endpointError);

                } finally {

                    if (timeoutId) clearTimeout(timeoutId);
                    if (abortRequest) {
                        controller.signal.removeEventListener('abort', abortRequest);
                    }

                }
            }

            if (!result) {
                throw new Error(errors.join(' | ') || 'All nearby places servers are unavailable.');
            }

            if (controller.signal.aborted) return;

            const places = [];

            (result.elements || []).forEach(element => {

                const tags = element.tags || {};

                const name =
                    tags.name ||
                    tags['name:en'] ||
                    tags['name:bn'] ||
                    tags.operator ||
                    '';

                if (!String(name).trim()) return;

                const placeLat = element.lat ?? element.center?.lat;
                const placeLng = element.lon ?? element.center?.lon;

                if (
                    !Number.isFinite(Number(placeLat)) ||
                    !Number.isFinite(Number(placeLng))
                ) {
                    return;
                }

                const place = {
                    name: String(name),
                    lat: Number(placeLat),
                    lng: Number(placeLng),
                    category: getCategory(tags)
                };

                place.distance = distanceBetween(current, place);

                if (place.distance <= 3000) {
                    places.push(place);
                }
            });

            // Remove duplicate records.
            const uniquePlaces = [];
            const seen = new Set();

            places.forEach(place => {

                const key =
                    place.name.toLowerCase() + '|' +
                    place.lat.toFixed(4) + '|' +
                    place.lng.toFixed(4);

                if (!seen.has(key)) {
                    seen.add(key);
                    uniquePlaces.push(place);
                }
            });

            uniquePlaces.sort((a, b) => a.distance - b.distance);

            if (controller.signal.aborted) return;

            // Cache only after a valid response has been received.
            lastPlaceSearch = current;
            lastPlaceSearchTime = Date.now();

            displayNearbyPlaces(uniquePlaces.slice(0, 40));

        } catch (error) {

            if (error.name === 'AbortError' || controller.signal.aborted) return;

            console.error('Nearby place search failed:', error);

            nearbyList.textContent =
                'Nearby places could not be loaded. The service may be busy; it will retry automatically.';
        }
    }


    // ====================================
    // DISPLAY NEARBY PLACES
    // ====================================

    function displayNearbyPlaces(places) {

        placeLayer.clearLayers();
        nearbyList.replaceChildren();

        if (!places.length) {
            nearbyList.textContent =
                'No named emergency services or places were found within 3 km. OpenStreetMap may not contain nearby listings.';
            return;
        }

        places.forEach(place => {

            const placeMarker = L.circleMarker(
                [place.lat, place.lng],
                {
                    radius: 7,
                    color: place.category.color,
                    fillColor: place.category.color,
                    fillOpacity: 0.9,
                    weight: 2
                }
            ).addTo(placeLayer);

            placeMarker.bindPopup(
                createPopup(
                    place.name,
                    place.category.name + ' · ' + formatDistance(place.distance)
                )
            );

            const card = document.createElement('div');
            card.className = 'place-item';

            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = place.name;

            button.addEventListener('click', () => {
                map.setView([place.lat, place.lng], 17);
                placeMarker.openPopup();
            });

            const details = document.createElement('small');
            details.textContent =
                place.category.name + ' · ' + formatDistance(place.distance);

            const direction = document.createElement('a');
            direction.href =
                'https://www.google.com/maps/dir/?api=1&destination=' +
                encodeURIComponent(place.lat + ',' + place.lng);
            direction.target = '_blank';
            direction.rel = 'noopener noreferrer';
            direction.textContent = 'Get Directions ↗';
            direction.style.display = 'inline-block';
            direction.style.marginTop = '9px';
            direction.style.color = '#6741a5';
            direction.style.fontSize = '13px';
            direction.style.fontWeight = '600';
            direction.style.textDecoration = 'none';

            card.appendChild(button);
            card.appendChild(details);
            card.appendChild(direction);

            nearbyList.appendChild(card);
        });
    }


    // ====================================
    // GPS LOCATION REFRESH
    // ====================================

    async function refresh() {

        if (refreshing) return;

        refreshing = true;

        try {

            const response = await fetch(

                'sos_location.php?token=' +
                encodeURIComponent(token),

                {
                    cache: 'no-store',

                    headers: {
                        'Accept': 'application/json'
                    }
                }

            );


            const data = await response.json();


            if (!response.ok || !data.ok) {

                status.textContent =
                    data.message ||
                    'Tracking information is unavailable.';

                return;

            }


            const latest = (data.locations || [])

                .map(p => ({

                    lat: Number(p.lat),

                    lng: Number(p.lng)

                }))

                .filter(p =>

                    Number.isFinite(p.lat) &&
                    Number.isFinite(p.lng) &&

                    Math.abs(p.lat) <= 90 &&
                    Math.abs(p.lng) <= 180

                );


            const active =
                data.status === 'active';


            trackingStatus.textContent =
                active ? 'ACTIVE' : 'STOPPED';

            trackingStatus.style.color =
                active ? '#16834b' : '#c03950';


            lastUpdate.textContent =
                data.last_seen || 'Not received yet';


            status.textContent =

                (data.name || 'User') +

                ' · Tracking ' +

                (active ? 'ACTIVE' : 'STOPPED') +

                ' · Last update: ' +

                (data.last_seen || 'Not received yet');


            if (!latest.length) {

                status.textContent +=
                    ' · Waiting for the first GPS update.';

                return;

            }


            const last =
                latest[latest.length - 1];


            // =================================
            // CURRENT LOCATION MARKER
            // =================================

            if (!marker) {

                marker = L.marker(last)

                    .addTo(map)

                    .bindPopup(

                        createPopup(

                            'Current SOS Location',

                            'Latest reported GPS position'

                        )

                    );


                map.setView(last, 16);

                firstLocationReceived = true;

            } else {

                marker.setLatLng(last);

            }


            // =================================
            // LOCATION HISTORY TRAIL
            // =================================

            const points = latest.map(p => [

                p.lat,

                p.lng

            ]);


            if (trail) {

                map.removeLayer(trail);

            }


            trail = L.polyline(

                points,

                {
                    color: '#7653bd',

                    weight: 4,

                    opacity: 0.8
                }

            ).addTo(map);


            // =================================
            // NEARBY PLACE SEARCH
            // =================================

            findNearbyPlaces(
                last.lat,
                last.lng
            );


        } catch (error) {

            console.error(
                'Tracking refresh error:',
                error
            );

            status.textContent =
                'Unable to refresh location. Check your internet connection.';

        } finally {

            refreshing = false;

        }

    }


    // ====================================
    // START TRACKING
    // ====================================

    refresh();

    setInterval(refresh, 5000);


})();

</script>

</body>
</html>
