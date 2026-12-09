
// ========================================
// LOCATION HELPER FOR INCIDENT / JOURNEY
// ========================================

function locate(button) {
    if (!navigator.geolocation) {
        alert('Location is unavailable in this browser.');
        return;
    }

    navigator.geolocation.getCurrentPosition(
        position => {
            const form = button.form;
            if (!form) return;

            const lat = form.querySelector('[name="lat"]');
            const lng = form.querySelector('[name="lng"]');

            if (lat) lat.value = position.coords.latitude;
            if (lng) lng.value = position.coords.longitude;
        },
        () => alert(
            'Location permission was denied or the location could not be detected.'
        ),
        {
            enableHighAccuracy: true,
            timeout: 10000,
            maximumAge: 30000
        }
    );
}


// ========================================
// ONE-CLICK EMERGENCY SOS
// ========================================

const sosForm = document.getElementById('sos-form');

if (sosForm) {
    sosForm.addEventListener('submit', event => {
        event.preventDefault();

        const button = document.getElementById('sos-submit');
        const status = document.getElementById('sos-status');
        const latInput = document.getElementById('sos-lat');
        const lngInput = document.getElementById('sos-lng');

        if (
            !button ||
            button.disabled ||
            sosForm.dataset.submitted === 'true'
        ) {
            return;
        }

        button.disabled = true;
        button.textContent = 'Detecting location and sending SOS…';

        if (status) {
            status.textContent =
                'Your emergency email will still be sent if GPS is unavailable.';
        }

        let finished = false;
        let timer = null;

        const submitSOS = () => {
            if (finished) return;

            finished = true;
            sosForm.dataset.submitted = 'true';

            if (timer) clearTimeout(timer);

            if (status) {
                status.textContent =
                    'Sending emergency email and creating your tracking link…';
            }

            HTMLFormElement.prototype.submit.call(sosForm);
        };

        timer = setTimeout(submitSOS, 7000);

        if (!navigator.geolocation) {
            submitSOS();
            return;
        }

        navigator.geolocation.getCurrentPosition(
            position => {
                if (finished) return;

                if (latInput) {
                    latInput.value = position.coords.latitude;
                }

                if (lngInput) {
                    lngInput.value = position.coords.longitude;
                }

                submitSOS();
            },
            () => {
                submitSOS();
            },
            {
                enableHighAccuracy: true,
                timeout: 6000,
                maximumAge: 10000
            }
        );
    });
}


// ========================================
// CONTINUOUS SOS LOCATION UPDATES
// ========================================

const trackingBox = document.getElementById('sos-tracking');

if (trackingBox && navigator.geolocation) {
    const sessionId = trackingBox.dataset.sessionId;
    const status = document.getElementById('tracking-status');
    const stopButton = document.getElementById('sos-stop');

    const csrfInput = document.querySelector(
        '#sos-form input[name="csrf"]'
    );

    const csrfToken = csrfInput ? csrfInput.value : '';

    let watchId = null;
    let lastSentAt = 0;
    let stopped = false;

    async function postTracking(payload) {
        const body = new URLSearchParams({
            csrf: csrfToken,
            session_id: sessionId,
            ...payload
        });

        const response = await fetch('sos_location.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded'
            },
            body
        });

        const result = await response.json();

        if (!response.ok || !result.ok) {
            throw new Error(
                result.message || 'Location update failed.'
            );
        }

        return result;
    }

    watchId = navigator.geolocation.watchPosition(
        async position => {
            if (stopped) return;

            const now = Date.now();

            if (now - lastSentAt < 5000) return;

            lastSentAt = now;

            try {
                await postTracking({
                    action: 'update',
                    lat: String(position.coords.latitude),
                    lng: String(position.coords.longitude),
                    accuracy: String(
                        position.coords.accuracy || ''
                    )
                });

                if (status) {
                    status.textContent =
                        'Live location sharing is active. Last location sent: ' +
                        new Date().toLocaleTimeString();
                }
            } catch (error) {
                if (status) {
                    status.textContent =
                        'Tracking update error: ' + error.message;
                }
            }
        },

        error => {
            if (!status) return;

            status.textContent = error.code === 1
                ? 'Location permission was denied. SOS email was sent, but live GPS updates are unavailable.'
                : 'GPS is temporarily unavailable. Keep this page open; the browser may retry.';
        },

        {
            enableHighAccuracy: true,
            maximumAge: 5000,
            timeout: 15000
        }
    );

    if (stopButton) {
        stopButton.addEventListener('click', async () => {
            if (stopped) return;

            stopButton.disabled = true;

            if (status) {
                status.textContent = 'Stopping location sharing…';
            }

            try {
                await postTracking({
                    action: 'stop'
                });

                stopped = true;

                if (watchId !== null) {
                    navigator.geolocation.clearWatch(watchId);
                }

                if (status) {
                    status.textContent =
                        'Live location sharing has been stopped.';
                }

                stopButton.hidden = true;

            } catch (error) {
                stopButton.disabled = false;

                if (status) {
                    status.textContent =
                        'Could not stop tracking: ' + error.message;
                }
            }
        });
    }
}


// ========================================
// SAFETY MAP AND INCIDENT ANALYTICS
// ========================================

const dataElement = document.getElementById('data');

if (dataElement) {
    let rows = [];

    try {
        rows = JSON.parse(dataElement.textContent || '[]');
    } catch (error) {
        console.error('Could not read incident data:', error);
    }

    const mapElement = document.getElementById('map');

    if (mapElement && window.L) {
        const map = L.map('map').setView(
            [23.81, 90.41],
            11
        );

        L.tileLayer(
            'https://basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}.png?key=cb1_5nfc_1_4e514837a6e4a83bbadfe994',
            {
                maxZoom: 20,
                attribution:
                    '&copy; OpenStreetMap contributors ' +
                    '&copy; <a href="https://carto.com/attributions">CARTO</a>'
            }
        ).addTo(map);

        rows.forEach(row => {
            if (
                row.lat === null ||
                row.lng === null ||
                !Number.isFinite(Number(row.lat)) ||
                !Number.isFinite(Number(row.lng))
            ) return;

            const popup = document.createElement('div');

            popup.textContent =
                `${row.category} | ${row.status} | Score: ${row.score ?? 'Unavailable'} | Why: ${row.reason ?? ''}`;

L.circleMarker(
    [Number(row.lat), Number(row.lng)],
    {
        radius: 9,
        color: '#ffffff',
        weight: 3,
        opacity: 1,
        fillColor: '#ef2020',
        fillOpacity: 1
    }
)
.addTo(map)
.bindPopup(popup);
        });
    }

    else if (window.Chart) {
        const chartConfigs = [
            ['category', 'category'],
            ['time', 'occurred'],
            ['area', 'area']
        ];

        chartConfigs.forEach(([canvasId, key]) => {
            const canvas = document.getElementById(canvasId);

            if (!canvas) return;

            const labels = [...new Set(
                rows.map(row =>
                    key === 'occurred'
                        ? String(row[key] || '').slice(0, 10)
                        : String(row[key] || 'Unknown')
                )
            )].sort();

            new Chart(canvas, {
                type: 'bar',

                data: {
                    labels,

                    datasets: ['verified', 'pending'].map(
                        (status, index) => ({
                            label: status,

                            data: labels.map(label =>
                                rows.filter(row => {
                                    const value =
                                        key === 'occurred'
                                            ? String(row[key] || '').slice(0, 10)
                                            : String(row[key] || 'Unknown');

                                    return (
                                        row.status === status &&
                                        value === label
                                    );
                                }).length
                            ),

                            backgroundColor: index
                                ? '#a9a1b8'
                                : '#7653bd'
                        })
                    )
                },

                options: {
                    responsive: true,

                    plugins: {
                        title: {
                            display: true,
                            text: 'Incidents by ' + canvasId
                        }
                    },

                    scales: {
                        y: {
                            beginAtZero: true,
                            ticks: {
                                precision: 0
                            }
                        }
                    }
                }
            });
        });
    }
}

// ========================================
// INCIDENT REPORT - AUTOMATIC GPS LOCATION
// ========================================

(() => {
    const button = document.getElementById('incident-locate');

    if (!button) return;

    const form = button.closest('form');
    const latInput = document.getElementById('incident-lat');
    const lngInput = document.getElementById('incident-lng');

    const status = document.getElementById(
        'incident-location-status'
    );

    if (!form || !latInput || !lngInput || !status) {
        console.error(
            'Incident GPS setup: required elements are missing.'
        );
        return;
    }

    let locationDetected = false;

    button.addEventListener('click', () => {
        if (!navigator.geolocation) {
            status.textContent =
                'GPS is not supported by this browser.';

            status.style.color = '#c0392b';
            return;
        }

        button.disabled = true;
        button.textContent = 'Detecting location...';

        status.textContent =
            'Please allow location access in your browser.';

        status.style.color = '';

        latInput.value = '';
        lngInput.value = '';
        locationDetected = false;

        navigator.geolocation.getCurrentPosition(
            position => {
                const latitude = Number(position.coords.latitude);
                const longitude = Number(position.coords.longitude);

                if (
                    !Number.isFinite(latitude) ||
                    !Number.isFinite(longitude) ||
                    Math.abs(latitude) > 90 ||
                    Math.abs(longitude) > 180
                ) {
                    button.disabled = false;
                    button.textContent = 'Try Again';

                    status.textContent =
                        'The browser returned an invalid location.';

                    status.style.color = '#c0392b';
                    return;
                }

                latInput.value = String(latitude);
                lngInput.value = String(longitude);

                locationDetected = true;

                button.disabled = false;
                button.textContent = '✓ Location Detected';

                status.textContent =
                    'Location detected. Estimated GPS accuracy: ' +
                    Math.round(position.coords.accuracy) +
                    ' metres.';

                status.style.color = '#23834b';
            },

            error => {
                latInput.value = '';
                lngInput.value = '';
                locationDetected = false;

                button.disabled = false;
                button.textContent =
                    '📍 Detect My Current Location';

                const messages = {
                    1: 'Location permission was denied. Allow location access and try again.',
                    2: 'Your location is unavailable. Check GPS and internet, then try again.',
                    3: 'Location detection timed out. Please try again.'
                };

                status.textContent =
                    messages[error.code] ||
                    'Unable to detect your location. Please try again.';

                status.style.color = '#c0392b';
            },

            {
                enableHighAccuracy: true,
                timeout: 15000,
                maximumAge: 0
            }
        );
    });

    form.addEventListener('submit', event => {
        const latitude = Number(latInput.value);
        const longitude = Number(lngInput.value);

        const validCoordinates =
            locationDetected &&
            latInput.value !== '' &&
            lngInput.value !== '' &&
            Number.isFinite(latitude) &&
            Number.isFinite(longitude) &&
            Math.abs(latitude) <= 90 &&
            Math.abs(longitude) <= 180;

        if (!validCoordinates) {
            event.preventDefault();

            status.textContent =
                'Please detect your current location before submitting this incident report.';

            status.style.color = '#c0392b';
            button.focus();
        }
    });
})();


// ========================================
// TRUSTED JOURNEY - AUTOMATIC GPS LOCATION
// ========================================

function getJourneyLocation() {
    const latInput = document.getElementById('journey-lat');
    const lngInput = document.getElementById('journey-lng');

    const status = document.getElementById(
        'journey-location-status'
    );

    if (!latInput || !lngInput || !status) {
        console.error(
            'Journey GPS setup: required elements are missing.'
        );
        return;
    }

    const button = document.querySelector(
        '[onclick="getJourneyLocation()"]'
    );

    if (!navigator.geolocation) {
        status.textContent =
            'GPS is not supported by this browser.';

        status.style.color = '#c0392b';
        return;
    }

    if (button) {
        button.disabled = true;
        button.textContent = 'Detecting location...';
    }

    status.textContent =
        'Please allow location access in your browser.';

    status.style.color = '';

    latInput.value = '';
    lngInput.value = '';

    navigator.geolocation.getCurrentPosition(
        position => {
            const latitude = Number(position.coords.latitude);
            const longitude = Number(position.coords.longitude);

            if (
                !Number.isFinite(latitude) ||
                !Number.isFinite(longitude) ||
                Math.abs(latitude) > 90 ||
                Math.abs(longitude) > 180
            ) {
                status.textContent =
                    'Invalid location received. Please try again.';

                status.style.color = '#c0392b';

                if (button) {
                    button.disabled = false;
                    button.textContent = 'Use My Current Location';
                }

                return;
            }

            // Save coordinates in hidden inputs.
            // Do not display latitude or longitude to the user.

            latInput.value = String(latitude);
            lngInput.value = String(longitude);

            status.textContent =
                '✓ Your current location has been detected successfully.';

            status.style.color = '#23834b';

            if (button) {
                button.disabled = false;
                button.textContent = '✓ Location Detected';
            }
        },

        error => {
            latInput.value = '';
            lngInput.value = '';

            const messages = {
                1: 'Location permission was denied. Please allow location access and try again.',
                2: 'Your location is unavailable. Check your device location settings and try again.',
                3: 'Location detection timed out. Please try again.'
            };

            status.textContent =
                messages[error.code] ||
                'Unable to detect your location. Please try again.';

            status.style.color = '#c0392b';

            if (button) {
                button.disabled = false;
                button.textContent = 'Use My Current Location';
            }
        },

        {
            enableHighAccuracy: true,
            timeout: 15000,
            maximumAge: 0
        }
    );
}


// ========================================
// TRUSTED JOURNEY - VALIDATE BEFORE SUBMIT
// ========================================

(() => {
    const latInput = document.getElementById('journey-lat');
    const lngInput = document.getElementById('journey-lng');

    const status = document.getElementById(
        'journey-location-status'
    );

    if (!latInput || !lngInput) return;

    const journeyForm = latInput.closest('form');

    if (!journeyForm) {
        console.error('Journey GPS setup: journey form was not found.');
        return;
    }

    journeyForm.addEventListener('submit', event => {
        const latitude = Number(latInput.value);
        const longitude = Number(lngInput.value);

        const validCoordinates =
            latInput.value !== '' &&
            lngInput.value !== '' &&
            Number.isFinite(latitude) &&
            Number.isFinite(longitude) &&
            Math.abs(latitude) <= 90 &&
            Math.abs(longitude) <= 180;

        if (!validCoordinates) {
            event.preventDefault();

            if (status) {
                status.textContent =
                    'Please detect your current location before starting your journey.';

                status.style.color = '#c0392b';
            }

            const button = document.querySelector(
                '[onclick="getJourneyLocation()"]'
            );

            if (button) button.focus();
        }
    });
})();

// ========================================
// MY REPORTS - EDIT REPORT INTERACTION
// ========================================

(() => {

    // Toggle the edit form for a report.
    document.addEventListener('click', event => {

        const toggle = event.target.closest('.report-edit-toggle');

        if (!toggle) return;

        const panelId = toggle.getAttribute('aria-controls');

        if (!panelId) return;

        const panel = document.getElementById(panelId);

        if (!panel) {
            console.error(
                'Edit report panel was not found:',
                panelId
            );
            return;
        }

        const willOpen = panel.hidden;

        // Close other open edit panels.
        document.querySelectorAll('.report-edit-panel').forEach(otherPanel => {

            if (otherPanel !== panel) {

                otherPanel.hidden = true;

                const otherToggle = document.querySelector(
                    `.report-edit-toggle[aria-controls="${CSS.escape(otherPanel.id)}"]`
                );

                if (otherToggle) {
                    otherToggle.setAttribute('aria-expanded', 'false');
                    otherToggle.textContent = 'Edit report';
                }
            }
        });

        panel.hidden = !willOpen;

        toggle.setAttribute(
            'aria-expanded',
            String(willOpen)
        );

        toggle.textContent = willOpen
            ? 'Cancel editing'
            : 'Edit report';

        if (willOpen) {

            const firstField = panel.querySelector(
                'textarea, input:not([type="hidden"]), select'
            );

            if (firstField) {
                firstField.focus();
            }
        }
    });


    // Validate and confirm before submitting an edit.
    document.addEventListener('submit', event => {

        const form = event.target;

        if (
            !(form instanceof HTMLFormElement) ||
            form.querySelector('input[name="action"]')?.value !== 'edit_incident'
        ) {
            return;
        }

        const description = form.querySelector('[name="description"]');
        const category = form.querySelector('[name="category"]');
        const severity = form.querySelector('[name="severity"]');
        const occurred = form.querySelector('[name="occurred"]');
        const area = form.querySelector('[name="area"]');


        // Required field validation.
        if (
            !description?.value.trim() ||
            !category?.value ||
            !severity?.value ||
            !occurred?.value ||
            !area?.value.trim()
        ) {
            event.preventDefault();

            alert(
                'Please complete all required incident details.'
            );

            return;
        }


        // Severity validation.
        const severityValue = Number(severity.value);

        if (
            !Number.isInteger(severityValue) ||
            severityValue < 1 ||
            severityValue > 5
        ) {
            event.preventDefault();

            alert(
                'Severity must be between 1 and 5.'
            );

            severity.focus();

            return;
        }


        // Evidence image validation.
        const image = form.querySelector(
            'input[type="file"][name="image"]'
        );

        if (image?.files?.length) {

            const file = image.files[0];

            const allowedTypes = [
                'image/jpeg',
                'image/png',
                'image/webp'
            ];

            if (!allowedTypes.includes(file.type)) {

                event.preventDefault();

                alert(
                    'Please upload a JPG, PNG or WebP image.'
                );

                image.focus();

                return;
            }

            if (file.size > 2 * 1024 * 1024) {

                event.preventDefault();

                alert(
                    'The evidence image must be 2 MB or smaller.'
                );

                image.focus();

                return;
            }
        }


        // Confirmation before saving.
        if (!window.confirm(
            'Save these changes to your incident report? The AI category and risk score will be recalculated.'
        )) {

            event.preventDefault();

            return;
        }


        // Prevent duplicate submissions.
        const submitButton = form.querySelector(
            'button[type="submit"]'
        );

        if (submitButton) {

            submitButton.disabled = true;

            submitButton.textContent =
                'Saving changes...';
        }

    });

})();



