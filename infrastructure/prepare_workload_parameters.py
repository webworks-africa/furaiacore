"""Generate zero-count CloudFormation workload inputs locally from foundation outputs."""
import argparse
import json
from pathlib import Path
import re

parser = argparse.ArgumentParser()
parser.add_argument('--foundation-outputs', type=Path, required=True, help='JSON from authorized describe-stacks, or exported Outputs array')
parser.add_argument('--account-id', required=True)
parser.add_argument('--image-uri', required=True)
parser.add_argument('--output', type=Path, required=True)
args = parser.parse_args()
if not re.fullmatch(r'[0-9]{12}', args.account_id):
    parser.error('Expected 12-digit account ID')
if not re.fullmatch(re.escape(args.account_id) + r'\.dkr\.ecr\.af-south-1\.amazonaws\.com/[^ ]+@sha256:[a-f0-9]{64}', args.image_uri):
    parser.error('Image must be a digest in the supplied staging account and region')
raw = json.loads(args.foundation_outputs.read_text())
outputs = raw['Stacks'][0]['Outputs'] if isinstance(raw, dict) and 'Stacks' in raw else raw
values = {x['OutputKey']: x['OutputValue'] for x in outputs}
template = json.loads((Path(__file__).parent / 'cloudformation/staging-workloads.json').read_text())
parameters = []
for name, definition in template['Parameters'].items():
    if name == 'ExpectedAccountId':
        value = args.account_id
    elif name == 'ImageUri':
        value = args.image_uri
    elif name in values:
        value = values[name]
    elif 'Default' in definition:
        value = str(definition['Default'])
    else:
        parser.error('Missing foundation output ' + name)
    parameters.append({'ParameterKey':name,'ParameterValue':str(value)})
args.output.write_text(json.dumps(parameters, indent=2) + '\n')
print('Prepared zero-count workload parameters; no AWS calls made.')
