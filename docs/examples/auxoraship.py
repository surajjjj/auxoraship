"""Small client for the Auxoraship API. Needs only Python 3.9 or newer."""
import base64, hashlib, hmac, json, time, urllib.error, urllib.request, uuid


class AuxorashipError(Exception):
    def __init__(self, status, problem):
        super().__init__(f"{status} {problem.get('code')}: {problem.get('detail')}")
        self.status, self.code, self.errors = status, problem.get("code"), problem.get("errors", [])


class Auxoraship:
    def __init__(self, base, key):
        self.base, self.key = base.rstrip("/") + "/v1", key

    def call(self, method, path, body=None, idempotency_key=None):
        """The same idempotency key is used for every try, so a repeated POST never happens twice."""
        headers = {"Authorization": f"Bearer {self.key}", "Accept": "application/json", "Content-Type": "application/json", "User-Agent": "auxoraship-python/1"}
        if method == "POST":
            headers["Idempotency-Key"] = idempotency_key or str(uuid.uuid4())
        data = None if body is None else json.dumps(body).encode()
        for attempt in range(4):
            try:
                with urllib.request.urlopen(urllib.request.Request(self.base + path, data, headers, method=method), timeout=60) as r:
                    return json.loads(r.read() or b"null")
            except urllib.error.HTTPError as e:
                if e.code not in (429, 502, 503) or attempt == 3:
                    raise AuxorashipError(e.code, json.loads(e.read() or b"{}")) from None
                wait = int(e.headers.get("Retry-After") or 2 ** attempt)
            except (urllib.error.URLError, TimeoutError):
                if attempt == 3:
                    raise
                wait = 2 ** attempt
            time.sleep(wait)

    def wait_for_booking(self, shipment_id, seconds=60):
        end = time.time() + seconds
        while True:
            s = self.call("GET", f"/shipments/{shipment_id}")
            if s["status"] != "booking" or time.time() > end:
                return s
            time.sleep(2)


def webhook_is_real(secret, headers, body: bytes):
    """headers: lower-case names. body: the raw bytes, not the parsed JSON."""
    if abs(time.time() - int(headers.get("webhook-timestamp", 0))) > 300:
        return False
    key = base64.b64decode(secret.removeprefix("whsec_"))
    want = base64.b64encode(hmac.new(key, f"{headers['webhook-id']}.{headers['webhook-timestamp']}.".encode() + body, hashlib.sha256).digest()).decode()
    return any(hmac.compare_digest(s, "v1," + want) for s in headers.get("webhook-signature", "").split())
