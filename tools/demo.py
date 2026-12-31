#!/usr/bin/env python3
"""Makes a demo company with test data through the panel API.

  python3 tools/demo.py http://localhost:8000 owner@example.com some-long-password

It uses only the test courier, so nothing leaves the server. Run the queue worker first.
"""
import http.cookiejar, json, random, sys, time, urllib.error, urllib.parse, urllib.request
from datetime import datetime, timedelta, timezone

BASE, EMAIL, PASSWORD = (sys.argv[1:] + ["http://localhost:8000", "demo@example.com", "demo-password-1"][len(sys.argv) - 1:])[:3]
jar = http.cookiejar.CookieJar()
web = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
random.seed(7)


def call(method, path, body=None, ok=True):
    r = urllib.request.Request(BASE + path, method=method, data=None if body is None else json.dumps(body).encode(), headers={"Accept": "application/json", "Content-Type": "application/json", "Origin": BASE})
    for c in jar:
        if c.name == "XSRF-TOKEN":
            r.add_header("X-XSRF-TOKEN", urllib.parse.unquote(c.value))
    try:
        with web.open(r, timeout=60) as x:
            t = x.read()
            return json.loads(t) if t else None
    except urllib.error.HTTPError as e:
        t = e.read().decode()
        if ok:
            sys.exit(f"{method} {path}: {e.code} {t[:600]}")
        return {"error": e.code, "body": t[:300]}


v = lambda m, p, b=None, ok=True: call(m, "/panel/v1/" + p, b, ok)

NAMES = ["Meera Nair", "Arjun Mehta", "Fatima Shaikh", "Rohit Verma", "Lakshmi Iyer", "Gurpreet Singh", "Ananya Das", "Karan Patel", "Divya Reddy", "Sameer Khan"]
PLACES = [("400050", "Mumbai", "Maharashtra"), ("560034", "Bengaluru", "Karnataka"), ("700019", "Kolkata", "West Bengal"), ("110017", "New Delhi", "Delhi"), ("600028", "Chennai", "Tamil Nadu"), ("380015", "Ahmedabad", "Gujarat"), ("302001", "Jaipur", "Rajasthan"), ("781001", "Guwahati", "Assam"), ("500034", "Hyderabad", "Telangana"), ("411004", "Pune", "Maharashtra")]
GOODS = [("TEE-BLK-M", "Cotton tee, black, M", 49900, 260), ("KURTA-IND-L", "Block print kurta, indigo, L", 129900, 420), ("MUG-CLAY", "Clay mug", 34900, 450), ("BAG-JUTE", "Jute tote bag", 59900, 380), ("SCARF-SILK", "Silk scarf", 89900, 120)]


def main():
    call("GET", "/panel/csrf")
    r = call("POST", "/panel/register", {"full_name": "Demo Owner", "company": "Demo Store", "email": EMAIL, "password": PASSWORD}, ok=False)
    if r.get("error"):
        sys.exit("Could not sign up: " + r["body"])
    w = v("POST", "warehouses", {"code": "DEL1", "name": "Delhi warehouse", "contact_name": "Ravi Kumar", "phone": "9812345670", "line1": "Plot 12, Okhla Phase 2", "city": "New Delhi", "state": "Delhi", "postal_code": "110020"})
    w2 = v("POST", "warehouses", {"code": "BLR1", "name": "Bengaluru warehouse", "contact_name": "Suma Rao", "phone": "9812345671", "line1": "44 Hosur Road", "city": "Bengaluru", "state": "Karnataka", "postal_code": "560068"})
    for code, name, price, grams in GOODS:
        s = v("POST", "products", {"name": name, "hsn_code": "6109", "tax_rate_bp": 500, "skus": [{"code": code, "barcode": "8901" + str(abs(hash(name)) % 10**9), "weight_g": grams, "length_mm": 250, "width_mm": 200, "height_mm": 60, "price_minor": price}]})["skus"][0]
        for x, q in ((w, random.randint(40, 90)), (w2, random.randint(0, 30))):
            if q:
                v("POST", "inventory/adjustments", {"sku_id": s["id"], "warehouse_id": x["id"], "quantity": q, "reason": "receipt"})
    v("POST", "integrations", {"connector_code": "test_courier", "label": "Test courier", "environment": "sandbox"})
    orders = []
    for i in range(46):
        code, name, price, _ = random.choice(GOODS)
        q = random.choice([1, 1, 1, 2, 3])
        pin, city, state = random.choice(PLACES)
        cod = random.random() < 0.6
        d = {"external_order_id": f"DEMO-{i}", "order_number": f"#{1001 + i}", "placed_at": (datetime.now(timezone.utc) - timedelta(hours=random.randint(1, 24 * 12))).isoformat(), "currency": "INR", "payment_method": "cod" if cod else "prepaid", "total_minor": price * q,
             "shipping_address": {"name": random.choice(NAMES), "phone": "98" + str(random.randint(10**7, 10**8 - 1)), "line1": f"{random.randint(1, 90)}, Lake View Road", "line2": "Near the post office", "city": city, "state": state, "postal_code": pin, "country": "IN"},
             "items": [{"external_item_id": "1", "sku": code, "name": name, "quantity": q, "unit_price_minor": price}]}
        if i == 5:
            d["shipping_address"]["postal_code"] = "999999"
        orders.append(v("POST", "orders", d))
    v("POST", f"orders/{orders[8]['id']}/hold", {"reason": "Buyer asked to wait"})
    v("POST", f"orders/{orders[9]['id']}/cancel", {"reason": "Buyer cancelled"})
    ids = [o["id"] for o in orders[12:42]]
    job = v("POST", "shipments/bulk-book", {"ids": ids})
    for _ in range(60):
        time.sleep(1)
        j = v("GET", f"jobs/{job['id']}")
        if j["status"] not in ("queued", "running"):
            break
    print("bulk booking:", j["status"], j["succeeded"], "ok,", j["failed"], "failed")
    for _ in range(60):  # The couriers answer in the background.
        ships = v("GET", "shipments?limit=100")["data"]
        if not any(s["status"] == "booking" for s in ships):
            break
        time.sleep(1)
    booked = [s for s in ships if s["status"] == "booked"]
    steps = ["picked_up", "in_transit", "out_for_delivery", "delivered"]
    for i, s in enumerate(booked):
        path = steps if i < 13 else steps[:3] + ["ndr"] if i < 18 else steps[:2] + ["rto_initiated"] if i < 20 else steps[:i % 4]
        for x in path:
            v("POST", f"shipments/{s['id']}/test-scan", {"status": x, "location": "Test hub", "remarks": "Buyer not available" if x == "ndr" else None})
    print("orders", len(orders), "shipments", len(ships), "booked", len(booked))


if __name__ == "__main__":
    main()
