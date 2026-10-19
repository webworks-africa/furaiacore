"""Validate exact downloaded candidate bytes and emit SSM inputs offline; no AWS calls."""
import argparse
import json
from pathlib import Path
import re
from automation.appconfig_approval import validate_content


def proposal(raw, version, change):
    if not isinstance(version, str) or re.fullmatch(r'[1-9][0-9]{0,8}', version) is None:
        raise ValueError('Explicit numeric hosted configuration version required.')
    if not isinstance(change, str) or re.fullmatch(r'[A-Z0-9][A-Z0-9._-]{0,63}', change) is None:
        raise ValueError('Use a bounded non-secret change/ticket identifier.')
    return {'ConfigurationVersion': [version], 'CandidateSha256': [validate_content(raw)], 'ChangeId': [change]}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--candidate-file', type=Path, required=True)
    parser.add_argument('--configuration-version', required=True)
    parser.add_argument('--change-id', required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    try:
        with args.candidate_file.open('rb') as candidate:
            values = proposal(candidate.read(1025), args.configuration_version, args.change_id)
        with args.output.open('x', encoding='utf-8', newline='\n') as output:
            output.write(json.dumps(values, indent=2) + '\n')
    except (ValueError, OSError) as error:
        parser.error(str(error))
    print('False-only candidate inputs prepared offline; no execution or approval submitted.')


if __name__ == '__main__':
    main()
