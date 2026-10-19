"""Prepare disabled approval infrastructure parameters offline; never fetch or overwrite."""
import argparse
import json
from pathlib import Path
import re
from prepare_workload_parameters import read_outputs

ROLE = r'aws-reserved/sso\.amazonaws\.com/(?:[a-z]{2}-[a-z]+-[0-9]/)?AWSReservedSSO_[A-Za-z0-9_+=,.@-]+_[a-f0-9]{16}'


def build_parameters(account, outputs, author, checker):
    if not isinstance(account, str) or re.fullmatch(r'[0-9]{12}', account) is None:
        raise ValueError('Expected twelve-digit staging account.')
    paths = []
    for arn in [author, checker]:
        if not isinstance(arn, str):
            raise ValueError('Identity Center role ARN required.')
        match = re.fullmatch(r'arn:aws:iam::' + account + ':role/(' + ROLE + ')', arn)
        if match is None:
            raise ValueError('Use an exact Identity Center role in the reviewed staging account.')
        paths.append(match[1])
    if paths[0] == paths[1]:
        raise ValueError('Separate author/checker roles required; verify disjoint human assignments before activation.')
    values = {'ExpectedAccountId': account, 'AuthorSsoRolePath': paths[0], 'CheckerSsoRolePath': paths[1],
              'ExecutionEnabled': 'false', 'ReviewedDocumentVersion': '1',
              'IdentitySeparationAcceptance': 'pending', 'OperatorPermissionsAcceptance': 'pending'}
    for name in ['AppConfigApplicationId', 'AppConfigEnvironmentId', 'AppConfigProfileId']:
        value = outputs.get(name)
        if not isinstance(value, str) or re.fullmatch(r'[a-z0-9]{4,7}', value) is None:
            raise ValueError('Missing or invalid reviewed foundation AppConfig ID: ' + name)
        values[name] = value
    return [{'ParameterKey': key, 'ParameterValue': value} for key, value in values.items()]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--foundation-outputs', type=Path, required=True)
    parser.add_argument('--account-id', required=True)
    parser.add_argument('--author-role-arn', required=True)
    parser.add_argument('--checker-role-arn', required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    try:
        parameters = build_parameters(args.account_id, read_outputs(args.foundation_outputs, args.account_id), args.author_role_arn, args.checker_role_arn)
        with args.output.open('x', encoding='utf-8', newline='\n') as output:
            output.write(json.dumps(parameters, indent=2) + '\n')
    except (ValueError, OSError) as error:
        parser.error(str(error))
    print('Disabled approval parameters prepared offline; no resources, deployment, notification or activation.')


if __name__ == '__main__':
    main()
