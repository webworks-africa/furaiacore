"""Offline official OpenAPI 3.1 schema + BF1 JSON Schema and Laravel route inventory checks."""
import hashlib
import json
from pathlib import Path
import subprocess
import os
import sys

from jsonschema import Draft202012Validator

root = Path(__file__).resolve().parents[1]
schema_path = root / 'docs/openapi/schema/openapi-3.1-2022-10-07.json'
provenance = json.loads((root / 'docs/openapi/schema/provenance.json').read_text())
assert hashlib.sha256(schema_path.read_bytes()).hexdigest() == provenance['sha256'], 'OpenAPI schema source hash changed'
schema = json.loads(schema_path.read_text())
contract = json.loads((root / 'docs/openapi/business-finance-bf1.json').read_text())
Draft202012Validator(schema).validate(contract)
for item in contract['components']['schemas'].values():
    Draft202012Validator.check_schema(item)
if len(sys.argv) == 3 and sys.argv[1] == '--response-schema':
    name = sys.argv[2]
    assert name in contract['components']['schemas'], 'Unknown response schema'
    raw = sys.stdin.buffer.read(131073)
    assert len(raw) <= 131072, 'Response fixture exceeds bound'
    validator = Draft202012Validator({'$ref': '#/components/schemas/' + name, 'components': contract['components']})
    assert validator.is_valid(json.loads(raw)), 'Response violates BF1 contract'
    print('Response matches BF1 schema.')
    raise SystemExit(0)
assert len(sys.argv) == 1, 'Invalid validator arguments'
php = os.environ.get('FURAIA_TEST_PHP', 'php')
result = subprocess.run([php, 'artisan', 'route:list', '--path=finance', '--json'], cwd=root,
                        check=True, capture_output=True, text=True, timeout=20)
actual = {(method, '/' + route['uri']) for route in json.loads(result.stdout)
          for method in route['method'].split('|') if method != 'HEAD'}
expected = {(method.upper(), '/api' + path) for path, operations in contract['paths'].items() for method in operations}
assert actual == expected, 'BF1 route/contract inventory mismatch'
print('Official OpenAPI 3.1 schema, component schemas, provenance and all seven Laravel operations passed. No AWS calls.')
