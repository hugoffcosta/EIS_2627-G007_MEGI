"""Local XAMPP integration test. Creates and removes its own temporary clients/orders.

Run from the repository root: python backend/tests/client_orders_integration.py
"""
import copy
import http.cookiejar
import json
from datetime import datetime, timedelta
from pathlib import Path
import subprocess
import uuid
from urllib.error import HTTPError
from urllib.request import HTTPCookieProcessor, Request, build_opener
from zoneinfo import ZoneInfo

ROOT = Path(__file__).resolve().parents[2]
BASE = 'http://localhost/' + ROOT.name + '/backend/api/'
MYSQL = Path('C:/xampp/mysql/bin/mysql.exe')
TAG = uuid.uuid4().hex[:16]
EMAILS = [f'orders-test-{TAG}-{n}@example.com' for n in range(2)]


def sql(query):
    result = subprocess.run([str(MYSQL), '-u', 'root', '-N', '-B', 'trustport', '-e', query],
                            capture_output=True, text=True, check=True)
    return result.stdout.strip()


def client():
    return build_opener(HTTPCookieProcessor(http.cookiejar.CookieJar()))


def request(browser, path, body=None):
    req = Request(BASE + path, data=json.dumps(body).encode() if body is not None else None,
                  headers={'Content-Type': 'application/json'})
    try:
        response = browser.open(req, timeout=15)
    except HTTPError as error:
        response = error
    return response.status, json.loads(response.read())


def run():
    browser, other = client(), client()
    assert request(browser, 'orders.php')[0] == 401
    assert request(browser, 'orders.php', {})[0] == 401
    for session, email in zip([browser, other], EMAILS):
        status, data = request(session, 'auth.php?action=register', {
            'role': 'client', 'name': 'Order integration test', 'email': email,
            'phone': '910000000', 'client_type': 'individual', 'company_name': '',
            'address': 'Test address', 'postal_code': '4000-123', 'city': 'Porto',
            'password': uuid.uuid4().hex,
        })
        assert status == 201, data
    payload = {
        'requestKey': 'test-' + TAG, 'client_id': -1, 'price': 0.01,
        'pickup': 'Rua de Cedofeita, Porto', 'dropoff': 'Avenida da Republica, Gaia',
        'origin': 'Porto', 'destination': 'Gaia', 'originLat': 41.15, 'originLng': -8.61,
        'destLat': 41.14, 'destLng': -8.62,
        'date': (datetime.now(ZoneInfo('Europe/Lisbon')) + timedelta(days=2)).strftime('%Y-%m-%d'),
        'service': 'Priority', 'paymentMethod': 'mbway', 'notes': 'Integration test',
        'pickupPoint': 'Test pickup point',
        'products': [
            {'description': 'Small parcel', 'category': 'Other', 'quantity': 2, 'weight': 0.001, 'volume': 0.000001},
            {'description': 'Box', 'category': 'Books and documents', 'quantity': 3, 'weight': 1.25, 'volume': 0.03},
        ],
    }
    status, data = request(browser, 'orders.php', payload)
    assert status == 201, data
    order = data['order']
    order_id = order['databaseId']
    assert order['price'] > 0.01  # Client-supplied price is ignored.
    assert order['ownerEmail'] == EMAILS[0]
    assert order['pickup'] == payload['pickup'] and order['notes'] == payload['notes']
    assert abs(order['weight'] - 3.752) < 1e-8
    assert abs(order['volume'] - 0.090002) < 1e-8
    assert sql(f'SELECT COUNT(*) FROM orders WHERE order_id={order_id}') == '1'
    assert sql(f'SELECT COUNT(*) FROM order_product WHERE order_id={order_id}') == '2'
    assert sql(f'SELECT SUM(quantity) FROM order_product WHERE order_id={order_id}') == '5'
    assert sql(f"SELECT CONCAT(payment_method, ':', payment_status) FROM payment WHERE order_id={order_id}") == 'mbway:pending'
    # Retry must return the same ID without duplicating products/payments.
    status, retry = request(browser, 'orders.php', payload)
    assert status == 201 and retry['order']['databaseId'] == order_id, retry
    assert sql(f'SELECT COUNT(*) FROM order_product WHERE order_id={order_id}') == '2'
    assert sql(f'SELECT COUNT(*) FROM payment WHERE order_id={order_id}') == '1'
    # Reload from MySQL, with account isolation and ownership checks.
    assert request(browser, 'orders.php')[1]['orders'][0]['databaseId'] == order_id
    assert request(other, 'orders.php')[1]['orders'] == []
    assert request(other, 'orders.php?action=cancel', {'orderId': order_id})[0] == 409
    assert request(other, 'orders.php', payload)[0] == 409
    for key, value in [('originLat', 91), ('date', '2020-01-01'), ('products', []), ('paymentMethod', 'invalid')]:
        invalid = copy.deepcopy(payload)
        invalid.update({key: value, 'requestKey': 'invalid-' + TAG})
        assert request(browser, 'orders.php', invalid)[0] == 400
    invalid = copy.deepcopy(payload)
    invalid['products'][1]['quantity'] = 1.5
    assert request(browser, 'orders.php', invalid)[0] == 400
    assert sql(f"SELECT COUNT(*) FROM orders WHERE client_request_key='invalid-{TAG}'") == '0'
    # Force a database error on product 2 after product 1 has been inserted.
    client_id = int(sql("SELECT c.client_id FROM client_profile c JOIN user u ON u.user_id=c.user_id WHERE u.email='" + EMAILS[0] + "'"))
    before_products = sql(f'SELECT COUNT(*) FROM product WHERE client_id={client_id}')
    broken = copy.deepcopy(payload)
    broken.update(requestKey='rollback-' + TAG, distance=1, price=15, serviceType='standard', details={})
    broken['products'][1]['quantity'] = 0  # Violates order_product's CHECK constraint.
    php = "require 'backend/dal/OrderDAL.php'; try {(new OrderDAL())->create((int)$argv[1], json_decode($argv[2], true)); exit(1);} catch (PDOException $e) {echo 'rolled back';}"
    rollback = subprocess.run(['C:/xampp/php/php.exe', '-r', php, str(client_id), json.dumps(broken)],
                              cwd=ROOT, capture_output=True, text=True, check=True)
    assert rollback.stdout == 'rolled back', rollback.stdout
    assert sql(f"SELECT COUNT(*) FROM orders WHERE client_request_key='rollback-{TAG}'") == '0'
    assert sql(f'SELECT COUNT(*) FROM product WHERE client_id={client_id}') == before_products
    status, cancelled = request(browser, 'orders.php?action=cancel', {'orderId': order_id})
    assert status == 200 and cancelled['orders'][0]['status'] == 'Cancelled', cancelled
    assert sql(f'SELECT order_status FROM orders WHERE order_id={order_id}') == 'cancelled'
    # Card orders save only the method, with no card credentials.
    card = copy.deepcopy(payload)
    card.update(requestKey='card-' + TAG, paymentMethod='card', service='Standard')
    status, data = request(browser, 'orders.php', card)
    assert status == 201 and data['order']['paymentMethod'] == 'card', data
    print('PASS: HTTP create/read/cancel, MySQL rows, products, precision, pending payment, retries, validation, transaction rollback and account isolation.')


try:
    run()
finally:
    # Only the two random accounts created by this invocation, with FK cascade.
    quoted = ','.join("'" + email + "'" for email in EMAILS)
    sql(f'DELETE FROM user WHERE email IN ({quoted})')
