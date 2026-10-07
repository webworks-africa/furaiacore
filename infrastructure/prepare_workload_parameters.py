"""Prepare zero-count, disabled staging workloads locally; no AWS calls or overwrite."""
import argparse
import json
from pathlib import Path
import re


def read_outputs(path, account_id):
    raw = json.loads(path.read_text(encoding='utf-8-sig'))
    if isinstance(raw, dict):
        stacks = raw.get('Stacks')
        if not isinstance(stacks, list) or len(stacks) != 1 or not isinstance(stacks[0], dict):
            raise ValueError('Expected exactly one stack or an exported Outputs array')
        stack = stacks[0]
        if 'StackId' in stack and not re.fullmatch(
            r'arn:aws:cloudformation:af-south-1:' + re.escape(account_id) + r':stack/[^/]+/[^/]+',
            str(stack['StackId']),
        ):
            raise ValueError('Stack export account or region mismatch')
        raw = stack.get('Outputs')
    if not isinstance(raw, list):
        raise ValueError('Expected Outputs array')
    values = {}
    for entry in raw:
        if not isinstance(entry, dict) or not isinstance(entry.get('OutputKey'), str) or not isinstance(entry.get('OutputValue'), str):
            raise ValueError('Malformed stack output')
        name = entry['OutputKey']
        if name in values:
            raise ValueError('Duplicate output ' + name)
        values[name] = entry['OutputValue']
    return values


def staff_inputs(values, account_id):
    bucket = 'furaia-staff-keys-' + account_id + '-af-south-1'
    if values.get('KeyBucketName') != bucket or values.get('KeyObjectArn') != 'arn:aws:s3:::' + bucket + '/staff/cognito-jwks.json':
        raise ValueError('Publisher bucket/object mismatch')
    issuer = values.get('StaffIssuer', '')
    match = re.fullmatch(r'https://cognito-idp\.af-south-1\.amazonaws\.com/(af-south-1_[A-Za-z0-9]+)', issuer)
    if match is None:
        raise ValueError('Publisher staff issuer invalid')
    key = re.fullmatch(
        r'arn:aws:kms:af-south-1:' + re.escape(account_id)
        + r':key/([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})',
        values.get('KeyEncryptionArn', ''),
    )
    if key is None:
        raise ValueError('Publisher KMS key account, region or ID invalid')
    return {'StaffPoolId': match[1], 'StaffKeyKmsKeyId': key[1]}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--foundation-outputs', type=Path, required=True, help='Reviewed describe-stacks JSON or exported Outputs array')
    parser.add_argument('--staff-key-outputs', type=Path, help='Optional reviewed publisher outputs; fills inputs without activation')
    parser.add_argument('--staff-identity-outputs', type=Path, help='Optional reviewed identity outputs; requires key outputs, fills client/domain without activation')
    parser.add_argument('--staff-session-outputs', type=Path, help='Optional reviewed broker outputs; requires reviewed private endpoint output and never activates')
    parser.add_argument('--account-id', required=True)
    parser.add_argument('--image-uri', required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    try:
        if not re.fullmatch(r'[0-9]{12}', args.account_id):
            raise ValueError('Expected 12-digit account ID')
        if not re.fullmatch(re.escape(args.account_id) + r'\.dkr\.ecr\.af-south-1\.amazonaws\.com/[^\s]+@sha256:[a-f0-9]{64}', args.image_uri):
            raise ValueError('Image must be a digest in the supplied staging account and region')
        values = read_outputs(args.foundation_outputs, args.account_id)
        staff = staff_inputs(read_outputs(args.staff_key_outputs, args.account_id), args.account_id) if args.staff_key_outputs else {}
        reviewer = {'StaffLoginBaseUrl': '', 'StaffClientId': '', 'ReviewerOrigin': ''}
        origin = values.get('ReviewerOrigin', '')
        if origin and (len(origin) > 261 or re.fullmatch(r'https://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?', origin) is None):
            raise ValueError('Reviewed private reviewer origin invalid')
        reviewer['ReviewerOrigin'] = origin
        if args.staff_identity_outputs:
            if not args.staff_key_outputs:
                raise ValueError('Reviewed key outputs required to match the identity pool')
            identity = read_outputs(args.staff_identity_outputs, args.account_id)
            if identity.get('StaffIssuer') != 'https://cognito-idp.af-south-1.amazonaws.com/' + staff['StaffPoolId']:
                raise ValueError('Identity and trusted key publisher pools differ')
            login = identity.get('StaffLoginBaseUrl', '')
            client = identity.get('StaffClientId', '')
            if re.fullmatch(r'https://[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])\.auth\.af-south-1\.amazoncognito\.com', login) is None or re.fullmatch(r'[a-z0-9]{1,128}', client) is None:
                raise ValueError('Reviewed managed login origin or client invalid')
            reviewer.update({'StaffLoginBaseUrl': login, 'StaffClientId': client})
        session = {}
        if args.staff_session_outputs:
            broker = read_outputs(args.staff_session_outputs, args.account_id)
            expected = 'arn:aws:lambda:af-south-1:' + args.account_id + ':function:furaia-staff-session-' + args.account_id + '-af-south-1'
            if broker.get('SessionBrokerArn') != expected:
                raise ValueError('Session broker account, region or function mismatch')
            endpoint = values.get('StaffSessionEndpointId', '')
            if re.fullmatch(r'vpce-[a-f0-9]+', endpoint) is None:
                raise ValueError('Reviewed private session endpoint output required')
            session['StaffSessionEndpointId'] = endpoint
        template = json.loads((Path(__file__).parent / 'cloudformation/staging-workloads.json').read_text())
        fixed = {'ExpectedAccountId': args.account_id, 'ImageUri': args.image_uri,
                 'ApiCount': '0', 'WorkerCount': '0', 'RefresherCount': '0',
                 'RuntimeAcceptance': 'pending', 'StaffKeysEnabled': 'false',
                 'StaffSessionBrokerEnabled': 'false', 'StaffSessionEndpointId': session.get('StaffSessionEndpointId', ''),
                 **reviewer,
                 'StaffPoolId': staff.get('StaffPoolId', ''), 'StaffKeyKmsKeyId': staff.get('StaffKeyKmsKeyId', '')}
        parameters = []
        for name, definition in template['Parameters'].items():
            if name in fixed:
                value = fixed[name]
            elif name in values:
                value = values[name]
            elif 'Default' in definition:
                value = str(definition['Default'])
            else:
                raise ValueError('Missing foundation output ' + name)
            parameters.append({'ParameterKey': name, 'ParameterValue': str(value)})
        # Do not replace a reviewed parameter file or create output for invalid inputs.
        with args.output.open('x', encoding='utf-8') as output:
            output.write(json.dumps(parameters, indent=2) + '\n')
    except (ValueError, OSError) as error:
        parser.error(str(error))
    print('Prepared zero-count workloads with staff key sharing disabled; no AWS calls made.')


if __name__ == '__main__':
    main()
