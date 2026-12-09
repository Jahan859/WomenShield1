
<!DOCTYPE html>
<html>
<head>
    <title>Women Shield GPS Test</title>
</head>
<body>

<h2>GPS Location Test</h2>

<button onclick="getLocation()">Detect My Location</button>

<p id="status">Waiting...</p>
<p id="coordinates"></p>

<script>
function getLocation() {

    const status = document.getElementById('status');
    const coordinates = document.getElementById('coordinates');

    if (!navigator.geolocation) {
        status.innerText = 'Geolocation not supported';
        return;
    }

    status.innerText = 'Requesting location permission...';

    navigator.geolocation.getCurrentPosition(

        function(position) {

            const lat = position.coords.latitude;
            const lng = position.coords.longitude;

            status.innerText = 'Location detected successfully!';

            coordinates.innerHTML =
                'Latitude: ' + lat +
                '<br>Longitude: ' + lng +
                '<br><a target="_blank" href="https://maps.google.com/?q='
                + lat + ',' + lng + '">Open Google Maps</a>';
        },

        function(error) {

            status.innerText =
                'Location Error: ' + error.message;

        },

        {
            enableHighAccuracy: true,
            timeout: 15000,
            maximumAge: 0
        }
    );
}
</script>

</body>
</html>
