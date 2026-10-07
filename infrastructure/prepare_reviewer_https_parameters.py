"""Prepare a disabled reviewer HTTPS parameter fragment offline. No AWS calls."""
import argparse
import json
from pathlib import Path
import re
from urllib.parse import urlsplit

from prepare_staff_identity_parameters import build_parameters as validate_identity


def read_identity(path):
    rows = json.loads(Path(path).read_text(encoding='utf-8-sig'))
    if not isinstance(rows, list):
        raise ValueError('Expected the reviewed identity parameter array, not stack outputs.')
    values = {}
    for row in rows:
        if not isinstance(row, dict) or set(row) != {'ParameterKey', 'ParameterValue'}:
            raise ValueError('Malformed identity parameter row.')
        key, value = row['ParameterKey'], row['ParameterValue']
        if not isinstance(key, str) or not isinstance(value, str) or key in values:
            raise ValueError('Invalid or duplicate identity parameter.')
        values[key] = value
    if set(values) != {'ExpectedAccountId', 'StaffDomainPrefix', 'StaffCallbackUrl', 'StaffLogoutUrl'}:
        raise ValueError('Unexpected or missing identity parameter.')
    validate_identity(values['ExpectedAccountId'], values['StaffDomainPrefix'], values['StaffCallbackUrl'], values['StaffLogoutUrl'])
    return values


def build_parameters(account_id, hostname, certificate_arn, identity):
    if not isinstance(account_id, str) or re.fullmatch(r'[0-9]{12}', account_id) is None:
        raise ValueError('Account ID must be twelve digits.')
    if not isinstance(hostname, str) or len(hostname) > 253 or re.fullmatch(
        r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?', hostname
    ) is None:
        raise ValueError('Use an exact lower-case DNS hostname, without port, URL or wildcard.')
    if hostname.endswith(('.localhost', '.test', '.invalid', '.example')) or any(
        hostname == root or hostname.endswith('.' + root) for root in ['example.com', 'example.net', 'example.org']
    ):
        raise ValueError('A controlled real DNS hostname is required, not a reserved example hostname.')
    if not isinstance(certificate_arn, str):
        raise ValueError('Certificate ARN must be a string.')
    match = re.fullmatch(r'arn:aws:acm:af-south-1:' + account_id + r':certificate/([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})', certificate_arn)
    if match is None:
        raise ValueError('Certificate must belong to the exact staging account and af-south-1.')
    if not isinstance(identity, dict) or set(identity) != {'ExpectedAccountId', 'StaffDomainPrefix', 'StaffCallbackUrl', 'StaffLogoutUrl'}:
        raise ValueError('Reviewed exact identity parameters are required.')
    validate_identity(identity['ExpectedAccountId'], identity['StaffDomainPrefix'], identity['StaffCallbackUrl'], identity['StaffLogoutUrl'])
    if identity['ExpectedAccountId'] != account_id:
        raise ValueError('Identity and foundation must use the same staging account.')
    for key in ['StaffCallbackUrl', 'StaffLogoutUrl']:
        if urlsplit(identity[key]).hostname != hostname:
            raise ValueError('Callback and logout must use the exact reviewer hostname.')
    if identity['StaffCallbackUrl'] != 'https://' + hostname + '/staff/callback' or identity['StaffLogoutUrl'] != 'https://' + hostname + '/staff/signed-out':
        raise ValueError('Reviewer client requires canonical exact /staff/callback and /staff/signed-out URLs, without explicit ports.')
    values = {'ExpectedAccountId': account_id, 'ReviewerHttpsEnabled': 'false',
              'ReviewerHostname': hostname, 'ReviewerCertificateId': match.group(1)}
    return [{'ParameterKey': key, 'ParameterValue': value} for key, value in values.items()]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--account-id', required=True)
    parser.add_argument('--hostname', required=True)
    parser.add_argument('--certificate-arn', required=True)
    parser.add_argument('--staff-identity-parameters', required=True, type=Path)
    parser.add_argument('--output', required=True, type=Path)
    args = parser.parse_args()
    try:
        values = build_parameters(args.account_id, args.hostname, args.certificate_arn, read_identity(args.staff_identity_parameters))
    except (ValueError, OSError) as error:
        parser.error(str(error))
    with args.output.open('x', encoding='utf-8', newline='\n') as output:
        json.dump(values, output, indent=2)
        output.write('\n')
    print('Disabled HTTPS parameter fragment prepared offline. Merge with reviewed foundation inputs; no deployment or activation.')


if __name__ == '__main__':
    main()
