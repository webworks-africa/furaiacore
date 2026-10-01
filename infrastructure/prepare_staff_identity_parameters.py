"""Prepare reviewed CloudFormation parameters offline; never call AWS."""
import argparse
import ipaddress
import json
from pathlib import Path
import re
from urllib.parse import urlsplit


def validate_url(value):
    """Require an exact DNS HTTPS URL usable by the future private staff client."""
    if not isinstance(value, str) or not re.fullmatch(
        'https://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?(?::443)?/[A-Za-z0-9/_~.-]*', value
    ):
        raise ValueError('Reviewer URLs must be exact HTTPS URLs without query, fragment, credentials or wildcards.')
    parsed = urlsplit(value)
    host = parsed.hostname
    if host is None or '.' not in host or host.endswith('.'):
        raise ValueError('Reviewer URLs must use a DNS hostname, not localhost or an IP address.')
    if any(not re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?', label) for label in host.split('.')):
        raise ValueError('Invalid reviewer DNS hostname.')
    try:
        ipaddress.ip_address(host)
    except ValueError:
        pass
    else:
        raise ValueError('Reviewer URLs must use a DNS hostname, not an IP address.')
    if parsed.port is not None and not 1 <= parsed.port <= 65535:
        raise ValueError('Invalid reviewer URL port.')
    return value


def build_parameters(account_id, domain_prefix, callback_url, logout_url):
    if not isinstance(account_id, str) or not re.fullmatch(r'[0-9]{12}', account_id):
        raise ValueError('Account ID must contain exactly twelve digits.')
    if not isinstance(domain_prefix, str) or not re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])', domain_prefix):
        raise ValueError('Domain prefix must be 3-63 lower-case letters, digits or interior hyphens.')
    if any(word in domain_prefix for word in ('aws', 'amazon', 'cognito')):
        raise ValueError('Domain prefix contains a reserved Cognito word.')
    values = {
        'ExpectedAccountId': account_id,
        'StaffDomainPrefix': domain_prefix,
        'StaffCallbackUrl': validate_url(callback_url),
        'StaffLogoutUrl': validate_url(logout_url),
    }
    return [{'ParameterKey': key, 'ParameterValue': value} for key, value in values.items()]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--account-id', required=True)
    parser.add_argument('--domain-prefix', required=True)
    parser.add_argument('--callback-url', required=True)
    parser.add_argument('--logout-url', required=True)
    parser.add_argument('--output', required=True, type=Path)
    args = parser.parse_args()
    try:
        parameters = build_parameters(args.account_id, args.domain_prefix, args.callback_url, args.logout_url)
    except ValueError as error:
        parser.error(str(error))
    # Exclusive creation avoids silently replacing a reviewed deployment input file.
    with args.output.open('x', encoding='utf-8', newline='\n') as output:
        json.dump(parameters, output, indent=2)
        output.write('\n')
    print('Parameters prepared offline. Review before any separately authorized AWS operation.')


if __name__ == '__main__':
    main()
