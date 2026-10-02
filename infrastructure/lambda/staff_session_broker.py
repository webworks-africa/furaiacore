"""Disabled staging Cognito session broker. Never logs events, tokens or SDK errors."""
import base64
import json
import os
import re
import time

DENIED = {'schema': 1, 'valid': False}
ENDPOINT = 'https://cognito-idp.af-south-1.amazonaws.com'


def unique_object(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise ValueError('Duplicate claim')
        result[key] = value
    return result


def claims_for(token, pool, client_id, now):
    # These are routing guards, not signature verification. Only a successful
    # Cognito GetUser authenticates the exact, unchanged bearer token below.
    if not isinstance(token, str) or not 1 <= len(token) <= 16384:
        raise ValueError('Invalid token size')
    segments = token.split('.')
    if len(segments) != 3 or any(re.fullmatch(r'[A-Za-z0-9_-]+', part) is None for part in segments):
        raise ValueError('Invalid token encoding')
    payload = segments[1]
    raw = base64.urlsafe_b64decode(payload + '=' * (-len(payload) % 4))
    if len(raw) > 8192 or base64.urlsafe_b64encode(raw).decode().rstrip('=') != payload:
        raise ValueError('Invalid claim encoding')
    claims = json.loads(raw, object_pairs_hook=unique_object,
                       parse_constant=lambda value: (_ for _ in ()).throw(ValueError('Nonfinite claim')))
    if not isinstance(claims, dict) or claims.get('iss') != ENDPOINT + '/' + pool or claims.get('client_id') != client_id:
        raise ValueError('Wrong issuer or client')
    if claims.get('token_use') != 'access' or type(claims.get('exp')) is not int or claims['exp'] <= now:
        raise ValueError('Invalid token use or expiry')
    if not isinstance(claims.get('sub'), str) or re.fullmatch(r'[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}', claims['sub']) is None:
        raise ValueError('Invalid subject')
    scopes = claims.get('scope')
    if not isinstance(scopes, str) or not {'furaia-staff/access', 'aws.cognito.signin.user.admin'} <= set(scopes.split()):
        raise ValueError('Missing scopes')
    return claims


def check(event, pool, client_id, client_factory, clock=None):
    clock = clock or time.time
    if not isinstance(pool, str) or re.fullmatch(r'af-south-1_[A-Za-z0-9]+', pool) is None:
        raise ValueError('Invalid configured pool')
    if not isinstance(client_id, str) or re.fullmatch(r'[a-z0-9]{1,128}', client_id) is None:
        raise ValueError('Invalid configured client')
    if not isinstance(event, dict) or set(event) != {'access_token'}:
        raise ValueError('Invalid request')
    token = event['access_token']
    claims = claims_for(token, pool, client_id, clock())
    result = client_factory().get_user(AccessToken=token)
    if not isinstance(result, dict) or not isinstance(result.get('UserAttributes'), list):
        raise ValueError('Malformed Cognito response')
    subjects = []
    for attribute in result['UserAttributes']:
        if not isinstance(attribute, dict) or not isinstance(attribute.get('Name'), str) or not isinstance(attribute.get('Value'), str):
            raise ValueError('Malformed attribute')
        if attribute['Name'] == 'sub':
            subjects.append(attribute['Value'])
    if subjects != [claims['sub']] or claims['exp'] <= clock():
        raise ValueError('Subject mismatch or expired during check')
    return {'schema': 1, 'valid': True, 'subject': subjects[0]}


def cognito_client():
    import boto3
    from botocore import UNSIGNED
    from botocore.config import Config
    # GetUser uses its bearer, not execution-role IAM. No credential discovery,
    # request retries, alternate endpoint, proxy or cached positive result.
    return boto3.client('cognito-idp', region_name='af-south-1', endpoint_url=ENDPOINT,
                        aws_access_key_id='', aws_secret_access_key='',
                        config=Config(signature_version=UNSIGNED, connect_timeout=1,
                                      read_timeout=2, retries={'total_max_attempts': 1}, proxies={}))


def handler(event, context):
    if os.environ.get('SESSION_BROKER_ENABLED') != 'true':
        return dict(DENIED)
    try:
        return check(event, os.environ['STAFF_POOL_ID'], os.environ['STAFF_CLIENT_ID'], cognito_client)
    except Exception:
        # No exception string, event, access token or returned attributes enter logs.
        return dict(DENIED)
