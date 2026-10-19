"""Embedded SSM Automation code. No invocation, client or AWS call at import time."""
from datetime import datetime, timezone
import hashlib
import json
import re

FLAG = 'furaia.money_writes_enabled'


def invalid():
    raise ValueError('AppConfig approval failed closed. Inspect execution and deployment state before any retry.') from None


def unique_object(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            invalid()
        result[key] = value
    return result


def validate_content(raw):
    if not isinstance(raw, bytes) or not 1 <= len(raw) <= 1024:
        invalid()
    try:
        value = json.loads(raw.decode('utf-8'), object_pairs_hook=unique_object)
    except (ValueError, UnicodeError):
        invalid()
    # Initial staging approval only. Enabling writes requires a separate reviewed batch.
    if not isinstance(value, dict) or set(value) != {FLAG} or value[FLAG] is not False:
        invalid()
    return hashlib.sha256(raw).hexdigest()


def sdk_client(service):
    import boto3
    from botocore.config import Config
    if service not in ('appconfig', 'ssm'):
        invalid()
    return boto3.client(service, region_name='af-south-1',
                        endpoint_url='https://' + service + '.af-south-1.amazonaws.com',
                        config=Config(connect_timeout=2, read_timeout=5,
                                      retries={'total_max_attempts': 1, 'mode': 'standard'}, proxies={}))


def run(events, factory=sdk_client):
    try:
        required = {'enabled', 'phase', 'application', 'environment', 'profile', 'strategy', 'version', 'sha256', 'approval', 'executionId', 'documentName', 'documentVersion'}
        if not isinstance(events, dict) or set(events) != required or events['enabled'] != 'true':
            invalid()
        if events['phase'] not in ('inspect', 'deploy') or (events['phase'] == 'deploy' and events['approval'] != 'Approved'):
            invalid()
        for field in ('application', 'environment', 'profile', 'strategy'):
            if not isinstance(events[field], str) or re.fullmatch(r'[a-z0-9]{4,7}', events[field]) is None:
                invalid()
        if not isinstance(events['version'], str) or re.fullmatch(r'[1-9][0-9]{0,8}', events['version']) is None:
            invalid()
        if not isinstance(events['sha256'], str) or re.fullmatch(r'[a-f0-9]{64}', events['sha256']) is None:
            invalid()
        if not isinstance(events['executionId'], str) or re.fullmatch(r'[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}', events['executionId']) is None:
            invalid()
        if not isinstance(events['documentName'], str) or re.fullmatch(r'furaia-flag-approve-false-[0-9]{12}-af-south-1', events['documentName']) is None:
            invalid()
        if not isinstance(events['documentVersion'], str) or re.fullmatch(r'[1-9][0-9]{0,5}', events['documentVersion']) is None:
            invalid()
        ssm = factory('ssm')
        execution = ssm.get_automation_execution(AutomationExecutionId=events['executionId']).get('AutomationExecution', {})
        if execution.get('Mode') != 'Auto' or execution.get('AutomationExecutionId') != events['executionId'] or execution.get('DocumentName') != events['documentName'] or execution.get('DocumentVersion') != events['documentVersion']:
            invalid()
        if any(execution.get(key) for key in ['ParentAutomationExecutionId', 'TargetLocations', 'TargetLocationsURL', 'TargetMaps', 'TargetParameterName', 'Targets']):
            invalid()
        steps = execution.get('StepExecutions', [])
        if not isinstance(steps, list) or execution.get('StepExecutionsTruncated') or any(not isinstance(step, dict) or step.get('OverriddenParameters') for step in steps):
            invalid()
        if events['phase'] == 'deploy':
            approvals = [step for step in steps if step.get('StepName') == 'independentApproval']
            if len(approvals) != 1 or approvals[0].get('StepStatus') != 'Success':
                invalid()
            ended = approvals[0].get('ExecutionEndTime')
            if not isinstance(ended, datetime) or ended.tzinfo is None or not 0 <= datetime.now(timezone.utc).timestamp() - ended.timestamp() <= 60:
                invalid()
        if events['phase'] == 'inspect':
            ssm.add_tags_to_resource(ResourceType='Automation', ResourceId=events['executionId'],
                Tags=[{'Key': 'FuraiaAppConfigApproval', 'Value': 'false-v1'}])
        client = factory('appconfig')
        version = int(events['version'])
        candidate = client.get_hosted_configuration_version(ApplicationId=events['application'],
                    ConfigurationProfileId=events['profile'], VersionNumber=version)
        stream = candidate.get('Content')
        if stream is None:
            invalid()
        try:
            raw = stream.read(1025)
        finally:
            stream.close()
        if candidate.get('ApplicationId') != events['application'] or candidate.get('ConfigurationProfileId') != events['profile']:
            invalid()
        if type(candidate.get('VersionNumber')) is not int or candidate['VersionNumber'] != version or candidate.get('ContentType') != 'application/json':
            invalid()
        digest = validate_content(raw)
        if digest != events['sha256']:
            invalid()
        if events['phase'] == 'inspect':
            return {'version': version, 'sha256': digest, 'money_writes_enabled': False}
        response = client.start_deployment(ApplicationId=events['application'], EnvironmentId=events['environment'],
                    DeploymentStrategyId=events['strategy'], ConfigurationProfileId=events['profile'],
                    ConfigurationVersion=str(version), Description='Furaia reviewed false-only staging configuration')
        number = response.get('DeploymentNumber')
        if type(number) is not int or number < 1:
            invalid()
        # Submission is not successful completion; operator must inspect GetDeployment.
        return {'deployment_number': number, 'status': 'submitted', 'sha256': digest, 'version': version}
    except Exception:
        invalid()


def handler(events, context):
    return run(events)
