# Private reverse geocoding

The customer profile address map can suggest returned house, street/sitio/purok, and barangay details after a map click or marker drag ends. It does not infer unavailable components, overwrite fields the customer has edited, or save the address until the customer submits the profile form and confirms the pin.

Reverse lookup is disabled by default. To enable it, configure `PRIVATE_REVERSE_GEOCODER_URL` in `includes/config.local.php` or set `FIXITPRO_PRIVATE_REVERSE_GEOCODER_URL` in the PHP process environment. The endpoint must be a private/self-hosted Nominatim-compatible reverse-geocoding endpoint returning JSON with an `address` object. The configured URL must have no credentials, query string, or fragment, and its hostname must resolve exclusively to loopback or private-network IP addresses. The application rejects public destinations, mixed public/private DNS results, redirects, provider city mismatches, and pins outside the existing Bacolod boundary.

The application sends only the selected coordinates to that configured private endpoint. If no endpoint is configured or a lookup fails, customers can continue by entering the address manually. Do not configure a public geocoder for private residential pins.

The PHP integration test starts a synthetic loopback provider and does not access the application database. The browser-side test uses mocked responses.
