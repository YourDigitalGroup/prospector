#!/usr/bin/env python3
"""
A stand-in for Google's Places API (New) text search — enough to prove the
new-lead form finds listings, shows them, and fills the form from the one
picked.

    python3 tests/mock_places.py 8794

Then point the app at it, which only an environment variable can do:

    PROSPECTOR_PLACES_BASE=http://127.0.0.1:8794

It checks what Google checks: an X-Goog-Api-Key (any key containing "bad" is
refused 403 the way Google refuses one), and an X-Goog-FieldMask. Searches
containing "nothing" find nothing; anything else returns two listings, the
first of them shaped around the words searched for.

    GET /__requests   what was asked, oldest first
"""

import json
import sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

REQUESTS = []


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def _send(self, status, payload):
        raw = json.dumps(payload).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def do_GET(self):
        if self.path == "/__requests":
            return self._send(200, REQUESTS)
        return self._send(404, {"error": {"message": "not found"}})

    def do_POST(self):
        length = int(self.headers.get("Content-Length") or 0)
        body = json.loads(self.rfile.read(length) or b"{}")
        key = self.headers.get("X-Goog-Api-Key", "")
        mask = self.headers.get("X-Goog-FieldMask", "")
        REQUESTS.append({"path": self.path, "body": body, "mask": mask})

        if self.path != "/v1/places:searchText":
            return self._send(404, {"error": {"message": "not found"}})
        if not key or "bad" in key:
            return self._send(403, {"error": {"code": 403, "message": "API key not valid. Please pass a valid API key.", "status": "PERMISSION_DENIED"}})
        if not mask:
            return self._send(400, {"error": {"message": "FieldMask is a required parameter."}})

        query = body.get("textQuery", "")
        if "nothing" in query.lower():
            return self._send(200, {})

        name = query.split(" Sioux")[0].strip() or "Wapiti Ridge Casino"
        return self._send(200, {"places": [
            {
                "id": "ChIJ_wapiti_ridge_1",
                "displayName": {"text": name, "languageCode": "en"},
                "formattedAddress": "4200 Ridge Rd, Sioux City, IA 51106, USA",
                "addressComponents": [
                    {"longText": "Sioux City", "shortText": "Sioux City", "types": ["locality", "political"]},
                    {"longText": "Iowa", "shortText": "IA", "types": ["administrative_area_level_1", "political"]},
                ],
                "nationalPhoneNumber": "(712) 555-0142",
                "websiteUri": "https://wapitiridgecasino.com/",
                "googleMapsUri": "https://maps.google.com/?cid=1234567890",
                "rating": 4.3,
                "userRatingCount": 812,
                "primaryTypeDisplayName": {"text": "Casino", "languageCode": "en"},
                "businessStatus": "OPERATIONAL",
            },
            {
                "id": "ChIJ_wapiti_ridge_2",
                "displayName": {"text": name + " Hotel", "languageCode": "en"},
                "formattedAddress": "4210 Ridge Rd, Sioux City, IA 51106, USA",
                "addressComponents": [
                    {"longText": "Sioux City", "shortText": "Sioux City", "types": ["locality", "political"]},
                    {"longText": "Iowa", "shortText": "IA", "types": ["administrative_area_level_1", "political"]},
                ],
                "nationalPhoneNumber": "(712) 555-0199",
                "googleMapsUri": "https://maps.google.com/?cid=99999",
                "rating": 3.9,
                "userRatingCount": 120,
                "primaryTypeDisplayName": {"text": "Hotel", "languageCode": "en"},
                "businessStatus": "CLOSED_TEMPORARILY",
            },
        ]})


if __name__ == "__main__":
    port = int(sys.argv[1]) if len(sys.argv) > 1 else 8794
    ThreadingHTTPServer(("127.0.0.1", port), Handler).serve_forever()
