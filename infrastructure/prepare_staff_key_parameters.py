"""Write disabled, reviewable publisher inputs once. No AWS calls."""
import argparse
import json
from pathlib import Path
import re


def parameters(account, pool, topic=''):
    if re.fullmatch(r'[0-9]{12}', account) is None or re.fullmatch(r'af-south-1_[A-Za-z0-9]+', pool) is None:
        raise ValueError('A dedicated staging account ID and af-south-1 staff pool ID are required.')
    if re.fullmatch(r'[A-Za-z0-9_-]{0,256}', topic) is None:
        raise ValueError('Invalid optional staging SNS topic name.')
    return [{'ParameterKey': key, 'ParameterValue': value} for key, value in (
        ('ExpectedAccountId', account), ('StaffPoolId', pool), ('PublisherEnabled', 'false'), ('AlarmTopicName', topic))]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--account-id', required=True)
    parser.add_argument('--staff-pool-id', required=True)
    parser.add_argument('--alarm-topic-name', default='')
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    try:
        values = parameters(args.account_id, args.staff_pool_id, args.alarm_topic_name)
        with args.output.open('x', encoding='utf-8') as file:
            file.write(json.dumps(values, indent=2) + '\n')
    except (ValueError, OSError) as error:
        parser.error(str(error))


if __name__ == '__main__':
    main()
