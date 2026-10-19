"""Offline disabled-staging input review. Never calls AWS or authorizes deployment."""
import argparse
import hashlib
import ipaddress
import json
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[1]
TEMPLATES = ('foundation', 'staff-identity', 'staff-key-publisher', 'staff-session-broker', 'appconfig-approval', 'workloads')
EVIDENCE = (
    'account-region-quotas-current-service-versions-and-budget',
    'independent-change-set-and-provisioner-permission-review',
    'reviewer-mfa-assignments-private-tls-and-session-termination',
    'distinct-author-checker-humans-and-no-alternate-permission-path',
    'image-source-base-digests-scan-and-ca-provenance',
    'bootstrap-migration-exits-and-locked-runtime-positive-negative-flows',
    'trusted-key-publication-rotation-and-current-cognito-session-check',
    'false-approval-denials-and-completed-appconfig-deployment',
    'refresher-lease-takeover-90-second-staleness-outage-and-recovery',
    'disabled-gate-final-replay-and-denied-new-key-preservation',
    'sns-confirmed-email-and-actual-probe-and-alarm-delivery',
    'monitoring-backup-restore-recovery-and-operational-ownership',
)


def unique(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise ValueError('Duplicate JSON member')
        result[key] = value
    return result


def read_parameters(path):
    if path.stat().st_size > 131072:
        raise ValueError('Parameter file exceeds review bound')
    rows = json.loads(path.read_text(encoding='utf-8-sig'), object_pairs_hook=unique)
    if not isinstance(rows, list):
        raise ValueError('Expected explicit CloudFormation parameter array')
    values = {}
    for row in rows:
        if not isinstance(row, dict) or set(row) != {'ParameterKey', 'ParameterValue'}:
            raise ValueError('Only explicit parameter key/value rows are accepted')
        key, value = row['ParameterKey'], row['ParameterValue']
        if not isinstance(key, str) or not isinstance(value, str) or key in values:
            raise ValueError('Invalid or duplicate parameter row')
        values[key] = value
    return values


def review(account, supplied, root=ROOT):
    if re.fullmatch(r'[0-9]{12}', account) is None or set(supplied) - set(TEMPLATES):
        raise ValueError('Invalid account or template selection')
    issues, stacks, resolved = [], [], {}
    for name in TEMPLATES:
        source = (root / 'infrastructure/cloudformation' / ('staging-' + name + '.json')).read_bytes()
        definitions = json.loads(source)['Parameters']
        explicit = supplied.get(name, {})
        if not isinstance(explicit, dict) or set(explicit) - set(definitions):
            raise ValueError('Unknown template parameter')
        values = {}
        missing = []
        for key, spec in definitions.items():
            value = explicit.get(key, spec.get('Default'))
            if key not in explicit and value is not None:
                value = str(value)
            if value is None:
                missing.append(key)
                continue
            if not isinstance(value, str) or spec.get('NoEcho'):
                raise ValueError('Only non-secret string inputs are accepted')
            if spec.get('AllowedPattern') and re.fullmatch(spec['AllowedPattern'], value) is None:
                issues.append(name + ':' + key + ':pattern')
            if 'AllowedValues' in spec and value not in [str(v) for v in spec['AllowedValues']]:
                issues.append(name + ':' + key + ':allowed-values')
            if len(value) < spec.get('MinLength', 0) or len(value) > spec.get('MaxLength', 4096):
                issues.append(name + ':' + key + ':length')
            if spec['Type'] == 'Number':
                try:
                    number = int(value)
                    if str(number) != value or number < spec.get('MinValue', number) or number > spec.get('MaxValue', number):
                        raise ValueError()
                except ValueError:
                    issues.append(name + ':' + key + ':number')
            if key.endswith('Enabled') and value != 'false':
                issues.append(name + ':' + key + ':activation')
            if key.endswith('Acceptance') and value != 'pending':
                issues.append(name + ':' + key + ':attestation')
            if key in ('ApiCount', 'WorkerCount', 'RefresherCount') and value != '0':
                issues.append(name + ':' + key + ':count')
            if key == 'ExpectedAccountId' and value != account:
                issues.append(name + ':account-mismatch')
            for arn in re.findall(r'arn:aws:[^\s,]+', value):
                parts = arn.split(':', 5)
                if len(parts) != 6 or (parts[3] and parts[3] != 'af-south-1') or (parts[4] and parts[4] != account):
                    issues.append(name + ':' + key + ':arn-scope')
            if key == 'ImageUri' and re.fullmatch(re.escape(account) + r'\.dkr\.ecr\.af-south-1\.amazonaws\.com/[a-z0-9][a-z0-9._/-]*@sha256:[a-f0-9]{64}', value) is None:
                issues.append(name + ':image-scope-or-digest')
            values[key] = value
        resolved[name] = values
        stacks.append({'template': name, 'source_sha256': hashlib.sha256(source).hexdigest(),
                       'parameter_file_supplied': name in supplied,
                       'resolved_inputs_sha256': hashlib.sha256(json.dumps(values, sort_keys=True, separators=(',', ':')).encode()).hexdigest(),
                       'missing_parameters': missing})
    foundation = resolved['foundation']
    try:
        vpc = ipaddress.IPv4Network(foundation['VpcCidr'])
        subnets = [ipaddress.IPv4Network(foundation[key]) for key in ('AppSubnetACidr', 'AppSubnetBCidr', 'DataSubnetACidr', 'DataSubnetBCidr')]
        if any(not net.subnet_of(vpc) or net == vpc for net in subnets) or any(a.overlaps(b) for i, a in enumerate(subnets) for b in subnets[i + 1:]):
            raise ValueError()
    except (ValueError, KeyError):
        issues.append('foundation:subnet-layout')
    if 'AvailabilityZones' in foundation:
        zones = foundation['AvailabilityZones'].split(',')
        if len(zones) != 2 or len(set(zones)) != 2 or any(re.fullmatch(r'af-south-1[a-z]', z) is None for z in zones):
            issues.append('foundation:two-distinct-region-zones')
    approval = resolved['appconfig-approval']
    if approval.get('AuthorSsoRolePath') and approval.get('AuthorSsoRolePath') == approval.get('CheckerSsoRolePath'):
        issues.append('appconfig-approval:same-role')
    for key in ('AppConfigApplicationId', 'AppConfigEnvironmentId', 'AppConfigProfileId', 'StaffPoolId', 'StaffClientId'):
        values = {rows[key] for rows in resolved.values() if rows.get(key)}
        if len(values) > 1:
            issues.append('cross-stack:' + key + ':mismatch')
    complete = not issues and all(not stack['missing_parameters'] for stack in stacks)
    return {'schema_version': 1, 'region': 'af-south-1', 'scope': 'disabled-definitions-only',
            'offline_inputs_complete': complete, 'deployment_authorized': False,
            'aws_state_verified': False, 'stacks': stacks, 'issues': sorted(set(issues)),
            'evidence': [{'requirement': item, 'status': 'pending'} for item in EVIDENCE]}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--account-id', required=True)
    parser.add_argument('--parameters', action='append', default=[], metavar='NAME=PATH')
    parser.add_argument('--output', type=Path, help='Exclusive new JSON report; never overwrites')
    args = parser.parse_args()
    try:
        supplied = {}
        for item in args.parameters:
            name, separator, path = item.partition('=')
            if not separator or name not in TEMPLATES or name in supplied:
                raise ValueError('Invalid or duplicate template selection')
            supplied[name] = read_parameters(Path(path))
        report = review(args.account_id, supplied)
        rendered = json.dumps(report, indent=2) + '\n'
        if args.output:
            with args.output.open('x', encoding='utf-8') as output:
                output.write(rendered)
        else:
            print(rendered, end='')
        return 0 if report['offline_inputs_complete'] else 1
    except (ValueError, OSError, KeyError, TypeError):
        # Never print supplied values, paths, credentials or parser/SDK payloads.
        print('Offline preflight rejected input or could not create a new report.')
        return 2


if __name__ == '__main__':
    raise SystemExit(main())
