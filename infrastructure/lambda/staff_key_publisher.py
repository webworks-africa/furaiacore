"""Trusted Cognito JWKS publisher. Importing this module performs no AWS calls."""
import base64
import json
import os
import re
import ssl
import time
import urllib.request

MAX_BYTES = 65536
OBJECT_KEY = 'staff/cognito-jwks.json'


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def unique_object(pairs):
    result = {}
    for name, value in pairs:
        if name in result:
            raise ValueError('Duplicate JSON field')
        result[name] = value
    return result


def component(value):
    if not isinstance(value, str) or re.fullmatch(r'[A-Za-z0-9_-]{1,1024}', value) is None:
        raise ValueError('Invalid RSA component')
    raw = base64.urlsafe_b64decode(value + '=' * (-len(value) % 4))
    if base64.urlsafe_b64encode(raw).decode().rstrip('=') != value or not raw or raw[0] == 0:
        raise ValueError('Noncanonical RSA component')
    return int.from_bytes(raw, 'big')


def validate_keys(raw):
    if not isinstance(raw, bytes) or not raw or len(raw) > MAX_BYTES:
        raise ValueError('Invalid response size')
    document = json.loads(raw, object_pairs_hook=unique_object)
    keys = document.get('keys') if isinstance(document, dict) else None
    if not isinstance(keys, list) or not 1 <= len(keys) <= 8:
        raise ValueError('Invalid key set')
    output, seen = [], set()
    for key in keys:
        if not isinstance(key, dict) or any(field in key for field in ('d', 'p', 'q', 'dp', 'dq', 'qi', 'oth')):
            raise ValueError('Private or invalid key')
        kid = key.get('kid')
        if not isinstance(kid, str) or re.fullmatch(r'[A-Za-z0-9_+=/.-]{1,128}', kid) is None or kid in seen:
            raise ValueError('Invalid or duplicate key ID')
        if key.get('kty') != 'RSA' or key.get('alg') != 'RS256' or key.get('use') != 'sig':
            raise ValueError('Unsupported key')
        modulus, exponent = component(key.get('n')), component(key.get('e'))
        if not 2048 <= modulus.bit_length() <= 4096 or modulus % 2 == 0 or not 3 <= exponent <= 4294967295 or exponent % 2 == 0:
            raise ValueError('Invalid RSA strength or exponent')
        seen.add(kid)
        output.append({field: key[field] for field in ('kid', 'kty', 'alg', 'use', 'n', 'e')})
    return output


def source_url(pool_id):
    if not isinstance(pool_id, str) or re.fullmatch(r'af-south-1_[A-Za-z0-9]+', pool_id) is None:
        raise ValueError('Invalid pool ID')
    return 'https://cognito-idp.af-south-1.amazonaws.com/' + pool_id + '/.well-known/jwks.json'


def download(url):
    context = ssl.create_default_context()
    context.minimum_version = ssl.TLSVersion.TLSv1_2
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect(), urllib.request.HTTPSHandler(context=context))
    request = urllib.request.Request(url, headers={'Accept': 'application/json', 'Cache-Control': 'no-cache'})
    with opener.open(request, timeout=5) as response:
        if response.status != 200 or response.headers.get('Content-Encoding', 'identity') != 'identity':
            raise ValueError('Invalid HTTPS response')
        return response.read(MAX_BYTES + 1)


def publish(pool_id, bucket, owner, key_arn, client, fetch=download, clock=time.time):
    url = source_url(pool_id)
    if re.fullmatch(r'[a-z0-9][a-z0-9-]{1,61}[a-z0-9]', bucket) is None or re.fullmatch(r'[0-9]{12}', owner) is None:
        raise ValueError('Invalid destination')
    if re.fullmatch(r'arn:aws:kms:af-south-1:' + owner + r':key/[0-9a-f-]{36}', key_arn) is None:
        raise ValueError('Invalid encryption key')
    fetched_at = int(clock())  # Conservative start-of-fetch time; never reuse old data.
    if fetched_at < 0:
        raise ValueError('Invalid publication time')
    keys = validate_keys(fetch(url))
    raw = json.dumps({'issuer': url.removesuffix('/.well-known/jwks.json'), 'fetched_at': fetched_at, 'keys': keys}, separators=(',', ':')).encode()
    if len(raw) > MAX_BYTES:
        raise ValueError('Bundle too large')
    client.put_object(Bucket=bucket, Key=OBJECT_KEY, ExpectedBucketOwner=owner, Body=raw,
                      ContentType='application/json', CacheControl='no-store',
                      ServerSideEncryption='aws:kms', SSEKMSKeyId=key_arn, BucketKeyEnabled=False)
    return fetched_at


def metric(success):
    print(json.dumps({'_aws': {'Timestamp': int(time.time() * 1000), 'CloudWatchMetrics': [{
        'Namespace': 'Furaia/StaffKeys', 'Dimensions': [['FunctionName']],
        'Metrics': [{'Name': 'PublicationSuccess', 'Unit': 'Count'}]}]},
        'FunctionName': os.environ['AWS_LAMBDA_FUNCTION_NAME'], 'PublicationSuccess': int(success)}))


def handler(event, context):
    if os.environ.get('PUBLISHER_ENABLED') != 'true':
        return {'published': False, 'disabled': True}
    # Event contents never select source/destination or reach logs.
    try:
        import boto3
        from botocore.config import Config
        client = boto3.client('s3', region_name='af-south-1', config=Config(
            connect_timeout=2, read_timeout=5, retries={'total_max_attempts': 1}))
        publish(os.environ['STAFF_POOL_ID'], os.environ['KEY_BUCKET'], os.environ['EXPECTED_ACCOUNT_ID'], os.environ['KEY_ARN'], client)
    except Exception:
        metric(False)
        raise RuntimeError('Trusted staff key publication failed') from None
    metric(True)
    return {'published': True}
